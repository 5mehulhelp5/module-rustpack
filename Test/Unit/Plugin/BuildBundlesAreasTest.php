<?php
declare(strict_types=1);

/**
 * Standalone check of the areas Plugin/BuildBundles.php builds at a static content deploy (no
 * PHPUnit, no Magento needed): the admin always, the storefront only with its build switch, a
 * theme without RequireJS without bundles, and of what Model/SelfCheck.php and
 * Console/Command/Status.php say about the result. The binary is a stand-in that writes what the
 * real one writes; the files are real files in a temporary folder.
 *   php app/code/Storeframe/Rustpack/Test/Unit/Plugin/BuildBundlesAreasTest.php
 * Exit code 0 when every case passes, 1 otherwise.
 */

namespace Magento\Csp\Model\SubresourceIntegrity {
    class HashGenerator
    {
        public function generate(string $content): string
        {
            return 'sha256-' . substr(hash('sha256', $content), 0, 8);
        }
    }
}

namespace Magento\Csp\Model {
    class SubresourceIntegrityFactory
    {
        public function create(array $args): array
        {
            return $args['data'];
        }
    }

    class SubresourceIntegrityRepositoryPool
    {
        /** @var array<string, int> context => saved hashes */
        public array $saved = [];

        public function get(string $context): object
        {
            return new class($this, $context) {
                public function __construct(private readonly SubresourceIntegrityRepositoryPool $pool, private readonly string $context)
                {
                }

                public function saveBunch(array $bunch): bool
                {
                    $this->pool->saved[$this->context] = count($bunch);
                    return true;
                }
            };
        }
    }
}

namespace Magento\Deploy\Console {
    class DeployStaticOptions
    {
        public const AREA = 'area';
        public const EXCLUDE_AREA = 'exclude-area';
        public const THEME = 'theme';
        public const EXCLUDE_THEME = 'exclude-theme';
        public const LANGUAGE = 'language';
        public const LANGUAGES_ARGUMENT = 'languages';
        public const EXCLUDE_LANGUAGE = 'exclude-language';
        public const JOBS_AMOUNT = 'jobs';
        public const NO_JAVASCRIPT = 'no-javascript';
        public const DRY_RUN = 'dry-run';
        public const REFRESH_CONTENT_VERSION_ONLY = 'refresh-content-version-only';
    }
}

namespace Magento\Deploy\Service {
    class DeployStaticContent
    {
    }
}

namespace Magento\Framework\App\Filesystem {
    class DirectoryList
    {
        public const STATIC_VIEW = 'static';
        public const ROOT = 'base';
    }
}

namespace Magento\Framework {
    class Filesystem
    {
        public function __construct(private readonly string $root)
        {
        }

        public function getDirectoryRead(string $code): object
        {
            return $this->dir($code);
        }

        public function getDirectoryWrite(string $code): object
        {
            return $this->dir($code);
        }

        private function dir(string $code): object
        {
            return new class($code === 'static' ? $this->root . '/pub/static' : $this->root) {
                public function __construct(private readonly string $path)
                {
                }

                public function getAbsolutePath(?string $path = null): string
                {
                    return $this->path . '/' . (string) $path;
                }

                public function isExist(string $path): bool
                {
                    return file_exists($this->path . '/' . $path);
                }

                public function writeFile(string $path, string $content): int
                {
                    return (int) file_put_contents($this->path . '/' . $path, $content);
                }

                public function create(string $path): bool
                {
                    return is_dir($this->path . '/' . $path) || mkdir($this->path . '/' . $path, 0777, true);
                }

                public function delete(string $path): bool
                {
                    $full = $this->path . '/' . $path;
                    foreach ((array) glob($full . '/*') as $f) {
                        unlink((string) $f);
                    }
                    return rmdir($full);
                }
            };
        }
    }
}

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
        public function load();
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
        public function getStores();
    }
}

namespace Psr\Log {
    interface LoggerInterface
    {
        public function error(string $message): void;

        public function info(string $message): void;
    }
}

namespace Symfony\Component\Console\Output {
    interface OutputInterface
    {
    }

    class ConsoleOutput
    {
        public function writeln(string $message): void
        {
        }
    }
}

namespace Symfony\Component\Console\Input {
    interface InputInterface
    {
    }
}

namespace Symfony\Component\Console\Command {
    class Command
    {
        public function __construct()
        {
        }
    }
}

namespace Storeframe\Rustpack\Model {
    /** Stand-in for the binary: records each build and writes what the real one writes. */
    class Binary
    {
        public const MANIFEST_FORMAT = 1;
        public const ACCEPTED_VERSION = 'stand-in';

        /** @var list<string> `<area> <theme> <locales>` */
        public array $builds = [];
        /** @var string[] themes whose pages do not load RequireJS */
        public array $noRequireJs = [];
        /** @var string[] themes whose build fails */
        public array $failing = [];
        public int $problemAsked = 0;

        public function __construct(private readonly string $root)
        {
        }

        public function problem(): ?string
        {
            $this->problemAsked++;
            return null;
        }

        public function path(): string
        {
            return 'stand-in';
        }

        public function version(): ?string
        {
            return self::ACCEPTED_VERSION;
        }

        /** @var list<array> per build: any argument after the previous release (a deploy hands none) */
        public array $more = [];

        public function build(string $root, string $area, string $theme, array $locales, int $threads, ?string $previous = null, ...$more): array
        {
            $this->more[] = $more;
            $this->builds[] = $area . ' ' . $theme . ' ' . implode(',', $locales);
            foreach ($locales as $locale) {
                $dir = $this->root . '/pub/static/' . $area . '/' . $theme . '/' . $locale . '/rustpack';
                is_dir($dir) || mkdir($dir, 0777, true);
                if (in_array($theme, $this->noRequireJs, true)) {
                    file_put_contents($dir . '/skip.json', json_encode(['format' => 1, 'deployed_version' => '7', 'reason' => 'no-requirejs']));
                    continue;
                }
                $js = 'define("a",[],function(){});';
                foreach (['core.aaaa.js', 'core.aaaa.min.js'] as $f) {
                    file_put_contents($dir . '/' . $f, $js);
                }
                if (in_array($theme, $this->failing, true)) {
                    continue;
                }
                $rjs = dirname($dir) . '/requirejs/require.min.js';
                file_put_contents($dir . '/manifest.json', json_encode(['format' => 1, 'deployed_version' => '7',
                    'requirejs' => ['file' => 'requirejs/require.min.js', 'sha256' => hash_file('sha256', $rjs)],
                    'core' => ['file' => 'core.aaaa.js', 'min_file' => 'core.aaaa.min.js', 'sha256' => hash('sha256', $js), 'modules' => ['a']],
                    'handles' => [], 'features' => ['preload' => true]]));
            }
            if (in_array($theme, $this->failing, true)) {
                return ['exit' => 4, 'stdout' => '', 'stderr' => 'build check: stand-in failure', 'seconds' => 0.1];
            }
            $out = in_array($theme, $this->noRequireJs, true) ? "$area/$theme: no RequireJS on this theme, nothing built" : "$area/$theme: built";
            return ['exit' => 0, 'stdout' => $out . "\n", 'stderr' => '', 'seconds' => 0.1];
        }
    }

    class ErrorCounter
    {
        public function day(string $day): array
        {
            return ['events' => [], 'ids' => []];
        }
    }
}

namespace {
    use Magento\Csp\Model\SubresourceIntegrity\HashGenerator;
    use Magento\Csp\Model\SubresourceIntegrityFactory;
    use Magento\Csp\Model\SubresourceIntegrityRepositoryPool;
    use Magento\Deploy\Service\DeployStaticContent;
    use Magento\Framework\App\CacheInterface;
    use Magento\Framework\App\Config\ScopeConfigInterface;
    use Magento\Framework\App\State;
    use Magento\Framework\App\View\Deployment\Version\StorageInterface;
    use Magento\Framework\Filesystem;
    use Magento\Framework\Lock\LockManagerInterface;
    use Magento\Store\Model\StoreManagerInterface;
    use Storeframe\Rustpack\Console\Command\Status;
    use Storeframe\Rustpack\Model\Binary;
    use Storeframe\Rustpack\Model\ErrorCounter;
    use Storeframe\Rustpack\Model\InUse;
    use Storeframe\Rustpack\Model\SelfCheck;
    use Storeframe\Rustpack\Model\StepBack;
    use Storeframe\Rustpack\Plugin\BuildBundles;

    foreach (['Model/SelfCheck', 'Model/ResponseCheck', 'Model/StepBack', 'Model/InUse', 'Plugin/BuildBundles', 'Console/Command/Status'] as $f) {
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

    /**
     * A deployed release in a temporary folder: one admin theme, a storefront theme, a storefront
     * theme without RequireJS, and a storefront theme with no RequireJS config file at all.
     *
     * @param array<string, mixed> $config config path => value; 'throw' makes every read fail
     * @return array{root: string, binary: Binary, pool: SubresourceIntegrityRepositoryPool, log: \ArrayObject, plugin: BuildBundles, selfCheck: SelfCheck, cache: \ArrayObject}
     */
    $release = static function (array $config = []): array {
        $root = sys_get_temp_dir() . '/rustpack-areas-test-' . bin2hex(random_bytes(4));
        foreach (['adminhtml/Acme/backend/en_US', 'frontend/Acme/store/en_US', 'frontend/Acme/store/nl_NL', 'frontend/Acme/plain/en_US', 'frontend/Acme/bare/en_US'] as $context) {
            $dir = $root . '/pub/static/' . $context;
            mkdir($dir . '/requirejs', 0777, true);
            mkdir($dir . '/Storeframe_Rustpack/js', 0777, true);
            file_put_contents($dir . '/requirejs/require.min.js', 'var requirejs;');
            file_put_contents($dir . '/Storeframe_Rustpack/js/fallback.min.js', '');
            if (!str_contains($context, '/bare/')) {
                file_put_contents($dir . '/requirejs-config.min.js', '');
            }
        }
        $scope = new class($config) implements ScopeConfigInterface {
            public function __construct(private readonly array $config)
            {
            }

            public function isSetFlag($path, $scopeType = 'default', $scopeCode = null)
            {
                return !empty($this->getValue($path, $scopeType, $scopeCode));
            }

            public function getValue($path, $scopeType = 'default', $scopeCode = null)
            {
                if (!empty($this->config['throw'])) {
                    throw new \RuntimeException('no database');
                }
                return $this->config[$path . '|' . $scopeCode] ?? $this->config[$path] ?? null;
            }
        };
        $cacheData = new \ArrayObject();
        $cache = new class($cacheData) implements CacheInterface {
            public function __construct(private readonly \ArrayObject $data)
            {
            }

            public function load($identifier)
            {
                return $this->data[$identifier] ?? false;
            }

            public function save($data, $identifier, $tags = [], $lifeTime = null)
            {
                $this->data[$identifier] = $data;
                return true;
            }
        };
        $filesystem = new Filesystem($root);
        $selfCheck = new SelfCheck($scope, new State(), $filesystem, new class implements StorageInterface {
            public function load()
            {
                return '7';
            }
        }, $cache);
        $binary = new Binary($root);
        $binary->noRequireJs = ['Acme/plain'];
        $pool = new SubresourceIntegrityRepositoryPool();
        $log = new \ArrayObject();
        $logger = new class($log) implements \Psr\Log\LoggerInterface {
            public function __construct(private readonly \ArrayObject $log)
            {
            }

            public function error(string $message): void
            {
                $this->log[] = 'error: ' . preg_replace('/\d+\.\ds/', 'Ns', $message);
            }

            public function info(string $message): void
            {
                $this->log[] = preg_replace('/\d+\.\ds/', 'Ns', $message);
            }
        };
        // what is in use: every deployed theme and language, unless a case sets an answer for an area
        $inUse = new class extends InUse {
            /** @var array<string, array{themes: array<string, true>|null, locales: array<string, true>}|null> area => answer */
            public array $answers = [];
            /** @var string[] the areas asked for */
            public array $asked = [];

            public function __construct()
            {
            }

            public function of(string $area): ?array
            {
                $this->asked[] = $area;
                return array_key_exists($area, $this->answers) ? $this->answers[$area] : [
                    'themes' => ['Acme/backend' => true, 'Acme/store' => true, 'Acme/plain' => true, 'Acme/bare' => true],
                    'locales' => ['en_US' => true, 'nl_NL' => true],
                ];
            }

            public function why(): string
            {
                return 'stand-in reason';
            }
        };
        $plugin = new BuildBundles($binary, $filesystem, new HashGenerator(), new SubresourceIntegrityFactory(), $pool, $logger, $selfCheck, $inUse);
        return ['root' => $root, 'binary' => $binary, 'pool' => $pool, 'log' => $log, 'plugin' => $plugin, 'selfCheck' => $selfCheck, 'cache' => $cache, 'inUse' => $inUse];
    };
    $remove = static function (string $root) use (&$remove): void {
        foreach ((array) glob($root . '/*') as $f) {
            is_dir((string) $f) ? $remove((string) $f) : unlink((string) $f);
        }
        rmdir($root);
    };
    $deploy = static fn(array $r, array $options = []): mixed => $r['plugin']->afterDeploy(new DeployStaticContent(), 'result', $options);
    $on = [SelfCheck::XML_STOREFRONT_BUILD => 1, 'dev/static/sign' => 1];

    // --- the build switch is off: the admin as before, nothing for the storefront
    $r = $release();
    $check('off: the deploy result is handed back', 'result', $deploy($r));
    $check('off: only the admin theme is built', ['adminhtml Acme/backend en_US'], $r['binary']->builds);
    $check('off: said so', true, in_array('rustpack: storefront bundles not built (rustpack/storefront/build is off)', (array) $r['log'], true));
    $check('off: the admin lines are the ones of before', ['rustpack: adminhtml/Acme/backend: built', 'rustpack: adminhtml/Acme/backend 1 locale(s) in Ns, 2 SRI hashes saved', 'rustpack: all admin themes done in Ns'],
        array_values(array_filter((array) $r['log'], static fn(string $l): bool => str_contains($l, 'admin'))));
    $check('off: no storefront folder got a rustpack folder', [], glob($r['root'] . '/pub/static/frontend/*/*/*/rustpack'));
    $check('off: the binary is handed nothing after the previous release', [[]], $r['binary']->more);
    $check('off: integrity saved for the admin only', ['adminhtml/Acme/backend/en_US' => 2], $r['pool']->saved);
    $remove($r['root']);

    // --- off, and a deploy of the storefront area only: the binary is not even asked
    $r = $release();
    $deploy($r, ['area' => ['frontend']]);
    $check('off, storefront-only deploy: nothing built, binary not checked', [[], 0], [$r['binary']->builds, $r['binary']->problemAsked]);
    $remove($r['root']);

    // --- the build switch is on: the admin first, then every storefront theme that has a RequireJS config
    $r = $release($on);
    $deploy($r);
    $check('on: admin, then the storefront themes with their locales', ['adminhtml Acme/backend en_US', 'frontend Acme/plain en_US', 'frontend Acme/store en_US,nl_NL'], $r['binary']->builds);
    $check('on: a theme with no RequireJS config file is not handed to the binary', false, in_array('frontend Acme/bare en_US', $r['binary']->builds, true));
    $check('on: integrity saved for the built contexts, none for the theme without RequireJS',
        ['adminhtml/Acme/backend/en_US' => 2, 'frontend/Acme/store/en_US' => 2, 'frontend/Acme/store/nl_NL' => 2], $r['pool']->saved);
    $check('on: the theme without RequireJS is reported, not failed', [
        'rustpack: frontend/Acme/plain: no RequireJS on this theme, nothing built',
        'rustpack: frontend/Acme/plain 1 locale(s) in Ns, 0 SRI hashes saved',
        'rustpack: frontend/Acme/plain 0 of 1 locale(s) verified for storefront pages',
    ], array_values(array_filter((array) $r['log'], static fn(string $l): bool => str_contains($l, 'Acme/plain'))));
    $check('on: its marker stays', true, is_file($r['root'] . '/pub/static/frontend/Acme/plain/en_US/rustpack/skip.json'));
    $check('on: time per theme and per area', [true, true], [in_array('rustpack: frontend/Acme/store 2 locale(s) in Ns, 4 SRI hashes saved', (array) $r['log'], true),
        in_array('rustpack: all storefront themes done in Ns', (array) $r['log'], true)]);
    $check('on: every built storefront locale is verified at deploy, the admin is not stamped', [true, true, true, false], [
        in_array('rustpack: frontend/Acme/store 2 of 2 locale(s) verified for storefront pages', (array) $r['log'], true),
        is_file($r['root'] . '/pub/static/frontend/Acme/store/en_US/rustpack/verified.json'),
        is_file($r['root'] . '/pub/static/frontend/Acme/store/nl_NL/rustpack/verified.json'),
        is_file($r['root'] . '/pub/static/adminhtml/Acme/backend/en_US/rustpack/verified.json')]);
    $check('on: no error line', [], array_values(array_filter((array) $r['log'], static fn(string $l): bool => str_starts_with($l, 'error'))));

    // --- what the self-check says about each context after that deploy
    $sc = $r['selfCheck'];
    $c = $sc->context('frontend/Acme/store/en_US');
    $check('self-check: storefront context ready, with the file names the storefront injection needs', [true, 'requirejs/require.min.js', true],
        [$c['ok'], $c['requirejs'] ?? null, $c['fallback'] ?? null]);
    $check('self-check: theme without RequireJS', ['ok' => false, 'reason' => 'no RequireJS on this theme'], $sc->context('frontend/Acme/plain/en_US'));
    $check('self-check: theme that was never built', 'no manifest for frontend/Acme/bare/en_US', $sc->context('frontend/Acme/bare/en_US')['reason']);
    file_put_contents($r['root'] . '/pub/static/frontend/Acme/plain/en_US/rustpack/skip.json', json_encode(['format' => 1, 'deployed_version' => '6', 'reason' => 'no-requirejs']));
    $check('self-check: a marker of another deploy says nothing', 'no manifest for frontend/Acme/plain/en_US', $sc->context('frontend/Acme/plain/en_US', false)['reason']);
    file_put_contents($r['root'] . '/pub/static/frontend/Acme/plain/en_US/rustpack/skip.json', json_encode(['format' => 1, 'deployed_version' => '7', 'reason' => '<b>text</b>']));
    $check('self-check: only the fixed marker word counts', 'no manifest for frontend/Acme/plain/en_US', $sc->context('frontend/Acme/plain/en_US', false)['reason']);
    file_put_contents($r['root'] . '/pub/static/frontend/Acme/plain/en_US/rustpack/skip.json', json_encode(['format' => 1, 'deployed_version' => '7', 'reason' => 'no-requirejs']));
    unlink($r['root'] . '/pub/static/frontend/Acme/store/nl_NL/Storeframe_Rustpack/js/fallback.min.js');
    $check('self-check: fallback.js not deployed is told apart', [true, false], [($c = $sc->context('frontend/Acme/store/nl_NL', false))['ok'], $c['fallback']]);

    // --- what a storefront request reads: the deploy's stamp, no bundle hashing
    $v = $sc->verifiedContext('frontend/Acme/store/en_US');
    $check('verified context: usable', [true, ['a']], [$v['ok'], $v['core']['modules']]);
    $bundle = $r['root'] . '/pub/static/frontend/Acme/store/en_US/rustpack/core.aaaa.js';
    file_put_contents($bundle, 'changed after the deploy');
    $check('verified context: a bundle is not hashed again in a request', true, $sc->verifiedContext('frontend/Acme/store/en_US')['ok']);
    $check('the full check (deploy, status) still sees the changed bundle', 'core.aaaa.js missing or sha256 differs', $sc->context('frontend/Acme/store/en_US', false)['reason']);
    file_put_contents($bundle, 'define("a",[],function(){});');
    unlink($bundle);
    $check('verified context: a missing bundle is seen', 'core.aaaa.js missing or sha256 differs', $sc->verifiedContext('frontend/Acme/store/en_US')['reason']);
    file_put_contents($bundle, 'define("a",[],function(){});');
    $manifest = $r['root'] . '/pub/static/frontend/Acme/store/en_US/rustpack/manifest.json';
    $kept = (string) file_get_contents($manifest);
    file_put_contents($manifest, str_replace('"modules":["a"]', '"modules":["a","b"]', $kept));
    $check('verified context: a manifest changed after the deploy is refused', ['ok' => false, 'reason' => 'not verified at deploy'], $sc->verifiedContext('frontend/Acme/store/en_US'));
    file_put_contents($manifest, $kept);
    $check('verified context: the admin, never stamped, is refused', 'not verified at deploy', $sc->verifiedContext('adminhtml/Acme/backend/en_US')['reason']);
    $check('verified context: a theme without RequireJS keeps its own reason', 'no RequireJS on this theme', $sc->verifiedContext('frontend/Acme/plain/en_US')['reason']);
    $check('stamp: refused for a context that fails the full check', false, $sc->stamp('frontend/Acme/bare/en_US'));

    // --- rustpack:status, the storefront part
    $stepBack = new StepBack($r['cache'], $sc, new class implements LockManagerInterface {
        public function lock(string $name, int $timeout = -1): bool
        {
            return true;
        }

        public function unlock(string $name): bool
        {
            return true;
        }
    });
    $stepBack->record('frontend/Acme/store/en_US', 'nl', 'page_one', 'marker-stripped');
    $stores = new class implements StoreManagerInterface {
        public function getStores()
        {
            $store = static fn(int $id, string $code): object => new class($id, $code) {
                public function __construct(private readonly int $id, private readonly string $code)
                {
                }

                public function getId(): int
                {
                    return $this->id;
                }

                public function getCode(): string
                {
                    return $this->code;
                }
            };
            return [$store(1, 'nl'), $store(2, 'de')];
        }
    };
    $lines = static function (SelfCheck $selfCheck, Filesystem $fs, StepBack $sb, StoreManagerInterface $stores): array {
        $status = new Status($selfCheck, new Binary(''), $fs, new ErrorCounter(), $sb, $stores);
        $m = (new \ReflectionClass(Status::class))->getMethod('storefrontLines');
        return preg_replace('/first \d{4}-\d\d-\d\d \d\d:\d\d UTC/', 'first T UTC', $m->invoke($status));
    };
    $check('status: storefront part', [
        'storefront build switch (rustpack/storefront/build, acts at a static content deploy): on',
        '  store view nl (rustpack/storefront/enabled): off',
        '  store view de (rustpack/storefront/enabled): off',
        '  frontend/Acme/bare/en_US: not ready: no manifest for frontend/Acme/bare/en_US',
        '  frontend/Acme/plain/en_US: no RequireJS on this theme, no bundles',
        '  frontend/Acme/store/en_US: ready (core 1 modules, 0 handle bundles)',
        '  frontend/Acme/store/nl_NL: ready (core 1 modules, 0 handle bundles); fallback.js not deployed, pages load the normal way',
        'storefront: READY, switched OFF (2 of 4 storefront theme/locale contexts ready, 1 without RequireJS)',
        'storefront step-backs since this deploy: 1',
        '  store view nl, frontend/Acme/store/en_US, page type page_one: marker-stripped (1 times, first T UTC)',
    ], $lines($sc, new Filesystem($r['root']), $stepBack, $stores));
    $remove($r['root']);

    // --- on for one store view with an exclusion list; nothing built yet
    $r = $release(['dev/static/sign' => 1, 'dev/js/merge_files|1' => 1, SelfCheck::XML_STOREFRONT_ENABLED . '|2' => 1, SelfCheck::XML_STOREFRONT_EXCLUDE . '|2' => 'page_two']);
    $out = $lines($r['selfCheck'], new Filesystem($r['root']), new StepBack($r['cache'], $r['selfCheck'], new class implements LockManagerInterface {
    }), $stores);
    $check('status: per store view, and not built', [
        'storefront build switch (rustpack/storefront/build, acts at a static content deploy): off',
        '  store view nl (rustpack/storefront/enabled): off; no bundles on this store view: dev/js/merge_files is on',
        '  store view de (rustpack/storefront/enabled): on; page types without bundles: page_two',
        'storefront: NOT BUILT (0 of 4 storefront theme/locale contexts ready, 0 without RequireJS)',
        'storefront step-backs since this deploy: 0',
    ], array_values(array_filter($out, static fn(string $l): bool => !str_contains($l, 'not ready'))));
    $remove($r['root']);

    // --- on, the storefront area excluded from this deploy
    $r = $release($on);
    $deploy($r, ['exclude-area' => ['frontend']]);
    $check('on, storefront excluded: admin only', ['adminhtml Acme/backend en_US'], $r['binary']->builds);
    $remove($r['root']);

    // --- on, a deploy of one storefront theme and one language
    $r = $release($on);
    $deploy($r, ['area' => ['frontend'], 'theme' => ['Acme/store'], 'languages' => ['nl_NL']]);
    $check('on, one theme and language', ['frontend Acme/store nl_NL'], $r['binary']->builds);
    $remove($r['root']);

    // --- on, one storefront theme fails its build: its output is removed, the rest is built, the deploy goes on
    $r = $release($on);
    $r['binary']->failing = ['Acme/store'];
    $check('failing theme: the deploy result is handed back', 'result', $deploy($r));
    $check('failing theme: every theme was tried', 3, count($r['binary']->builds));
    $check('failing theme: its output is gone', [], glob($r['root'] . '/pub/static/frontend/Acme/store/*/rustpack'));
    $check('failing theme: the admin is built', true, is_file($r['root'] . '/pub/static/adminhtml/Acme/backend/en_US/rustpack/manifest.json'));
    $check('failing theme: one error line', ['error: rustpack: frontend/Acme/store build failed (exit 4, Ns), no bundles: build check: stand-in failure'],
        array_values(array_filter((array) $r['log'], static fn(string $l): bool => str_starts_with($l, 'error'))));
    $remove($r['root']);

    // --- the configuration cannot be read at deploy: the storefront is not built, the admin is (features off, as before)
    $r = $release(['throw' => true]);
    $deploy($r);
    $check('unreadable config: admin only', ['adminhtml Acme/backend en_US'], $r['binary']->builds);
    $check('unreadable config: said so', true, in_array('error: rustpack: storefront build switch unreadable, storefront not built: no database', (array) $r['log'], true));
    $remove($r['root']);

    // --- deploys that build nothing at all, as before
    foreach (['no-javascript' => true, 'dry-run' => true, 'refresh-content-version-only' => true] as $option => $value) {
        $r = $release($on);
        $deploy($r, [$option => $value]);
        $check("$option: nothing built", [], $r['binary']->builds);
        $remove($r['root']);
    }

    // --- only what is in use is built: one storefront theme in one language, the admin theme
    $r = $release($on + [SelfCheck::XML_ADMIN_ENABLED => 1]);
    $r['inUse']->answers = [
        'adminhtml' => ['themes' => null, 'locales' => ['en_US' => true]],
        'frontend' => ['themes' => ['Acme/store' => true], 'locales' => ['nl_NL' => true, 'fr_FR' => true]],
    ];
    // a folder left by an earlier deploy into the same pub/static
    $stale = $r['root'] . '/pub/static/frontend/Acme/plain/en_US/rustpack';
    mkdir($stale);
    file_put_contents($stale . '/core.old.js', 'old');
    $check('in use: the deploy result is handed back', 'result', $deploy($r));
    $check('in use: only the theme and language in use are handed to the binary', ['adminhtml Acme/backend en_US', 'frontend Acme/store nl_NL'], $r['binary']->builds);
    $check('in use: asked once per area', ['adminhtml', 'frontend'], $r['inUse']->asked);
    $check('in use: said plainly, with the way back', [
        'rustpack: frontend: not in use, not built (2 of 2 marked): Acme/plain/en_US, Acme/store/en_US. Read from the database this deploy is connected to; set rustpack/build/unused to 1 to build everything.',
    ], array_values(array_filter((array) $r['log'], static fn(string $l): bool => str_contains($l, 'not in use'))));
    $check('in use: nothing is said about the admin, where everything deployed is in use', [],
        array_values(array_filter((array) $r['log'], static fn(string $l): bool => str_contains($l, 'adminhtml:'))));
    $check('in use: a theme with no RequireJS config file is left alone, as before', false, is_dir($r['root'] . '/pub/static/frontend/Acme/bare/en_US/rustpack'));
    $check('in use: the marker replaces what an earlier deploy left', [['skip.json'], ['format' => 1, 'deployed_version' => '7', 'reason' => 'not-in-use']],
        [array_map('basename', (array) glob($stale . '/*')), json_decode((string) file_get_contents($stale . '/skip.json'), true)]);
    $check('in use: integrity saved for the built contexts only', ['adminhtml/Acme/backend/en_US' => 2, 'frontend/Acme/store/nl_NL' => 2], $r['pool']->saved);
    $check('in use: only the built storefront context is stamped', [false, true], [
        is_file($r['root'] . '/pub/static/frontend/Acme/store/en_US/rustpack/verified.json'),
        is_file($r['root'] . '/pub/static/frontend/Acme/store/nl_NL/rustpack/verified.json')]);
    $check('in use: no error line', [], array_values(array_filter((array) $r['log'], static fn(string $l): bool => str_starts_with($l, 'error'))));
    $sc = $r['selfCheck'];
    $check('in use: the self-check of a skipped context fails with a fixed reason', ['ok' => false, 'reason' => 'not in use, not built'], $sc->context('frontend/Acme/store/en_US', false));
    $check('in use: so does the check a storefront request makes', ['ok' => false, 'reason' => 'not in use, not built'], $sc->verifiedContext('frontend/Acme/store/en_US'));
    $check('in use: the built context is ready', true, $sc->verifiedContext('frontend/Acme/store/nl_NL')['ok']);
    file_put_contents($stale . '/skip.json', json_encode(['format' => 1, 'deployed_version' => '6', 'reason' => 'not-in-use']));
    $check('in use: a marker of another deploy says nothing', 'no manifest for frontend/Acme/plain/en_US', $sc->context('frontend/Acme/plain/en_US', false)['reason']);
    file_put_contents($stale . '/skip.json', json_encode(['format' => 1, 'deployed_version' => '7', 'reason' => 'not-in-use']));
    $noLock = new class implements LockManagerInterface {
    };
    $check('in use: rustpack:status, storefront part', [
        '  frontend/Acme/bare/en_US: not ready: no manifest for frontend/Acme/bare/en_US',
        '  frontend/Acme/plain/en_US: not in use, not built',
        '  frontend/Acme/store/en_US: not in use, not built',
        '  frontend/Acme/store/nl_NL: ready (core 1 modules, 0 handle bundles)',
        'storefront: READY, switched OFF (1 of 4 storefront theme/locale contexts ready, 0 without RequireJS, 2 not in use)',
    ], array_values(array_filter($lines($sc, new Filesystem($r['root']), new StepBack($r['cache'], $sc, $noLock), $stores),
        static fn(string $l): bool => str_contains($l, 'frontend/') || str_starts_with($l, 'storefront:'))));
    $remove($r['root']);

    // --- an admin language that is not in use: marked, and rustpack:status says so in its admin part
    $r = $release($on + [SelfCheck::XML_ADMIN_ENABLED => 1]);
    $extra = $r['root'] . '/pub/static/adminhtml/Acme/backend/nl_NL';
    mkdir($extra . '/requirejs', 0777, true);
    file_put_contents($extra . '/requirejs/require.min.js', 'var requirejs;');
    file_put_contents($extra . '/requirejs-config.min.js', '');
    $r['inUse']->answers = ['adminhtml' => ['themes' => null, 'locales' => ['en_US' => true]]];
    $deploy($r, ['area' => ['adminhtml']]);
    $check('admin language not in use: not built', ['adminhtml Acme/backend en_US'], $r['binary']->builds);
    $said = new \ArrayObject();
    $output = new class($said) implements \Symfony\Component\Console\Output\OutputInterface {
        public function __construct(private readonly \ArrayObject $said)
        {
        }

        public function writeln(string $message): void
        {
            $this->said[] = $message;
        }
    };
    $status = new Status($r['selfCheck'], new Binary(''), new Filesystem($r['root']), new ErrorCounter(), new StepBack($r['cache'], $r['selfCheck'], $noLock), $stores);
    (new \ReflectionClass(Status::class))->getMethod('execute')->invoke($status, new class implements \Symfony\Component\Console\Input\InputInterface {
    }, $output);
    $check('admin language not in use: rustpack:status, admin part', [
        '  adminhtml/Acme/backend/en_US: ready (core 1 modules, 0 handle bundles)',
        '  adminhtml/Acme/backend/nl_NL: not in use, not built',
        'result: READY, switched ON (1 of 2 admin theme/locale contexts ready, 1 not in use)',
    ], array_values(array_filter((array) $said, static fn(string $l): bool => str_contains($l, 'adminhtml/') || str_starts_with($l, 'result:'))));
    $remove($r['root']);

    // --- a theme or a language named on the deploy command is built, in use or not
    $narrow = ['frontend' => ['themes' => ['Acme/store' => true], 'locales' => ['nl_NL' => true]]];
    $r = $release($on);
    $r['inUse']->answers = $narrow;
    $deploy($r, ['area' => ['frontend'], 'theme' => ['Acme/plain']]);
    $check('named theme, not in use, deployed in no language in use: built all the same', ['frontend Acme/plain en_US'], $r['binary']->builds);
    $remove($r['root']);
    $r = $release($on);
    $r['inUse']->answers = $narrow;
    $deploy($r, ['area' => ['frontend'], 'theme' => ['Acme/plain'], 'languages' => ['en_US']]);
    $check('named theme and language, neither in use: built', ['frontend Acme/plain en_US'], $r['binary']->builds);
    $check('named theme and language: nothing is marked as not in use', [], array_values(array_filter((array) $r['log'], static fn(string $l): bool => str_contains($l, 'not in use'))));
    $remove($r['root']);
    $r = $release($on);
    $r['inUse']->answers = $narrow;
    $deploy($r, ['area' => ['frontend'], 'languages' => ['en_US', 'nl_NL']]);
    $check('named languages: built for the theme in use only', ['frontend Acme/store en_US,nl_NL'], $r['binary']->builds);
    $remove($r['root']);
    $r = $release($on);
    $r['inUse']->answers = $narrow;
    $deploy($r, ['area' => ['frontend'], 'theme' => ['all'], 'languages' => ['all']]);
    $check('"all" names nothing: only what is in use', ['frontend Acme/store nl_NL'], $r['binary']->builds);
    $remove($r['root']);

    // --- what is in use is not known: everything deployed is built, as before, and the reason is said
    $r = $release($on);
    $r['inUse']->answers = ['adminhtml' => null, 'frontend' => null];
    $deploy($r);
    $check('not known: everything is built', ['adminhtml Acme/backend en_US', 'frontend Acme/plain en_US', 'frontend Acme/store en_US,nl_NL'], $r['binary']->builds);
    $check('not known: said with the reason', [
        'rustpack: adminhtml: every deployed theme and language is built (stand-in reason)',
        'rustpack: frontend: every deployed theme and language is built (stand-in reason)',
    ], array_values(array_filter((array) $r['log'], static fn(string $l): bool => str_contains($l, 'every deployed'))));
    $check('not known: no marker anywhere', 1, count((array) glob($r['root'] . '/pub/static/*/*/*/*/rustpack/skip.json')));
    $remove($r['root']);

    // --- the answer names nothing that is deployed (a theme or a language): it cannot be right, everything is built
    foreach ([['themes' => ['Other/theme' => true], 'locales' => ['en_US' => true]], ['themes' => ['Acme/store' => true], 'locales' => ['fr_FR' => true]]] as $answer) {
        $r = $release($on);
        $r['inUse']->answers = ['frontend' => $answer];
        $deploy($r, ['area' => ['frontend']]);
        $check('nothing deployed is in use: everything is built', ['frontend Acme/plain en_US', 'frontend Acme/store en_US,nl_NL'], $r['binary']->builds);
        $check('nothing deployed is in use: said', true, in_array('rustpack: frontend: every deployed theme and language is built (none of them is among those in use)', (array) $r['log'], true));
        $remove($r['root']);
    }

    // --- started by its own command, after a static content deploy that did not start it: builds what is missing
    $r = $release($on);
    $r['plugin']->build([], true);
    $check('own command, nothing built yet: everything in use is built', ['adminhtml Acme/backend en_US', 'frontend Acme/plain en_US', 'frontend Acme/store en_US,nl_NL'], $r['binary']->builds);
    $remove($r['root']);

    // --- started by its own command after the deploy already built: nothing is built twice, and it says so
    $r = $release($on);
    $deploy($r);
    $r['binary']->builds = [];
    $r['plugin']->build([], true);
    $check('own command, already built: nothing built', [], $r['binary']->builds);
    $check('own command, already built: said per area', [
        'rustpack: adminhtml: already built for this deploy, nothing to do',
        'rustpack: frontend: already built for this deploy, nothing to do',
    ], array_values(array_filter((array) $r['log'], static fn(string $l): bool => str_contains($l, 'already built'))));
    $remove($r['root']);

    // --- a "not in use" marker of this deploy counts as an answer; one language whose bundles are gone is built alone
    $r = $release($on);
    $r['inUse']->answers = ['frontend' => ['themes' => ['Acme/store' => true], 'locales' => ['en_US' => true, 'nl_NL' => true]]];
    $deploy($r);
    $remove($r['root'] . '/pub/static/frontend/Acme/store/nl_NL/rustpack');
    $r['binary']->builds = [];
    $r['plugin']->build([], true);
    $check('own command: only the missing language is built', ['frontend Acme/store nl_NL'], $r['binary']->builds);
    $remove($r['root']);

    // --- bundles of an older deploy are no answer: built again
    $r = $release($on);
    $deploy($r, ['area' => ['adminhtml']]);
    $m = $r['root'] . '/pub/static/adminhtml/Acme/backend/en_US/rustpack/manifest.json';
    file_put_contents($m, str_replace('"deployed_version":"7"', '"deployed_version":"6"', (string) file_get_contents($m)));
    $r['binary']->builds = [];
    $r['plugin']->build(['area' => ['adminhtml']], true);
    $check('own command: bundles of another deploy are built again', ['adminhtml Acme/backend en_US'], $r['binary']->builds);
    $remove($r['root']);

    // --- the deploy named its themes: the themes it left out are not in use, so the command marks them and builds nothing;
    // --- a theme the deploy built because it was named keeps its bundles although it is not in use
    $r = $release($on);
    $r['inUse']->answers = ['frontend' => ['themes' => ['Acme/store' => true], 'locales' => ['en_US' => true, 'nl_NL' => true]]];
    $deploy($r, ['theme' => ['Acme/store', 'Acme/backend']]);
    $r['binary']->builds = [];
    $r['plugin']->build([], true);
    $check('own command after a deploy with named themes: nothing built', [], $r['binary']->builds);
    $check('own command after a deploy with named themes: the left-out theme is marked', true, is_file($r['root'] . '/pub/static/frontend/Acme/plain/en_US/rustpack/skip.json'));
    $check('own command after a deploy with named themes: never "none of them is in use"', [], array_values(array_filter((array) $r['log'], static fn(string $l): bool => str_contains($l, 'none of them'))));
    $remove($r['root']);

    $r = $release($on);
    $r['inUse']->answers = ['frontend' => ['themes' => ['Acme/store' => true], 'locales' => ['en_US' => true, 'nl_NL' => true]]];
    $deploy($r, ['theme' => ['Acme/plain', 'Acme/backend']]);
    $r['binary']->builds = [];
    $r['plugin']->build([], true);
    $check('own command: a named theme the deploy built keeps its answer', true, is_file($r['root'] . '/pub/static/frontend/Acme/plain/en_US/rustpack/skip.json')
        && str_contains((string) file_get_contents($r['root'] . '/pub/static/frontend/Acme/plain/en_US/rustpack/skip.json'), 'no-requirejs'));
    $check('own command: the theme in use that the deploy left out is built', ['frontend Acme/store en_US,nl_NL'], $r['binary']->builds);
    $remove($r['root']);

    // --- an area with no deployed static content: nothing is said to be built
    $r = $release($on);
    $remove($r['root'] . '/pub/static/frontend');
    $r['plugin']->build([], true);
    $check('own command, no storefront static content: not called already built', [], array_values(array_filter((array) $r['log'], static fn(string $l): bool => str_contains($l, 'frontend: already built'))));
    $remove($r['root']);

    echo $checks - $failures . " of $checks checks passed\n";
    exit($failures === 0 ? 0 : 1);
}
