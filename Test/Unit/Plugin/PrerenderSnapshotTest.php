<?php
declare(strict_types=1);

namespace Storeframe\Rustpack\Test\Unit\Plugin;

use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\FrontControllerInterface;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\State;
use Magento\Framework\App\View\Deployment\Version\StorageInterface;
use Magento\Framework\Filesystem;
use Magento\Framework\Message\Error;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\Message\MessageInterface;
use Magento\Framework\Message\Notice;
use Magento\Framework\Message\Success;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Storeframe\Rustpack\Model\PrerenderGuard;
use Storeframe\Rustpack\Model\PrerenderMessages;
use Storeframe\Rustpack\Model\SelfCheck;
use Storeframe\Rustpack\Plugin\PrerenderSnapshot;
use Storeframe\Rustpack\Test\Unit\Plugin\Fixture\CountingMessageCollection;

/**
 * Plugin/PrerenderSnapshot.php and Model/PrerenderMessages.php: around a request the browser marks as
 * a prerender the waiting messages are remembered, and after a refusal only what the request added is
 * taken back; any other request touches nothing; no failure escapes. The messages and the collection
 * are core's (messages kept by type, clear() leaves sticky ones, no way to remove one message).
 */
class PrerenderSnapshotTest extends TestCase
{
    private const PRERENDER = ['Sec-Purpose' => 'prefetch;prerender', 'Sec-Fetch-Dest' => 'document'];
    private const ON = [SelfCheck::XML_ADMIN_ENABLED => true, SelfCheck::XML_PRERENDER => true];

    /** @var bool[] the `clear` argument of every getMessages() call of the manager made last */
    private array $calls = [];

    /** @var bool whether the manager made last fails on getMessages() */
    private bool $managerThrows = false;

    /** @var int isSetFlag() calls of every config made by selfCheck() */
    private int $flagsAsked = 0;

    /** @var int getHeader() calls of the request made last by request() */
    private int $headersAsked = 0;

    /**
     * A core message of a type.
     *
     * @param string $text
     * @param string $type
     * @param bool $sticky
     * @return MessageInterface
     */
    private static function message(string $text, string $type = 'error', bool $sticky = false): MessageInterface
    {
        $classes = ['error' => Error::class, 'success' => Success::class, 'notice' => Notice::class];
        $message = new $classes[$type]($text);
        $message->setIsSticky($sticky);
        return $message;
    }

    /**
     * A session's message manager over one collection; records every look in $this->calls.
     *
     * @param CountingMessageCollection $collection
     * @param bool $throws
     * @return ManagerInterface
     */
    private function manager(CountingMessageCollection $collection, bool $throws = false): ManagerInterface
    {
        $this->calls = [];
        $this->managerThrows = $throws;
        $manager = $this->createStub(ManagerInterface::class);
        $manager->method('getMessages')->willReturnCallback(
            function ($clear = false) use ($collection): CountingMessageCollection {
                $this->calls[] = $clear;
                if ($this->managerThrows) {
                    throw new \RuntimeException('session not available');
                }
                return $collection;
            }
        );
        return $manager;
    }

    /**
     * A SelfCheck over the given config flags (path => on); counts every flag read in $this->flagsAsked.
     *
     * @param array<string, bool>|null $flags null: every flag on
     * @return SelfCheck
     */
    private function selfCheck(?array $flags): SelfCheck
    {
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('isSetFlag')->willReturnCallback(
            function ($path) use ($flags): bool {
                $this->flagsAsked++;
                return $flags === null || !empty($flags[$path]);
            }
        );
        return new SelfCheck(
            $config,
            $this->createStub(State::class),
            $this->createStub(Filesystem::class),
            $this->createStub(StorageInterface::class),
            $this->createStub(CacheInterface::class)
        );
    }

    /**
     * An HTTP request with the given headers; counts header reads in $this->headersAsked.
     *
     * @param array<string, string> $headers
     * @param bool $throws
     * @return HttpRequest
     */
    private function request(array $headers, bool $throws = false): HttpRequest
    {
        $this->headersAsked = 0;
        $request = $this->createStub(HttpRequest::class);
        $request->method('getHeader')->willReturnCallback(
            function ($name, $default = false) use ($headers, $throws) {
                $this->headersAsked++;
                if ($throws) {
                    throw new \RuntimeException('request not readable');
                }
                return $headers[$name] ?? $default;
            }
        );
        return $request;
    }

    /**
     * The texts of the messages in a collection, in its order.
     *
     * @param CountingMessageCollection $c
     * @return string[]
     */
    private static function texts(CountingMessageCollection $c): array
    {
        return array_map(static fn(MessageInterface $m): string => $m->getText(), $c->getItems());
    }

    /**
     * One admin request through the plugin, with predispatch observers adding a message before and after the guard.
     *
     * @param array<string, bool> $flags
     * @param RequestInterface $req
     * @param bool $refuse
     * @param bool $throws
     * @return array{before: bool[], calls: bool[], end: string[], headers: int, result: mixed}
     */
    private function dispatch(array $flags, RequestInterface $req, bool $refuse, bool $throws = false): array
    {
        $front = $this->createStub(FrontControllerInterface::class);
        $c = new CountingMessageCollection();
        $c->addMessage(self::message('saved', 'success'));
        $holder = new PrerenderMessages($this->manager($c, $throws));
        $plugin = new PrerenderSnapshot(
            $this->selfCheck($flags),
            new PrerenderGuard(),
            $holder,
            $this->createStub(LoggerInterface::class)
        );
        $plugin->beforeDispatch($front, $req);
        $afterBefore = $this->calls;
        $c->addMessage(self::message('licence')); // a predispatch observer
        if ($refuse) {
            $holder->refuse(); // the guard
        }
        $c->addMessage(self::message('later')); // a predispatch observer after the guard
        $result = $plugin->afterDispatch($front, 'the result');
        return [
            'before' => $afterBefore,
            'calls' => $this->calls,
            'end' => self::texts($c),
            'headers' => $req instanceof HttpRequest ? $this->headersAsked : 0,
            'result' => $result,
        ];
    }

    public function testWhatCounts(): void
    {
        $c = new CountingMessageCollection();
        $holder = new PrerenderMessages($this->manager($c));
        self::assertSame(0, $holder->pending(), 'nothing waits: 0');
        $c->addMessage(self::message('password', 'notice', true));
        self::assertSame(0, $holder->pending(), 'a sticky notice does not count');
        $c->addMessage(self::message('saved', 'success'));
        $c->addMessage(self::message('failed'));
        self::assertSame(2, $holder->pending(), 'one-time messages count, of every type');
        $late = self::message('made sticky after it was added', 'notice');
        $c->addMessage($late);
        $late->setIsSticky();
        self::assertSame(
            2,
            $holder->pending(),
            'sticky is read when counting (core marks its notice after adding it)'
        );
        self::assertSame(
            [0, false],
            [$c->cleared, in_array(true, $this->calls, true)],
            'counting never clears'
        );
    }

    public function testRefusalTakesBackWhatTheRequestAddedAndOnlyThat(): void
    {
        $c = new CountingMessageCollection();
        $sticky = self::message('password', 'notice', true);
        $saved = self::message('saved', 'success');
        $failed = self::message('failed');
        $c->addMessage($sticky)->addMessage($saved)->addMessage($failed);
        $holder = new PrerenderMessages($this->manager($c));
        $holder->snapshot();
        $c->addMessage(self::message('licence'));
        $c->addMessage(self::message('failed')); // the same text as an earlier one, another message
        $holder->snapshot(); // a second look (the guard's) does not move the "before"
        self::assertSame(
            [5, 4],
            [count($c->getItems()), $holder->pending()],
            'before the refusal: five wait, four of them one-time'
        );
        $holder->refuse();
        self::assertSame(
            [$sticky, $saved, $failed],
            $c->getItems(),
            'after the refusal: the three from before, the same objects'
        );
        self::assertSame(2, $holder->pending(), 'after the refusal: two one-time messages wait');
        $c->addMessage(self::message('licence again'));
        $holder->settle();
        self::assertSame(
            ['password', 'saved', 'failed'],
            self::texts($c),
            'added after the refusal: gone at the end of the request'
        );
        $cleared = $c->cleared;
        $holder->settle();
        self::assertSame($cleared, $c->cleared, 'nothing new: the collection is not rewritten');
    }

    public function testNoRefusalTakesNothingBack(): void
    {
        $c = new CountingMessageCollection();
        $holder = new PrerenderMessages($this->manager($c));
        $holder->snapshot();
        $c->addMessage(self::message('licence'));
        $holder->settle();
        self::assertSame([['licence'], 0], [self::texts($c), $c->cleared], 'not refused: what the request added stays');
    }

    public function testStickyMessagesAreNeverDropped(): void
    {
        // a sticky message added during a refused request stays, an earlier sticky one is never dropped
        $c = new CountingMessageCollection();
        $c->addMessage(self::message('password', 'notice', true));
        $holder = new PrerenderMessages($this->manager($c));
        $holder->snapshot();
        $c->addMessage(self::message('new sticky', 'notice', true));
        $holder->refuse();
        self::assertSame(
            [['password', 'new sticky'], 0],
            [self::texts($c), $c->cleared],
            'only a sticky one was added: nothing rewritten'
        );
        $c->addMessage(self::message('licence'));
        $holder->settle();
        self::assertSame(
            ['password', 'new sticky'],
            self::texts($c),
            'a one-time one added too: it goes, both sticky ones stay'
        );
    }

    public function testWithoutAnEarlyLookTheGuardsLookIsTheBefore(): void
    {
        // no early look (the plugin did not run): the guard's own look is the "before"
        $c = new CountingMessageCollection();
        $c->addMessage(self::message('added before the guard'));
        $holder = new PrerenderMessages($this->manager($c));
        self::assertSame(1, $holder->pending(), 'no early look: what waits at the guard counts');
        $holder->refuse();
        $c->addMessage(self::message('added after the guard'));
        $holder->settle();
        self::assertSame(
            ['added before the guard'],
            self::texts($c),
            'no early look: only what came after the guard is taken back'
        );
    }

    public function testFailuresRefuseAndNothingEscapes(): void
    {
        // unknown "before" means the guard must refuse; nothing escapes, nothing is rewritten
        $c = new CountingMessageCollection();
        $c->addMessage(self::message('saved', 'success'));
        $holder = new PrerenderMessages($this->manager($c, true));
        $holder->snapshot();
        $this->managerThrows = false;
        $thrown = null;
        try {
            $holder->pending();
        } catch (\RuntimeException $e) {
            $thrown = get_class($e);
        }
        self::assertSame(
            'RuntimeException',
            $thrown,
            'the first look failed: counting throws, so the guard refuses'
        );
        $c->addMessage(self::message('licence'));
        $holder->refuse();
        $holder->settle();
        self::assertSame(
            [['saved', 'licence'], 0],
            [self::texts($c), $c->cleared],
            'the first look failed: nothing is taken back, nothing escapes'
        );

        $c = new CountingMessageCollection();
        $c->addMessage(self::message('saved', 'success'));
        $holder = new PrerenderMessages($this->manager($c));
        $holder->snapshot();
        $c->addMessage(self::message('licence'));
        $c->clearThrows = true;
        $holder->refuse();
        $holder->settle();
        self::assertSame(
            ['saved', 'licence'],
            self::texts($c),
            'the collection cannot be rewritten: nothing escapes'
        );
    }

    public function testStateDoesNotLivePastTheRequest(): void
    {
        $c = new CountingMessageCollection();
        $holder = new PrerenderMessages($this->manager($c));
        $holder->snapshot();
        $holder->refuse();
        $holder->_resetState();
        $c->addMessage(self::message('next request'));
        $holder->settle();
        self::assertSame(['next request'], self::texts($c), 'after a reset: no refusal is remembered');
        $holder->snapshot();
        $c->addMessage(self::message('added'));
        $holder->refuse();
        self::assertSame(['next request'], self::texts($c), 'after a reset: a new "before" is taken');
    }

    public function testPluginLooksAtTheSessionOnlyForAPrerenderWithTheSwitchOn(): void
    {
        $r = $this->dispatch(self::ON, $this->request(self::PRERENDER), true);
        self::assertSame([false], $r['before'], 'prerender, on: one look before the request, not the clearing call');
        self::assertSame(['saved'], $r['end'], 'prerender, on, refused: only what waited before is left');
        self::assertSame('the result', $r['result'], 'the result is passed on as it is');
        $r = $this->dispatch(self::ON, $this->request(self::PRERENDER), false);
        self::assertSame(
            [[false], ['saved', 'licence', 'later']],
            [$r['calls'], $r['end']],
            'prerender, on, let through: one look, nothing taken back'
        );
        $r = $this->dispatch(self::ON, $this->request([]), false);
        self::assertSame(
            [true, [], ['saved', 'licence', 'later']],
            [$r['headers'] <= 2, $r['calls'], $r['end']],
            'normal request: two header reads at most, the session is never looked at'
        );
        $r = $this->dispatch(
            self::ON,
            $this->request(['Sec-Purpose' => 'prefetch;prerender', 'Sec-Fetch-Dest' => 'empty']),
            false
        );
        self::assertSame([], $r['calls'], 'a request from inside a prepared page: the session is never looked at');
        $r = $this->dispatch([SelfCheck::XML_ADMIN_ENABLED => true], $this->request(self::PRERENDER), false);
        self::assertSame(
            [[], ['saved', 'licence', 'later']],
            [$r['calls'], $r['end']],
            'switch off: the session is never looked at'
        );
        $r = $this->dispatch([SelfCheck::XML_PRERENDER => true], $this->request(self::PRERENDER), false);
        self::assertSame([], $r['calls'], 'rustpack disabled: the session is never looked at');
        $r = $this->dispatch(self::ON, $this->createStub(RequestInterface::class), false);
        self::assertSame([], $r['calls'], 'a request object of another kind: nothing');
        $r = $this->dispatch(self::ON, $this->request(self::PRERENDER, true), false);
        self::assertSame(
            [[], 'the result'],
            [$r['calls'], $r['result']],
            'the request cannot be read: nothing escapes, nothing looked at'
        );
        $r = $this->dispatch(self::ON, $this->request(self::PRERENDER), true, true);
        self::assertSame(
            [['saved', 'licence', 'later'], 'the result'],
            [$r['end'], $r['result']],
            'the session cannot be read: nothing escapes, nothing taken back'
        );
    }

    public function testNormalRequestDoesNotReadTheSwitch(): void
    {
        $front = $this->createStub(FrontControllerInterface::class);
        $plugin = new PrerenderSnapshot(
            $this->selfCheck(null),
            new PrerenderGuard(),
            new PrerenderMessages($this->manager(new CountingMessageCollection())),
            $this->createStub(LoggerInterface::class)
        );
        $this->flagsAsked = 0;
        $plugin->beforeDispatch($front, $this->request([]));
        $plugin->afterDispatch($front, null);
        self::assertSame(0, $this->flagsAsked, 'normal request: the switch is not read');
    }

    public function testAFailureWhileSettlingIsLogged(): void
    {
        $front = $this->createStub(FrontControllerInterface::class);
        $messages = $this->createStub(PrerenderMessages::class);
        $messages->method('settle')->willThrowException(new \RuntimeException('session gone'));
        $logged = [];
        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('error')->willReturnCallback(
            static function ($message, array $context = []) use (&$logged): void {
                $logged[] = (string) $message;
            }
        );
        $plugin = new PrerenderSnapshot($this->selfCheck(self::ON), new PrerenderGuard(), $messages, $logger);
        self::assertSame(
            ['the result', ['rustpack: prerender messages not settled: session gone']],
            [$plugin->afterDispatch($front, 'the result'), $logged],
            'new: a failure while settling: the result goes out as it is, the failure is logged'
        );
    }

    public function testALoggerThatFailsDoesNotEscape(): void
    {
        $front = $this->createStub(FrontControllerInterface::class);
        $messages = $this->createStub(PrerenderMessages::class);
        $messages->method('settle')->willThrowException(new \RuntimeException('session gone'));
        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('error')->willThrowException(new \RuntimeException('log not writable'));
        $plugin = new PrerenderSnapshot($this->selfCheck(self::ON), new PrerenderGuard(), $messages, $logger);
        self::assertSame(
            'the result',
            $plugin->afterDispatch($front, 'the result'),
            'new: settling and logging both fail: the result still goes out as it is'
        );
    }
}
