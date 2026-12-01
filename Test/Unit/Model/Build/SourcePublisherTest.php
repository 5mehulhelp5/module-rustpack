<?php
declare(strict_types=1);

namespace Storeframe\Rustpack\Test\Unit\Model\Build;

use Magento\Deploy\Package\Package;
use Magento\Deploy\Package\PackageFile;
use Magento\Deploy\Package\PackagePool;
use Magento\Deploy\Service\DeployRequireJsConfig;
use Magento\Framework\App\State;
use Magento\Framework\App\View\Asset\Publisher;
use Magento\Framework\View\Asset\File;
use Magento\Framework\View\Asset\Repository;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Storeframe\Rustpack\Model\Build\SourcePublisher;
use Storeframe\Rustpack\Model\InUse;

/**
 * Model/Build/SourcePublisher.php: which packages of Magento's static content deploy it fills (the
 * themes and languages in use of one area, real packages only), that each package first aggregates its
 * ancestors, that only `.js` and `.html` files are published (through the publisher it is given, in the
 * area), that a failing file is logged and skipped, and that requirejs-config.js is written per context.
 */
class SourcePublisherTest extends TestCase
{
    /**
     * A package of the deploy with files (deployed file id => extension).
     *
     * @param string $path `<area>/<Vendor>/<theme>/<locale>`
     * @param array<string, string> $files
     * @param bool $virtual
     * @param string[] $log what happens, in order
     * @return Package
     */
    private function package(string $path, array $files, bool $virtual, array &$log): Package
    {
        [$area, $vendor, $theme, $locale] = explode('/', $path);
        $package = $this->createStub(Package::class);
        $package->method('isVirtual')->willReturn($virtual);
        $package->method('getArea')->willReturn($area);
        $package->method('getTheme')->willReturn($vendor . '/' . $theme);
        $package->method('getLocale')->willReturn($locale);
        $package->method('getPath')->willReturn($path);
        $package->method('aggregate')->willReturnCallback(static function () use (&$log, $path): bool {
            $log[] = 'aggregate ' . $path;
            return true;
        });
        $list = [];
        foreach ($files as $id => $extension) {
            $file = $this->createStub(PackageFile::class);
            $file->method('getDeployedFileId')->willReturn($id);
            $file->method('getExtension')->willReturn($extension);
            $list[$id] = $file;
        }
        $package->method('getFiles')->willReturn($list);
        return $package;
    }

    /**
     * A publisher over packages, with what is in use per area (null: not known).
     *
     * @param Package[] $packages
     * @param array<string, array|null> $use
     * @param string[] $log
     * @param array<int, array> $options what the package pool was asked for
     * @return SourcePublisher
     */
    private function publisher(array $packages, array $use, array &$log, array &$options): SourcePublisher
    {
        $pool = $this->createStub(PackagePool::class);
        $pool->method('getPackagesForDeployment')->willReturnCallback(
            static function (array $o) use ($packages, &$options): array {
                $options[] = $o;
                return $packages;
            }
        );
        $repository = $this->createStub(Repository::class);
        $repository->method('createAsset')->willReturnCallback(function ($id, array $params) use (&$log): File {
            if (str_contains((string) $id, 'broken')) {
                throw new \RuntimeException('Unable to resolve the source file for ' . $id);
            }
            $asset = $this->createStub(File::class);
            $asset->method('getPath')->willReturn($params['area'] . '/' . $params['theme'] . '/' . $params['locale']
                . '/' . str_replace('::', '/', (string) $id));
            return $asset;
        });
        $publisher = $this->createStub(Publisher::class);
        $publisher->method('publish')->willReturnCallback(static function (File $asset) use (&$log): bool {
            $log[] = 'publish ' . $asset->getPath();
            return true;
        });
        $requireJs = $this->createStub(DeployRequireJsConfig::class);
        $requireJs->method('deploy')->willReturnCallback(
            static function ($area, $theme, $locale) use (&$log): bool {
                $log[] = 'requirejs-config ' . $area . '/' . $theme . '/' . $locale;
                return true;
            }
        );
        $state = $this->createStub(State::class);
        $state->method('emulateAreaCode')->willReturnCallback(
            static function ($area, callable $callback) use (&$log) {
                $log[] = 'area ' . $area;
                return $callback();
            }
        );
        $inUse = new class($use) extends InUse {
            /**
             * @param array<string, array|null> $use
             */
            public function __construct(private readonly array $use)
            {
            }

            /**
             * @inheritdoc
             */
            public function of(string $area): ?array
            {
                return $this->use[$area] ?? null;
            }
        };
        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(static function ($message) use (&$log): void {
            $log[] = 'warning: ' . $message;
        });
        return new SourcePublisher($pool, $repository, $publisher, $requireJs, $state, $inUse, $logger);
    }

    public function testFillsTheContextsInUseWithJsAndHtmlOnly(): void
    {
        $log = [];
        $options = [];
        $packages = [
            $this->package('frontend/Vendor/theme/en_US', [
                'Vendor_Module::js/view.js' => 'js',
                'Vendor_Module::template/item.html' => 'html',
                'Vendor_Module::css/styles.css' => 'css',
                'Vendor_Module::css/source/_module.less' => 'less',
                'Vendor_Module::js/broken.js' => 'js',
                'jquery/jquery.cookie.js' => 'js',
            ], false, $log),
            $this->package('frontend/Vendor/theme/de_DE', ['Vendor_Module::js/view.js' => 'js'], false, $log),
            $this->package('frontend/Vendor/other/en_US', ['Vendor_Module::js/view.js' => 'js'], false, $log),
            $this->package('frontend/Magento/base/default', ['Vendor_Module::js/view.js' => 'js'], true, $log),
            $this->package('adminhtml/Magento/backend/en_US', ['Vendor_Module::js/admin.js' => 'js'], false, $log),
        ];
        $use = [
            'frontend' => ['themes' => ['Vendor/theme' => true], 'locales' => ['en_US' => true]],
            'adminhtml' => ['themes' => null, 'locales' => ['en_US' => true, 'nl_NL' => true]],
        ];
        $publisher = $this->publisher($packages, $use, $log, $options);
        $done = $publisher->publish('frontend');
        self::assertSame(
            ['frontend/Vendor/theme/en_US' => ['files' => 3, 'failed' => 1]],
            $done,
            'new: only the theme and language in use of the area, real packages only; counts per context'
        );
        self::assertSame(
            [
                'area frontend',
                'aggregate frontend/Vendor/theme/en_US',
                'publish frontend/Vendor/theme/en_US/Vendor_Module/js/view.js',
                'publish frontend/Vendor/theme/en_US/Vendor_Module/template/item.html',
                'warning: rustpack: frontend/Vendor/theme/en_US: Vendor_Module::js/broken.js not put in place:'
                    . ' Unable to resolve the source file for Vendor_Module::js/broken.js',
                'publish frontend/Vendor/theme/en_US/jquery/jquery.cookie.js',
                'requirejs-config frontend/Vendor/theme/en_US',
            ],
            $log,
            'new: in the area, ancestors aggregated first, .js and .html only, a failing file logged and skipped,'
            . ' then the RequireJS configuration'
        );
        $log = [];
        self::assertSame(
            ['adminhtml/Magento/backend/en_US' => ['files' => 1, 'failed' => 0]],
            $publisher->publish('adminhtml'),
            'new: the admin: every theme, the languages in use'
        );
        self::assertSame(
            [[
                'area' => ['all'],
                'exclude-area' => ['none'],
                'theme' => ['all'],
                'exclude-theme' => ['none'],
                'language' => ['en_US', 'nl_NL'],
                'exclude-language' => ['none'],
            ]],
            $options,
            'new: the deploy packages are collected once, for the languages in use in either area'
        );
    }

    public function testWhatIsInUseNotKnown(): void
    {
        $log = [];
        $options = [];
        $packages = [
            $this->package('frontend/Vendor/theme/en_US', ['Vendor_Module::js/view.js' => 'js'], false, $log),
            $this->package('frontend/Vendor/other/fr_FR', ['Vendor_Module::js/view.js' => 'js'], false, $log),
        ];
        $publisher = $this->publisher($packages, ['adminhtml' => null, 'frontend' => null], $log, $options);
        self::assertSame(
            [
                ['frontend/Vendor/theme/en_US', 'frontend/Vendor/other/fr_FR'],
                ['all'],
            ],
            [array_keys($publisher->publish('frontend')), $options[0]['language'] ?? null],
            'new: not known what is in use: every package of the area, the languages Magento finds itself'
        );
    }
}
