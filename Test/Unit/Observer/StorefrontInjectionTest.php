<?php
declare(strict_types=1);

namespace Storeframe\Rustpack\Test\Unit\Observer;

use Magento\Backend\Model\UrlInterface as BackendUrl;
use Magento\Csp\Model\SubresourceIntegrity;
use Magento\Csp\Model\SubresourceIntegrityRepository;
use Magento\Csp\Model\SubresourceIntegrityRepositoryPool;
use Magento\Framework\App\Cache\StateInterface as CacheState;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\Response\Http as HttpResponse;
use Magento\Framework\App\State;
use Magento\Framework\App\View\Deployment\Version\StorageInterface;
use Magento\Framework\DataObject;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\Driver\File as FileDriver;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\View\Asset\AssetInterface;
use Magento\Framework\View\Asset\Collection;
use Magento\Framework\View\Asset\File as AssetFile;
use Magento\Framework\View\Asset\Repository;
use Magento\Framework\View\Element\AbstractBlock;
use Magento\Framework\View\Helper\SecureHtmlRenderer;
use Magento\Framework\View\Layout\ProcessorInterface;
use Magento\Framework\View\LayoutInterface;
use Magento\Framework\View\Page\Config as PageConfig;
use Magento\Framework\View\Page\Config\Renderer;
use Magento\RequireJs\Block\Html\Head\Config as RequireJsHeadConfig;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Storeframe\Rustpack\Model\DevPageCache;
use Storeframe\Rustpack\Model\Inject\Injector;
use Storeframe\Rustpack\Model\PageState;
use Storeframe\Rustpack\Model\ResponseCheck;
use Storeframe\Rustpack\Model\SelfCheck;
use Storeframe\Rustpack\Model\StepBack;
use Storeframe\Rustpack\Model\StorefrontPage;
use Storeframe\Rustpack\Observer\CheckResponse;
use Storeframe\Rustpack\Observer\InjectBundles;
use Storeframe\Rustpack\Plugin\PlaceFallback;
use Storeframe\Rustpack\Test\Unit\Observer\Fixture\Shop;
use Storeframe\Rustpack\Test\Unit\Observer\Fixture\ShopConfig;
use Storeframe\Rustpack\Test\Unit\Observer\Fixture\ShopSelfCheck;

/**
 * The storefront path, from the injection to the step-back: Model/Inject/Injector.php through
 * Observer/InjectBundles.php, Plugin/PlaceFallback.php, Observer/CheckResponse.php,
 * Model/PageState.php, Model/StepBack.php, Model/StorefrontPage.php and the storefront switches of
 * Model/SelfCheck.php. Each request renders the `require.js` block, then the head, then hands the
 * response to the final check.
 * Optional: the cost of one storefront request with a manifest of real size, when
 * RUSTPACK_BENCH_MANIFEST names a manifest.json (testCostWithARealSizeManifest).
 */
class StorefrontInjectionTest extends TestCase
{
    private const SHOP = Shop::CONTEXT;
    private const ADMIN = Shop::ADMIN_CONTEXT;
    private const STATIC_URL = 'https://shop.test/static/version7/';
    private const VAR_REQUIRE = '<script>var require = {"baseUrl": "' . self::STATIC_URL . self::SHOP . '"};</script>';
    private const OTHER_THEME = 'frontend/Acme/other/en_US';
    private const OTHER_LANGUAGE = 'frontend/Acme/store/fr_FR';
    private const OTHER_ADMIN = 'adminhtml/Acme/backend/fr_FR';
    private const ON = [SelfCheck::XML_STOREFRONT_ENABLED => 1, 'dev/static/sign' => 1];
    private const FALLBACK_TAG = '<script type="text/javascript" src="' . self::STATIC_URL . self::SHOP
        . '/Storeframe_Rustpack/js/fallback.min.js" data-rustpack="fallback"></script>';
    private const REQUIRE_TAG = '<script type="text/javascript" src="' . self::STATIC_URL . self::SHOP
        . '/requirejs/require.min.js"></script>';

    /**
     * A shop with this configuration.
     *
     * @param array<string, mixed> $config
     * @return Shop
     */
    private static function shop(array $config = []): Shop
    {
        $shop = new Shop();
        $shop->config = $config;
        return $shop;
    }

    /**
     * A tag as the secure renderer writes it (attribute values escaped, `link` self-closed).
     *
     * @param string $tag
     * @param array<string, mixed> $attrs
     * @param string|null $content
     * @return string
     */
    private static function tag(string $tag, array $attrs, ?string $content): string
    {
        $html = '<' . $tag;
        foreach ($attrs as $k => $v) {
            $html .= ' ' . $k . '="' . htmlspecialchars((string) $v) . '"';
        }
        return $tag === 'link' ? $html . '/>' : $html . '>' . $content . '</' . $tag . '>';
    }

    /**
     * The shop's cache: an array kept on the shop.
     *
     * @param Shop $shop
     * @return CacheInterface
     */
    private function cache(Shop $shop): CacheInterface
    {
        $cache = $this->createStub(CacheInterface::class);
        $cache->method('load')->willReturnCallback(
            static fn($identifier) => $shop->cacheData[$identifier] ?? false
        );
        $cache->method('save')->willReturnCallback(
            static function ($data, $identifier) use ($shop): bool {
                $shop->cacheData[$identifier] = $data;
                return true;
            }
        );
        return $cache;
    }

    /**
     * The page-entry lock: taken unless another request holds it.
     *
     * @param Shop $shop
     * @return LockManagerInterface
     */
    private function lock(Shop $shop): LockManagerInterface
    {
        $lock = $this->createStub(LockManagerInterface::class);
        $lock->method('lock')->willReturnCallback(static fn(): bool => !$shop->locked);
        $lock->method('unlock')->willReturn(true);
        return $lock;
    }

    /**
     * The shop's self-check, in production mode.
     *
     * @param Shop $shop
     * @return SelfCheck
     */
    private function selfCheck(Shop $shop): SelfCheck
    {
        $state = $this->createStub(State::class);
        $state->method('getMode')->willReturnCallback(static fn(): string => $shop->mode);
        return new ShopSelfCheck(
            $shop,
            new ShopConfig($shop),
            $state,
            $this->createStub(Filesystem::class),
            $this->createStub(StorageInterface::class),
            $this->cache($shop)
        );
    }

    /**
     * The shop's cache type state: only `full_page` may be on.
     *
     * @param Shop $shop
     * @return CacheState
     */
    private function cacheState(Shop $shop): CacheState
    {
        $cacheState = $this->createStub(CacheState::class);
        $cacheState->method('isEnabled')->willReturnCallback(static function ($type) use ($shop): bool {
            $shop->cacheStateReads++;
            return $type === DevPageCache::CACHE_TYPE && $shop->fullPageCache;
        });
        return $cacheState;
    }

    /**
     * The shop's step-back store, as one request builds it.
     *
     * @param Shop $shop
     * @return StepBack
     */
    private function stepBack(Shop $shop): StepBack
    {
        $lock = $this->createStub(LockManagerInterface::class);
        $lock->method('lock')->willReturn(true);
        $lock->method('unlock')->willReturn(true);
        return new StepBack($this->cache($shop), $this->selfCheck($shop), $lock);
    }

    /**
     * A logger that writes `error: …` / `warning: …` lines into the shop's log.
     *
     * @param Shop $shop
     * @return LoggerInterface
     */
    private function logger(Shop $shop): LoggerInterface
    {
        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('error')->willReturnCallback(static function ($message) use ($shop): void {
            $shop->log[] = 'error: ' . $message;
        });
        $logger->method('warning')->willReturnCallback(static function ($message) use ($shop): void {
            $shop->log[] = 'warning: ' . $message;
        });
        return $logger;
    }

    /**
     * Everything one page request is made of, before anything runs: the head assets (with the
     * integrity script when the shop has hashes), the page config that collects link assets into
     * $remote, the page state, the observer and the `require.js` block of a layout with $handles.
     *
     * @param Shop $shop
     * @param string[] $handles
     * @param string $context
     * @param array<string, array{url: string, type: string, properties: array}> $remote
     * @return array{assets: Collection, state: PageState, observer: InjectBundles, block: AbstractBlock,
     *     pages: StorefrontPage}
     */
    private function page(Shop $shop, array $handles, string $context, array &$remote): array
    {
        $assets = new Collection();
        $ids = ['css/styles.css', 'requirejs/require.js', 'mage/requirejs/mixins.js', 'requirejs-config.js'];
        if ($shop->hashes) {
            $ids[] = 'Magento_Csp::js/sri.js';
        }
        foreach ($ids as $id) {
            $assets->add($id, $this->createStub(AssetInterface::class));
        }
        $pageConfig = $this->createStub(PageConfig::class);
        $pageConfig->method('getAssetCollection')->willReturn($assets);
        $pageConfig->method('addRemotePageAsset')->willReturnCallback(
            static function ($url, $contentType, array $properties = [], $name = null) use (&$remote): void {
                $remote[$name ?? $url] = ['url' => $url, 'type' => $contentType, 'properties' => $properties];
            }
        );
        $repository = $this->createStub(Repository::class);
        $repository->method('createAsset')->willReturnCallback(function ($fileId): AssetFile {
            $file = $this->createStub(AssetFile::class);
            $file->method('getFilePath')->willReturn(str_replace('::', '/', (string) $fileId));
            return $file;
        });
        $renderer = $this->createStub(SecureHtmlRenderer::class);
        $renderer->method('renderTag')->willReturnCallback(
            static fn(string $tag, array $attrs, ?string $content = null): string => self::tag($tag, $attrs, $content)
        );
        $backendUrl = $this->createStub(BackendUrl::class);
        $backendUrl->method('getUrl')->willReturnCallback(
            static fn($route = null): string => 'https://shop.test/admin/' . $route . '/'
        );
        $integrity = $this->createStub(SubresourceIntegrityRepository::class);
        $integrity->method('getByPath')->willReturnCallback(
            static fn(string $path): ?SubresourceIntegrity => isset($shop->hashes[$path])
                ? new SubresourceIntegrity(['path' => $path, 'hash' => $shop->hashes[$path]])
                : null
        );
        $pool = $this->createStub(SubresourceIntegrityRepositoryPool::class);
        $pool->method('get')->willReturn($integrity);
        $storeManager = $this->createStub(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturnCallback(function () use ($shop): StoreInterface {
            $store = $this->createStub(StoreInterface::class);
            $store->method('getCode')->willReturn($shop->store);
            return $store;
        });
        $state = new PageState();
        $pages = new StorefrontPage($this->selfCheck($shop), $this->cache($shop), $this->lock($shop));
        $selfCheck = $this->selfCheck($shop);
        $observer = new InjectBundles(
            $selfCheck,
            $this->logger($shop),
            new Injector(
                $selfCheck,
                $pageConfig,
                $repository,
                $renderer,
                $backendUrl,
                $this->createStub(RequestInterface::class),
                $pool,
                $state,
                $this->stepBack($shop),
                $storeManager,
                $pages,
                new DevPageCache($selfCheck, $this->cacheState($shop))
            )
        );
        $update = $this->createStub(ProcessorInterface::class);
        $update->method('getHandles')->willReturn($handles);
        $headConfig = $this->createStub(RequireJsHeadConfig::class);
        $layout = $this->createStub(LayoutInterface::class);
        $layout->method('getBlock')->willReturnCallback(
            static fn($name) => $name === 'requirejs-config' ? $headConfig : false
        );
        $layout->method('getUpdate')->willReturn($update);
        $layout->method('isCacheable')->willReturnCallback(static fn(): bool => $shop->cacheable);
        $block = $this->createStub(AbstractBlock::class);
        $block->method('getNameInLayout')->willReturn('require.js');
        $block->method('getLayout')->willReturn($layout);
        $block->method('getViewFileUrl')->willReturn(self::STATIC_URL . $context . '/');
        return ['assets' => $assets, 'state' => $state, 'observer' => $observer, 'block' => $block, 'pages' => $pages];
    }

    /**
     * The `require.js` block's event, as Magento dispatches it after rendering the block.
     *
     * @param AbstractBlock $block
     * @param DataObject $transport
     * @return Observer
     */
    private static function blockEvent(AbstractBlock $block, DataObject $transport): Observer
    {
        return new Observer(['event' => new Event(['block' => $block, 'transport' => $transport])]);
    }

    /**
     * A response about to be sent.
     *
     * @param string $body
     * @param int $status
     * @return Observer
     */
    private function responseEvent(string $body, int $status): Observer
    {
        $response = $this->createStub(HttpResponse::class);
        $response->method('getBody')->willReturn($body);
        $response->method('getHttpResponseCode')->willReturn($status);
        return new Observer(['event' => new Event(['response' => $response])]);
    }

    /**
     * One page request: renders the `require.js` block, then the head, then hands the response to
     * the final check. $tamper changes the finished page before it is sent, as other code may.
     *
     * @param Shop $shop
     * @param string[] $handles
     * @param string $context
     * @param callable|null $tamper
     * @param int $status
     * @return array{block: string, head: string, body: string, state: ?array, order: string[],
     *     before: string[], remote: array, data: array, twice: bool}
     */
    private function request(
        Shop $shop,
        array $handles = ['default', 'page_one'],
        string $context = self::SHOP,
        ?callable $tamper = null,
        int $status = 200
    ): array {
        $ext = $shop->min ? '.min.js' : '.js';
        $remote = [];
        $page = $this->page($shop, $handles, $context, $remote);
        $assets = $page['assets'];
        $state = $page['state'];
        $before = array_keys($assets->getAll());
        $base = self::STATIC_URL . $context . '/';
        $transport = new DataObject(['html' => self::VAR_REQUIRE]);
        $page['observer']->execute(self::blockEvent($page['block'], $transport));
        $block = (string) $transport->getData('html');
        // the head as Magento renders its assets: styles, then scripts, then other link assets
        $head = '<link rel="stylesheet" href="' . $base . 'css/styles.css"/>' . "\n";
        foreach (array_keys($assets->getAll()) as $id) {
            if ($id !== 'css/styles.css') {
                $file = match ($id) {
                    'requirejs/require.js' => 'requirejs/require' . $ext,
                    'requirejs-config.js' => 'requirejs-config' . $ext,
                    default => str_replace(['::', '.js'], ['/', $ext], $id),
                };
                $head .= '<script type="text/javascript" src="' . $base . $file . '"></script>' . "\n";
            }
        }
        foreach ($remote as $r) {
            $head .= self::tag('link', $r['properties']['attributes'] + ['href' => $r['url']], null) . "\n";
        }
        $place = new PlaceFallback($state, new ResponseCheck(), $this->logger($shop));
        $head = $place->afterRenderAssets($this->createStub(Renderer::class), $head);
        $again = $place->afterRenderAssets($this->createStub(Renderer::class), $head);
        $body = "<!doctype html><html><head><title>t</title>\n" . $block . "\n" . $again
            . '</head><body><p>content</p></body></html>';
        if ($tamper !== null) {
            $body = $tamper($body);
        }
        (new CheckResponse($state, new ResponseCheck(), $this->stepBack($shop), $this->logger($shop)))
            ->execute($this->responseEvent($body, $status));
        $data = preg_match('#\}\)\((\{.*\})\);</script>#', $block, $m) ? (array) json_decode($m[1], true) : [];
        return [
            'block' => substr($block, strlen(self::VAR_REQUIRE)),
            'head' => $head,
            'body' => $body,
            'state' => $state->get(),
            'order' => array_keys($assets->getAll()),
            'before' => $before,
            'remote' => $remote,
            'data' => $data,
            'twice' => $again === $head,
        ];
    }

    public function testEverythingOffLeavesTheStorefrontPageUntouched(): void
    {
        // everything off (the default)
        $shop = self::shop();
        $r = $this->request($shop);
        self::assertSame('', $r['block'], 'off: nothing appended to the require.js block');
        self::assertSame(
            [null, false, true],
            [$r['state'], str_contains($r['head'], 'rustpack'), $r['order'] === $r['before']],
            'off: no state, head as rendered, assets as they were'
        );
        self::assertSame(
            [[], []],
            [$this->stepBack($shop)->records(), $shop->log],
            'off: nothing recorded, nothing logged'
        );
        self::assertTrue(
            in_array([SelfCheck::XML_STOREFRONT_ENABLED, 'store', null], $shop->asked, true),
            'off: the storefront switch was read for the store view'
        );
    }

    public function testAdminAndStorefrontSwitchesAreSeparate(): void
    {
        // the admin switch does not switch the storefront on, nor the storefront switch the admin
        $shop = self::shop([SelfCheck::XML_ADMIN_ENABLED => 1]);
        self::assertSame('', $this->request($shop)['block'], 'admin switch only: storefront page untouched');
        $shop->config = self::ON;
        $a = $this->request($shop, ['default', 'page_one'], self::ADMIN);
        self::assertSame(['', null], [$a['block'], $a['state']], 'storefront switch only: admin page untouched');

        // the admin page is written as before this change: no marker, fallback.js as a page asset, no state
        $shop->config = [SelfCheck::XML_ADMIN_ENABLED => 1, SelfCheck::XML_STOREFRONT_ENABLED => 1];
        $a = $this->request($shop, ['default', 'page_one'], self::ADMIN);
        self::assertSame(
            [true, false],
            [
                str_starts_with($a['block'], '<script>(function(d){'),
                str_contains($a['block'], 'data-rustpack="bundles"'),
            ],
            'admin: plain script tag, no marker'
        );
        self::assertSame(
            [true, true, false],
            [isset($a['data']['report']), array_key_exists('relay', $a['data']), array_key_exists('g', $a['data'])],
            'admin: report URL and relay as before, no guard flag'
        );
        self::assertSame(
            [
                'css/styles.css',
                'requirejs/require.js',
                'Storeframe_Rustpack/js/fallback.js',
                'mage/requirejs/mixins.js',
                'requirejs-config.js',
            ],
            $a['order'],
            'admin: fallback.js is a page asset behind require.js'
        );
        self::assertSame(
            2,
            substr_count($a['block'], 'fetchpriority="high"'),
            'admin: preload links in the block with high priority'
        );
        self::assertSame(
            [null, []],
            [$a['state'], $this->stepBack($shop)->records()],
            'admin: no storefront state, nothing recorded'
        );
    }

    public function testStorefrontSwitchOnForThisStoreView(): void
    {
        $shop = self::shop(self::ON);
        $r = $this->request($shop);
        self::assertSame(
            [1, true],
            [
                substr_count($r['block'], '<script'),
                str_starts_with($r['block'], '<script data-rustpack="bundles">(function(d){'),
            ],
            'on: one marked inline script'
        );
        self::assertSame(
            ['bundles', 'paths', 'ctx', 'g'],
            array_keys($r['data']),
            'on: the page data is bundles, paths, context and the guard flag only'
        );
        self::assertSame(
            ['rustpack/core.aaaa' => ['jquery', 'underscore'], 'rustpack/page_one.bbbb' => ['one/a']],
            $r['data']['bundles'],
            'on: bundles of core and the page handle'
        );
        self::assertSame([self::SHOP, 1], [$r['data']['ctx'], $r['data']['g']], 'on: context and guard');
        self::assertSame(0, substr_count($r['block'], '<link'), 'on: no link in the block');
        self::assertTrue($r['order'] === $r['before'], 'on: fallback.js is not a page asset');
        $link = ['rel' => 'preload', 'as' => 'script', 'data-rustpack' => 'preload'];
        self::assertSame(
            [
                'rustpack-preload/core.aaaa.min.js' => [
                    'url' => self::STATIC_URL . self::SHOP . '/rustpack/core.aaaa.min.js',
                    'type' => 'preload',
                    'properties' => ['attributes' => $link],
                ],
                'rustpack-preload/page_one.bbbb.min.js' => [
                    'url' => self::STATIC_URL . self::SHOP . '/rustpack/page_one.bbbb.min.js',
                    'type' => 'preload',
                    'properties' => ['attributes' => $link],
                ],
            ],
            $r['remote'],
            'on: preload links are link assets without a priority hint'
        );
        self::assertTrue(
            str_contains($r['head'], self::REQUIRE_TAG . "\n" . self::FALLBACK_TAG . "\n"),
            'on: fallback.js tag directly behind the require.js tag in the rendered head'
        );
        self::assertSame(
            [1, true],
            [substr_count($r['head'], 'data-rustpack="fallback"'), $r['twice']],
            'on: placed once'
        );
        self::assertTrue(
            strpos($r['head'], 'rel="preload"') > strpos($r['head'], 'requirejs-config.min.js'),
            'on: preload links behind the scripts'
        );
        self::assertSame(
            [
                'context' => self::SHOP,
                'store' => 'nl',
                'page' => 'page_one',
                'requirejs' => 'requirejs/require.min.js',
                'config' => 'requirejs-config.min.js',
                'fallback' => 'Storeframe_Rustpack/js/fallback.min.js',
            ],
            array_intersect_key(
                (array) $r['state'],
                array_flip(['context', 'store', 'page', 'requirejs', 'config', 'fallback'])
            ),
            'on: state for the final check'
        );
        self::assertSame(
            [[], []],
            [$this->stepBack($shop)->records(), $shop->log],
            'on: the untouched page passes the final check'
        );
        self::assertNull(
            (new ResponseCheck())->problem(
                $r['body'],
                $r['state']['bundles'],
                'requirejs/require.min.js',
                'Storeframe_Rustpack/js/fallback.min.js',
                'requirejs-config.min.js'
            ),
            'on: the real page passes the check directly too'
        );
        self::assertTrue(
            $this->request($shop)['block'] !== '',
            'on: the same page type keeps its bundles on the next request'
        );
    }

    public function testAContextTheDeployBuiltNoBundlesFor(): void
    {
        // a theme or language the deploy built no bundles for (not in use): the page loads the
        // normal way, without a trace
        $shop = self::shop(
            [SelfCheck::XML_ADMIN_ENABLED => 1, SelfCheck::XML_STOREFRONT_ENABLED => 1, 'dev/static/sign' => 1]
        );
        foreach ([self::OTHER_THEME, self::OTHER_LANGUAGE] as $context) {
            $r = $this->request($shop, ['default', 'page_one'], $context);
            self::assertSame(
                ['', null],
                [$r['block'], $r['state']],
                "not built ($context): nothing appended, no state"
            );
            self::assertSame(
                [false, true, []],
                [str_contains($r['head'], 'rustpack'), $r['order'] === $r['before'], $r['remote']],
                "not built ($context): head as rendered, assets as they were, no link asset"
            );
        }
        self::assertSame(
            [[], []],
            [$this->stepBack($shop)->records(), $shop->log],
            'not built: nothing recorded, nothing logged'
        );
        self::assertTrue(
            $this->request($shop)['block'] !== '',
            'not built: the same store view still gets bundles on the theme that was built'
        );
        $a = $this->request($shop, ['default', 'page_one'], self::OTHER_ADMIN);
        self::assertSame(
            ['', true, null],
            [$a['block'], $a['order'] === $a['before'], $a['state']],
            'not built, admin: nothing appended, no fallback.js asset, no state'
        );
        self::assertSame([], $shop->log, 'not built, admin: nothing logged');
    }

    public function testPageAndBuildVariants(): void
    {
        $config = [SelfCheck::XML_ADMIN_ENABLED => 1, SelfCheck::XML_STOREFRONT_ENABLED => 1, 'dev/static/sign' => 1];

        // a page without a handle bundle counts under core
        $r = $this->request(self::shop($config), ['default', 'page_none']);
        self::assertSame(
            [['rustpack/core.aaaa'], 'core'],
            [array_keys($r['data']['bundles']), $r['state']['page']],
            'core only: one bundle, page key core'
        );

        // not minified: the plain file names
        $shop = self::shop($config);
        $shop->min = false;
        $r = $this->request($shop);
        self::assertSame(
            ['requirejs/require.js', 'requirejs-config.js', 'Storeframe_Rustpack/js/fallback.js'],
            [$r['state']['requirejs'], $r['state']['config'], $r['state']['fallback']],
            'not minified: file names'
        );
        self::assertSame(
            [1, []],
            [substr_count($r['head'], 'data-rustpack="fallback"'), $this->stepBack($shop)->records()],
            'not minified: placed and intact'
        );

        // a build without preload, a context whose fallback.js is not deployed
        $shop = self::shop($config);
        $shop->preload = false;
        self::assertSame([], $this->request($shop)['remote'], 'no preload build: no link assets');
        $shop = self::shop($config);
        $shop->fallbackDeployed = false;
        $r = $this->request($shop);
        self::assertSame(['', null], [$r['block'], $r['state']], 'fallback.js not deployed: page untouched');

        // integrity pages: the tag and the links carry the stored hashes
        $shop = self::shop($config);
        $shop->hashes = [
            self::SHOP . '/Storeframe_Rustpack/js/fallback.min.js' => 'sha256-fb',
            self::SHOP . '/rustpack/core.aaaa.min.js' => 'sha256-core',
        ];
        $r = $this->request($shop);
        self::assertTrue(
            str_contains(
                $r['head'],
                'fallback.min.js" integrity="sha256-fb" crossorigin="anonymous" data-rustpack="fallback"></script>'
            ),
            'integrity: fallback tag'
        );
        self::assertSame(
            [true, false],
            [
                isset($r['remote']['rustpack-preload/core.aaaa.min.js']['properties']['attributes']['integrity']),
                isset($r['remote']['rustpack-preload/page_one.bbbb.min.js']['properties']['attributes']['integrity']),
            ],
            'integrity: core link has it, the page link has none'
        );
        self::assertSame(
            [true, []],
            [
                strpos($r['head'], 'fallback.min.js') < strpos($r['head'], 'Magento_Csp/js/sri.min.js')
                    && strpos($r['head'], 'sri.min.js') > 0,
                $this->stepBack($shop)->records(),
            ],
            'integrity: fallback.js, then the integrity script, then the config; intact'
        );
    }

    public function testTheExclusionList(): void
    {
        // a page with a listed handle loads the normal way
        $shop = self::shop(self::ON + [SelfCheck::XML_STOREFRONT_EXCLUDE => "page_two,\n page_one \n"]);
        $r = $this->request($shop);
        self::assertSame(['', null], [$r['block'], $r['state']], 'excluded handle: page untouched');
        self::assertTrue(
            $this->request($shop, ['default', 'page_three'])['block'] !== '',
            'excluded handle: other page types keep their bundles'
        );
        self::assertTrue(
            in_array([SelfCheck::XML_STOREFRONT_EXCLUDE, 'store', null], $shop->asked, true),
            'exclusion list is read per store view'
        );
        self::assertSame(
            ['page_two', 'page_one'],
            $this->selfCheck($shop)->excludedHandles(),
            'exclusion list: names only'
        );
        $shop->config = self::ON + [SelfCheck::XML_STOREFRONT_EXCLUDE => '<script>, ../x , ok_handle'];
        self::assertSame(
            ['ok_handle'],
            $this->selfCheck($shop)->excludedHandles(),
            'exclusion list: anything that is not a handle name is dropped'
        );
    }

    public function testFullPageCacheOutsideProduction(): void
    {
        $seen = [];
        $cases = [
            'developer, page cache on, cacheable page' => [State::MODE_DEVELOPER, true, true],
            'developer, page cache on, page never stored' => [State::MODE_DEVELOPER, true, false],
            'developer, page cache off, cacheable page' => [State::MODE_DEVELOPER, false, true],
            'default, page cache on, cacheable page' => [State::MODE_DEFAULT, true, true],
            'production, page cache on, cacheable page' => [State::MODE_PRODUCTION, true, true],
        ];
        foreach ($cases as $name => [$mode, $fpc, $cacheable]) {
            $shop = self::shop(self::ON);
            $shop->mode = $mode;
            $shop->fullPageCache = $fpc;
            $shop->cacheable = $cacheable;
            $r = $this->request($shop);
            $seen[$name] = [array_keys((array) ($r['data']['bundles'] ?? [])), $shop->cacheStateReads > 0];
        }
        $bundles = ['rustpack/core.aaaa', 'rustpack/page_one.bbbb'];
        self::assertSame(
            [
                'developer, page cache on, cacheable page' => [[], true],
                'developer, page cache on, page never stored' => [$bundles, true],
                'developer, page cache off, cacheable page' => [$bundles, true],
                'default, page cache on, cacheable page' => [[], true],
                'production, page cache on, cacheable page' => [$bundles, false],
            ],
            $seen,
            'new: outside production with the full page cache on, a page the cache may store gets no bundles;'
            . ' other pages, the cache off and production (cache state never read) are as before'
        );
    }

    public function testOnForOneStoreViewOffForTheOther(): void
    {
        $shop = self::shop([SelfCheck::XML_STOREFRONT_ENABLED . '|nl' => 1, 'dev/static/sign' => 1]);
        self::assertTrue($this->request($shop)['block'] !== '', 'store view nl on');
        $shop->store = 'de';
        self::assertSame('', $this->request($shop)['block'], 'store view de off');
    }

    public function testAChangedPageStepsItsPageTypeBack(): void
    {
        // other code changes the finished page: the page type steps back for that store view
        $shop = self::shop(self::ON);
        $strip = static fn(string $html): string => str_replace(' data-rustpack="bundles"', '', $html);
        $r = $this->request($shop, ['default', 'page_one'], self::SHOP, $strip);
        self::assertTrue($r['block'] !== '', 'tampered: this response still went out with the bundles');
        $records = $this->stepBack($shop)->records();
        $id = 'nl|' . self::SHOP . '|page_one';
        self::assertSame(
            [$id],
            array_keys($records),
            'tampered: one record for store view, context and page type'
        );
        self::assertSame(
            ['marker-stripped', 1],
            [$records[$id]['reason'], $records[$id]['count']],
            'tampered: reason and count'
        );
        self::assertSame(
            [
                'warning: rustpack: storefront step-back, marker-stripped on ' . self::SHOP
                . ' (store view nl, page type page_one) until the next deploy',
            ],
            $shop->log,
            'tampered: one warning names it'
        );
        $r = $this->request($shop, ['default', 'page_one'], self::SHOP, $strip);
        self::assertSame(
            ['', null, false],
            [$r['block'], $r['state'], str_contains($r['head'], 'rustpack')],
            'stepped back: the next page of that type is untouched'
        );
        self::assertSame(
            [1, 1],
            [$this->stepBack($shop)->records()[$id]['count'], count($shop->log)],
            'stepped back: no second record, no second warning'
        );
        $fresh = self::shop(self::ON);
        self::assertSame(
            'page_one',
            $this->request($fresh, ['default', 'page_one', 'page_one_id_42'])['state']['page'] ?? null,
            'a request-specific handle never is the key'
        );
        self::assertTrue(
            $this->request($shop, ['default', 'page_two'])['block'] !== '',
            'stepped back: other page types keep their bundles'
        );
        self::assertTrue(
            $this->request($shop, ['default'])['block'] !== '',
            'stepped back: pages without a handle bundle keep theirs'
        );
        $shop->store = 'de';
        self::assertTrue($this->request($shop)['block'] !== '', 'stepped back: another store view keeps its bundles');
        $shop->store = 'nl';
        $shop->version = '8';
        self::assertSame(
            [true, []],
            [$this->request($shop)['block'] !== '', $this->stepBack($shop)->records()],
            'next deploy: the page type gets its bundles again'
        );
    }

    public function testEachKindOfChangeGivesItsReason(): void
    {
        // the reasons themselves are checked in ResponseCheckTest
        $tampers = [
            'not-classic' => static fn(string $h): string => str_replace(
                '<script data-rustpack="bundles">',
                '<script type="text/x-magento-template" data-rustpack="bundles">',
                $h
            ),
            'foreign-bundles' => static fn(string $h): string => str_replace(
                '</head>',
                '<script>require.config({bundles: {"other/build": ["a"]}});</script></head>',
                $h
            ),
            'foreign-loader' => static fn(string $h): string => str_replace(
                self::REQUIRE_TAG,
                self::REQUIRE_TAG . '<script>require.load = function () {};</script>',
                $h
            ),
            'fallback-missing' => static fn(string $h): string => str_replace(self::FALLBACK_TAG, '', $h),
            'requirejs-missing' => static fn(string $h): string => str_replace(
                'requirejs/require.min.js',
                'merged/all.min.js',
                $h
            ),
        ];
        foreach ($tampers as $reason => $tamper) {
            $s = self::shop(self::ON);
            $this->request($s, ['default', 'page_one'], self::SHOP, $tamper);
            self::assertSame(
                [$reason],
                array_values(array_map(static fn(array $r): string => $r['reason'], $this->stepBack($s)->records())),
                "reason $reason"
            );
        }
        $s = self::shop(self::ON);
        $this->request(
            $s,
            ['default', 'page_one'],
            self::SHOP,
            static fn(string $h): string => str_replace(
                self::REQUIRE_TAG,
                self::REQUIRE_TAG . '<script>window.dataLayer = [];</script>',
                $h
            )
        );
        self::assertSame(
            [],
            $this->stepBack($s)->records(),
            'an inline script between require.js and fallback.js that does neither: no step-back'
        );
    }

    public function testResponsesThatAreNotTheRenderedPageAreNotJudged(): void
    {
        $s = self::shop(self::ON);
        $strip = static fn(string $html): string => str_replace(' data-rustpack="bundles"', '', $html);
        $this->request($s, ['default', 'page_one'], self::SHOP, static fn(string $h): string => '', 200);
        $fragment = static fn(string $h): string => '{"html": "fragment"}';
        $this->request($s, ['default', 'page_one'], self::SHOP, $fragment, 200);
        $this->request($s, ['default', 'page_one'], self::SHOP, $strip, 404);
        $this->request($s, ['default', 'page_one'], self::SHOP, $strip, 302);
        self::assertSame([], $this->stepBack($s)->records(), 'empty body, fragment, 404, redirect: nothing recorded');
    }

    public function testNoRequireJsTagInTheRenderedHead(): void
    {
        // nothing is placed, the check steps back
        $s = self::shop(self::ON);
        $state = new PageState();
        $state->set(['requirejs' => 'requirejs/require.min.js', 'fallbackTag' => self::FALLBACK_TAG]);
        $place = new PlaceFallback($state, new ResponseCheck(), $this->logger($s));
        $renderer = $this->createStub(Renderer::class);
        self::assertSame(
            '<script src="/a.js"></script>',
            $place->afterRenderAssets($renderer, '<script src="/a.js"></script>'),
            'no require.js tag: head unchanged'
        );
        self::assertSame(
            self::REQUIRE_TAG,
            (new PlaceFallback(new PageState(), new ResponseCheck(), $this->logger($s)))
                ->afterRenderAssets($renderer, self::REQUIRE_TAG),
            'no state: head unchanged'
        );
        self::assertNull($place->afterRenderAssets($renderer, null), 'not a string: handed back');
        self::assertSame(
            '<!-- ' . self::REQUIRE_TAG . ' -->',
            $place->afterRenderAssets($renderer, '<!-- ' . self::REQUIRE_TAG . ' -->'),
            'a tag in a comment is not the require.js tag'
        );
        $state->_resetState();
        self::assertSame([null, false], [$state->get(), $state->claimPlacement()], 'state is empty after the request');
    }

    public function testTheStepBackStoreTakesFixedWordsAndPlainNamesOnly(): void
    {
        $s = self::shop();
        $sb = $this->stepBack($s);
        self::assertFalse($sb->record(self::SHOP, 'nl', 'page_one', 'something else'), 'unknown reason refused');
        self::assertFalse($sb->record(self::ADMIN, 'nl', 'page_one', 'marker-stripped'), 'admin context refused');
        self::assertFalse(
            $sb->record('frontend/../x/y/en_US', 'nl', 'page_one', 'marker-stripped'),
            'path in the context refused'
        );
        self::assertSame(
            [false, false],
            [
                $sb->record(self::SHOP, 'n l', 'page_one', 'marker-stripped'),
                $sb->record(self::SHOP, 'nl', 'page|one', 'marker-stripped'),
            ],
            'odd store or key refused'
        );
        self::assertSame([], $sb->records(), 'nothing stored');
        self::assertTrue($sb->record(self::SHOP, 'nl', 'page_one', 'marker-stripped'), 'stored');
        $sb->record(self::SHOP, 'nl', 'page_one', 'bundles-changed');
        self::assertSame(
            ['marker-stripped', 2],
            [$sb->reason(self::SHOP, 'nl', 'page_one'), $sb->records()['nl|' . self::SHOP . '|page_one']['count']],
            'same page type again: counted, first reason kept'
        );
        self::assertSame(
            'marker-stripped',
            $this->stepBack($s)->reason(self::SHOP, 'nl', 'page_one'),
            'another instance (another request) sees it'
        );
        self::assertNull($sb->reason(self::SHOP, 'nl', 'page_two'), 'no record: null');
        $s->version = '';
        self::assertSame(
            [false, []],
            [
                $this->stepBack($s)->record(self::SHOP, 'nl', 'page_one', 'marker-stripped'),
                $this->stepBack($s)->records(),
            ],
            'no deploy version: nothing stored, nothing read'
        );
        $s->version = '7';
        for ($i = 0; $i < 520; $i++) {
            $sb->record(self::SHOP, 'nl', 'h' . $i, 'marker-stripped');
        }
        self::assertSame(500, count($sb->records()), 'at most 500 records per deploy');
    }

    public function testJsMergingAndBundlingAreReadForTheStoreViewServed(): void
    {
        // JS merging and JS bundling are store-view settings
        foreach (['dev/js/merge_files', 'dev/js/enable_js_bundling'] as $path) {
            $s = self::shop(self::ON + [$path => 0, $path . '|nl' => 1]);
            $r = $this->request($s);
            self::assertSame(
                ['', null],
                [$r['block'], $r['state']],
                "$path on for this store view only: page untouched"
            );
            self::assertTrue(in_array([$path, 'store', null], $s->asked, true), "$path: read at store scope");
            $s->store = 'de';
            self::assertTrue($this->request($s)['block'] !== '', "$path: the other store view keeps its bundles");
            $s = self::shop(self::ON + [$path => 1, $path . '|nl' => 0]);
            self::assertTrue(
                $this->request($s)['block'] !== '',
                "$path on by default, off for this store view: bundles"
            );
            self::assertSame(
                $path . ' is on',
                (new \ReflectionMethod(SelfCheck::class, 'settingsProblem'))->invoke($this->selfCheck($s)),
                "$path: the admin still reads the default scope"
            );
        }
        $s = self::shop([SelfCheck::XML_STOREFRONT_ENABLED => 1]);
        self::assertSame('', $this->request($s)['block'], 'static signing off: page untouched');
    }

    public function testTheWholeManifestIsReadOncePerDeployAndContext(): void
    {
        // request cost: not per request
        $s = self::shop(self::ON);
        $this->request($s);
        $this->request($s);
        $this->request($s, ['default', 'page_two']);
        $this->request($s, ['default', 'page_one', 'page_one_id_7']);
        $this->request($s, ['default', 'page_one', 'page_one_id_8']);
        self::assertSame(1, $s->manifestReads, 'five requests, two page types: one manifest read');
        self::assertSame(
            4,
            count(array_filter(
                array_keys($s->cacheData),
                static fn(string $k): bool => str_starts_with($k, 'storeframe_rustpack_page_')
            )),
            'cache entries: whole check, index, one per page type'
        );
        self::assertSame(4, count($s->cacheData), 'a request-specific handle makes no new entry');
        $s->version = '8';
        $this->request($s);
        self::assertSame(2, $s->manifestReads, 'next deploy: read again once');
        $s->flushPages();
        $s->locked = true;
        $r = $this->request($s);
        self::assertSame(
            ['', 2],
            [$r['block'], $s->manifestReads],
            'entry missing while another request builds it: this page loads the normal way, nothing is read'
        );
        $s->locked = false;
        $r = $this->request($s);
        self::assertSame([true, 3], [$r['block'] !== '', $s->manifestReads], 'afterwards: bundles again, one read');
    }

    public function testTheBuildSwitchIsADefaultScopeSwitch(): void
    {
        // the stand-in configuration holds no defaults
        $s = self::shop();
        self::assertFalse($this->selfCheck($s)->storefrontBuildSwitch(), 'build switch not set: off');
        $s->config = [SelfCheck::XML_STOREFRONT_BUILD => 1];
        self::assertTrue($this->selfCheck($s)->storefrontBuildSwitch(), 'build switch on');
    }

    /**
     * Optional: the cost of one storefront request with a manifest of real size.
     * RUSTPACK_BENCH_MANIFEST=<manifest.json> with T=<this file>. Times the module's own work per
     * request (page entry from the cache, injection, placing fallback.js, final-response check) with
     * the cache warm. The cache is an array in this process: the round trips to a real cache backend
     * (three small reads) are not in it.
     */
    public function testCostWithARealSizeManifest(): void
    {
        $benchFile = getenv('RUSTPACK_BENCH_MANIFEST');
        if (!is_string($benchFile) || $benchFile === '') {
            self::markTestSkipped('RUSTPACK_BENCH_MANIFEST not set');
        }
        $m = json_decode((string) (new FileDriver())->fileGetContents($benchFile), true);
        $bundle = static fn(array $e): array => [
            'id' => 'rustpack/' . substr($e['file'], 0, -3),
            'file' => $e['min_file'],
            'modules' => $e['modules'],
            'paths' => $e['paths'] ?? [],
        ];
        $handles = array_map($bundle, $m['handles']);
        uasort($handles, static fn(array $a, array $b): int => count($b['modules']) <=> count($a['modules']));
        $big = array_slice(array_keys($handles), 0, 2);
        $s = self::shop(self::ON);
        $s->real = ['ok' => true, 'version' => '7', 'requirejs' => 'requirejs/require.min.js', 'fallback' => true,
            'core' => $bundle($m['core']), 'handles' => $handles, 'features' => ['preload' => true], 'index' => true,
            'transforms' => []];
        $pageHandles = array_merge(['default'], $big, [$big[0] . '_id_42']);
        $first = $this->request($s, $pageHandles);
        $body = str_replace(
            '<p>content</p>',
            '<p>content</p>'
            . str_repeat('<div class="b"><a href="/p"><span>product name</span></a></div>' . "\n", 1500)
            . str_repeat('<script type="text/x-magento-init">{"#el": {"one/widget": {"id": 1}}}</script>' . "\n", 50),
            $first['body']
        );
        $remote = [];
        $page = $this->page($s, $pageHandles, self::SHOP, $remote);
        $state = $page['state'];
        $place = new PlaceFallback($state, new ResponseCheck(), $this->logger($s));
        $checker = new CheckResponse($state, new ResponseCheck(), $this->stepBack($s), $this->logger($s));
        $response = $this->responseEvent($body, 200);
        $renderer = $this->createStub(Renderer::class);
        $inject = static function () use ($page, $state): void {
            $state->_resetState();
            $page['observer']->execute(
                self::blockEvent($page['block'], new DataObject(['html' => self::VAR_REQUIRE]))
            );
        };
        $unplaced = str_replace($first['state']['fallbackTag'], '', $first['head']);
        $pages = $page['pages'];
        $tEntry = self::median(static fn() => $pages->get(self::SHOP, $pageHandles));
        $tInject = self::median(static function () use ($inject, $place, $renderer, $unplaced): void {
            $inject();
            $place->afterRenderAssets($renderer, $unplaced);
        });
        $inject();
        $tCheck = self::median(static fn() => $checker->execute($response));
        $full = (string) json_encode($s->real);
        $tOld = self::median(static fn() => json_decode($full, true), 101);
        printf(
            "cost with a real-size manifest (%d handle bundles, whole check %d KB; this page: %d ids in %d bundles,"
            . " page entry %d KB, response %d KB), medians:\n",
            count($handles),
            (int) (strlen($full) / 1024),
            array_sum(array_map('count', $first['state']['bundles'])),
            count($first['state']['bundles']),
            (int) (strlen((string) json_encode($pages->get(self::SHOP, $pageHandles))) / 1024),
            (int) (strlen($body) / 1024)
        );
        printf("  page entry from the cache (index + entry), part of the next line: %.3f ms\n", $tEntry);
        printf(
            "  injection and placing fallback.js (settings, exclusion list, page entry, step-back look-up,"
            . " both tags): %.3f ms\n",
            $tInject
        );
        printf("  final-response check: %.3f ms\n  per request, everything: %.3f ms\n", $tCheck, $tInject + $tCheck);
        printf("  for comparison, decoding the whole check per request as before this change: %.3f ms\n", $tOld);
        self::assertSame(
            1,
            $s->manifestReads,
            'cost: a storefront request never read the whole manifest after the first'
        );
    }

    /**
     * The median run time of $fn in milliseconds.
     *
     * @param callable $fn
     * @param int $n
     * @return float
     */
    private static function median(callable $fn, int $n = 301): float
    {
        $t = [];
        for ($i = 0; $i < $n; $i++) {
            $t0 = hrtime(true);
            $fn();
            $t[] = (hrtime(true) - $t0) / 1e6;
        }
        sort($t);
        return $t[intdiv($n, 2)];
    }
}
