<?php
declare(strict_types=1);

namespace Storeframe\Rustpack\Test\Unit\Model;

use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\State;
use Magento\Framework\App\View\Deployment\Version\StorageInterface;
use Magento\Framework\Filesystem;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Storeframe\Rustpack\Console\Command\Status;
use Storeframe\Rustpack\Model\Binary;
use Storeframe\Rustpack\Model\DevPageCache;
use Storeframe\Rustpack\Model\ErrorCounter;
use Storeframe\Rustpack\Model\SelfCheck;
use Storeframe\Rustpack\Model\StepBack;

/**
 * The master switch in Model/SelfCheck.php, the feature and runtime lines of
 * Console/Command/Status.php, and the switch defaults in etc/config.xml.
 */
class SelfCheckTransformActiveTest extends TestCase
{
    /**
     * A SelfCheck over the given config flags (path => on); anything not listed is off.
     *
     * @param array<string, bool> $flags
     * @return SelfCheck
     */
    private function make(array $flags): SelfCheck
    {
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('isSetFlag')->willReturnCallback(
            static fn($path): bool => !empty($flags[$path])
        );
        return new SelfCheck(
            $config,
            $this->createStub(State::class),
            $this->createStub(Filesystem::class),
            $this->createStub(StorageInterface::class),
            $this->createStub(CacheInterface::class)
        );
    }

    /**
     * The master switch and every feature switch.
     *
     * @param bool $enabled
     * @param bool $features
     * @return array<string, bool>
     */
    private static function flags(bool $enabled, bool $features): array
    {
        $f = [SelfCheck::XML_ADMIN_ENABLED => $enabled];
        foreach (SelfCheck::TRANSFORMS as $name) {
            $f['rustpack/admin/' . $name] = $features;
        }
        return $f;
    }

    /**
     * A checked manifest in which the deploy applied every feature (or none).
     *
     * @param bool $applied
     * @param bool $ok
     * @return array<string, mixed>
     */
    private static function manifest(bool $applied, bool $ok = true): array
    {
        $t = [];
        foreach (SelfCheck::TRANSFORMS as $name) {
            $t[$name] = [
                'on' => $applied,
                'applied' => $applied,
                'bundles' => $name === 'grid_data_once' ? [] : ['core'],
                'reason' => $applied ? null : 'code differs',
            ];
        }
        return ['ok' => $ok, 'transforms' => $t];
    }

    /**
     * A rustpack:status command over the given SelfCheck.
     *
     * @param SelfCheck $selfCheck
     * @return Status
     */
    private function command(SelfCheck $selfCheck): Status
    {
        return new Status(
            $selfCheck,
            $this->createStub(Binary::class),
            $this->createStub(Filesystem::class),
            $this->createStub(ErrorCounter::class),
            $this->createStub(StepBack::class),
            $this->createStub(StoreManagerInterface::class),
            $this->createStub(DevPageCache::class)
        );
    }

    /**
     * The feature lines rustpack:status prints for a checked manifest.
     *
     * @param SelfCheck $selfCheck
     * @param array<string, mixed> $c
     * @return string[]
     */
    private function lines(SelfCheck $selfCheck, array $c): array
    {
        $method = new \ReflectionMethod(Status::class, 'transformLines');
        return $method->invoke($this->command($selfCheck), $c, $selfCheck->switches());
    }

    /**
     * The runtime switch lines rustpack:status prints.
     *
     * @param SelfCheck $selfCheck
     * @return string[]
     */
    private function runtime(SelfCheck $selfCheck): array
    {
        $method = new \ReflectionMethod(Status::class, 'runtimeLines');
        return $method->invoke($this->command($selfCheck));
    }

    public function testMasterSwitchOffMakesNoFeatureActive(): void
    {
        // Master switch off: no feature is active, whatever its own switch and the deploy say.
        $off = $this->make(self::flags(false, true));
        foreach (SelfCheck::TRANSFORMS as $name) {
            self::assertFalse(
                $off->transformActive(self::manifest(true), $name),
                "enabled 0, feature 1, applied: $name"
            );
        }
    }

    public function testMasterSwitchOnKeepsTheEarlierAnswer(): void
    {
        // Master switch on: the result of before this change (manifest ok + applied + feature switch).
        $on = $this->make(self::flags(true, true));
        $onFeaturesOff = $this->make(self::flags(true, false));
        foreach (SelfCheck::TRANSFORMS as $name) {
            self::assertTrue(
                $on->transformActive(self::manifest(true), $name),
                "enabled 1, feature 1, applied: $name"
            );
            self::assertFalse(
                $on->transformActive(self::manifest(false), $name),
                "enabled 1, feature 1, not applied: $name"
            );
            self::assertFalse(
                $on->transformActive(self::manifest(true, false), $name),
                "enabled 1, feature 1, manifest not ok: $name"
            );
            self::assertFalse(
                $on->transformActive(['ok' => true, 'transforms' => []], $name),
                "enabled 1, feature 1, no manifest entry: $name"
            );
            self::assertFalse(
                $onFeaturesOff->transformActive(self::manifest(true), $name),
                "enabled 1, feature 0, applied: $name"
            );
        }
    }

    public function testOneFeatureSwitchOnItsOwn(): void
    {
        $one = $this->make([SelfCheck::XML_ADMIN_ENABLED => true, 'rustpack/admin/grid_data_once' => true]);
        self::assertTrue($one->transformActive(self::manifest(true), 'grid_data_once'), 'only grid_data_once on');
        self::assertFalse(
            $one->transformActive(self::manifest(true), 'template_guard'),
            'only grid_data_once on: template_guard'
        );
    }

    public function testStatusFeatureLinesUseTheSameAnswer(): void
    {
        $off = $this->make(self::flags(false, true));
        $on = $this->make(self::flags(true, true));
        self::assertSame(
            [
                'template_guard: inactive (rustpack disabled)',
                'grid_data_once: inactive (rustpack disabled)',
                'grid_rows_early: inactive (rustpack disabled)',
                'pagebuilder_on_open: inactive (rustpack disabled)',
            ],
            $this->lines($off, self::manifest(true)),
            'status, enabled 0, feature 1, applied'
        );
        self::assertSame(
            [
                'template_guard: active (bundles: core)',
                'grid_data_once: active',
                'grid_rows_early: active (bundles: core)',
                'pagebuilder_on_open: active (bundles: core)',
            ],
            $this->lines($on, self::manifest(true)),
            'status, enabled 1, feature 1, applied'
        );
        foreach ([false, true] as $enabled) {
            $e = (int) $enabled;
            self::assertSame(
                [
                    'template_guard: switched off after the deploy; its bundles (core) are not used until the next'
                        . ' deploy',
                    'grid_data_once: switched off after the deploy; its bundles (none) are not used until the next'
                        . ' deploy',
                    'grid_rows_early: switched off after the deploy; its bundles (core) are not used until the next'
                        . ' deploy',
                    'pagebuilder_on_open: switched off after the deploy; its bundles (core) are not used until the'
                        . ' next deploy',
                ],
                $this->lines($this->make(self::flags($enabled, false)), self::manifest(true)),
                "status, enabled $e, feature 0, applied"
            );
            self::assertSame(
                [
                    'template_guard: not active: switched on after the deploy; takes effect after the next deploy',
                    'grid_data_once: not active: switched on after the deploy; takes effect after the next deploy',
                    'grid_rows_early: not active: switched on after the deploy; takes effect after the next deploy',
                    'pagebuilder_on_open: not active: switched on after the deploy; takes effect after the next'
                        . ' deploy',
                ],
                $this->lines($this->make(self::flags($enabled, true)), self::manifest(false)),
                "status, enabled $e, feature 1, not applied"
            );
            self::assertSame(
                [],
                $this->lines($this->make(self::flags($enabled, false)), self::manifest(false)),
                "status, enabled $e, feature 0, not applied"
            );
        }
        foreach ($this->lines($off, self::manifest(true)) as $line) {
            self::assertFalse(
                str_ends_with($line, ': active') || str_contains($line, ': active '),
                "status, enabled 0: no line says active: $line"
            );
        }
    }

    public function testRuntimeSwitchesActOnlyWhileRustpackIsEnabled(): void
    {
        // Runtime switches (no deploy needed): each acts only while rustpack is enabled.
        $cases = [
            [false, false, false, 'off'],
            [false, true, false, 'inactive (rustpack disabled)'],
            [true, false, false, 'off'],
            [true, true, true, 'on'],
        ];
        foreach ($cases as [$enabled, $switch, $acts, $word]) {
            $e = (int) $enabled;
            $w = (int) $switch;
            $sc = $this->make([SelfCheck::XML_ADMIN_ENABLED => $enabled, SelfCheck::XML_PAINT_FIRST => $switch]);
            self::assertSame($acts, $sc->isPaintFirstEnabled(), "paint_first: enabled $e, switch $w: acts");
            self::assertSame($switch, $sc->paintFirstSwitch(), "paint_first: enabled $e, switch $w: switch as set");
            self::assertSame(
                'loading order, page first (rustpack/admin/paint_first): ' . $word,
                $this->runtime($sc)[0],
                "paint_first: enabled $e, switch $w: status line"
            );
            $pr = $this->make([SelfCheck::XML_ADMIN_ENABLED => $enabled, SelfCheck::XML_PRERENDER => $switch]);
            self::assertSame($acts, $pr->isPrerenderEnabled(), "prerender: enabled $e, switch $w: acts");
            self::assertSame($switch, $pr->prerenderSwitch(), "prerender: enabled $e, switch $w: switch as set");
            self::assertSame(
                'next page prepared ahead of the click (rustpack/admin/prerender): ' . $word,
                $this->runtime($pr)[1],
                "prerender: enabled $e, switch $w: status line, the last one"
            );
            self::assertSame(
                [2, 'loading order, page first (rustpack/admin/paint_first): off'],
                [count($this->runtime($pr)), $this->runtime($pr)[0]],
                "prerender: enabled $e, switch $w: the other line stays off"
            );
        }
    }

    public function testConfigXmlTurnsEverySwitchOn(): void
    {
        // Defaults (etc/config.xml): every switch is on, so an install takes effect at once.
        $xml = simplexml_load_string((string) file_get_contents(__DIR__ . '/../../../etc/config.xml'));
        $defaults = $xml->default->rustpack;
        self::assertSame(
            [
                'enabled' => '1',
                'template_guard' => '1',
                'grid_data_once' => '1',
                'grid_rows_early' => '1',
                'pagebuilder_on_open' => '1',
                'paint_first' => '1',
                'prerender' => '1',
            ],
            array_map('strval', (array) $defaults->admin),
            'config.xml: the admin switches, all on'
        );
        self::assertSame(
            ['1', '1', ''],
            [
                (string) $defaults->storefront->enabled,
                (string) $defaults->storefront->build,
                (string) $defaults->storefront->exclude_handles,
            ],
            'config.xml: the storefront switches on, no page type excluded'
        );
        self::assertSame(
            [],
            array_values(array_diff(SelfCheck::TRANSFORMS, array_keys((array) $defaults->admin))),
            'config.xml: every behaviour feature has its default'
        );
    }
}
