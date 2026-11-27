<?php
declare(strict_types=1);

/**
 * Standalone check of the loading order in Observer/InjectBundles.php (no PHPUnit, no Magento
 * needed): where the preload links go and what the page is told, with the switch
 * rustpack/admin/paint_first off and on.
 *   php app/code/Storeframe/Rustpack/Test/Unit/Observer/InjectBundlesLoadingOrderTest.php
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

    interface RequestInterface
    {
        public function getParam(string $key);
    }

    class State
    {
    }
}

namespace Magento\Framework\ObjectManager {
    interface ResetAfterRequestInterface
    {
    }
}

namespace Magento\Framework\Lock {
    interface LockManagerInterface
    {
    }
}

namespace Magento\Store\Model {
    interface ScopeInterface
    {
        public const SCOPE_STORE = 'store';
    }

    interface StoreManagerInterface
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
    /** The page's assets, in order; remote link assets are kept apart as Magento renders them after CSS and scripts. */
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
            return $content === null ? $html . '/>' : $html . '>' . $content . '</' . $tag . '>';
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
    use Magento\Framework\View\Asset\Collection;
    use Magento\Framework\View\Asset\Repository;
    use Magento\Framework\View\Element\AbstractBlock;
    use Magento\Framework\View\Helper\SecureHtmlRenderer;
    use Magento\Framework\View\Page\Config as PageConfig;
    use Storeframe\Rustpack\Model\SelfCheck;
    use Storeframe\Rustpack\Observer\InjectBundles;

    require_once __DIR__ . '/../../../Model/SelfCheck.php';
    require_once __DIR__ . '/../../../Model/PageState.php';
    require_once __DIR__ . '/../../../Model/ResponseCheck.php';
    require_once __DIR__ . '/../../../Model/StepBack.php';
    require_once __DIR__ . '/../../../Model/StorefrontPage.php';
    require_once __DIR__ . '/../../../Observer/InjectBundles.php';

    $failures = 0;
    $checks = 0;
    $check = static function (string $name, mixed $expected, mixed $actual) use (&$failures, &$checks): void {
        $checks++;
        if ($expected !== $actual) {
            $failures++;
            fwrite(STDERR, sprintf("FAIL %s\n  expected %s\n  actual   %s\n", $name, var_export($expected, true), var_export($actual, true)));
        }
    };

    const CONTEXT = 'adminhtml/Acme/backend/en_US';
    const BASE = 'https://shop.test/static/version7/' . CONTEXT . '/';
    const FALLBACK = 'Storeframe_Rustpack/js/fallback.js';

    /**
     * Renders the `require.js` block of a page with handle `page_one` and returns what the
     * observer appended, the page's asset order, its remote link assets and the logged errors.
     *
     * @param array<string, bool> $flags config path => on
     * @param array<string, string> $hashes SRI hashes by path; any hash also puts sri.js on the page
     * @return array{html: string, order: string[], remote: array, errors: string[], data: array}
     */
    $render = static function (array $flags, bool $preloadBuilt = true, array $hashes = []): array {
        $config = new class($flags) implements ScopeConfigInterface {
            public function __construct(private readonly array $flags)
            {
            }

            public function isSetFlag(string $path): bool
            {
                return !empty($this->flags[$path]);
            }
        };
        $selfCheck = new class($config, new State(), new Filesystem(), new class implements StorageInterface {
        }, new class implements CacheInterface {
        }) extends SelfCheck {
            public bool $preloadBuilt = true;

            public function settingsProblem(): ?string
            {
                return null;
            }

            public function context(string $context, bool $useCache = true): array
            {
                $bundle = static fn(string $name, array $ids): array => ['id' => 'rustpack/' . $name, 'file' => $name . '.min.js', 'modules' => $ids, 'paths' => []];
                return ['ok' => $context === CONTEXT, 'version' => '7', 'core' => $bundle('core.aaaa', ['jquery', 'underscore']),
                    'handles' => ['page_one' => $bundle('page_one.bbbb', ['one/a'])],
                    'features' => ['preload' => $this->preloadBuilt], 'index' => false, 'transforms' => []];
            }
        };
        $selfCheck->preloadBuilt = $preloadBuilt;
        $assets = new Collection();
        $assets->order = ['css/styles.css', 'requirejs/require.js', 'mage/requirejs/mixins.js', 'requirejs-config.js'];
        if ($hashes) {
            $assets->order[] = 'Magento_Csp::js/sri.js';
        }
        $pageConfig = new PageConfig($assets);
        $logger = new class implements \Psr\Log\LoggerInterface {
            /** @var string[] */
            public array $errors = [];

            public function error(string $message): void
            {
                $this->errors[] = $message;
            }
        };
        $layout = new class {
            public function getBlock(string $name): ?object
            {
                return $name === 'requirejs-config' ? new \Magento\RequireJs\Block\Html\Head\Config() : null;
            }

            public function getUpdate(): object
            {
                return new class {
                    public function getHandles(): array
                    {
                        return ['default', 'page_one'];
                    }
                };
            }
        };
        $observer = new InjectBundles(
            $selfCheck,
            $pageConfig,
            new Repository(),
            new SecureHtmlRenderer(),
            $logger,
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
            new SubresourceIntegrityRepositoryPool($hashes),
            // the storefront's collaborators: never used on an admin page
            new \Storeframe\Rustpack\Model\PageState(),
            new \Storeframe\Rustpack\Model\StepBack(new class implements CacheInterface {
            }, $selfCheck, new class implements \Magento\Framework\Lock\LockManagerInterface {
            }),
            new class implements \Magento\Store\Model\StoreManagerInterface {
            },
            new \Storeframe\Rustpack\Model\StorefrontPage($selfCheck, new class implements CacheInterface {
            }, new class implements \Magento\Framework\Lock\LockManagerInterface {
            })
        );
        $transport = new DataObject(['html' => '<script>var require = {};</script>']);
        $observer->execute(new Observer(new DataObject(['block' => new AbstractBlock('require.js', $layout, BASE), 'transport' => $transport])));
        $html = substr((string) $transport->getData('html'), strlen('<script>var require = {};</script>'));
        $data = preg_match('#\}\)\((\{.*\})\);</script>#', $html, $m) ? (array) json_decode($m[1], true) : [];
        return ['html' => $html, 'order' => $assets->order, 'remote' => $pageConfig->remote, 'errors' => $logger->errors, 'data' => $data];
    };
    $on = [SelfCheck::XML_ADMIN_ENABLED => true];
    $core = BASE . 'rustpack/core.aaaa.min.js';
    $page = BASE . 'rustpack/page_one.bbbb.min.js';

    // Switch off: today's output. The links sit in the require.js block, in front of the head's own files, with high priority.
    $r = $render($on);
    $check('off: no error', [], $r['errors']);
    $check('off: two links in the block', 2, substr_count($r['html'], '<link '));
    $check('off: core link, high priority', true, str_contains($r['html'], '<link rel="preload" as="script" fetchpriority="high" href="' . $core . '" data-rustpack="preload"/>'));
    $check('off: page link, high priority', true, str_contains($r['html'], '<link rel="preload" as="script" fetchpriority="high" href="' . $page . '" data-rustpack="preload"/>'));
    $check('off: nothing added to the head assets', [], $r['remote']);
    $check('off: the page is not told to wait', false, array_key_exists('pf', $r['data']));
    $check('off: bundles configured', ['rustpack/core.aaaa', 'rustpack/page_one.bbbb'], array_keys($r['data']['bundles'] ?? []));
    $check('off: fallback.js directly after require.js', ['css/styles.css', 'requirejs/require.js', FALLBACK, 'mage/requirejs/mixins.js', 'requirejs-config.js'], $r['order']);

    $r = $render($on, true, [CONTEXT . '/rustpack/core.aaaa.min.js' => 'sha256-abc']);
    $check('off, integrity: same tag as before this change', true, str_contains($r['html'], '<link rel="preload" as="script" fetchpriority="high" href="' . $core . '" integrity="sha256-abc" crossorigin="anonymous" data-rustpack="preload"/>'));

    // Switch on: no link in front of the head; one link asset per bundle, rendered by Magento after
    // the page's own CSS and scripts, without a priority hint; the page is told to paint first.
    $r = $render($on + [SelfCheck::XML_PAINT_FIRST => true]);
    $check('on: no error', [], $r['errors']);
    $check('on: no link in the block', 0, substr_count($r['html'], '<link'));
    $check('on: no priority hint anywhere', false, str_contains($r['html'] . json_encode($r['remote']), 'fetchpriority'));
    $check('on: link assets, core then page', [
        'rustpack-preload/core.aaaa.min.js' => ['url' => $core, 'type' => 'preload', 'properties' => ['attributes' => ['rel' => 'preload', 'as' => 'script', 'data-rustpack' => 'preload']]],
        'rustpack-preload/page_one.bbbb.min.js' => ['url' => $page, 'type' => 'preload', 'properties' => ['attributes' => ['rel' => 'preload', 'as' => 'script', 'data-rustpack' => 'preload']]],
    ], $r['remote']);
    $check('on: content type is none of the types Magento renders first', false, in_array('preload', ['css', 'ico', 'js', 'eot', 'svg', 'ttf', 'woff', 'woff2'], true));
    $check('on: the page is told to wait for the paint', 1, $r['data']['pf'] ?? null);
    $check('on: same bundles as off', ['rustpack/core.aaaa', 'rustpack/page_one.bbbb'], array_keys($r['data']['bundles'] ?? []));
    $check('on: fallback.js directly after require.js', ['css/styles.css', 'requirejs/require.js', FALLBACK, 'mage/requirejs/mixins.js', 'requirejs-config.js'], $r['order']);

    // Switch on, integrity page: the link asset carries the same integrity as the script node will.
    $r = $render($on + [SelfCheck::XML_PAINT_FIRST => true], true, [CONTEXT . '/rustpack/core.aaaa.min.js' => 'sha256-abc']);
    $check('on, integrity: core link has it', ['rel' => 'preload', 'as' => 'script', 'integrity' => 'sha256-abc', 'crossorigin' => 'anonymous', 'data-rustpack' => 'preload'],
        $r['remote']['rustpack-preload/core.aaaa.min.js']['properties']['attributes'] ?? null);
    $check('on, integrity: a bundle without a stored hash has none', ['rel' => 'preload', 'as' => 'script', 'data-rustpack' => 'preload'],
        $r['remote']['rustpack-preload/page_one.bbbb.min.js']['properties']['attributes'] ?? null);

    // Switch on, build without preload: no links at all, the page still paints first.
    $r = $render($on + [SelfCheck::XML_PAINT_FIRST => true], false);
    $check('on, no preload build: no links', [0, []], [substr_count($r['html'], '<link'), $r['remote']]);
    $check('on, no preload build: still told to wait', 1, $r['data']['pf'] ?? null);

    // Master switch off: nothing at all, whatever the loading-order switch says.
    $r = $render([SelfCheck::XML_PAINT_FIRST => true]);
    $check('enabled 0: nothing appended', ['', []], [$r['html'], $r['remote']]);
    $check('enabled 0: no fallback.js', false, in_array(FALLBACK, $r['order'], true));

    // Prerender (switch rustpack/admin/prerender): the page is told only with its switch and rustpack on; nothing else changes.
    $r = $render($on + [SelfCheck::XML_PRERENDER => true]);
    $check('prerender on: the page is told', 1, $r['data']['pr'] ?? null);
    $check('prerender on: nothing else differs from the page without the switch', [$render($on)['data'], $render($on)['order']],
        [array_diff_key($r['data'], ['pr' => 1]), $r['order']]);
    $check('prerender off: the page is not told', false, array_key_exists('pr', $render($on)['data']));
    $check('prerender on, enabled 0: nothing', '', $render([SelfCheck::XML_PRERENDER => true])['html']);

    echo $checks - $failures . " of $checks checks passed\n";
    exit($failures === 0 ? 0 : 1);
}
