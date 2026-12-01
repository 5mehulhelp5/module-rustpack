<?php
declare(strict_types=1);

namespace Storeframe\Rustpack\Console\Command;

use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Filesystem;
use Magento\Store\Model\StoreManagerInterface;
use Storeframe\Rustpack\Model\Binary;
use Storeframe\Rustpack\Model\DevPageCache;
use Storeframe\Rustpack\Model\ErrorCounter;
use Storeframe\Rustpack\Model\SelfCheck;
use Storeframe\Rustpack\Model\StepBack;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * bin/magento rustpack:status — binary, settings, switch and the self-check of every deployed
 * admin theme/locale, and today's admin fallback counters. Read-only; never rebuilds.
 * The storefront follows at the end: its switches per store view, the self-check of every deployed
 * storefront theme/locale ("no RequireJS on this theme" where the build left that marker) and the
 * page types that stepped back since the deploy.
 * A theme or language the deploy left out because no page is served on it (Model/InUse) is listed
 * as "not in use, not built".
 * Exit code 1 when the admin result is NOT READY (binary or settings problem, for example JS bundling
 * on, or no admin theme/locale ready), 0 otherwise, also while switched off.
 * Outside production mode a context whose bundles were built before a source file changed names that
 * file ("changed since rustpack:build: <path>"); `rustpack:build` builds it again. With the full page
 * cache on in that mode it warns that cacheable pages get no bundles (Model/DevPageCache).
 */
class Status extends Command
{
    /**
     * @param SelfCheck $selfCheck
     * @param Binary $binary
     * @param Filesystem $filesystem
     * @param ErrorCounter $errorCounter
     * @param StepBack $stepBack
     * @param StoreManagerInterface $storeManager
     * @param DevPageCache $devPageCache
     */
    public function __construct(
        private readonly SelfCheck $selfCheck,
        private readonly Binary $binary,
        private readonly Filesystem $filesystem,
        private readonly ErrorCounter $errorCounter,
        private readonly StepBack $stepBack,
        private readonly StoreManagerInterface $storeManager,
        private readonly DevPageCache $devPageCache
    ) {
        parent::__construct();
    }

    /**
     * @inheritdoc
     */
    protected function configure(): void
    {
        $this->setName('rustpack:status')
            ->setDescription('Show the rustpack binary, settings and the self-check per admin theme and locale');
        parent::configure();
    }

    /**
     * @inheritdoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $binProblem = $this->binary->problem();
        $output->writeln('binary:   ' . $this->binary->path());
        $output->writeln('version:  ' . ($this->binary->version() ?? 'unavailable')
            . ' (accepted: ' . Binary::ACCEPTED_VERSION . ')');
        $output->writeln('binary check: ' . ($binProblem ?? 'ok'));
        $settings = $this->selfCheck->settingsProblem();
        $developer = $this->selfCheck->developerMode();
        $output->writeln('settings: ' . ($settings ?? ($developer
            ? 'ok (developer or default mode, JS bundling off, JS merging off, static signing on)'
            : 'ok (production mode, JS bundling off, JS merging off, static signing on)')));
        if ($developer) {
            $output->writeln('developer or default mode: bundles are checked against their source files on every'
                . ' page; after a JS or template change pages load single files until bin/magento rustpack:build');
            if ($this->devPageCache->isOn()) {
                $output->writeln('warning: ' . DevPageCache::WARNING);
            }
        }
        $enabled = $this->selfCheck->isAdminEnabled();
        $output->writeln('admin switch (rustpack/admin/enabled): ' . ($enabled ? 'on' : 'off'));
        $output->writeln('deployed_version.txt: ' . $this->selfCheck->deployedVersion());
        $switches = $this->selfCheck->switches();
        $output->writeln('behaviour switches (rustpack/admin/<name>, act after a static content deploy): '
            . implode(', ', array_map(
                static fn(string $n, bool $on): string => $n . ' ' . ($on ? 'on' : 'off'),
                array_keys($switches),
                array_values($switches)
            )));
        foreach ($this->runtimeLines() as $line) {
            $output->writeln($line);
        }

        $ready = 0;
        $total = 0;
        $unused = 0;
        foreach ($this->contexts() as $context) {
            $total++;
            $c = $this->selfCheck->context($context, false);
            if (!empty($c['ok'])) {
                $ready++;
                $output->writeln(sprintf(
                    '  %s: ready (core %d modules, %d handle bundles)',
                    $context,
                    count($c['core']['modules']),
                    count($c['handles'])
                ));
                foreach ($this->transformLines($c, $switches) as $line) {
                    $output->writeln('    ' . $line);
                }
            } elseif (($c['reason'] ?? null) === SelfCheck::REASON_NOT_IN_USE) {
                $unused++;
                $output->writeln(sprintf('  %s: %s', $context, SelfCheck::REASON_NOT_IN_USE));
            } else {
                $output->writeln(sprintf('  %s: not ready: %s', $context, (string) ($c['reason'] ?? '?')));
            }
        }
        $usable = $binProblem === null && $settings === null && $ready > 0;
        if (!$usable) {
            $verdict = 'NOT READY';
        } elseif ($enabled) {
            $verdict = 'READY, switched ON';
        } else {
            $verdict = 'READY, switched OFF';
        }
        $output->writeln(sprintf(
            'result: %s (%d of %d admin theme/locale contexts ready%s)',
            $verdict,
            $ready,
            $total,
            $unused ? sprintf(', %d not in use', $unused) : ''
        ));
        $day = $this->errorCounter->day(gmdate('Ymd'));
        $events = $day['events'];
        ksort($events);
        $output->writeln(sprintf('fallback events today (UTC %s): %d', gmdate('Y-m-d'), array_sum($events)));
        foreach ($events as $key => $n) {
            $output->writeln(sprintf('  %s: %d', $key, $n));
        }
        $ids = $day['ids'];
        arsort($ids);
        foreach (array_slice($ids, 0, 20, true) as $id => $n) {
            $output->writeln(sprintf('  id %s: %d', $id, $n));
        }
        if (count($ids) > 20) {
            $output->writeln(sprintf('  ... %d more ids', count($ids) - 20));
        }
        foreach ($this->storefrontLines() as $line) {
            $output->writeln($line);
        }
        return $usable ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * The storefront lines of the status output.
     *
     * The storefront: build switch, the switch and exclusion list per store view, the self-check
     * of every deployed storefront theme/locale and the step-backs of this deploy.
     *
     * @return string[]
     */
    private function storefrontLines(): array
    {
        $lines = ['storefront build switch (' . SelfCheck::XML_STOREFRONT_BUILD
            . ', acts at a static content deploy): '
            . ($this->selfCheck->storefrontBuildSwitch() ? 'on' : 'off')];
        $anyOn = false;
        try {
            foreach ($this->storeManager->getStores() as $store) {
                $on = $this->selfCheck->isStorefrontEnabled($store->getId());
                $anyOn = $anyOn || $on;
                $excluded = $this->selfCheck->excludedHandles($store->getId());
                $settings = $this->selfCheck->storefrontSettingsProblem($store->getId());
                $lines[] = sprintf(
                    '  store view %s (' . SelfCheck::XML_STOREFRONT_ENABLED . '): %s%s%s',
                    $store->getCode(),
                    $on ? 'on' : 'off',
                    $excluded ? '; page types without bundles: ' . implode(', ', $excluded) : '',
                    $settings !== null ? '; no bundles on this store view: ' . $settings : ''
                );
            }
        } catch (\Throwable $e) {
            $lines[] = '  store views not readable (' . substr($e->getMessage(), 0, 120) . ')';
        }
        $ready = 0;
        $total = 0;
        $none = 0;
        $unused = 0;
        foreach ($this->contexts('frontend') as $context) {
            $total++;
            $c = $this->selfCheck->context($context, false);
            if (!empty($c['ok'])) {
                $ready++;
                $lines[] = sprintf(
                    '  %s: ready (core %d modules, %d handle bundles)%s%s',
                    $context,
                    count($c['core']['modules']),
                    count($c['handles']),
                    empty($c['fallback']) ? '; fallback.js not deployed, pages load the normal way' : '',
                    $this->selfCheck->developerMode() || $this->selfCheck->stamped($context)
                        ? ''
                        : '; ' . SelfCheck::REASON_NOT_VERIFIED . ', pages load the normal way'
                );
            } elseif (($c['reason'] ?? null) === SelfCheck::REASON_NO_REQUIREJS) {
                $none++;
                $lines[] = sprintf('  %s: %s, no bundles', $context, SelfCheck::REASON_NO_REQUIREJS);
            } elseif (($c['reason'] ?? null) === SelfCheck::REASON_NOT_IN_USE) {
                $unused++;
                $lines[] = sprintf('  %s: %s', $context, SelfCheck::REASON_NOT_IN_USE);
            } else {
                $lines[] = sprintf('  %s: not ready: %s', $context, (string) ($c['reason'] ?? '?'));
            }
        }
        $lines[] = sprintf(
            'storefront: %s (%d of %d storefront theme/locale contexts ready, %d without RequireJS%s)',
            $ready === 0
                ? 'NOT BUILT'
                : ($anyOn ? 'READY, switched ON for at least one store view' : 'READY, switched OFF'),
            $ready,
            $total,
            $none,
            $unused ? sprintf(', %d not in use', $unused) : ''
        );
        $records = $this->stepBack->records();
        ksort($records);
        $lines[] = sprintf('storefront step-backs since this deploy: %d', count($records));
        foreach ($records as $id => $r) {
            [$store, $context, $key] = explode('|', $id, 3) + ['', '', ''];
            $lines[] = sprintf(
                '  store view %s, %s, page type %s: %s (%d times, first %s UTC)',
                $store,
                $context,
                $key,
                $r['reason'],
                $r['count'],
                gmdate('Y-m-d H:i', $r['first'])
            );
        }
        return $lines;
    }

    /**
     * One line per runtime switch that needs no deploy: on, off, or inactive while rustpack is disabled.
     *
     * @return string[]
     */
    private function runtimeLines(): array
    {
        $state = fn(bool $switch): string => !$switch
            ? 'off'
            : ($this->selfCheck->isAdminEnabled() ? 'on' : 'inactive (rustpack disabled)');
        return [
            'loading order, page first (' . SelfCheck::XML_PAINT_FIRST . '): '
                . $state($this->selfCheck->paintFirstSwitch()),
            'next page prepared ahead of the click (' . SelfCheck::XML_PRERENDER . '): '
                . $state($this->selfCheck->prerenderSwitch()),
        ];
    }

    /**
     * Every deployed theme/locale of an area as `<area>/<Vendor>/<theme>/<locale>`.
     *
     * @param string $area
     * @return string[]
     */
    private function contexts(string $area = 'adminhtml'): array
    {
        $static = $this->filesystem->getDirectoryRead(DirectoryList::STATIC_VIEW);
        $contexts = [];
        foreach ((array) glob($static->getAbsolutePath($area) . '/*/*/*', GLOB_ONLYDIR) as $dir) {
            $dir = (string) $dir;
            $contexts[] = $area . '/' . basename(dirname($dir, 2)) . '/' . basename(dirname($dir))
                . '/' . basename($dir);
        }
        return $contexts;
    }

    /**
     * One line per behaviour feature that is switched on now or was applied by the deploy.
     *
     * @param array<string,mixed> $c
     * @param array<string,bool> $switches
     * @return string[]
     */
    private function transformLines(array $c, array $switches): array
    {
        $lines = [];
        foreach (SelfCheck::TRANSFORMS as $name) {
            $t = $c['transforms'][$name] ?? null;
            $on = !empty($switches[$name]);
            $applied = is_array($t) && !empty($t['applied']);
            if (!$on && !$applied) {
                continue;
            }
            if ($this->selfCheck->transformActive($c, $name)) {
                $lines[] = $name . ': active'
                    . ($t['bundles'] ? ' (bundles: ' . implode(', ', $t['bundles']) . ')' : '');
            } elseif ($on && $applied && !$this->selfCheck->isAdminEnabled()) {
                $lines[] = $name . ': inactive (rustpack disabled)';
            } elseif ($applied && !$on) {
                $lines[] = $name . ': switched off after the deploy; its bundles ('
                    . (implode(', ', $t['bundles']) ?: 'none') . ') are not used until the next deploy';
            } elseif (!is_array($t)) {
                $lines[] = $name . ': not active: this deploy predates the feature; takes effect after the next deploy';
            } elseif (empty($t['on'])) {
                $lines[] = $name . ': not active: switched on after the deploy; takes effect after the next deploy';
            } else {
                $lines[] = $name . ': not active: ' . (string) ($t['reason'] ?? 'not applied');
            }
        }
        return $lines;
    }
}
