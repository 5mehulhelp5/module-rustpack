<?php
declare(strict_types=1);

/**
 * Standalone check of the admin report endpoint (Controller/Adminhtml/Report/Index.php) with
 * Model/ErrorCounter.php, and of the feature lines of `rustpack:status` (no PHPUnit, no Magento):
 *   php app/code/Storeframe/Rustpack/Test/Unit/Controller/ReportIndexTest.php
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

namespace Magento\Framework\App\Filesystem {
    class DirectoryList
    {
        public const STATIC_VIEW = 'static';
    }
}

namespace Magento\Framework\App\View\Deployment\Version {
    interface StorageInterface
    {
    }
}

namespace Magento\Framework\App\Action {
    interface HttpPostActionInterface
    {
    }
}

namespace Magento\Framework {
    class Filesystem
    {
        /** @param string[] $files */
        public function __construct(public array $files = [])
        {
        }

        public function getDirectoryRead(string $code): object
        {
            return new class($this->files) {
                public function __construct(private readonly array $files)
                {
                }

                public function isFile(string $path): bool
                {
                    return in_array($path, $this->files, true);
                }
            };
        }
    }
}

namespace Magento\Framework\Lock {
    interface LockManagerInterface
    {
    }
}

namespace Magento\Framework\Controller\Result {
    class Json
    {
        public array $data = [];
        public int $code = 200;

        public function setData(array $data): static
        {
            $this->data = $data;
            return $this;
        }

        public function setHttpResponseCode(int $code): static
        {
            $this->code = $code;
            return $this;
        }
    }

    class JsonFactory
    {
        public function create(): Json
        {
            return new Json();
        }
    }
}

namespace Magento\Backend\App\Action {
    class Context
    {
        public function __construct(public readonly object $request)
        {
        }
    }
}

namespace Magento\Backend\App {
    class Action
    {
        public function __construct(private readonly Action\Context $context)
        {
        }

        public function getRequest(): object
        {
            return $this->context->request;
        }
    }
}

namespace Symfony\Component\Console\Command {
    class Command
    {
    }
}


namespace {
    use Magento\Backend\App\Action\Context;
    use Magento\Framework\App\CacheInterface;
    use Magento\Framework\App\Config\ScopeConfigInterface;
    use Magento\Framework\App\State;
    use Magento\Framework\App\View\Deployment\Version\StorageInterface;
    use Magento\Framework\Controller\Result\JsonFactory;
    use Magento\Framework\Filesystem;
    use Magento\Framework\Lock\LockManagerInterface;
    use Storeframe\Rustpack\Console\Command\Status;
    use Storeframe\Rustpack\Controller\Adminhtml\Report\Index;
    use Storeframe\Rustpack\Model\ErrorCounter;
    use Storeframe\Rustpack\Model\SelfCheck;

    $module = dirname(__DIR__, 3);
    require_once $module . '/Model/SelfCheck.php';
    require_once $module . '/Model/ErrorCounter.php';
    require_once $module . '/Controller/Adminhtml/Report/Index.php';
    require_once $module . '/Console/Command/Status.php';

    $failures = 0;
    $checks = 0;
    $check = static function (string $name, mixed $expected, mixed $actual) use (&$failures, &$checks): void {
        $checks++;
        if ($expected !== $actual) {
            $failures++;
            fwrite(STDERR, sprintf("FAIL %s\n  expected %s\n  actual   %s\n", $name, var_export($expected, true), var_export($actual, true)));
        }
    };

    class FakeCache implements CacheInterface
    {
        /** @var array<string, string> */
        public array $data = [];

        public function load(string $key): string|false
        {
            return $this->data[$key] ?? false;
        }

        public function save(string $value, string $key, array $tags = [], ?int $lifetime = null): bool
        {
            $this->data[$key] = $value;
            return true;
        }
    }

    class FakeRequest
    {
        public function __construct(private readonly array $post)
        {
        }

        public function getPost(string $name): mixed
        {
            return $this->post[$name] ?? null;
        }
    }

    const CTX = 'adminhtml/Acme/backend/en_US';
    $bundle = static fn(string $file, array $modules): array => ['id' => 'rustpack/' . $file, 'file' => $file . '.js', 'modules' => $modules, 'paths' => []];
    $manifest = ['ok' => true, 'context' => CTX, 'version' => '1',
        'core' => $bundle('core.aaaa', ['jquery', 'underscore']),
        'handles' => ['page_one' => $bundle('page_one.bbbb', ['one/a', 'one/b'])],
        'features' => [], 'index' => false, 'transforms' => []];

    /** The parts under test over shared fakes; $flags = config path => value. */
    $make = static function (array $flags) use ($manifest): array {
        $config = new class($flags) implements ScopeConfigInterface {
            public function __construct(public array $flags)
            {
            }

            public function isSetFlag(string $path): bool
            {
                return !empty($this->flags[$path]);
            }
        };
        $cache = new FakeCache();
        $filesystem = new Filesystem([CTX . '/rustpack/manifest.json']);
        $selfCheck = new class($config, new State(), $filesystem, new class implements StorageInterface {
        }, $cache, $manifest) extends SelfCheck {
            public function __construct($config, $state, $filesystem, $storage, $cache, public array $manifest)
            {
                parent::__construct($config, $state, $filesystem, $storage, $cache);
            }

            public function context(string $context, bool $useCache = true): array
            {
                return $context === CTX ? $this->manifest : ['ok' => false, 'reason' => 'no manifest for ' . $context];
            }
        };
        $lock = new class implements LockManagerInterface {
            public function lock(string $name, int $timeout): bool
            {
                return true;
            }

            public function unlock(string $name): bool
            {
                return true;
            }
        };
        $counter = new ErrorCounter($cache, $selfCheck, $filesystem, $lock);
        $post = static function (array $fields) use ($counter, $selfCheck) {
            return (new Index(new Context(new FakeRequest($fields)), new JsonFactory(), $counter, $selfCheck))->execute();
        };
        return compact('cache', 'selfCheck', 'counter', 'post');
    };
    $event = ['ctx' => CTX, 'bundle' => 'rustpack/core.aaaa', 'trigger' => '404', 'ids' => ['jquery']];
    $today = static fn(array $t): array => $t['counter']->day(gmdate('Ymd'));

    // --- a fallback event is counted: fixed keys only, ids only from the reported bundle
    $t = $make([SelfCheck::XML_ADMIN_ENABLED => true]);
    $r = $t['post']($event);
    $check('fallback event counted', [200, ['counted' => true]], [$r->code, $r->data]);
    $check('fallback event: counter', ['events' => ['404 core' => 1], 'ids' => ['jquery' => 1]], $today($t));
    $r = $t['post'](['bundle' => 'rustpack/page_one.bbbb', 'trigger' => 'a', 'ids' => ['one/a', 'jquery', '../../etc/passwd']] + $event);
    $check('second event, a handle bundle: only its own ids are counted', [['counted' => true], ['events' => ['404 core' => 1, 'a page_one' => 1], 'ids' => ['jquery' => 1, 'one/a' => 1]]],
        [$r->data, $today($t)]);
    $check('the counter lives in one cache entry per day', ['storeframe_rustpack_report_' . gmdate('Ymd')], array_keys($t['cache']->data));

    // --- refused: nothing is counted, nothing is written
    foreach ([
        'unknown trigger' => ['trigger' => 'x'] + $event,
        'bundle not in the manifest' => ['bundle' => 'rustpack/other.zzzz'] + $event,
        'context not deployed' => ['ctx' => 'adminhtml/Acme/other/en_US'] + $event,
        'context not a context' => ['ctx' => '../../etc'] + $event,
        'ids not a list' => ['ids' => 'jquery'] + $event,
        'fields not text' => ['ctx' => [CTX], 'bundle' => ['x'], 'trigger' => ['404']] + $event,
        'no fields' => [],
    ] as $name => $fields) {
        $t = $make([SelfCheck::XML_ADMIN_ENABLED => true]);
        $r = $t['post']($fields);
        $check("$name: not counted, nothing written", [200, ['counted' => false], []], [$r->code, $r->data, $t['cache']->data]);
    }

    // --- the master switch off: the endpoint counts nothing
    $t = $make([]);
    $check('enabled 0: not counted, nothing written', [['counted' => false], []], [$t['post']($event)->data, $t['cache']->data]);

    // --- status feature lines: "inactive (rustpack disabled)" only when the master switch is off
    $featureLines = static function (array $t, array $c): array {
        $class = new \ReflectionClass(Status::class);
        $status = $class->newInstanceWithoutConstructor();
        $class->getProperty('selfCheck')->setValue($status, $t['selfCheck']);
        return $class->getMethod('transformLines')->invoke($status, $c, $t['selfCheck']->switches());
    };
    $applied = ['ok' => true, 'transforms' => ['grid_data_once' => ['on' => true, 'applied' => true, 'bundles' => [], 'reason' => null]]];
    $t = $make(['rustpack/admin/grid_data_once' => true]);
    $check('feature line, enabled 0', ['grid_data_once: inactive (rustpack disabled)'], $featureLines($t, $applied));
    $t = $make([SelfCheck::XML_ADMIN_ENABLED => true, 'rustpack/admin/grid_data_once' => true]);
    $check('feature line, enabled 1', ['grid_data_once: active'], $featureLines($t, $applied));
    // enabled, switched on and applied, yet not active (manifest not ok): never blamed on the master switch
    $check('feature line, enabled 1 but manifest not ok', ['grid_data_once: not active: not applied'], $featureLines($t, ['ok' => false] + $applied));

    echo $checks - $failures . " of $checks checks passed\n";
    exit($failures === 0 ? 0 : 1);
}
