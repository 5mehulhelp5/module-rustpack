<?php
declare(strict_types=1);

/**
 * Standalone check of the master switch in Model/SelfCheck.php and of the feature lines of
 * Console/Command/Status.php (no PHPUnit, no Magento needed):
 *   php app/code/Storeframe/Rustpack/Test/Unit/Model/SelfCheckTransformActiveTest.php
 * Exit code 0 when every case passes, 1 otherwise.
 */

namespace Magento\Framework\App\Config {
    interface ScopeConfigInterface
    {
        public function isSetFlag(string $path): bool;
    }
}

namespace Magento\Framework\App {
    interface CacheInterface
    {
    }

    class State
    {
    }
}

namespace Magento\Framework\App\View\Deployment\Version {
    interface StorageInterface
    {
    }
}

namespace Magento\Framework {
    class Filesystem
    {
    }
}

namespace Symfony\Component\Console\Command {
    class Command
    {
    }
}

namespace {
    use Magento\Framework\App\CacheInterface;
    use Magento\Framework\App\Config\ScopeConfigInterface;
    use Magento\Framework\App\State;
    use Magento\Framework\App\View\Deployment\Version\StorageInterface;
    use Magento\Framework\Filesystem;
    use Storeframe\Rustpack\Console\Command\Status;
    use Storeframe\Rustpack\Model\SelfCheck;

    require_once __DIR__ . '/../../../Model/SelfCheck.php';
    require_once __DIR__ . '/../../../Console/Command/Status.php';

    $failures = 0;
    $checks = 0;
    $check = static function (string $name, mixed $expected, mixed $actual) use (&$failures, &$checks): void {
        $checks++;
        if ($expected !== $actual) {
            $failures++;
            fwrite(STDERR, sprintf("FAIL %s\n  expected %s\n  actual   %s\n", $name, var_export($expected, true), var_export($actual, true)));
        }
    };

    /** A SelfCheck over the given config flags (path => on); anything not listed is off. */
    $make = static function (array $flags): SelfCheck {
        $config = new class($flags) implements ScopeConfigInterface {
            public function __construct(private readonly array $flags)
            {
            }

            public function isSetFlag(string $path): bool
            {
                return !empty($this->flags[$path]);
            }
        };
        return new SelfCheck($config, new State(), new Filesystem(), new class implements StorageInterface {
        }, new class implements CacheInterface {
        });
    };
    $flags = static function (bool $enabled, bool $features): array {
        $f = [SelfCheck::XML_ADMIN_ENABLED => $enabled];
        foreach (SelfCheck::TRANSFORMS as $name) {
            $f['rustpack/admin/' . $name] = $features;
        }
        return $f;
    };
    /** A checked manifest in which the deploy applied every feature (or none). */
    $manifest = static function (bool $applied, bool $ok = true): array {
        $t = [];
        foreach (SelfCheck::TRANSFORMS as $name) {
            $t[$name] = ['on' => $applied, 'applied' => $applied, 'bundles' => $name === 'grid_data_once' ? [] : ['core'],
                'reason' => $applied ? null : 'code differs'];
        }
        return ['ok' => $ok, 'transforms' => $t];
    };

    // Master switch off: no feature is active, whatever its own switch and the deploy say.
    $off = $make($flags(false, true));
    foreach (SelfCheck::TRANSFORMS as $name) {
        $check("enabled 0, feature 1, applied: $name", false, $off->transformActive($manifest(true), $name));
    }
    // Master switch on: the result of before this change (manifest ok + applied + feature switch).
    $on = $make($flags(true, true));
    $onFeaturesOff = $make($flags(true, false));
    foreach (SelfCheck::TRANSFORMS as $name) {
        $check("enabled 1, feature 1, applied: $name", true, $on->transformActive($manifest(true), $name));
        $check("enabled 1, feature 1, not applied: $name", false, $on->transformActive($manifest(false), $name));
        $check("enabled 1, feature 1, manifest not ok: $name", false, $on->transformActive($manifest(true, false), $name));
        $check("enabled 1, feature 1, no manifest entry: $name", false, $on->transformActive(['ok' => true, 'transforms' => []], $name));
        $check("enabled 1, feature 0, applied: $name", false, $onFeaturesOff->transformActive($manifest(true), $name));
    }
    // One feature switch on its own.
    $one = $make([SelfCheck::XML_ADMIN_ENABLED => true, 'rustpack/admin/grid_data_once' => true]);
    $check('only grid_data_once on', true, $one->transformActive($manifest(true), 'grid_data_once'));
    $check('only grid_data_once on: template_guard', false, $one->transformActive($manifest(true), 'template_guard'));

    // rustpack:status feature lines use the same answer.
    $lines = static function (SelfCheck $selfCheck, array $c): array {
        $class = new \ReflectionClass(Status::class);
        $status = $class->newInstanceWithoutConstructor();
        $class->getProperty('selfCheck')->setValue($status, $selfCheck);
        return $class->getMethod('transformLines')->invoke($status, $c, $selfCheck->switches());
    };
    $check('status, enabled 0, feature 1, applied', [
        'template_guard: inactive (rustpack disabled)',
        'grid_data_once: inactive (rustpack disabled)',
        'grid_rows_early: inactive (rustpack disabled)',
        'pagebuilder_on_open: inactive (rustpack disabled)',
    ], $lines($off, $manifest(true)));
    $check('status, enabled 1, feature 1, applied', [
        'template_guard: active (bundles: core)',
        'grid_data_once: active',
        'grid_rows_early: active (bundles: core)',
        'pagebuilder_on_open: active (bundles: core)',
    ], $lines($on, $manifest(true)));
    foreach ([false, true] as $enabled) {
        $e = (int) $enabled;
        $check("status, enabled $e, feature 0, applied", [
            'template_guard: switched off after the deploy; its bundles (core) are not used until the next deploy',
            'grid_data_once: switched off after the deploy; its bundles (none) are not used until the next deploy',
            'grid_rows_early: switched off after the deploy; its bundles (core) are not used until the next deploy',
            'pagebuilder_on_open: switched off after the deploy; its bundles (core) are not used until the next deploy',
        ], $lines($make($flags($enabled, false)), $manifest(true)));
        $check("status, enabled $e, feature 1, not applied", [
            'template_guard: not active: switched on after the deploy; takes effect after the next deploy',
            'grid_data_once: not active: switched on after the deploy; takes effect after the next deploy',
            'grid_rows_early: not active: switched on after the deploy; takes effect after the next deploy',
            'pagebuilder_on_open: not active: switched on after the deploy; takes effect after the next deploy',
        ], $lines($make($flags($enabled, true)), $manifest(false)));
        $check("status, enabled $e, feature 0, not applied", [], $lines($make($flags($enabled, false)), $manifest(false)));
    }
    foreach ($lines($off, $manifest(true)) as $line) {
        $check("status, enabled 0: no line says active: $line", false, str_ends_with($line, ': active') || str_contains($line, ': active '));
    }

    // Runtime switches (no deploy needed): each acts only while rustpack is enabled.
    $runtime = static function (SelfCheck $selfCheck): array {
        $class = new \ReflectionClass(Status::class);
        $status = $class->newInstanceWithoutConstructor();
        $class->getProperty('selfCheck')->setValue($status, $selfCheck);
        return $class->getMethod('runtimeLines')->invoke($status);
    };
    foreach ([[false, false, false, 'off'], [false, true, false, 'inactive (rustpack disabled)'], [true, false, false, 'off'], [true, true, true, 'on']] as [$enabled, $switch, $acts, $word]) {
        $e = (int) $enabled;
        $w = (int) $switch;
        $sc = $make([SelfCheck::XML_ADMIN_ENABLED => $enabled, SelfCheck::XML_PAINT_FIRST => $switch]);
        $check("paint_first: enabled $e, switch $w: acts", $acts, $sc->isPaintFirstEnabled());
        $check("paint_first: enabled $e, switch $w: switch as set", $switch, $sc->paintFirstSwitch());
        $check("paint_first: enabled $e, switch $w: status line", 'loading order, page first (rustpack/admin/paint_first): ' . $word, $runtime($sc)[0]);
        $pr = $make([SelfCheck::XML_ADMIN_ENABLED => $enabled, SelfCheck::XML_PRERENDER => $switch]);
        $check("prerender: enabled $e, switch $w: acts", $acts, $pr->isPrerenderEnabled());
        $check("prerender: enabled $e, switch $w: switch as set", $switch, $pr->prerenderSwitch());
        $check("prerender: enabled $e, switch $w: status line, the last one", 'next page prepared ahead of the click (rustpack/admin/prerender): ' . $word, $runtime($pr)[1]);
        $check("prerender: enabled $e, switch $w: the other line stays off", [2, 'loading order, page first (rustpack/admin/paint_first): off'],
            [count($runtime($pr)), $runtime($pr)[0]]);
    }

    // Defaults (etc/config.xml): every switch is on, so an install takes effect at once.
    $defaults = simplexml_load_string((string) file_get_contents(__DIR__ . '/../../../etc/config.xml'))->default->rustpack;
    $check('config.xml: the admin switches, all on', ['enabled' => '1', 'template_guard' => '1', 'grid_data_once' => '1', 'grid_rows_early' => '1',
        'pagebuilder_on_open' => '1', 'paint_first' => '1', 'prerender' => '1'], array_map('strval', (array) $defaults->admin));
    $check('config.xml: the storefront switches on, no page type excluded', ['1', '1', ''],
        [(string) $defaults->storefront->enabled, (string) $defaults->storefront->build, (string) $defaults->storefront->exclude_handles]);
    $check('config.xml: every behaviour feature has its default', [], array_values(array_diff(SelfCheck::TRANSFORMS, array_keys((array) $defaults->admin))));

    echo $checks - $failures . " of $checks checks passed\n";
    exit($failures === 0 ? 0 : 1);
}
