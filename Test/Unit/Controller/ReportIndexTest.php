<?php
declare(strict_types=1);

namespace Storeframe\Rustpack\Test\Unit\Controller;

use Magento\Backend\App\Action\Context;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\State;
use Magento\Framework\App\View\Deployment\Version\StorageInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\Directory\ReadInterface;
use Magento\Framework\Lock\LockManagerInterface;
use PHPUnit\Framework\TestCase;
use Storeframe\Rustpack\Console\Command\Status;
use Storeframe\Rustpack\Controller\Adminhtml\Report\Index;
use Storeframe\Rustpack\Model\ErrorCounter;
use Storeframe\Rustpack\Model\SelfCheck;

/**
 * The admin report endpoint (Controller/Adminhtml/Report/Index.php) with Model/ErrorCounter.php
 * over a cache held in memory, and the feature lines of `rustpack:status`.
 */
class ReportIndexTest extends TestCase
{
    private const CTX = 'adminhtml/Acme/backend/en_US';

    /** @var array<string, string> the cache, key => value */
    private array $cache = [];

    /** @var array<string, mixed> the manifest check of CTX */
    private array $manifest;

    /** @var array<string, mixed> one fallback event as fallback.js posts it */
    private array $event;

    protected function setUp(): void
    {
        $this->cache = [];
        $bundle = static fn(string $file, array $modules): array => [
            'id' => 'rustpack/' . $file, 'file' => $file . '.js', 'modules' => $modules, 'paths' => [],
        ];
        $this->manifest = ['ok' => true, 'context' => self::CTX, 'version' => '1',
            'core' => $bundle('core.aaaa', ['jquery', 'underscore']),
            'handles' => ['page_one' => $bundle('page_one.bbbb', ['one/a', 'one/b'])],
            'features' => [], 'index' => false, 'transforms' => []];
        $this->event = ['ctx' => self::CTX, 'bundle' => 'rustpack/core.aaaa', 'trigger' => '404', 'ids' => ['jquery']];
    }

    /**
     * A self-check over the switches `$flags` (config path => value) whose only deployed context is CTX.
     *
     * @param array<string, mixed> $flags
     * @return SelfCheck
     */
    private function selfCheck(array $flags): SelfCheck
    {
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('isSetFlag')->willReturnCallback(
            static fn($path, $scopeType = 'default', $scopeCode = null): bool => !empty($flags[$path])
        );
        return new class (
            $config,
            $this->createStub(State::class),
            $this->filesystem(),
            $this->createStub(StorageInterface::class),
            $this->cache(),
            $this->manifest
        ) extends SelfCheck {
            /**
             * @var array
             */
            private array $manifest;

            /**
             * @param ScopeConfigInterface $config
             * @param State $state
             * @param Filesystem $filesystem
             * @param StorageInterface $storage
             * @param CacheInterface $cache
             * @param array $manifest
             */
            public function __construct(
                ScopeConfigInterface $config,
                State $state,
                Filesystem $filesystem,
                StorageInterface $storage,
                CacheInterface $cache,
                array $manifest
            ) {
                parent::__construct($config, $state, $filesystem, $storage, $cache);
                $this->manifest = $manifest;
            }

            /**
             * @inheritdoc
             */
            public function context(string $context, bool $useCache = true): array
            {
                return $context === 'adminhtml/Acme/backend/en_US'
                    ? $this->manifest
                    : ['ok' => false, 'reason' => 'no manifest for ' . $context];
            }
        };
    }

    /**
     * The cache over `$this->cache`.
     *
     * @return CacheInterface
     */
    private function cache(): CacheInterface
    {
        $cache = $this->createStub(CacheInterface::class);
        $cache->method('load')->willReturnCallback(fn($identifier) => $this->cache[$identifier] ?? false);
        $cache->method('save')->willReturnCallback(
            function ($data, $identifier, $tags = [], $lifeTime = null): bool {
                $this->cache[$identifier] = $data;
                return true;
            }
        );
        return $cache;
    }

    /**
     * A filesystem whose static folder holds the manifest of CTX only.
     *
     * @return Filesystem
     */
    private function filesystem(): Filesystem
    {
        $static = $this->createStub(ReadInterface::class);
        $static->method('isFile')->willReturnCallback(
            static fn($path): bool => $path === self::CTX . '/rustpack/manifest.json'
        );
        $filesystem = $this->createStub(Filesystem::class);
        $filesystem->method('getDirectoryRead')->willReturn($static);
        return $filesystem;
    }

    /**
     * The error counter over the same cache and filesystem as `$selfCheck`.
     *
     * @param SelfCheck $selfCheck
     * @return ErrorCounter
     */
    private function counter(SelfCheck $selfCheck): ErrorCounter
    {
        $lock = $this->createStub(LockManagerInterface::class);
        $lock->method('lock')->willReturn(true);
        $lock->method('unlock')->willReturn(true);
        return new ErrorCounter($this->cache(), $selfCheck, $this->filesystem(), $lock);
    }

    /**
     * Posts `$fields` to the endpoint; returns what the JSON result was given: the response code
     * (200 while none is set, as the response has it) and the data.
     *
     * @param SelfCheck $selfCheck
     * @param array<string, mixed> $fields
     * @return \stdClass
     */
    private function post(SelfCheck $selfCheck, array $fields): \stdClass
    {
        $request = $this->createStub(Http::class);
        $request->method('getPost')->willReturnCallback(
            static fn($name = null, $default = null) => $fields[$name] ?? null
        );
        $context = $this->createStub(Context::class);
        $context->method('getRequest')->willReturn($request);
        $sent = (object) ['code' => 200, 'data' => null];
        $json = $this->createStub(Json::class);
        $json->method('setData')->willReturnCallback(
            static function ($data, $cycleCheck = false, $options = []) use ($sent, $json): Json {
                $sent->data = $data;
                return $json;
            }
        );
        $json->method('setHttpResponseCode')->willReturnCallback(
            static function ($httpCode) use ($sent, $json): Json {
                $sent->code = $httpCode;
                return $json;
            }
        );
        $factory = $this->createStub(JsonFactory::class);
        $factory->method('create')->willReturn($json);
        (new Index($context, $factory, $this->counter($selfCheck), $selfCheck))->execute();
        return $sent;
    }

    /**
     * Today's counters.
     *
     * @param SelfCheck $selfCheck
     * @return array
     */
    private function today(SelfCheck $selfCheck): array
    {
        return $this->counter($selfCheck)->day(gmdate('Ymd'));
    }

    /**
     * The feature lines `rustpack:status` prints for the checked manifest `$c`.
     *
     * @param SelfCheck $selfCheck
     * @param array<string, mixed> $c
     * @return string[]
     */
    private static function featureLines(SelfCheck $selfCheck, array $c): array
    {
        $class = new \ReflectionClass(Status::class);
        $status = $class->newInstanceWithoutConstructor();
        $class->getProperty('selfCheck')->setValue($status, $selfCheck);
        return $class->getMethod('transformLines')->invoke($status, $c, $selfCheck->switches());
    }

    public function testAFallbackEventIsCounted(): void
    {
        // fixed keys only, ids only from the reported bundle
        $selfCheck = $this->selfCheck([SelfCheck::XML_ADMIN_ENABLED => true]);
        $r = $this->post($selfCheck, $this->event);
        self::assertSame([200, ['counted' => true]], [$r->code, $r->data], 'fallback event counted');
        self::assertSame(
            ['events' => ['404 core' => 1], 'ids' => ['jquery' => 1]],
            $this->today($selfCheck),
            'fallback event: counter'
        );
        $r = $this->post(
            $selfCheck,
            ['bundle' => 'rustpack/page_one.bbbb', 'trigger' => 'a', 'ids' => ['one/a', 'jquery', '../../etc/passwd']]
            + $this->event
        );
        self::assertSame(
            [
                ['counted' => true],
                ['events' => ['404 core' => 1, 'a page_one' => 1], 'ids' => ['jquery' => 1, 'one/a' => 1]],
            ],
            [$r->data, $this->today($selfCheck)],
            'second event, a handle bundle: only its own ids are counted'
        );
        self::assertSame(
            ['storeframe_rustpack_report_' . gmdate('Ymd')],
            array_keys($this->cache),
            'the counter lives in one cache entry per day'
        );
    }

    public function testRefusedEventsCountAndWriteNothing(): void
    {
        $event = $this->event;
        foreach ([
            'unknown trigger' => ['trigger' => 'x'] + $event,
            'bundle not in the manifest' => ['bundle' => 'rustpack/other.zzzz'] + $event,
            'context not deployed' => ['ctx' => 'adminhtml/Acme/other/en_US'] + $event,
            'context not a context' => ['ctx' => '../../etc'] + $event,
            'ids not a list' => ['ids' => 'jquery'] + $event,
            'fields not text' => ['ctx' => [self::CTX], 'bundle' => ['x'], 'trigger' => ['404']] + $event,
            'no fields' => [],
        ] as $name => $fields) {
            $this->cache = [];
            $r = $this->post($this->selfCheck([SelfCheck::XML_ADMIN_ENABLED => true]), $fields);
            self::assertSame(
                [200, ['counted' => false], []],
                [$r->code, $r->data, $this->cache],
                "$name: not counted, nothing written"
            );
        }
    }

    public function testTheMasterSwitchOffCountsNothing(): void
    {
        $r = $this->post($this->selfCheck([]), $this->event);
        self::assertSame(
            [['counted' => false], []],
            [$r->data, $this->cache],
            'enabled 0: not counted, nothing written'
        );
    }

    public function testStatusFeatureLines(): void
    {
        // "inactive (rustpack disabled)" only when the master switch is off
        $applied = ['ok' => true, 'transforms' => [
            'grid_data_once' => ['on' => true, 'applied' => true, 'bundles' => [], 'reason' => null],
        ]];
        $selfCheck = $this->selfCheck(['rustpack/admin/grid_data_once' => true]);
        self::assertSame(
            ['grid_data_once: inactive (rustpack disabled)'],
            self::featureLines($selfCheck, $applied),
            'feature line, enabled 0'
        );
        $selfCheck = $this->selfCheck([SelfCheck::XML_ADMIN_ENABLED => true, 'rustpack/admin/grid_data_once' => true]);
        self::assertSame(
            ['grid_data_once: active'],
            self::featureLines($selfCheck, $applied),
            'feature line, enabled 1'
        );
        // enabled, switched on and applied, yet not active (manifest not ok): never blamed on the master switch
        self::assertSame(
            ['grid_data_once: not active: not applied'],
            self::featureLines($selfCheck, ['ok' => false] + $applied),
            'feature line, enabled 1 but manifest not ok'
        );
    }

    public function testTheEndpointNeedsAnyAdminResource(): void
    {
        $asked = [];
        $deny = false;
        $authorization = $this->createStub(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturnCallback(
            static function ($resource, $privilege = null) use (&$asked, &$deny): bool {
                $asked[] = $resource;
                return $resource === 'Magento_Backend::admin' && !$deny;
            }
        );
        $context = $this->createStub(Context::class);
        $context->method('getRequest')->willReturn($this->createStub(Http::class));
        $context->method('getAuthorization')->willReturn($authorization);
        $selfCheck = $this->selfCheck([SelfCheck::XML_ADMIN_ENABLED => true]);
        $controller = new Index(
            $context,
            $this->createStub(JsonFactory::class),
            $this->counter($selfCheck),
            $selfCheck
        );
        $isAllowed = new \ReflectionMethod(Index::class, '_isAllowed');
        $isAllowed->setAccessible(true);

        $allowed = $isAllowed->invoke($controller);
        $deny = true;
        $denied = $isAllowed->invoke($controller);
        self::assertSame(
            ['Magento_Backend::admin', true, false, ['Magento_Backend::admin', 'Magento_Backend::admin']],
            [Index::ADMIN_RESOURCE, $allowed, $denied, $asked],
            'new: the endpoint asks the ACL for Magento_Backend::admin, no override'
        );
    }
}
