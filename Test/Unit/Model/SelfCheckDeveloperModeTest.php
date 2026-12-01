<?php
declare(strict_types=1);

namespace Storeframe\Rustpack\Test\Unit\Model;

use Magento\Framework\App\Cache\StateInterface as CacheState;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\State;
use Magento\Framework\App\View\Deployment\Version\StorageInterface;
use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\Directory\ReadFactory;
use Magento\Framework\Filesystem\Directory\WriteFactory;
use Magento\Framework\Filesystem\DriverPool;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Storeframe\Rustpack\Console\Command\Status;
use Storeframe\Rustpack\Model\Binary;
use Storeframe\Rustpack\Model\DevPageCache;
use Storeframe\Rustpack\Model\ErrorCounter;
use Storeframe\Rustpack\Model\SelfCheck;
use Storeframe\Rustpack\Model\StepBack;
use Storeframe\Rustpack\Model\StorefrontPage;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Developer and default mode in Model/SelfCheck.php, Model/StorefrontPage.php and
 * Console/Command/Status.php: the mode refusal is lifted while the other settings stay required;
 * a context is checked once per request against the files its build examined (dev-sources.json),
 * by size and modification time, and against the RequireJS files by content; nothing is cached or
 * stamped. Production mode keeps its stamp and cache and never reads dev-sources.json. The files
 * are real files in a temporary folder: source files outside pub/static, linked into it as
 * Magento's developer mode does.
 */
class SelfCheckDeveloperModeTest extends TestCase
{
    private const CONTEXT = 'frontend/Vendor/theme/en_US';

    /** The bundled source files, by their path below the context folder. */
    private const SOURCES = [
        'jquery/jquery.cookie.js' => 'define("jquery/jquery.cookie",[],function(){});',
        'Vendor_Module/js/view.js' => 'define("Vendor_Module/js/view",[],function(){});',
        'Vendor_Module/template/item.html' => '<div data-bind="text: name"></div>',
        // examined by the build, kept out of the bundles (not a single define)
        'Vendor_Module/js/other.js' => 'var notAModule = 1;',
    ];

    /** @var string[] temporary folders made by this test */
    private array $roots = [];

    protected function tearDown(): void
    {
        foreach ($this->roots as $root) {
            self::remove($root);
        }
        $this->roots = [];
    }

    /**
     * Removes a folder and everything in it; links are removed, never followed.
     *
     * @param string $dir
     * @return void
     */
    private static function remove(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $f) {
            if ($f === '.' || $f === '..') {
                continue;
            }
            $p = $dir . '/' . $f;
            is_dir($p) && !is_link($p) ? self::remove($p) : unlink($p);
        }
        rmdir($dir);
    }

    /**
     * A shop folder with one built context: the source files under lib/web and app/code, linked into
     * pub/static, RequireJS and its configuration, a manifest and dev-sources.json listing every
     * source (unless `$withSources` is false: a production build).
     *
     * @param bool $withSources
     * @return string the shop folder
     */
    private function shop(bool $withSources = true): string
    {
        $root = sys_get_temp_dir() . '/rustpack-devmode-test-' . bin2hex(random_bytes(4));
        $this->roots[] = $root;
        $ctx = $root . '/pub/static/' . self::CONTEXT;
        $past = time() - 100;
        $sources = [];
        foreach (self::SOURCES as $path => $content) {
            $real = $root . '/app/code/Vendor/Module/view/frontend/web/' . basename($path);
            if (str_starts_with($path, 'jquery/')) {
                $real = $root . '/lib/web/' . $path;
            }
            is_dir(dirname($real)) || mkdir(dirname($real), 0777, true);
            file_put_contents($real, $content);
            touch($real, $past);
            is_dir(dirname($ctx . '/' . $path)) || mkdir(dirname($ctx . '/' . $path), 0777, true);
            symlink($real, $ctx . '/' . $path);
            $sources[] = ['path' => $path, 'size' => strlen($content), 'mtime' => $past];
        }
        mkdir($ctx . '/requirejs', 0777, true);
        mkdir($ctx . '/rustpack', 0777, true);
        file_put_contents($ctx . '/requirejs/require.js', 'var requirejs;');
        file_put_contents($ctx . '/requirejs-config.js', 'require.config({});');
        $js = 'define("a",[],function(){});';
        file_put_contents($ctx . '/rustpack/core.aaaa.js', $js);
        file_put_contents($ctx . '/rustpack/core.aaaa.min.js', $js);
        $core = ['file' => 'core.aaaa.js', 'min_file' => 'core.aaaa.min.js', 'sha256' => hash('sha256', $js),
            'modules' => ['jquery/jquery.cookie', 'Vendor_Module/js/view', 'text!Vendor_Module/template/item.html']];
        if ($withSources) {
            file_put_contents(
                $ctx . '/rustpack/' . SelfCheck::DEV_SOURCES_FILE,
                json_encode(['format' => 1, 'files' => $sources])
            );
        }
        file_put_contents($ctx . '/rustpack/manifest.json', json_encode([
            'format' => 1,
            'deployed_version' => '7',
            'requirejs' => ['file' => 'requirejs/require.js', 'sha256' => hash('sha256', 'var requirejs;')],
            'inputs' => [['file' => 'requirejs-config.js', 'sha256' => hash('sha256', 'require.config({});')]],
            'core' => $core,
            'handles' => [],
            'features' => ['preload' => true],
        ]));
        return $root;
    }

    /**
     * A SelfCheck over a shop folder in a mode; every setting rustpack needs holds unless `$flags` says
     * otherwise. `$cache` collects what is cached; the SelfCheck counts its stat() calls per file in
     * its public `$stats`.
     *
     * @param string $root
     * @param string $mode
     * @param array<string, bool> $flags
     * @param array<string, string> $cache
     * @return SelfCheck
     */
    private function selfCheck(string $root, string $mode, array $flags = [], array &$cache = []): SelfCheck
    {
        $flags += ['dev/static/sign' => true];
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('isSetFlag')->willReturnCallback(static fn($path): bool => !empty($flags[$path]));
        $state = $this->createStub(State::class);
        if ($mode === 'throws') {
            $state->method('getMode')->willThrowException(new \RuntimeException('no deployment configuration'));
        } else {
            $state->method('getMode')->willReturn($mode);
        }
        $version = $this->createStub(StorageInterface::class);
        $version->method('load')->willReturn('7');
        $store = $this->createStub(CacheInterface::class);
        $store->method('load')->willReturnCallback(static function ($id) use (&$cache) {
            return $cache[$id] ?? false;
        });
        $store->method('save')->willReturnCallback(static function ($data, $id) use (&$cache): bool {
            $cache[$id] = $data;
            return true;
        });
        $drivers = new DriverPool();
        $filesystem = new Filesystem(new DirectoryList($root), new ReadFactory($drivers), new WriteFactory($drivers));
        return new class($config, $state, $filesystem, $version, $store) extends SelfCheck {
            /** @var array<string, int> file => stat() calls */
            public array $stats = [];

            /**
             * @inheritdoc
             */
            protected function statFile(string $file): array|false
            {
                $this->stats[$file] = ($this->stats[$file] ?? 0) + 1;
                return parent::statFile($file);
            }
        };
    }

    /**
     * The real file behind a source path of the shop.
     *
     * @param string $root
     * @param string $path
     * @return string
     */
    private static function real(string $root, string $path): string
    {
        return (string) realpath($root . '/pub/static/' . self::CONTEXT . '/' . $path);
    }

    public function testModeGates(): void
    {
        $root = $this->shop();
        $modes = [State::MODE_DEVELOPER, State::MODE_DEFAULT, State::MODE_PRODUCTION];
        $seen = [];
        foreach ($modes as $mode) {
            $seen[$mode] = [
                $this->selfCheck($root, $mode)->developerMode(),
                $this->selfCheck($root, $mode)->settingsProblem(),
                $this->selfCheck($root, $mode)->storefrontSettingsProblem(),
                $this->selfCheck($root, $mode, ['dev/js/merge_files' => true])->settingsProblem(),
                $this->selfCheck($root, $mode, ['dev/js/enable_js_bundling' => true])->storefrontSettingsProblem(),
                $this->selfCheck($root, $mode, ['dev/static/sign' => false])->settingsProblem(),
                $this->selfCheck($root, $mode, ['dev/static/sign' => false])->storefrontSettingsProblem(),
            ];
        }
        $refused = ['dev/js/merge_files is on', 'dev/js/enable_js_bundling is on', 'dev/static/sign is off',
            'dev/static/sign is off'];
        self::assertSame(
            [
                State::MODE_DEVELOPER => [true, null, null, ...$refused],
                State::MODE_DEFAULT => [true, null, null, ...$refused],
                State::MODE_PRODUCTION => [false, null, null, ...$refused],
            ],
            $seen,
            'new: every mode is allowed; merging, bundling and signing off are still refused in every mode'
        );
        self::assertFalse(
            $this->selfCheck($root, 'throws')->developerMode(),
            'new: an unreadable mode counts as production'
        );
    }

    public function testDeveloperModeReadyWhileNothingChanged(): void
    {
        $root = $this->shop();
        foreach ([State::MODE_DEVELOPER, State::MODE_DEFAULT] as $mode) {
            $check = $this->selfCheck($root, $mode);
            $request = $check->context(self::CONTEXT);
            $status = $check->context(self::CONTEXT, false);
            self::assertSame(
                [
                    true,
                    true,
                    ['jquery/jquery.cookie', 'Vendor_Module/js/view', 'text!Vendor_Module/template/item.html'],
                ],
                [$request['ok'] ?? null, $status['ok'] ?? null, $request['core']['modules'] ?? null],
                $mode . ': nothing changed since the build, the context is ready (page check and status check)'
            );
            self::assertSame(
                true,
                $check->verifiedContext(self::CONTEXT)['ok'] ?? null,
                $mode . ': the storefront needs no deploy stamp outside production'
            );
            self::assertNull(
                $check->changedSource(self::CONTEXT, (array) $check->devSources(self::CONTEXT)),
                $mode . ': no file changed'
            );
        }
    }

    /**
     * The decoded dev-sources.json of the shop's context.
     *
     * @param string $root
     * @return array<string, mixed>
     */
    private static function devSources(string $root): array
    {
        return json_decode(
            (string) file_get_contents(
                $root . '/pub/static/' . self::CONTEXT . '/rustpack/' . SelfCheck::DEV_SOURCES_FILE
            ),
            true
        );
    }

    public function testAnEditMakesTheContextNotReadyAndNamesTheFile(): void
    {
        $edits = [
            // a newer modification time, same size (a dotted module id)
            'mtime' => ['jquery/jquery.cookie.js', static function (string $real): void {
                touch($real, time() - 50);
            }],
            // another size, the old modification time (a module file)
            'size' => ['Vendor_Module/js/view.js', static function (string $real): void {
                $old = filemtime($real);
                file_put_contents($real, 'define("Vendor_Module/js/view",[],function(){return 1;});');
                touch($real, $old);
            }],
            // a text! template deleted after the build
            'deleted' => ['Vendor_Module/template/item.html', static function (string $real): void {
                unlink($real);
            }],
            // same size, the old modification time, but edited in the second the build wrote its manifest
            'same second as the build' => ['jquery/jquery.cookie.js', static function (string $real, string $m): void {
                file_put_contents($real, strrev((string) file_get_contents($real)));
                touch($real, (int) filemtime($m));
            }],
        ];
        $seen = [];
        foreach ($edits as $name => [$path, $edit]) {
            $root = $this->shop();
            $manifest = $root . '/pub/static/' . self::CONTEXT . '/rustpack/manifest.json';
            if ($name === 'same second as the build') {
                // the manifest's own time, and the source's recorded time, in that second
                $m = self::devSources($root);
                $m['files'][0]['mtime'] = time() - 10;
                file_put_contents(dirname($manifest) . '/' . SelfCheck::DEV_SOURCES_FILE, json_encode($m));
                touch($manifest, time() - 10);
                touch(self::real($root, $path), time() - 10);
            }
            $check = $this->selfCheck($root, State::MODE_DEVELOPER);
            $before = $check->context(self::CONTEXT)['ok'] ?? null;
            $edit(self::real($root, $path), $manifest);
            // the next request
            $check = $this->selfCheck($root, State::MODE_DEVELOPER);
            $seen[$name] = [
                $before,
                $check->context(self::CONTEXT),
                $check->context(self::CONTEXT, false)['reason'] ?? null,
            ];
        }
        $expected = [];
        foreach ($edits as $name => [$path]) {
            $expected[$name] = [
                $name === 'same second as the build' ? false : true,
                ['ok' => false, 'reason' => 'changed since rustpack:build: ' . $path],
                'changed since rustpack:build: ' . $path,
            ];
        }
        self::assertSame(
            $expected,
            $seen,
            'new: outside production an edited, resized or deleted source file, or one modified in the second'
            . ' of the build or later, makes the context not ready at once (no cache), naming the file'
        );
    }

    public function testRequireJsConfigIsComparedByContent(): void
    {
        $root = $this->shop();
        $config = $root . '/pub/static/' . self::CONTEXT . '/requirejs-config.js';
        $check = $this->selfCheck($root, State::MODE_DEVELOPER);
        // Magento's developer mode writes the same configuration again on every page
        file_put_contents($config, 'require.config({});');
        touch($config, time() + 5);
        $same = $check->context(self::CONTEXT)['ok'] ?? null;
        file_put_contents($config, 'require.config({config:{mixins:{"a":{"b":true}}}});');
        $check->forget(); // the next request
        self::assertSame(
            [true, ['ok' => false, 'reason' => 'changed since rustpack:build: requirejs-config.js']],
            [$same, $check->context(self::CONTEXT)],
            'new: requirejs-config.js rewritten with the same content stays ready; a new mixin makes it not ready'
        );
    }

    public function testAProductionBuildIsNotUsedOutsideProduction(): void
    {
        $root = $this->shop(false);
        self::assertSame(
            ['ok' => false, 'reason' => SelfCheck::REASON_NOT_DEV_BUILT],
            $this->selfCheck($root, State::MODE_DEVELOPER)->context(self::CONTEXT),
            'new: a context without dev-sources.json was not built in this mode: run rustpack:build'
        );
    }

    public function testNothingIsCachedOutsideProduction(): void
    {
        $root = $this->shop();
        $cache = [];
        $check = $this->selfCheck($root, State::MODE_DEVELOPER, [], $cache);
        $check->context(self::CONTEXT);
        $check->context(self::CONTEXT, false);
        $check->verifiedContext(self::CONTEXT);
        self::assertSame([], $cache, 'new: no check result is cached outside production');
    }

    public function testAnUnreadableFileListIsNotBuiltForThisMode(): void
    {
        $seen = [];
        foreach (['not json' => '{', 'other format' => '{"format":2,"files":[]}', 'no list' => '{"format":1}',
            'not a list' => '{"format":1,"files":{"a":{}}}'] as $name => $text) {
            $root = $this->shop();
            file_put_contents(
                $root . '/pub/static/' . self::CONTEXT . '/rustpack/' . SelfCheck::DEV_SOURCES_FILE,
                $text
            );
            $seen[$name] = $this->selfCheck($root, State::MODE_DEVELOPER)->context(self::CONTEXT)['reason'] ?? null;
        }
        self::assertSame(
            array_fill_keys(['not json', 'other format', 'no list', 'not a list'], SelfCheck::REASON_NOT_DEV_BUILT),
            $seen,
            'new: an invalid dev-sources.json counts as not built in this mode'
        );
    }

    public function testEachListedPathIsStatedOncePerCheck(): void
    {
        $root = $this->shop();
        $list = self::devSources($root);
        // a path listed twice is looked at once
        $list['files'][] = $list['files'][1];
        file_put_contents(
            $root . '/pub/static/' . self::CONTEXT . '/rustpack/' . SelfCheck::DEV_SOURCES_FILE,
            json_encode($list)
        );
        $check = $this->selfCheck($root, State::MODE_DEVELOPER);
        $ok = $check->context(self::CONTEXT)['ok'] ?? null;
        $base = $root . '/pub/static/' . self::CONTEXT . '/';
        $expected = [$base . 'rustpack/manifest.json' => 1];
        foreach (array_keys(self::SOURCES) as $path) {
            $expected[$base . $path] = 1;
        }
        self::assertSame(
            [true, $expected],
            [$ok, $check->stats],
            'new: the manifest and each listed path are stated once'
        );
    }

    public function testOneCheckPerRequestShared(): void
    {
        $root = $this->shop();
        $check = $this->selfCheck($root, State::MODE_DEVELOPER);
        // the page injection and the grid plugin ask in the same request
        $first = $check->context(self::CONTEXT);
        $second = $check->context(self::CONTEXT);
        $afterTwo = array_sum($check->stats);
        $check->context(self::CONTEXT, false);
        $afterStatus = array_sum($check->stats);
        $check->forget();
        $check->context(self::CONTEXT);
        self::assertSame(
            [true, true, 5, 10, 15],
            [$first['ok'] ?? null, $first === $second, $afterTwo, $afterStatus, array_sum($check->stats)],
            'new: two callers in one request share one check; rustpack:status (no cache) and a new request'
            . ' check again'
        );
    }

    public function testARestoredFileTheBuildKeptOutMakesTheContextNotReady(): void
    {
        $root = $this->shop();
        $other = self::real($root, 'Vendor_Module/js/other.js');
        self::assertSame(
            [true, false],
            [
                $this->selfCheck($root, State::MODE_DEVELOPER)->context(self::CONTEXT)['ok'] ?? null,
                in_array('Vendor_Module/js/other', self::manifestModules($root), true),
            ],
            'the build examined other.js and kept it out of the bundles'
        );
        // restored to a plain define: the next build would bundle it
        file_put_contents($other, 'define("Vendor_Module/js/other",[],function(){});');
        touch($other, time() - 50);
        self::assertSame(
            ['ok' => false, 'reason' => 'changed since rustpack:build: Vendor_Module/js/other.js'],
            $this->selfCheck($root, State::MODE_DEVELOPER)->context(self::CONTEXT),
            'new: a file the build examined but did not bundle is watched too'
        );
    }

    /**
     * The core module ids of the shop's manifest.
     *
     * @param string $root
     * @return string[]
     */
    private static function manifestModules(string $root): array
    {
        $m = json_decode(
            (string) file_get_contents($root . '/pub/static/' . self::CONTEXT . '/rustpack/manifest.json'),
            true
        );
        return $m['core']['modules'];
    }

    public function testProductionIgnoresSourcesAndKeepsItsCacheAndStamp(): void
    {
        $root = $this->shop();
        $cache = [];
        $check = $this->selfCheck($root, State::MODE_PRODUCTION, [], $cache);
        $first = $check->context(self::CONTEXT);
        unlink(self::real($root, 'Vendor_Module/js/view.js'));
        touch(self::real($root, 'jquery/jquery.cookie.js'), time() + 5);
        $fresh = $this->selfCheck($root, State::MODE_PRODUCTION, [], $cache);
        $uncached = $this->selfCheck($root, State::MODE_PRODUCTION)->context(self::CONTEXT, false);
        self::assertSame(
            [true, 1, true, true, true],
            [
                $first['ok'] ?? null,
                count($cache),
                $fresh->context(self::CONTEXT) === $first,
                $uncached['ok'] ?? null,
                !array_key_exists('sources', (array) ($uncached['core'] ?? [])),
            ],
            'unchanged: production caches the check per deploy version and never reads dev-sources.json'
        );
        self::assertSame(
            ['ok' => false, 'reason' => SelfCheck::REASON_NOT_VERIFIED],
            $this->selfCheck($root, State::MODE_PRODUCTION)->verifiedContext(self::CONTEXT),
            'unchanged: a production storefront still needs the deploy stamp'
        );
    }

    public function testStorefrontPageAsksOnEveryRequestOutsideProduction(): void
    {
        $seen = [];
        foreach ([State::MODE_DEVELOPER, State::MODE_PRODUCTION] as $mode) {
            $root = $this->shop();
            $cache = [];
            $inner = $this->selfCheck($root, $mode, [], $cache);
            if ($mode === State::MODE_PRODUCTION) {
                $inner->stamp(self::CONTEXT);
            }
            $counting = new class($inner) extends SelfCheck {
                /** @var int */
                public int $asked = 0;

                /**
                 * @param SelfCheck $inner
                 */
                public function __construct(private readonly SelfCheck $inner)
                {
                }

                /**
                 * @inheritdoc
                 */
                public function developerMode(): bool
                {
                    return $this->inner->developerMode();
                }

                /**
                 * @inheritdoc
                 */
                public function deployedVersion(): string
                {
                    return $this->inner->deployedVersion();
                }

                /**
                 * @inheritdoc
                 */
                public function verifiedContext(string $context): array
                {
                    $this->asked++;
                    return $this->inner->verifiedContext($context);
                }
            };
            $store = $this->createStub(CacheInterface::class);
            $store->method('load')->willReturnCallback(static function ($id) use (&$cache) {
                return $cache[$id] ?? false;
            });
            $store->method('save')->willReturnCallback(static function ($data, $id) use (&$cache): bool {
                $cache[$id] = $data;
                return true;
            });
            $lock = $this->createStub(LockManagerInterface::class);
            $lock->method('lock')->willReturn(true);
            $pages = new StorefrontPage($counting, $store, $lock);
            $results = [];
            for ($i = 0; $i < 3; $i++) {
                $inner->forget(); // each request
                $page = $pages->get(self::CONTEXT, ['default', 'cms_index_index']);
                $results[] = $page['selected']['core']['id'] ?? null;
            }
            unlink(self::real($root, 'Vendor_Module/js/view.js'));
            $inner->forget();
            $results[] = $pages->get(self::CONTEXT, ['default'])['selected']['core']['id'] ?? null;
            $seen[$mode] = [$counting->asked, $results, count($cache)];
        }
        self::assertSame(
            [
                State::MODE_DEVELOPER => [
                    4,
                    ['rustpack/core.aaaa', 'rustpack/core.aaaa', 'rustpack/core.aaaa', null],
                    0,
                ],
                State::MODE_PRODUCTION => [
                    1,
                    ['rustpack/core.aaaa', 'rustpack/core.aaaa', 'rustpack/core.aaaa', 'rustpack/core.aaaa'],
                    3,
                ],
            ],
            $seen,
            'new: outside production every request is checked and nothing cached, a deleted source stops the'
            . ' bundles at once; production unchanged (one check per deploy, then the cache)'
        );
    }

    public function testStatusNamesTheChangedFile(): void
    {
        $root = $this->shop();
        touch(self::real($root, 'Vendor_Module/js/view.js'), time() + 5);
        $check = $this->selfCheck($root, State::MODE_DEVELOPER);
        $drivers = new DriverPool();
        $filesystem = new Filesystem(new DirectoryList($root), new ReadFactory($drivers), new WriteFactory($drivers));
        $counter = $this->createStub(ErrorCounter::class);
        $counter->method('day')->willReturn(['events' => [], 'ids' => []]);
        $stepBack = $this->createStub(StepBack::class);
        $stepBack->method('records')->willReturn([]);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStores')->willReturn([]);
        $seen = [];
        foreach (['page cache off' => false, 'page cache on' => true] as $case => $fpc) {
            $cacheState = $this->createStub(CacheState::class);
            $cacheState->method('isEnabled')->willReturnCallback(
                static fn($type): bool => $fpc && $type === DevPageCache::CACHE_TYPE
            );
            $status = new Status(
                $check,
                $this->createStub(Binary::class),
                $filesystem,
                $counter,
                $stepBack,
                $stores,
                new DevPageCache($check, $cacheState)
            );
            $output = new BufferedOutput();
            (new \ReflectionMethod(Status::class, 'execute'))->invoke(
                $status,
                $this->createStub(InputInterface::class),
                $output
            );
            $seen[$case] = array_values(array_filter(
                explode("\n", $output->fetch()),
                static fn(string $l): bool => str_starts_with($l, 'settings:') || str_starts_with($l, 'warning:')
                    || str_contains($l, self::CONTEXT)
            ));
        }
        $lines = [
            'settings: ok (developer or default mode, JS bundling off, JS merging off, static signing on)',
            '  frontend/Vendor/theme/en_US: not ready: changed since rustpack:build: Vendor_Module/js/view.js',
        ];
        self::assertSame(
            [
                'page cache off' => $lines,
                'page cache on' => [$lines[0], 'warning: developer mode with full_page cache on: cacheable pages'
                    . ' load files the normal way; turn the page cache off while editing JS', $lines[1]],
            ],
            $seen,
            'new: rustpack:status outside production says the mode is fine, names the changed file and warns'
            . ' while the full page cache is on'
        );
    }

    public function testVersionFileWrittenOnlyWhenMissingOutsideProduction(): void
    {
        $seen = [];
        foreach ([State::MODE_DEVELOPER, State::MODE_PRODUCTION] as $mode) {
            foreach (['missing' => null, 'present' => '1700000000'] as $case => $present) {
                $root = sys_get_temp_dir() . '/rustpack-devmode-test-' . bin2hex(random_bytes(4));
                $this->roots[] = $root;
                mkdir($root . '/pub/static', 0777, true);
                $file = $root . '/pub/static/deployed_version.txt';
                if ($present !== null) {
                    file_put_contents($file, $present);
                }
                $config = $this->createStub(ScopeConfigInterface::class);
                $state = $this->createStub(State::class);
                $state->method('getMode')->willReturn($mode);
                $drivers = new DriverPool();
                $filesystem = new Filesystem(
                    new DirectoryList($root),
                    new ReadFactory($drivers),
                    new WriteFactory($drivers)
                );
                $storage = new \Magento\Framework\App\View\Deployment\Version\Storage\File(
                    $filesystem,
                    DirectoryList::STATIC_VIEW,
                    'deployed_version.txt'
                );
                $check = new SelfCheck(
                    $config,
                    $state,
                    $filesystem,
                    $storage,
                    $this->createStub(CacheInterface::class)
                );
                $version = $check->ensureDeployedVersion();
                $seen[$mode . ' ' . $case] = [
                    $present ?? (ctype_digit($version) && abs((int) $version - time()) < 60 ? 'timestamp' : $version),
                    is_file($file) ? ((string) file_get_contents($file) === $version) : 'no file',
                ];
            }
        }
        self::assertSame(
            [
                'developer missing' => ['timestamp', true],
                'developer present' => ['1700000000', true],
                'production missing' => ['', 'no file'],
                'production present' => ['1700000000', true],
            ],
            $seen,
            'new: outside production a missing version file is written once (a timestamp), an existing one'
            . ' is kept; production never writes it'
        );
    }
}
