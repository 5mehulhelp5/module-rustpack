<?php
declare(strict_types=1);

namespace Storeframe\Rustpack\Model\Build;

use Magento\Deploy\Console\DeployStaticOptions as Options;
use Magento\Deploy\Package\Package;
use Magento\Deploy\Package\PackagePool;
use Magento\Deploy\Service\DeployRequireJsConfig;
use Magento\Framework\App\State;
use Magento\Framework\App\View\Asset\Publisher;
use Magento\Framework\View\Asset\Repository;
use Psr\Log\LoggerInterface;
use Storeframe\Rustpack\Model\InUse;

/**
 * Outside production mode, before `rustpack:build` builds an area: puts every `.js` and `.html` file
 * of the themes and languages in use into pub/static the way Magento's developer mode does when a
 * browser asks for it, so that the build sees all of them. The files are the ones the static content
 * deploy would deploy (Magento\Deploy\Package\PackagePool, which collects them through
 * Magento\Deploy\Collector\Collector; each package aggregates its `base` and parent theme packages);
 * each is published through the `developerPublisher` of Magento's app/etc/di.xml (a link to the
 * source file; a file already in place is left alone). Then requirejs-config.js through
 * Magento\Deploy\Service\DeployRequireJsConfig. A file that cannot be published is logged and
 * skipped. Never used in production mode.
 */
class SourcePublisher
{
    /** The file types a bundle can hold: modules and `text!` templates. */
    private const EXTENSIONS = ['js', 'html'];

    /**
     * Packages of the static content deploy, collected once.
     *
     * @var Package[]|null
     */
    private ?array $packages = null;

    /**
     * Constructor.
     *
     * @param PackagePool $packagePool
     * @param Repository $assetRepository
     * @param Publisher $publisher the `developerPublisher` (etc/di.xml)
     * @param DeployRequireJsConfig $requireJsConfig
     * @param State $appState
     * @param InUse $inUse
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly PackagePool $packagePool,
        private readonly Repository $assetRepository,
        private readonly Publisher $publisher,
        private readonly DeployRequireJsConfig $requireJsConfig,
        private readonly State $appState,
        private readonly InUse $inUse,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Fills pub/static for the themes and languages of `$area` that are in use.
     *
     * Every one Magento would deploy when that is not known. Returns, per context
     * `<area>/<Vendor>/<theme>/<locale>`, how many files were put in place or were already there, and
     * how many failed.
     *
     * @param string $area
     * @return array<string, array{files: int, failed: int}>
     */
    public function publish(string $area): array
    {
        $use = $this->inUse->of($area);
        $selected = [];
        foreach ($this->packages() as $package) {
            if ($package->isVirtual() || $package->getArea() !== $area
                || ($use !== null && $use['themes'] !== null && !isset($use['themes'][$package->getTheme()]))
                || ($use !== null && !isset($use['locales'][$package->getLocale()]))
            ) {
                continue;
            }
            $selected[] = $package;
        }
        return $this->appState->emulateAreaCode($area, function () use ($selected): array {
            $done = [];
            foreach ($selected as $package) {
                $done[$package->getPath()] = $this->publishPackage($package);
            }
            return $done;
        });
    }

    /**
     * Every package the static content deploy would build.
     *
     * For the languages in use in either area, or the ones Magento finds itself when that is not known.
     *
     * @return Package[]
     */
    private function packages(): array
    {
        if ($this->packages === null) {
            $locales = [];
            foreach (['adminhtml', 'frontend'] as $area) {
                $use = $this->inUse->of($area);
                if ($use === null) {
                    $locales = null;
                    break;
                }
                $locales += $use['locales'];
            }
            $this->packages = $this->packagePool->getPackagesForDeployment([
                Options::AREA => ['all'],
                Options::EXCLUDE_AREA => ['none'],
                Options::THEME => ['all'],
                Options::EXCLUDE_THEME => ['none'],
                Options::LANGUAGE => $locales ? array_keys($locales) : ['all'],
                Options::EXCLUDE_LANGUAGE => ['none'],
            ]);
        }
        return $this->packages;
    }

    /**
     * Publishes the `.js` and `.html` files of one package and its RequireJS configuration.
     *
     * The package's files include those of its ancestors.
     *
     * @param Package $package
     * @return array{files: int, failed: int}
     */
    private function publishPackage(Package $package): array
    {
        $files = 0;
        $failed = 0;
        $package->aggregate();
        $params = ['area' => $package->getArea(), 'theme' => $package->getTheme(), 'locale' => $package->getLocale()];
        foreach ($package->getFiles() as $file) {
            if (!in_array(strtolower((string) $file->getExtension()), self::EXTENSIONS, true)) {
                continue;
            }
            $id = (string) $file->getDeployedFileId();
            try {
                $this->publisher->publish($this->assetRepository->createAsset($id, $params));
                $files++;
            } catch (\Throwable $e) {
                $failed++;
                $this->logger->warning(sprintf(
                    'rustpack: %s: %s not put in place: %s',
                    $package->getPath(),
                    $id,
                    $e->getMessage()
                ));
            }
        }
        try {
            $this->requireJsConfig->deploy($package->getArea(), $package->getTheme(), $package->getLocale());
        } catch (\Throwable $e) {
            $failed++;
            $this->logger->error(sprintf(
                'rustpack: %s: requirejs-config.js not written: %s',
                $package->getPath(),
                $e->getMessage()
            ));
        }
        return ['files' => $files, 'failed' => $failed];
    }
}
