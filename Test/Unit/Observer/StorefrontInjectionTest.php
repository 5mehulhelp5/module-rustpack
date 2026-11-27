<?php
declare(strict_types=1);

/**
 * Standalone check of the storefront path (no PHPUnit, no Magento needed), from the injection to
 * the step-back: Observer/InjectBundles.php, Plugin/PlaceFallback.php, Observer/CheckResponse.php,
 * Model/PageState.php, Model/StepBack.php and the storefront switches of Model/SelfCheck.php.
 *   php app/code/Storeframe/Rustpack/Test/Unit/Observer/StorefrontInjectionTest.php
 * Exit code 0 when every case passes, 1 otherwise.
 */

namespace Magento\Framework\App\Config {
    interface ScopeConfigInterface
    {
        public function isSetFlag($path, $scopeType = 'default', $scopeCode = null);

        public function getValue($path, $scopeType = 'default', $scopeCode = null);
    }
}

namespace Magento\Framework\App {
    interface CacheInterface
    {
        public function load($identifier);

        public function save($data, $identifier, $tags = [], $lifeTime = null);
    }

    interface RequestInterface
    {
        public function getParam(string $key);
    }

    class State
    {
        public const MODE_PRODUCTION = 'production';

        public function getMode(): string
        {
            return self::MODE_PRODUCTION;
        }
    }
}

namespace Magento\Framework\App\View\Deployment\Version {
    interface StorageInterface
    {
    }
}

namespace Magento\Framework\ObjectManager {
    interface ResetAfterRequestInterface
    {
        public function _resetState(): void;
    }
}

namespace Magento\Framework\Lock {
    interface LockManagerInterface
    {
        public function lock(string $name, int $timeout = -1): bool;

        public function unlock(string $name): bool;
    }
}

namespace Magento\Store\Model {
    interface ScopeInterface
    {
        public const SCOPE_STORE = 'store';
    }

    interface StoreManagerInterface
    {
        public function getStore();
    }
}

namespace Magento\Framework {
    class Filesystem
    {
    }

    class DataObject
    {
        public function __construct(private array $data = [])
        {
        }

        public function getData(string $key)
        {
            return $this->data[$key] ?? null;
        }

        public function setData(string $key, $value): void
        {
            $this->data[$key] = $value;
        }
    }
}

namespace Magento\Framework\Event {
    class Observer
    {
        public function __construct(private readonly \Magento\Framework\DataObject $event)
        {
        }

        public function getEvent(): \Magento\Framework\DataObject
        {
            return $this->event;
        }
    }

    interface ObserverInterface
    {
    }
}

namespace Magento\Backend\Model {
    interface UrlInterface
    {
        public function getUrl(string $route): string;
    }
}

namespace Magento\Csp\Model {
    class SubresourceIntegrityRepositoryPool
    {
        /** @param array<string, string> $hashes path => hash */
        public function __construct(public array $hashes = [])
        {
        }

        public function get(string $context): object
        {
            return new class($this->hashes) {
                public function __construct(private readonly array $hashes)
                {
                }

                public function getByPath(string $path): ?object
                {
                    if (!isset($this->hashes[$path])) {
                        return null;
                    }
                    return new class($this->hashes[$path]) {
                        public function __construct(private readonly string $hash)
                        {
                        }

                        public function getHash(): string
                        {
                            return $this->hash;
                        }
                    };
                }
            };
        }
    }
}

namespace Magento\Framework\View\Asset {
    class Collection
    {
        /** @var string[] */
        public array $order = [];

        public function has(string $id): bool
        {
            return in_array($id, $this->order, true);
        }

        public function insert(string $id, object $asset, string $after): void
        {
            array_splice($this->order, array_search($after, $this->order, true) + 1, 0, [$id]);
        }
    }

    class Repository
    {
        public function createAsset(string $fileId): object
        {
            return new class($fileId) {
                public function __construct(private readonly string $id)
                {
                }

                public function getFilePath(): string
                {
                    return str_replace('::', '/', $this->id);
                }
            };
        }
    }
}

namespace Magento\Framework\View\Page {
    class Config
    {
        /** @var array<string, array{url: string, type: string, properties: array}> */
        public array $remote = [];

        public function __construct(public \Magento\Framework\View\Asset\Collection $assets)
        {
        }

        public function getAssetCollection(): \Magento\Framework\View\Asset\Collection
        {
            return $this->assets;
        }

        public function addRemotePageAsset(string $url, string $contentType, array $properties = [], ?string $name = null): self
        {
            $this->remote[$name ?? $url] = ['url' => $url, 'type' => $contentType, 'properties' => $properties];
            return $this;
        }
    }
}

namespace Magento\Framework\View\Page\Config {
    class Renderer
    {
    }
}

namespace Magento\RequireJs\Block\Html\Head {
    class Config
    {
    }
}

namespace Magento\Framework\View\Helper {
    class SecureHtmlRenderer
    {
        public function renderTag(string $tag, array $attrs, ?string $content, bool $escape): string
        {
            $html = '<' . $tag;
            foreach ($attrs as $k => $v) {
                $html .= ' ' . $k . '="' . htmlspecialchars((string) $v) . '"';
            }
            return $tag === 'link' ? $html . '/>' : $html . '>' . $content . '</' . $tag . '>';
        }
    }
}

namespace Magento\Framework\View\Element {
    class AbstractBlock
    {
        public function __construct(private readonly string $name, private readonly object $layout, private readonly string $baseUrl)
        {
        }

        public function getNameInLayout(): string
        {
            return $this->name;
        }

        public function getLayout(): object
        {
            return $this->layout;
        }

        public function getViewFileUrl(string $file): string
        {
            return $this->baseUrl;
        }
    }
}

namespace Psr\Log {
    interface LoggerInterface
    {
        public function error(string $message): void;

        public function warning(string $message): void;
    }
}

namespace {
    use Magento\Csp\Model\SubresourceIntegrityRepositoryPool;
    use Magento\Framework\App\CacheInterface;
    use Magento\Framework\App\Config\ScopeConfigInterface;
    use Magento\Framework\App\RequestInterface;
    use Magento\Framework\App\State;
    use Magento\Framework\App\View\Deployment\Version\StorageInterface;
    use Magento\Framework\DataObject;
    use Magento\Framework\Event\Observer;
    use Magento\Framework\Filesystem;
    use Magento\Framework\Lock\LockManagerInterface;
    use Magento\Framework\View\Asset\Collection;
    use Magento\Framework\View\Asset\Repository;
    use Magento\Framework\View\Element\AbstractBlock;
    use Magento\Framework\View\Helper\SecureHtmlRenderer;
    use Magento\Framework\View\Page\Config as PageConfig;
    use Magento\Framework\View\Page\Config\Renderer;
    use Magento\Store\Model\StoreManagerInterface;
    use Storeframe\Rustpack\Model\PageState;
    use Storeframe\Rustpack\Model\ResponseCheck;
    use Storeframe\Rustpack\Model\SelfCheck;
    use Storeframe\Rustpack\Model\StepBack;
    use Storeframe\Rustpack\Observer\CheckResponse;
    use Storeframe\Rustpack\Observer\InjectBundles;
    use Storeframe\Rustpack\Plugin\PlaceFallback;

    foreach (['Model/SelfCheck', 'Model/PageState', 'Model/ResponseCheck', 'Model/StepBack', 'Model/StorefrontPage', 'Observer/InjectBundles', 'Observer/CheckResponse', 'Plugin/PlaceFallback'] as $f) {
        require_once __DIR__ . '/../../../' . $f . '.php';
    }

    $failures = 0;
    $checks = 0;
    $check = static function (string $name, mixed $expected, mixed $actual) use (&$failures, &$checks): void {
        $checks++;
        if ($expected !== $actual) {
            $failures++;
            fwrite(STDERR, sprintf("FAIL %s\n  expected %s\n  actual   %s\n", $name, var_export($expected, true), var_export($actual, true)));
        }
    };

    const SHOP = 'frontend/Acme/store/en_US';
    const ADMIN = 'adminhtml/Acme/backend/en_US';
    const STATIC_URL = 'https://shop.test/static/version7/';
    const VAR_REQUIRE = '<script>var require = {"baseUrl": "' . STATIC_URL . SHOP . '"};</script>';

    /**
     * One shop: configuration, cache and step-backs live across its requests; each request gets
     * its own page state, as in Magento.
     */
    final class Shop
    {
        /** @var array<string, mixed> config path, or `path|store`, => value */
        public array $config = [];
        /** @var array<string, string> */
        public array $cacheData = [];
        public string $version = '7';
        public string $store = 'nl';
        public bool $min = true;
        public bool $fallbackDeployed = true;
        public bool $preload = true;
        /** @var array<string, string> SRI hashes by path; any hash also puts the integrity script on the page */
        public array $hashes = [];
        /** @var string[] */
        public array $log = [];
        /** @var list<array{0: string, 1: mixed, 2: mixed}> isSetFlag / getValue calls */
        public array $asked = [];
        /** @var array<string, mixed>|null a checked manifest of real size (cost measurement only) */
        public ?array $real = null;
        /** How often the whole manifest was read and checked. */
        public int $manifestReads = 0;
        /** Another request holds the lock. */
        public bool $locked = false;

        /** Forgets the cached page entries (as a cache flush does), keeps the step-backs. */
        public function flushPages(): void
        {
            $this->cacheData = array_filter($this->cacheData, static fn(string $k): bool => !str_starts_with($k, 'storeframe_rustpack_page_'), ARRAY_FILTER_USE_KEY);
        }

        public function lock(): LockManagerInterface
        {
            return new class($this) implements LockManagerInterface {
                public function __construct(private readonly Shop $shop)
                {
                }

                public function lock(string $name, int $timeout = -1): bool
                {
                    return !$this->shop->locked;
                }

                public function unlock(string $name): bool
                {
                    return true;
                }
            };
        }

        public function selfCheck(): SelfCheck
        {
            $shop = $this;
            $config = new class($shop) implements ScopeConfigInterface {
                public function __construct(private readonly Shop $shop)
                {
                }

                public function isSetFlag($path, $scopeType = 'default', $scopeCode = null)
                {
                    return !empty($this->getValue($path, $scopeType, $scopeCode));
                }

                public function getValue($path, $scopeType = 'default', $scopeCode = null)
                {
                    $this->shop->asked[] = [$path, $scopeType, $scopeCode];
                    $store = $scopeType === 'store' ? ($scopeCode ?? $this->shop->store) : null;
                    return $this->shop->config[$path . '|' . $store] ?? $this->shop->config[$path] ?? null;
                }
            };
            $check = new class($config, new State(), new Filesystem(), new class implements StorageInterface {
            }, $this->cache()) extends SelfCheck {
                public Shop $shop;

                public function settingsProblem(): ?string
                {
                    return null;
                }

                public function deployedVersion(): string
                {
                    return $this->shop->version;
                }

                public function verifiedContext(string $context): array
                {
                    $this->shop->manifestReads++;
                    return $this->context($context);
                }

                public function context(string $context, bool $useCache = true): array
                {
                    if ($this->shop->real !== null) {
                        return $this->shop->real;
                    }
                    $ext = $this->shop->min ? '.min.js' : '.js';
                    $bundle = static fn(string $name, array $ids): array => ['id' => 'rustpack/' . $name, 'file' => $name . $ext, 'modules' => $ids, 'paths' => []];
                    return ['ok' => in_array($context, [SHOP, ADMIN], true), 'version' => $this->shop->version,
                        'requirejs' => 'requirejs/require' . $ext, 'fallback' => $this->shop->fallbackDeployed,
                        'core' => $bundle('core.aaaa', ['jquery', 'underscore']),
                        'handles' => ['page_one' => $bundle('page_one.bbbb', ['one/a']), 'page_two' => $bundle('page_two.cccc', ['two/a'])],
                        'features' => ['preload' => $this->shop->preload, 'idle_prefetch' => true], 'index' => true, 'transforms' => []];
                }
            };
            $check->shop = $this;
            return $check;
        }

        public function cache(): CacheInterface
        {
            return new class($this) implements CacheInterface {
                public function __construct(private readonly Shop $shop)
                {
                }

                public function load($identifier)
                {
                    return $this->shop->cacheData[$identifier] ?? false;
                }

                public function save($data, $identifier, $tags = [], $lifeTime = null)
                {
                    $this->shop->cacheData[$identifier] = $data;
                    return true;
                }
            };
        }

        public function stepBack(): StepBack
        {
            return new StepBack($this->cache(), $this->selfCheck(), new class implements LockManagerInterface {
                public function lock(string $name, int $timeout = -1): bool
                {
                    return true;
                }

                public function unlock(string $name): bool
                {
                    return true;
                }
            });
        }

        public function logger(): \Psr\Log\LoggerInterface
        {
            return new class($this) implements \Psr\Log\LoggerInterface {
                public function __construct(private readonly Shop $shop)
                {
                }

                public function error(string $message): void
                {
                    $this->shop->log[] = 'error: ' . $message;
                }

                public function warning(string $message): void
                {
                    $this->shop->log[] = 'warning: ' . $message;
                }
            };
        }
    }

    /**
     * One page request: renders the `require.js` block, then the head, then hands the response to
     * the final check. $tamper changes the finished page before it is sent, as other code may.
     *
     * @param string[] $handles
     * @return array{block: string, head: string, body: string, state: ?array, order: string[], remote: array, data: array}
     */
    $request = static function (Shop $shop, array $handles = ['default', 'page_one'], string $context = SHOP, ?callable $tamper = null, int $status = 200): array {
        $ext = $shop->min ? '.min.js' : '.js';
        $assets = new Collection();
        $assets->order = ['css/styles.css', 'requirejs/require.js', 'mage/requirejs/mixins.js', 'requirejs-config.js'];
        if ($shop->hashes) {
            $assets->order[] = 'Magento_Csp::js/sri.js';
        }
        $before = $assets->order;
        $pageConfig = new PageConfig($assets);
        $state = new PageState();
        $layout = new class($handles) {
            public function __construct(private readonly array $handles)
            {
            }

            public function getBlock(string $name): ?object
            {
                return $name === 'requirejs-config' ? new \Magento\RequireJs\Block\Html\Head\Config() : null;
            }

            public function getUpdate(): object
            {
                return new class($this->handles) {
                    public function __construct(private readonly array $handles)
                    {
                    }

                    public function getHandles(): array
                    {
                        return $this->handles;
                    }
                };
            }
        };
        $observer = new InjectBundles(
            $shop->selfCheck(),
            $pageConfig,
            new Repository(),
            new SecureHtmlRenderer(),
            $shop->logger(),
            new class implements \Magento\Backend\Model\UrlInterface {
                public function getUrl(string $route): string
                {
                    return 'https://shop.test/admin/' . $route . '/';
                }
            },
            new class implements RequestInterface {
                public function getParam(string $key)
                {
                    return null;
                }
            },
            new SubresourceIntegrityRepositoryPool($shop->hashes),
            $state,
            $shop->stepBack(),
            new class($shop) implements StoreManagerInterface {
                public function __construct(private readonly Shop $shop)
                {
                }

                public function getStore()
                {
                    return new class($this->shop->store) {
                        public function __construct(private readonly string $code)
                        {
                        }

                        public function getCode(): string
                        {
                            return $this->code;
                        }
                    };
                }
            },
            new \Storeframe\Rustpack\Model\StorefrontPage($shop->selfCheck(), $shop->cache(), $shop->lock())
        );
        $base = STATIC_URL . $context . '/';
        $transport = new DataObject(['html' => VAR_REQUIRE]);
        $observer->execute(new Observer(new DataObject(['block' => new AbstractBlock('require.js', $layout, $base), 'transport' => $transport])));
        $block = (string) $transport->getData('html');
        // the head as Magento renders its assets: styles, then scripts, then other link assets
        $head = '<link rel="stylesheet" href="' . $base . 'css/styles.css"/>' . "\n";
        foreach ($assets->order as $id) {
            if ($id !== 'css/styles.css') {
                $file = match ($id) {
                    'requirejs/require.js' => 'requirejs/require' . $ext,
                    'requirejs-config.js' => 'requirejs-config' . $ext,
                    default => str_replace(['::', '.js'], ['/', $ext], $id),
                };
                $head .= '<script type="text/javascript" src="' . $base . $file . '"></script>' . "\n";
            }
        }
        foreach ($pageConfig->remote as $r) {
            $head .= (new SecureHtmlRenderer())->renderTag('link', $r['properties']['attributes'] + ['href' => $r['url']], null, false) . "\n";
        }
        $place = new PlaceFallback($state, new ResponseCheck(), $shop->logger());
        $head = $place->afterRenderAssets(new Renderer(), $head);
        $again = $place->afterRenderAssets(new Renderer(), $head);
        $body = "<!doctype html><html><head><title>t</title>\n" . $block . "\n" . $again . "</head><body><p>content</p></body></html>";
        if ($tamper !== null) {
            $body = $tamper($body);
        }
        $response = new class($body, $status) {
            public function __construct(private readonly string $body, private readonly int $status)
            {
            }

            public function getBody(): string
            {
                return $this->body;
            }

            public function getHttpResponseCode(): int
            {
                return $this->status;
            }
        };
        (new CheckResponse($state, new ResponseCheck(), $shop->stepBack(), $shop->logger()))->execute(new Observer(new DataObject(['response' => $response])));
        $data = preg_match('#\}\)\((\{.*\})\);</script>#', $block, $m) ? (array) json_decode($m[1], true) : [];
        return ['block' => substr($block, strlen(VAR_REQUIRE)), 'head' => $head, 'body' => $body, 'state' => $state->get(),
            'order' => $assets->order, 'before' => $before, 'remote' => $pageConfig->remote, 'data' => $data, 'twice' => $again === $head];
    };
    $on = [SelfCheck::XML_STOREFRONT_ENABLED => 1, 'dev/static/sign' => 1];
    $fallbackTag = '<script type="text/javascript" src="' . STATIC_URL . SHOP . '/Storeframe_Rustpack/js/fallback.min.js" data-rustpack="fallback"></script>';
    $requireTag = '<script type="text/javascript" src="' . STATIC_URL . SHOP . '/requirejs/require.min.js"></script>';

    // --- everything off (the default): a storefront page is untouched
    $shop = new Shop();
    $r = $request($shop);
    $check('off: nothing appended to the require.js block', '', $r['block']);
    $check('off: no state, head as rendered, assets as they were', [null, false, true], [$r['state'], str_contains($r['head'], 'rustpack'), $r['order'] === $r['before']]);
    $check('off: nothing recorded, nothing logged', [[], []], [$shop->stepBack()->records(), $shop->log]);
    $check('off: the storefront switch was read for the store view', true, in_array([SelfCheck::XML_STOREFRONT_ENABLED, 'store', null], $shop->asked, true));

    // --- the admin switch does not switch the storefront on, nor the storefront switch the admin
    $shop = new Shop();
    $shop->config = [SelfCheck::XML_ADMIN_ENABLED => 1];
    $check('admin switch only: storefront page untouched', '', $request($shop)['block']);
    $shop->config = $on;
    $check('storefront switch only: admin page untouched', ['', null], [($a = $request($shop, ['default', 'page_one'], ADMIN))['block'], $a['state']]);

    // --- the admin page is written as before this change: no marker, fallback.js as a page asset, no state
    $shop->config = [SelfCheck::XML_ADMIN_ENABLED => 1, SelfCheck::XML_STOREFRONT_ENABLED => 1];
    $a = $request($shop, ['default', 'page_one'], ADMIN);
    $check('admin: plain script tag, no marker', [true, false], [str_starts_with($a['block'], '<script>(function(d){'), str_contains($a['block'], 'data-rustpack="bundles"')]);
    $check('admin: report URL and relay as before, no guard flag', [true, true, false], [isset($a['data']['report']), array_key_exists('relay', $a['data']), array_key_exists('g', $a['data'])]);
    $check('admin: fallback.js is a page asset behind require.js', ['css/styles.css', 'requirejs/require.js', 'Storeframe_Rustpack/js/fallback.js', 'mage/requirejs/mixins.js', 'requirejs-config.js'], $a['order']);
    $check('admin: preload links in the block with high priority', 2, substr_count($a['block'], 'fetchpriority="high"'));
    $check('admin: no storefront state, nothing recorded', [null, []], [$a['state'], $shop->stepBack()->records()]);

    // --- storefront switch on for this store view
    $shop = new Shop();
    $shop->config = $on;
    $r = $request($shop);
    $check('on: one marked inline script', [1, true], [substr_count($r['block'], '<script'), str_starts_with($r['block'], '<script data-rustpack="bundles">(function(d){')]);
    $check('on: the page data is bundles, paths, context and the guard flag only', ['bundles', 'paths', 'ctx', 'g'], array_keys($r['data']));
    $check('on: bundles of core and the page handle', ['rustpack/core.aaaa' => ['jquery', 'underscore'], 'rustpack/page_one.bbbb' => ['one/a']], $r['data']['bundles']);
    $check('on: context and guard', [SHOP, 1], [$r['data']['ctx'], $r['data']['g']]);
    $check('on: no link in the block', 0, substr_count($r['block'], '<link'));
    $check('on: fallback.js is not a page asset', true, $r['order'] === $r['before']);
    $check('on: preload links are link assets without a priority hint', [
        'rustpack-preload/core.aaaa.min.js' => ['url' => STATIC_URL . SHOP . '/rustpack/core.aaaa.min.js', 'type' => 'preload', 'properties' => ['attributes' => ['rel' => 'preload', 'as' => 'script', 'data-rustpack' => 'preload']]],
        'rustpack-preload/page_one.bbbb.min.js' => ['url' => STATIC_URL . SHOP . '/rustpack/page_one.bbbb.min.js', 'type' => 'preload', 'properties' => ['attributes' => ['rel' => 'preload', 'as' => 'script', 'data-rustpack' => 'preload']]],
    ], $r['remote']);
    $check('on: fallback.js tag directly behind the require.js tag in the rendered head', true, str_contains($r['head'], $requireTag . "\n" . $fallbackTag . "\n"));
    $check('on: placed once', [1, true], [substr_count($r['head'], 'data-rustpack="fallback"'), $r['twice']]);
    $check('on: preload links behind the scripts', true, strpos($r['head'], 'rel="preload"') > strpos($r['head'], 'requirejs-config.min.js'));
    $check('on: state for the final check', ['context' => SHOP, 'store' => 'nl', 'page' => 'page_one', 'requirejs' => 'requirejs/require.min.js',
        'config' => 'requirejs-config.min.js', 'fallback' => 'Storeframe_Rustpack/js/fallback.min.js'],
        array_intersect_key((array) $r['state'], array_flip(['context', 'store', 'page', 'requirejs', 'config', 'fallback'])));
    $check('on: the untouched page passes the final check', [[], []], [$shop->stepBack()->records(), $shop->log]);
    $check('on: the real page passes the check directly too', null, (new ResponseCheck())->problem($r['body'], $r['state']['bundles'], 'requirejs/require.min.js', 'Storeframe_Rustpack/js/fallback.min.js', 'requirejs-config.min.js'));
    $check('on: the same page type keeps its bundles on the next request', true, $request($shop)['block'] !== '');

    // --- a theme or language the deploy built no bundles for (not in use): the page loads the normal way, without a trace
    const OTHER_THEME = 'frontend/Acme/other/en_US';
    const OTHER_LANGUAGE = 'frontend/Acme/store/fr_FR';
    const OTHER_ADMIN = 'adminhtml/Acme/backend/fr_FR';
    $shop = new Shop();
    $shop->config = [SelfCheck::XML_ADMIN_ENABLED => 1, SelfCheck::XML_STOREFRONT_ENABLED => 1, 'dev/static/sign' => 1];
    foreach ([OTHER_THEME, OTHER_LANGUAGE] as $context) {
        $r = $request($shop, ['default', 'page_one'], $context);
        $check("not built ($context): nothing appended, no state", ['', null], [$r['block'], $r['state']]);
        $check("not built ($context): head as rendered, assets as they were, no link asset", [false, true, []], [str_contains($r['head'], 'rustpack'), $r['order'] === $r['before'], $r['remote']]);
    }
    $check('not built: nothing recorded, nothing logged', [[], []], [$shop->stepBack()->records(), $shop->log]);
    $check('not built: the same store view still gets bundles on the theme that was built', true, $request($shop)['block'] !== '');
    $a = $request($shop, ['default', 'page_one'], OTHER_ADMIN);
    $check('not built, admin: nothing appended, no fallback.js asset, no state', ['', true, null], [$a['block'], $a['order'] === $a['before'], $a['state']]);
    $check('not built, admin: nothing logged', [], $shop->log);

    // --- a page without a handle bundle counts under core
    $r = $request($shop, ['default', 'page_none']);
    $check('core only: one bundle, page key core', [['rustpack/core.aaaa'], 'core'], [array_keys($r['data']['bundles']), $r['state']['page']]);

    // --- not minified: the plain file names
    $shop->min = false;
    $shop->flushPages();
    $r = $request($shop);
    $check('not minified: file names', ['requirejs/require.js', 'requirejs-config.js', 'Storeframe_Rustpack/js/fallback.js'], [$r['state']['requirejs'], $r['state']['config'], $r['state']['fallback']]);
    $check('not minified: placed and intact', [1, []], [substr_count($r['head'], 'data-rustpack="fallback"'), $shop->stepBack()->records()]);
    $shop->min = true;
    $shop->flushPages();

    // --- a build without preload, a context whose fallback.js is not deployed
    $shop->preload = false;
    $shop->flushPages();
    $check('no preload build: no link assets', [], $request($shop)['remote']);
    $shop->preload = true;
    $shop->fallbackDeployed = false;
    $shop->flushPages();
    $check('fallback.js not deployed: page untouched', ['', null], [($r = $request($shop))['block'], $r['state']]);
    $shop->fallbackDeployed = true;
    $shop->flushPages();

    // --- integrity pages: the tag and the links carry the stored hashes
    $shop->hashes = [SHOP . '/Storeframe_Rustpack/js/fallback.min.js' => 'sha256-fb', SHOP . '/rustpack/core.aaaa.min.js' => 'sha256-core'];
    $r = $request($shop);
    $check('integrity: fallback tag', true, str_contains($r['head'], 'fallback.min.js" integrity="sha256-fb" crossorigin="anonymous" data-rustpack="fallback"></script>'));
    $check('integrity: core link has it, the page link has none', [true, false], [
        isset($r['remote']['rustpack-preload/core.aaaa.min.js']['properties']['attributes']['integrity']),
        isset($r['remote']['rustpack-preload/page_one.bbbb.min.js']['properties']['attributes']['integrity'])]);
    $check('integrity: fallback.js, then the integrity script, then the config; intact', [true, []], [
        strpos($r['head'], 'fallback.min.js') < strpos($r['head'], 'Magento_Csp/js/sri.min.js') && strpos($r['head'], 'sri.min.js') > 0, $shop->stepBack()->records()]);
    $shop->hashes = [];

    // --- the exclusion list: a page with a listed handle loads the normal way
    $shop->config = $on + [SelfCheck::XML_STOREFRONT_EXCLUDE => "page_two,\n page_one \n"];
    $check('excluded handle: page untouched', ['', null], [($r = $request($shop))['block'], $r['state']]);
    $check('excluded handle: other page types keep their bundles', true, $request($shop, ['default', 'page_three'])['block'] !== '');
    $check('exclusion list is read per store view', true, in_array([SelfCheck::XML_STOREFRONT_EXCLUDE, 'store', null], $shop->asked, true));
    $check('exclusion list: names only', ['page_two', 'page_one'], $shop->selfCheck()->excludedHandles());
    $shop->config = $on + [SelfCheck::XML_STOREFRONT_EXCLUDE => '<script>, ../x , ok_handle'];
    $check('exclusion list: anything that is not a handle name is dropped', ['ok_handle'], $shop->selfCheck()->excludedHandles());

    // --- per store view: on for one, off for the other
    $shop = new Shop();
    $shop->config = [SelfCheck::XML_STOREFRONT_ENABLED . '|nl' => 1, 'dev/static/sign' => 1];
    $check('store view nl on', true, $request($shop)['block'] !== '');
    $shop->store = 'de';
    $check('store view de off', '', $request($shop)['block']);

    // --- other code changes the finished page: the page type steps back for that store view
    $shop = new Shop();
    $shop->config = $on;
    $strip = static fn(string $html): string => str_replace(' data-rustpack="bundles"', '', $html);
    $r = $request($shop, ['default', 'page_one'], SHOP, $strip);
    $check('tampered: this response still went out with the bundles', true, $r['block'] !== '');
    $records = $shop->stepBack()->records();
    $check('tampered: one record for store view, context and page type', ['nl|' . SHOP . '|page_one'], array_keys($records));
    $check('tampered: reason and count', ['marker-stripped', 1], [$records['nl|' . SHOP . '|page_one']['reason'], $records['nl|' . SHOP . '|page_one']['count']]);
    $check('tampered: one warning names it', ['warning: rustpack: storefront step-back, marker-stripped on ' . SHOP . ' (store view nl, page type page_one) until the next deploy'], $shop->log);
    $r = $request($shop, ['default', 'page_one'], SHOP, $strip);
    $check('stepped back: the next page of that type is untouched', ['', null, false], [$r['block'], $r['state'], str_contains($r['head'], 'rustpack')]);
    $check('stepped back: no second record, no second warning', [1, 1], [$shop->stepBack()->records()['nl|' . SHOP . '|page_one']['count'], count($shop->log)]);
    $fresh = new Shop();
    $fresh->config = $on;
    $check('a request-specific handle never is the key', 'page_one', $request($fresh, ['default', 'page_one', 'page_one_id_42'])['state']['page'] ?? null);
    $check('stepped back: other page types keep their bundles', true, $request($shop, ['default', 'page_two'])['block'] !== '');
    $check('stepped back: pages without a handle bundle keep theirs', true, $request($shop, ['default'])['block'] !== '');
    $shop->store = 'de';
    $check('stepped back: another store view keeps its bundles', true, $request($shop)['block'] !== '');
    $shop->store = 'nl';
    $shop->version = '8';
    $check('next deploy: the page type gets its bundles again', [true, []], [$request($shop)['block'] !== '', $shop->stepBack()->records()]);

    // --- each kind of change gives its reason (the reasons themselves are checked in ResponseCheckTest)
    foreach ([
        'not-classic' => static fn(string $h): string => str_replace('<script data-rustpack="bundles">', '<script type="text/x-magento-template" data-rustpack="bundles">', $h),
        'foreign-bundles' => static fn(string $h): string => str_replace('</head>', '<script>require.config({bundles: {"other/build": ["a"]}});</script></head>', $h),
        'foreign-loader' => static fn(string $h): string => str_replace($requireTag, $requireTag . '<script>require.load = function () {};</script>', $h),
        'fallback-missing' => static fn(string $h): string => str_replace($fallbackTag, '', $h),
        'requirejs-missing' => static fn(string $h): string => str_replace('requirejs/require.min.js', 'merged/all.min.js', $h),
    ] as $reason => $tamper) {
        $s = new Shop();
        $s->config = $on;
        $request($s, ['default', 'page_one'], SHOP, $tamper);
        $check("reason $reason", [$reason], array_values(array_map(static fn(array $r): string => $r['reason'], $s->stepBack()->records())));
    }
    $s = new Shop();
    $s->config = $on;
    $request($s, ['default', 'page_one'], SHOP, static fn(string $h): string => str_replace($requireTag, $requireTag . '<script>window.dataLayer = [];</script>', $h));
    $check('an inline script between require.js and fallback.js that does neither: no step-back', [], $s->stepBack()->records());

    // --- responses that are not the rendered page are not judged
    $s = new Shop();
    $s->config = $on;
    $request($s, ['default', 'page_one'], SHOP, static fn(string $h): string => '', 200);
    $request($s, ['default', 'page_one'], SHOP, static fn(string $h): string => '{"html": "fragment"}', 200);
    $request($s, ['default', 'page_one'], SHOP, $strip, 404);
    $request($s, ['default', 'page_one'], SHOP, $strip, 302);
    $check('empty body, fragment, 404, redirect: nothing recorded', [], $s->stepBack()->records());

    // --- the require.js tag is not in the rendered head: nothing is placed, the check steps back
    $s = new Shop();
    $s->config = $on;
    $state = new PageState();
    $state->set(['requirejs' => 'requirejs/require.min.js', 'fallbackTag' => $fallbackTag]);
    $place = new PlaceFallback($state, new ResponseCheck(), $s->logger());
    $check('no require.js tag: head unchanged', '<script src="/a.js"></script>', $place->afterRenderAssets(new Renderer(), '<script src="/a.js"></script>'));
    $check('no state: head unchanged', $requireTag, (new PlaceFallback(new PageState(), new ResponseCheck(), $s->logger()))->afterRenderAssets(new Renderer(), $requireTag));
    $check('not a string: handed back', null, $place->afterRenderAssets(new Renderer(), null));
    $check('a tag in a comment is not the require.js tag', '<!-- ' . $requireTag . ' -->', $place->afterRenderAssets(new Renderer(), '<!-- ' . $requireTag . ' -->'));
    $state->_resetState();
    $check('state is empty after the request', [null, false], [$state->get(), $state->claimPlacement()]);

    // --- the step-back store takes fixed words and plain names only
    $s = new Shop();
    $sb = $s->stepBack();
    $check('unknown reason refused', false, $sb->record(SHOP, 'nl', 'page_one', 'something else'));
    $check('admin context refused', false, $sb->record(ADMIN, 'nl', 'page_one', 'marker-stripped'));
    $check('path in the context refused', false, $sb->record('frontend/../x/y/en_US', 'nl', 'page_one', 'marker-stripped'));
    $check('odd store or key refused', [false, false], [$sb->record(SHOP, 'n l', 'page_one', 'marker-stripped'), $sb->record(SHOP, 'nl', 'page|one', 'marker-stripped')]);
    $check('nothing stored', [], $sb->records());
    $check('stored', true, $sb->record(SHOP, 'nl', 'page_one', 'marker-stripped'));
    $sb->record(SHOP, 'nl', 'page_one', 'bundles-changed');
    $check('same page type again: counted, first reason kept', ['marker-stripped', 2], [$sb->reason(SHOP, 'nl', 'page_one'), $sb->records()['nl|' . SHOP . '|page_one']['count']]);
    $check('another instance (another request) sees it', 'marker-stripped', $s->stepBack()->reason(SHOP, 'nl', 'page_one'));
    $check('no record: null', null, $sb->reason(SHOP, 'nl', 'page_two'));
    $s->version = '';
    $check('no deploy version: nothing stored, nothing read', [false, []], [$s->stepBack()->record(SHOP, 'nl', 'page_one', 'marker-stripped'), $s->stepBack()->records()]);
    $s->version = '7';
    for ($i = 0; $i < 520; $i++) {
        $sb->record(SHOP, 'nl', 'h' . $i, 'marker-stripped');
    }
    $check('at most 500 records per deploy', 500, count($sb->records()));

    // --- JS merging and JS bundling are store-view settings: read for the store view being served
    foreach (['dev/js/merge_files', 'dev/js/enable_js_bundling'] as $path) {
        $s = new Shop();
        $s->config = $on + [$path => 0, $path . '|nl' => 1];
        $check("$path on for this store view only: page untouched", ['', null], [($r = $request($s))['block'], $r['state']]);
        $check("$path: read at store scope", true, in_array([$path, 'store', null], $s->asked, true));
        $s->store = 'de';
        $check("$path: the other store view keeps its bundles", true, $request($s)['block'] !== '');
        $s = new Shop();
        $s->config = $on + [$path => 1, $path . '|nl' => 0];
        $check("$path on by default, off for this store view: bundles", true, $request($s)['block'] !== '');
        $check("$path: the admin still reads the default scope", $path . ' is on', (new \ReflectionMethod(SelfCheck::class, 'settingsProblem'))->invoke($s->selfCheck()));
    }
    $s = new Shop();
    $s->config = [SelfCheck::XML_STOREFRONT_ENABLED => 1];
    $check('static signing off: page untouched', '', $request($s)['block']);

    // --- request cost: the whole manifest is read once per deploy and context, not per request
    $s = new Shop();
    $s->config = $on;
    $request($s);
    $request($s);
    $request($s, ['default', 'page_two']);
    $request($s, ['default', 'page_one', 'page_one_id_7']);
    $request($s, ['default', 'page_one', 'page_one_id_8']);
    $check('five requests, two page types: one manifest read', 1, $s->manifestReads);
    $check('cache entries: whole check, index, one per page type', 4, count(array_filter(array_keys($s->cacheData), static fn(string $k): bool => str_starts_with($k, 'storeframe_rustpack_page_'))));
    $check('a request-specific handle makes no new entry', 4, count($s->cacheData));
    $s->version = '8';
    $request($s);
    $check('next deploy: read again once', 2, $s->manifestReads);
    $s->flushPages();
    $s->locked = true;
    $check('entry missing while another request builds it: this page loads the normal way, nothing is read', ['', 2], [$request($s)['block'], $s->manifestReads]);
    $s->locked = false;
    $check('afterwards: bundles again, one read', [true, 3], [$request($s)['block'] !== '', $s->manifestReads]);

    // --- the build switch is a default-scope switch (the stand-in configuration holds no defaults)
    $s = new Shop();
    $check('build switch not set: off', false, $s->selfCheck()->storefrontBuildSwitch());
    $s->config = [SelfCheck::XML_STOREFRONT_BUILD => 1];
    $check('build switch on', true, $s->selfCheck()->storefrontBuildSwitch());

    // --- optional: the cost of one storefront request with a manifest of real size.
    //     RUSTPACK_BENCH_MANIFEST=<manifest.json> php StorefrontInjectionTest.php
    //     Times the module's own work per request (page entry from the cache, injection, placing
    //     fallback.js, final-response check) with the cache warm. The cache is an array in this
    //     process: the round trips to a real cache backend (three small reads) are not in it.
    $benchFile = getenv('RUSTPACK_BENCH_MANIFEST');
    if (is_string($benchFile) && $benchFile !== '') {
        $m = json_decode((string) file_get_contents($benchFile), true);
        $bundle = static fn(array $e): array => ['id' => 'rustpack/' . substr($e['file'], 0, -3), 'file' => $e['min_file'], 'modules' => $e['modules'], 'paths' => $e['paths'] ?? []];
        $handles = array_map($bundle, $m['handles']);
        uasort($handles, static fn(array $a, array $b): int => count($b['modules']) <=> count($a['modules']));
        $big = array_slice(array_keys($handles), 0, 2);
        $s = new Shop();
        $s->config = $on;
        $s->real = ['ok' => true, 'version' => '7', 'requirejs' => 'requirejs/require.min.js', 'fallback' => true, 'core' => $bundle($m['core']),
            'handles' => $handles, 'features' => ['preload' => true], 'index' => true, 'transforms' => []];
        $pageHandles = array_merge(['default'], $big, [$big[0] . '_id_42']);
        $first = $request($s, $pageHandles);
        $body = str_replace('<p>content</p>', '<p>content</p>' . str_repeat('<div class="b"><a href="/p"><span>product name</span></a></div>' . "\n", 1500)
            . str_repeat('<script type="text/x-magento-init">{"#el": {"one/widget": {"id": 1}}}</script>' . "\n", 50), $first['body']);
        $median = static function (callable $fn, int $n = 301): float {
            $t = [];
            for ($i = 0; $i < $n; $i++) {
                $t0 = hrtime(true);
                $fn();
                $t[] = (hrtime(true) - $t0) / 1e6;
            }
            sort($t);
            return $t[intdiv($n, 2)];
        };
        $state = new PageState();
        $assets = new Collection();
        $assets->order = ['css/styles.css', 'requirejs/require.js', 'mage/requirejs/mixins.js', 'requirejs-config.js'];
        $layout = new class($pageHandles) {
            public function __construct(private readonly array $handles)
            {
            }

            public function getBlock(string $name): ?object
            {
                return $name === 'requirejs-config' ? new \Magento\RequireJs\Block\Html\Head\Config() : null;
            }

            public function getUpdate(): object
            {
                return new class($this->handles) {
                    public function __construct(private readonly array $handles)
                    {
                    }

                    public function getHandles(): array
                    {
                        return $this->handles;
                    }
                };
            }
        };
        $pages = new \Storeframe\Rustpack\Model\StorefrontPage($s->selfCheck(), $s->cache(), $s->lock());
        $observer = new InjectBundles($s->selfCheck(), new PageConfig($assets), new Repository(), new SecureHtmlRenderer(), $s->logger(),
            new class implements \Magento\Backend\Model\UrlInterface {
                public function getUrl(string $route): string
                {
                    return '';
                }
            },
            new class implements RequestInterface {
                public function getParam(string $key)
                {
                    return null;
                }
            },
            new SubresourceIntegrityRepositoryPool(), $state, $s->stepBack(),
            new class implements StoreManagerInterface {
                public function getStore()
                {
                    return new class {
                        public function getCode(): string
                        {
                            return 'nl';
                        }
                    };
                }
            }, $pages);
        $block = new AbstractBlock('require.js', $layout, STATIC_URL . SHOP . '/');
        $place = new PlaceFallback($state, new ResponseCheck(), $s->logger());
        $checker = new CheckResponse($state, new ResponseCheck(), $s->stepBack(), $s->logger());
        $response = new class($body) {
            public function __construct(private readonly string $body)
            {
            }

            public function getBody(): string
            {
                return $this->body;
            }

            public function getHttpResponseCode(): int
            {
                return 200;
            }
        };
        $inject = static function () use ($observer, $block, $state): void {
            $state->_resetState();
            $observer->execute(new Observer(new DataObject(['block' => $block, 'transport' => new DataObject(['html' => VAR_REQUIRE])])));
        };
        $unplaced = str_replace($first['state']['fallbackTag'], '', $first['head']);
        $tEntry = $median(static fn() => $pages->get(SHOP, $pageHandles));
        $tInject = $median(static function () use ($inject, $place, $unplaced): void {
            $inject();
            $place->afterRenderAssets(new Renderer(), $unplaced);
        });
        $inject();
        $tCheck = $median(static fn() => $checker->execute(new Observer(new DataObject(['response' => $response]))));
        $full = (string) json_encode($s->real);
        $tOld = $median(static fn() => json_decode($full, true), 101);
        printf("cost with a real-size manifest (%d handle bundles, whole check %d KB; this page: %d ids in %d bundles, page entry %d KB, response %d KB), medians:\n",
            count($handles), (int) (strlen($full) / 1024), array_sum(array_map('count', $first['state']['bundles'])), count($first['state']['bundles']),
            (int) (strlen((string) json_encode($pages->get(SHOP, $pageHandles))) / 1024), (int) (strlen($body) / 1024));
        printf("  page entry from the cache (index + entry), part of the next line: %.3f ms\n", $tEntry);
        printf("  injection and placing fallback.js (settings, exclusion list, page entry, step-back look-up, both tags): %.3f ms\n", $tInject);
        printf("  final-response check: %.3f ms\n  per request, everything: %.3f ms\n", $tCheck, $tInject + $tCheck);
        printf("  for comparison, decoding the whole check per request as before this change: %.3f ms\n", $tOld);
        $check('cost: a storefront request never read the whole manifest after the first', 1, $s->manifestReads);
    }

    echo $checks - $failures . " of $checks checks passed\n";
    exit($failures === 0 ? 0 : 1);
}
