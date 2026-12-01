<?php
declare(strict_types=1);

namespace Storeframe\Rustpack\Test\Unit\Observer;

use Magento\Backend\Model\UrlInterface as BackendUrl;
use Magento\Csp\Model\SubresourceIntegrity;
use Magento\Csp\Model\SubresourceIntegrityRepository;
use Magento\Csp\Model\SubresourceIntegrityRepositoryPool;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\State;
use Magento\Framework\App\View\Deployment\Version\StorageInterface;
use Magento\Framework\DataObject;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Framework\Filesystem;
use Magento\Framework\View\Asset\GroupedCollection;
use Magento\Framework\View\Asset\LocalInterface;
use Magento\Framework\View\Asset\Repository;
use Magento\Framework\View\Element\AbstractBlock;
use Magento\Framework\View\Helper\SecureHtmlRenderer;
use Magento\Framework\View\Layout\ProcessorInterface;
use Magento\Framework\View\LayoutInterface;
use Magento\Framework\View\Page\Config as PageConfig;
use Magento\RequireJs\Block\Html\Head\Config as RequireJsHeadConfig;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Storeframe\Rustpack\Model\DevPageCache;
use Storeframe\Rustpack\Model\Inject\Injector;
use Storeframe\Rustpack\Model\PageState;
use Storeframe\Rustpack\Model\SelfCheck;
use Storeframe\Rustpack\Model\StepBack;
use Storeframe\Rustpack\Model\StorefrontPage;
use Storeframe\Rustpack\Observer\InjectBundles;

/**
 * The loading order in Model/Inject/Injector.php, through Observer/InjectBundles.php: where the
 * preload links go and what the page is told, with the switch rustpack/admin/paint_first off and on,
 * and the prerender mark of the switch rustpack/admin/prerender.
 */
class InjectBundlesLoadingOrderTest extends TestCase
{
    private const CONTEXT = 'adminhtml/Acme/backend/en_US';
    private const BASE = 'https://shop.test/static/version7/' . self::CONTEXT . '/';
    private const FALLBACK = 'Storeframe_Rustpack/js/fallback.js';
    private const BLOCK_HTML = '<script>var require = {};</script>';
    private const CORE = self::BASE . 'rustpack/core.aaaa.min.js';
    private const PAGE = self::BASE . 'rustpack/page_one.bbbb.min.js';
    private const ON = [SelfCheck::XML_ADMIN_ENABLED => true];
    private const ORDER = [
        'css/styles.css', 'requirejs/require.js', self::FALLBACK, 'mage/requirejs/mixins.js', 'requirejs-config.js',
    ];

    /**
     * SelfCheck with this config, production settings and a manifest of one core and one page bundle
     * for CONTEXT; `preload` as the build recorded it.
     *
     * @param array<string, bool> $flags config path => on
     * @param bool $preloadBuilt
     * @return SelfCheck
     */
    private function selfCheck(array $flags, bool $preloadBuilt): SelfCheck
    {
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('isSetFlag')->willReturnCallback(static fn($path): bool => !empty($flags[$path]));
        $selfCheck = new class(
            $config,
            $this->createStub(State::class),
            $this->createStub(Filesystem::class),
            $this->createStub(StorageInterface::class),
            $this->createStub(CacheInterface::class)
        ) extends SelfCheck {
            /** @var bool */
            public $preloadBuilt = true;
            /** @var string */
            public $builtContext = '';

            /**
             * @inheritdoc
             */
            public function settingsProblem(): ?string
            {
                return null;
            }

            /**
             * @inheritdoc
             */
            public function context(string $context, bool $useCache = true): array
            {
                $bundle = static fn(string $name, array $ids): array => [
                    'id' => 'rustpack/' . $name, 'file' => $name . '.min.js', 'modules' => $ids, 'paths' => [],
                ];
                return [
                    'ok' => $context === $this->builtContext,
                    'version' => '7',
                    'core' => $bundle('core.aaaa', ['jquery', 'underscore']),
                    'handles' => ['page_one' => $bundle('page_one.bbbb', ['one/a'])],
                    'features' => ['preload' => $this->preloadBuilt],
                    'index' => false,
                    'transforms' => [],
                ];
            }
        };
        $selfCheck->preloadBuilt = $preloadBuilt;
        $selfCheck->builtContext = self::CONTEXT;
        return $selfCheck;
    }

    /**
     * The page's SRI hashes, as Magento_Csp's repository pool hands them out.
     *
     * @param array<string, string> $hashes path => hash
     * @return SubresourceIntegrityRepositoryPool
     */
    private function integrityPool(array $hashes): SubresourceIntegrityRepositoryPool
    {
        $repository = $this->createStub(SubresourceIntegrityRepository::class);
        $repository->method('getByPath')->willReturnCallback(
            static fn(string $path): ?SubresourceIntegrity => isset($hashes[$path])
                ? new SubresourceIntegrity(['path' => $path, 'hash' => $hashes[$path]])
                : null
        );
        $pool = $this->createStub(SubresourceIntegrityRepositoryPool::class);
        $pool->method('get')->willReturn($repository);
        return $pool;
    }

    /**
     * A renderer that writes tags as the stock one does, but escapes attributes only as far as HTML
     * needs, so the URLs can be compared as written.
     *
     * @return SecureHtmlRenderer
     */
    private function renderer(): SecureHtmlRenderer
    {
        $renderer = $this->createStub(SecureHtmlRenderer::class);
        $renderer->method('renderTag')->willReturnCallback(
            static function (string $tag, array $attrs, ?string $content = null, bool $text = true): string {
                $html = '<' . $tag;
                foreach ($attrs as $k => $v) {
                    $html .= ' ' . $k . '="' . htmlspecialchars((string) $v) . '"';
                }
                return $content === null ? $html . '/>' : $html . '>' . $content . '</' . $tag . '>';
            }
        );
        return $renderer;
    }

    /**
     * The page's head assets, in order; remote link assets are kept apart as Magento renders them
     * after CSS and scripts.
     *
     * @param string[] $order
     * @param array<string, array<string, mixed>> $remote
     * @return PageConfig
     */
    private function pageConfig(array &$order, array &$remote): PageConfig
    {
        $assets = $this->createStub(GroupedCollection::class);
        $assets->method('has')->willReturnCallback(
            static function ($id) use (&$order): bool {
                return in_array($id, $order, true);
            }
        );
        $assets->method('insert')->willReturnCallback(
            static function ($id, $asset, $after) use (&$order): bool {
                array_splice($order, array_search($after, $order, true) + 1, 0, [$id]);
                return true;
            }
        );
        $pageConfig = $this->createStub(PageConfig::class);
        $pageConfig->method('getAssetCollection')->willReturn($assets);
        $pageConfig->method('addRemotePageAsset')->willReturnCallback(
            static function ($url, $type, array $properties = [], $name = null) use (&$remote, &$pageConfig) {
                $remote[$name ?? $url] = ['url' => $url, 'type' => $type, 'properties' => $properties];
                return $pageConfig;
            }
        );
        return $pageConfig;
    }

    /**
     * The `require.js` block of a page with handle `page_one`.
     *
     * @return AbstractBlock
     */
    private function block(): AbstractBlock
    {
        $update = $this->createStub(ProcessorInterface::class);
        $update->method('getHandles')->willReturn(['default', 'page_one']);
        $headConfig = $this->createStub(RequireJsHeadConfig::class);
        $layout = $this->createStub(LayoutInterface::class);
        $layout->method('getBlock')->willReturnCallback(
            static fn($name) => $name === 'requirejs-config' ? $headConfig : null
        );
        $layout->method('getUpdate')->willReturn($update);
        $block = $this->createStub(AbstractBlock::class);
        $block->method('getNameInLayout')->willReturn('require.js');
        $block->method('getLayout')->willReturn($layout);
        $block->method('getViewFileUrl')->willReturn(self::BASE);
        return $block;
    }

    /**
     * Renders the `require.js` block and returns what the observer appended, the page's asset order,
     * its remote link assets, the logged errors and the data handed to fallback.js.
     *
     * @param array<string, bool> $flags config path => on
     * @param bool $preloadBuilt
     * @param array<string, string> $hashes SRI hashes by path; any hash also puts sri.js on the page
     * @return array<string, mixed>
     */
    private function render(array $flags, bool $preloadBuilt = true, array $hashes = []): array
    {
        $selfCheck = $this->selfCheck($flags, $preloadBuilt);
        $order = ['css/styles.css', 'requirejs/require.js', 'mage/requirejs/mixins.js', 'requirejs-config.js'];
        if ($hashes) {
            $order[] = 'Magento_Csp::js/sri.js';
        }
        $remote = [];
        $pageConfig = $this->pageConfig($order, $remote);
        $errors = [];
        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('error')->willReturnCallback(
            static function ($message) use (&$errors): void {
                $errors[] = (string) $message;
            }
        );
        $assetRepository = $this->createStub(Repository::class);
        $assetRepository->method('createAsset')->willReturnCallback(
            function ($fileId): LocalInterface {
                $asset = $this->createStub(LocalInterface::class);
                $asset->method('getFilePath')->willReturn(str_replace('::', '/', $fileId));
                return $asset;
            }
        );
        $backendUrl = $this->createStub(BackendUrl::class);
        $backendUrl->method('getUrl')->willReturnCallback(
            static fn($route): string => 'https://shop.test/admin/' . $route . '/'
        );
        $request = $this->createStub(RequestInterface::class);
        $request->method('getParam')->willReturn(null);
        $observer = new InjectBundles(
            $selfCheck,
            $logger,
            new Injector(
                $selfCheck,
                $pageConfig,
                $assetRepository,
                $this->renderer(),
                $backendUrl,
                $request,
                $this->integrityPool($hashes),
                // the storefront's collaborators: never used on an admin page
                $this->createStub(PageState::class),
                $this->createStub(StepBack::class),
                $this->createStub(StoreManagerInterface::class),
                $this->createStub(StorefrontPage::class),
                $this->createStub(DevPageCache::class)
            )
        );
        $transport = new DataObject(['html' => self::BLOCK_HTML]);
        $event = new Event(['block' => $this->block(), 'transport' => $transport]);
        $observer->execute(new Observer(['event' => $event]));
        $html = substr((string) $transport->getData('html'), strlen(self::BLOCK_HTML));
        $data = preg_match('#\}\)\((\{.*\})\);</script>#', $html, $m) ? (array) json_decode($m[1], true) : [];
        return ['html' => $html, 'order' => $order, 'remote' => $remote, 'errors' => $errors, 'data' => $data];
    }

    /**
     * The attributes of a preload link asset, with the integrity pair when given.
     *
     * @param string|null $integrity
     * @return array<string, string>
     */
    private static function linkAttributes(?string $integrity = null): array
    {
        $attrs = ['rel' => 'preload', 'as' => 'script'];
        if ($integrity !== null) {
            $attrs += ['integrity' => $integrity, 'crossorigin' => 'anonymous'];
        }
        return $attrs + ['data-rustpack' => 'preload'];
    }

    public function testSwitchOffKeepsTodaysOutput(): void
    {
        // Switch off: today's output. The links sit in the require.js block, in front of the head's own
        // files, with high priority.
        $r = $this->render(self::ON);
        self::assertSame([], $r['errors'], 'off: no error');
        self::assertSame(2, substr_count($r['html'], '<link '), 'off: two links in the block');
        self::assertTrue(
            str_contains(
                $r['html'],
                '<link rel="preload" as="script" fetchpriority="high" href="' . self::CORE
                . '" data-rustpack="preload"/>'
            ),
            'off: core link, high priority'
        );
        self::assertTrue(
            str_contains(
                $r['html'],
                '<link rel="preload" as="script" fetchpriority="high" href="' . self::PAGE
                . '" data-rustpack="preload"/>'
            ),
            'off: page link, high priority'
        );
        self::assertSame([], $r['remote'], 'off: nothing added to the head assets');
        self::assertFalse(array_key_exists('pf', $r['data']), 'off: the page is not told to wait');
        self::assertSame(
            ['rustpack/core.aaaa', 'rustpack/page_one.bbbb'],
            array_keys($r['data']['bundles'] ?? []),
            'off: bundles configured'
        );
        self::assertSame(self::ORDER, $r['order'], 'off: fallback.js directly after require.js');

        $r = $this->render(self::ON, true, [self::CONTEXT . '/rustpack/core.aaaa.min.js' => 'sha256-abc']);
        self::assertTrue(
            str_contains(
                $r['html'],
                '<link rel="preload" as="script" fetchpriority="high" href="' . self::CORE
                . '" integrity="sha256-abc" crossorigin="anonymous" data-rustpack="preload"/>'
            ),
            'off, integrity: same tag as before this change'
        );
    }

    public function testSwitchOnPaintsFirst(): void
    {
        // Switch on: no link in front of the head; one link asset per bundle, rendered by Magento after
        // the page's own CSS and scripts, without a priority hint; the page is told to paint first.
        $r = $this->render(self::ON + [SelfCheck::XML_PAINT_FIRST => true]);
        self::assertSame([], $r['errors'], 'on: no error');
        self::assertSame(0, substr_count($r['html'], '<link'), 'on: no link in the block');
        self::assertFalse(
            str_contains($r['html'] . json_encode($r['remote']), 'fetchpriority'),
            'on: no priority hint anywhere'
        );
        self::assertSame(
            [
                'rustpack-preload/core.aaaa.min.js' => [
                    'url' => self::CORE, 'type' => 'preload', 'properties' => ['attributes' => self::linkAttributes()],
                ],
                'rustpack-preload/page_one.bbbb.min.js' => [
                    'url' => self::PAGE, 'type' => 'preload', 'properties' => ['attributes' => self::linkAttributes()],
                ],
            ],
            $r['remote'],
            'on: link assets, core then page'
        );
        self::assertFalse(
            in_array('preload', ['css', 'ico', 'js', 'eot', 'svg', 'ttf', 'woff', 'woff2'], true),
            'on: content type is none of the types Magento renders first'
        );
        self::assertSame(1, $r['data']['pf'] ?? null, 'on: the page is told to wait for the paint');
        self::assertSame(
            ['rustpack/core.aaaa', 'rustpack/page_one.bbbb'],
            array_keys($r['data']['bundles'] ?? []),
            'on: same bundles as off'
        );
        self::assertSame(self::ORDER, $r['order'], 'on: fallback.js directly after require.js');
    }

    public function testSwitchOnIntegrityPage(): void
    {
        // Switch on, integrity page: the link asset carries the same integrity as the script node will.
        $r = $this->render(
            self::ON + [SelfCheck::XML_PAINT_FIRST => true],
            true,
            [self::CONTEXT . '/rustpack/core.aaaa.min.js' => 'sha256-abc']
        );
        self::assertSame(
            self::linkAttributes('sha256-abc'),
            $r['remote']['rustpack-preload/core.aaaa.min.js']['properties']['attributes'] ?? null,
            'on, integrity: core link has it'
        );
        self::assertSame(
            self::linkAttributes(),
            $r['remote']['rustpack-preload/page_one.bbbb.min.js']['properties']['attributes'] ?? null,
            'on, integrity: a bundle without a stored hash has none'
        );
    }

    public function testSwitchOnWithoutPreloadBuild(): void
    {
        // Switch on, build without preload: no links at all, the page still paints first.
        $r = $this->render(self::ON + [SelfCheck::XML_PAINT_FIRST => true], false);
        self::assertSame(
            [0, []],
            [substr_count($r['html'], '<link'), $r['remote']],
            'on, no preload build: no links'
        );
        self::assertSame(1, $r['data']['pf'] ?? null, 'on, no preload build: still told to wait');
    }

    public function testMasterSwitchOffAddsNothing(): void
    {
        // Master switch off: nothing at all, whatever the loading-order switch says.
        $r = $this->render([SelfCheck::XML_PAINT_FIRST => true]);
        self::assertSame(['', []], [$r['html'], $r['remote']], 'enabled 0: nothing appended');
        self::assertFalse(in_array(self::FALLBACK, $r['order'], true), 'enabled 0: no fallback.js');
    }

    public function testPrerenderMark(): void
    {
        // Prerender (switch rustpack/admin/prerender): the page is told only with its switch and rustpack
        // on; nothing else changes.
        $r = $this->render(self::ON + [SelfCheck::XML_PRERENDER => true]);
        self::assertSame(1, $r['data']['pr'] ?? null, 'prerender on: the page is told');
        self::assertSame(
            [$this->render(self::ON)['data'], $this->render(self::ON)['order']],
            [array_diff_key($r['data'], ['pr' => 1]), $r['order']],
            'prerender on: nothing else differs from the page without the switch'
        );
        self::assertFalse(
            array_key_exists('pr', $this->render(self::ON)['data']),
            'prerender off: the page is not told'
        );
        self::assertSame(
            '',
            $this->render([SelfCheck::XML_PRERENDER => true])['html'],
            'prerender on, enabled 0: nothing'
        );
    }
}
