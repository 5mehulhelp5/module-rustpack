<?php
declare(strict_types=1);

namespace Storeframe\Rustpack\Test\Unit\Observer;

use Magento\Backend\Model\Auth\Session;
use Magento\Framework\App\ActionFlag;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\Response\Http as HttpResponse;
use Magento\Framework\App\State;
use Magento\Framework\App\View\Deployment\Version\StorageInterface;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Framework\Filesystem;
use Magento\Framework\Message\Collection;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\Message\MessageInterface;
use Magento\Framework\Message\Notice;
use Magento\Framework\View\Layout\ProcessorInterface;
use Magento\Framework\View\LayoutInterface;
use Magento\Framework\View\Model\Layout\Merge;
use PHPUnit\Framework\TestCase;
use Storeframe\Rustpack\Model\PrerenderGuard;
use Storeframe\Rustpack\Model\PrerenderMessages;
use Storeframe\Rustpack\Model\SelfCheck;
use Storeframe\Rustpack\Observer\GuardPrerender;
use Storeframe\Rustpack\Test\Unit\Model\Fixture\GetOnlyAction;

/**
 * Observer/GuardPrerender.php: with the switch rustpack/admin/prerender, a top-level request the
 * browser marks as a prerender is refused with an empty 409 unless the rule of Model/PrerenderGuard
 * lets it run; off, nothing is touched. The session's messages are core's own Collection and
 * messages, so a sticky notice survives clear() as it does on a shop.
 */
class GuardPrerenderTest extends TestCase
{
    private const PRERENDER = ['Sec-Purpose' => 'prefetch;prerender', 'Sec-Fetch-Dest' => 'document'];
    private const ON = [SelfCheck::XML_ADMIN_ENABLED => true, SelfCheck::XML_PRERENDER => true];
    private const NO_DISPATCH = [['', 'no-dispatch', true]];
    private const UNTOUCHED = [
        'flags' => [], 'response' => [], 'session' => 0, 'layout' => [], 'messages' => [], 'left' => [], 'end' => [],
    ];

    /**
     * The response calls of a refusal with this reason.
     *
     * @param string $reason
     * @return string[]
     */
    private static function refused(string $reason): array
    {
        return ['clearBody', 'code 409', 'header X-Rustpack-Prerender: ' . $reason . ' (replace)'];
    }

    /**
     * A session message as core makes one; a text that starts with `sticky` makes it sticky.
     *
     * @param string $text
     * @return MessageInterface
     */
    private static function message(string $text): MessageInterface
    {
        $message = new Notice($text);
        $message->setIsSticky(str_starts_with($text, 'sticky'));
        return $message;
    }

    /**
     * The texts of the messages that wait in the collection, in core's order.
     *
     * @param Collection $collection
     * @return string[]
     */
    private static function texts(Collection $collection): array
    {
        return array_map(static fn(MessageInterface $m): string => (string) $m->getText(), $collection->getItems());
    }

    /**
     * What `$layout->getUpdate()` returns: core's Merge, the class that has pageHandleExists(); every
     * handle asked for is recorded.
     *
     * @param bool $page whether the page handle exists
     * @param string[] $asked
     * @return ProcessorInterface
     */
    private function layoutUpdate(bool $page, array &$asked, bool $merge = true): ProcessorInterface
    {
        if (!$merge) {
            // a layout update of another kind: no pageHandleExists() to ask
            return $this->createStub(ProcessorInterface::class);
        }
        $update = $this->createStub(Merge::class);
        $update->method('pageHandleExists')->willReturnCallback(
            static function ($handle) use ($page, &$asked): bool {
                $asked[] = $handle;
                return $page;
            }
        );
        return $update;
    }

    /**
     * One request through the observer.
     *
     * Options: loggedIn, action, page, messages (count of one-time messages that wait), waiting (texts),
     * addedEarlier, addedLater, layoutThrows, merge (false: a layout update that is not Merge), messagesThrow,
     * request.
     *
     * @param array<string, bool> $flags config path => on
     * @param array<string, string> $headers
     * @param array<string, mixed> $o
     * @return array<string, mixed>
     */
    private function guard(array $flags, array $headers, array $o = []): array
    {
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('isSetFlag')->willReturnCallback(static fn($path): bool => !empty($flags[$path]));
        $selfCheck = new SelfCheck(
            $config,
            $this->createStub(State::class),
            $this->createStub(Filesystem::class),
            $this->createStub(StorageInterface::class),
            $this->createStub(CacheInterface::class)
        );

        $flagsSet = [];
        $actionFlag = $this->createStub(ActionFlag::class);
        $actionFlag->method('set')->willReturnCallback(
            static function ($action, $flag, $value) use (&$flagsSet): void {
                $flagsSet[] = [$action, $flag, $value];
            }
        );

        $calls = [];
        $response = $this->createStub(HttpResponse::class);
        $response->method('clearBody')->willReturnCallback(
            static function () use (&$calls, &$response) {
                $calls[] = 'clearBody';
                return $response;
            }
        );
        $response->method('setHttpResponseCode')->willReturnCallback(
            static function ($code) use (&$calls, &$response) {
                $calls[] = 'code ' . $code;
                return $response;
            }
        );
        $response->method('setHeader')->willReturnCallback(
            static function ($name, $value, $replace = false) use (&$calls, &$response) {
                $calls[] = 'header ' . $name . ': ' . $value . ($replace ? ' (replace)' : '');
                return $response;
            }
        );

        $sessionAsked = 0;
        $loggedIn = $o['loggedIn'] ?? true;
        $session = $this->createStub(Session::class);
        $session->method('isLoggedIn')->willReturnCallback(
            static function () use (&$sessionAsked, $loggedIn): bool {
                $sessionAsked++;
                return $loggedIn;
            }
        );

        $collection = new Collection();
        foreach ($o['waiting'] ?? array_fill(0, $o['messages'] ?? 0, 'one-time') as $text) {
            $collection->addMessage(self::message($text));
        }
        $messageCalls = [];
        $throws = $o['messagesThrow'] ?? false;
        $messages = $this->createStub(ManagerInterface::class);
        $messages->method('getMessages')->willReturnCallback(
            static function ($clear = false) use (&$messageCalls, $throws, $collection): Collection {
                $messageCalls[] = $clear;
                if ($throws) {
                    throw new \RuntimeException('session not available');
                }
                return $collection;
            }
        );
        $holder = new PrerenderMessages($messages);
        if (isset($o['addedEarlier'])) {
            // the start of the request, then another predispatch observer that runs before the guard
            $holder->snapshot();
            foreach ($o['addedEarlier'] as $text) {
                $collection->addMessage(self::message($text));
            }
        }

        $asked = [];
        $page = $o['page'] ?? true;
        $layoutThrows = $o['layoutThrows'] ?? false;
        $merge = $o['merge'] ?? true;
        $layout = $this->createStub(LayoutInterface::class);
        $layout->method('getUpdate')->willReturnCallback(
            function () use ($page, $layoutThrows, $merge, &$asked): ProcessorInterface {
                if ($layoutThrows) {
                    throw new \RuntimeException('layout not available');
                }
                return $this->layoutUpdate($page, $asked, $merge);
            }
        );

        if (array_key_exists('request', $o)) {
            $request = $o['request'];
        } else {
            $request = $this->createStub(HttpRequest::class);
            $request->method('getHeader')->willReturnCallback(
                // as Magento's: the value, or the default (false) when the request has no such header
                static fn($name, $default = false) => $headers[$name] ?? $default
            );
            $request->method('getFullActionName')->willReturn('Catalog_Product_Index');
        }

        $observer = new GuardPrerender(
            $selfCheck,
            new PrerenderGuard(),
            $actionFlag,
            $response,
            $session,
            $holder,
            $layout
        );
        $observer->execute(new Observer(['event' => new Event([
            'request' => $request,
            'controller_action' => array_key_exists('action', $o) ? $o['action'] : new GetOnlyAction(),
        ])]));
        $left = self::texts($collection);
        foreach ($o['addedLater'] ?? [] as $text) {
            // another predispatch observer that runs after the guard, then the end of the request
            $collection->addMessage(self::message($text));
        }
        $holder->settle();
        return [
            'flags' => $flagsSet,
            'response' => $calls,
            'session' => $sessionAsked,
            'layout' => $asked,
            'messages' => $messageCalls,
            'left' => $left,
            'end' => self::texts($collection),
        ];
    }

    /**
     * An action with no HTTP method interface.
     *
     * @return object
     */
    private static function plainAction(): object
    {
        return new class implements \Magento\Framework\App\ActionInterface {
            /**
             * @inheritdoc
             */
            public function execute()
            {
                return null;
            }
        };
    }

    /**
     * An action that takes GET and POST (the sign-out shape).
     *
     * @return object
     */
    private static function getAndPostAction(): object
    {
        return new class implements
            \Magento\Framework\App\Action\HttpGetActionInterface,
            \Magento\Framework\App\Action\HttpPostActionInterface
        {
            /**
             * @inheritdoc
             */
            public function execute()
            {
                return null;
            }
        };
    }

    public function testSwitchOffTouchesNothing(): void
    {
        // Switch off: nothing is touched, whatever the request says and whoever sends it.
        self::assertSame(
            self::UNTOUCHED,
            $this->guard([SelfCheck::XML_ADMIN_ENABLED => true], self::PRERENDER, ['loggedIn' => false]),
            'switch off, prerender headers, not signed in: nothing touched'
        );
        self::assertSame(
            self::UNTOUCHED,
            $this->guard([SelfCheck::XML_ADMIN_ENABLED => true], self::PRERENDER, ['action' => self::plainAction()]),
            'switch off, an action that would be refused: nothing touched'
        );
        self::assertSame(
            self::UNTOUCHED,
            $this->guard([SelfCheck::XML_PRERENDER => true], self::PRERENDER, ['loggedIn' => false]),
            'switch on, rustpack disabled: nothing touched'
        );
        self::assertSame(
            self::UNTOUCHED,
            $this->guard([], self::PRERENDER, ['loggedIn' => false]),
            'nothing set at all: nothing touched'
        );
    }

    public function testNotATopLevelPrerenderTouchesNothing(): void
    {
        // Switch on, a request that is not a top-level prerender: nothing is touched.
        self::assertSame(
            self::UNTOUCHED,
            $this->guard(self::ON, [], ['loggedIn' => false, 'action' => self::plainAction()]),
            'on, normal page request: nothing touched'
        );
        self::assertSame(
            self::UNTOUCHED,
            $this->guard(
                self::ON,
                ['Sec-Purpose' => 'prefetch', 'Sec-Fetch-Dest' => 'document'],
                ['action' => self::plainAction()]
            ),
            'on, prefetch only: nothing touched'
        );
        self::assertSame(
            self::UNTOUCHED,
            $this->guard(
                self::ON,
                ['Sec-Purpose' => 'prefetch;prerender', 'Sec-Fetch-Dest' => 'empty'],
                ['action' => self::plainAction()]
            ),
            'on, a request from inside a prepared page (dest empty): nothing touched'
        );
        self::assertSame(
            self::UNTOUCHED,
            $this->guard(self::ON, self::PRERENDER, ['request' => new \stdClass(), 'loggedIn' => false]),
            'on, a request object of another kind: nothing touched'
        );
    }

    public function testNotSignedInIsRefusedFirst(): void
    {
        // Not signed in: refused before the layout or the messages are looked at.
        $r = $this->guard(self::ON, self::PRERENDER, ['loggedIn' => false]);
        self::assertSame(self::NO_DISPATCH, $r['flags'], 'not signed in: the action does not run');
        self::assertSame(self::refused('no-session'), $r['response'], 'not signed in: empty 409 with the reason');
        self::assertSame(
            [[], []],
            [$r['layout'], $r['messages']],
            'not signed in: layout and messages never asked'
        );
    }

    public function testAllowedRequestRuns(): void
    {
        // Allowed: GET-only, a page layout of its own, signed in, no pending message.
        $r = $this->guard(self::ON, self::PRERENDER);
        self::assertSame([], $r['flags'], 'allowed: the action runs');
        self::assertSame([], $r['response'], 'allowed: the response is untouched');
        self::assertSame(
            ['catalog_product_index'],
            $r['layout'],
            'allowed: the page handle asked for is the lower-cased full action name'
        );
        self::assertSame(
            [true, false],
            [$r['messages'] !== [], in_array(true, $r['messages'], true)],
            'allowed: messages are read, never through the clearing call'
        );
        $r = $this->guard(self::ON, ['Sec-Purpose' => 'prefetch;prerender']);
        self::assertSame([[], []], [$r['flags'], $r['response']], 'allowed, dest header absent: the action runs');
    }

    public function testRefusedByTheRule(): void
    {
        $r = $this->guard(self::ON, self::PRERENDER, ['action' => self::plainAction()]);
        self::assertSame(
            [self::NO_DISPATCH, self::refused('not-get')],
            [$r['flags'], $r['response']],
            'no method interface: refused'
        );
        $r = $this->guard(self::ON, self::PRERENDER, ['action' => self::getAndPostAction()]);
        self::assertSame(
            [self::NO_DISPATCH, self::refused('not-get-only')],
            [$r['flags'], $r['response']],
            'GET and POST: refused'
        );
        $r = $this->guard(self::ON, self::PRERENDER, ['action' => null]);
        self::assertSame(
            [self::NO_DISPATCH, self::refused('not-get')],
            [$r['flags'], $r['response']],
            'no action object: refused'
        );
        $r = $this->guard(self::ON, self::PRERENDER, ['page' => false]);
        self::assertSame(
            [self::NO_DISPATCH, self::refused('no-page')],
            [$r['flags'], $r['response']],
            'no page layout: refused'
        );
        $r = $this->guard(self::ON, self::PRERENDER, ['messages' => 1]);
        self::assertSame(
            [self::NO_DISPATCH, self::refused('message')],
            [$r['flags'], $r['response']],
            'a pending message: refused'
        );
        self::assertFalse(
            in_array(true, $r['messages'], true),
            'a pending message: never read through the clearing call'
        );
        self::assertSame(
            [['one-time'], ['one-time']],
            [$r['left'], $r['end']],
            'a pending message: it still waits'
        );
    }

    public function testStickyNoticesDoNotBlock(): void
    {
        // Sticky notices (core keeps them across every page render) do not block; one-time messages do.
        $r = $this->guard(self::ON, self::PRERENDER, ['waiting' => ['sticky notice']]);
        self::assertSame([[], []], [$r['flags'], $r['response']], 'only a sticky notice waits: the action runs');
        self::assertSame(['sticky notice'], $r['end'], 'only a sticky notice waits: it still waits');
        $r = $this->guard(self::ON, self::PRERENDER, ['waiting' => ['sticky a', 'sticky b']]);
        self::assertSame([[], []], [$r['flags'], $r['response']], 'several sticky notices: the action runs');
        $r = $this->guard(self::ON, self::PRERENDER, ['waiting' => ['sticky notice', 'saved']]);
        self::assertSame(
            [self::NO_DISPATCH, self::refused('message')],
            [$r['flags'], $r['response']],
            'a sticky notice and a one-time message: refused'
        );
        self::assertSame(
            ['sticky notice', 'saved'],
            $r['end'],
            'a sticky notice and a one-time message: both still wait'
        );
    }

    public function testARefusalTakesBackWhatThisRequestAdded(): void
    {
        // A refusal leaves no new message behind: what other observers added in this request is taken back.
        $r = $this->guard(self::ON, self::PRERENDER, ['addedEarlier' => ['licence']]);
        self::assertSame(
            [self::NO_DISPATCH, self::refused('message')],
            [$r['flags'], $r['response']],
            'added before the guard: refused (it is a one-time message that waits)'
        );
        self::assertSame([], $r['left'], 'added before the guard: gone right after the refusal');
        $r = $this->guard(self::ON, self::PRERENDER, [
            'waiting' => ['sticky notice', 'saved'], 'addedEarlier' => ['licence'], 'action' => self::plainAction(),
        ]);
        self::assertSame(
            ['sticky notice', 'saved'],
            $r['left'],
            'refused for another reason, one added before the guard: only that one is gone'
        );
        $r = $this->guard(self::ON, self::PRERENDER, [
            'waiting' => ['saved'], 'addedLater' => ['licence'], 'action' => self::plainAction(),
        ]);
        self::assertSame(
            ['saved'],
            $r['end'],
            'refused, one added after the guard: gone at the end of the request, the earlier one waits'
        );
        $r = $this->guard(self::ON, self::PRERENDER, [
            'waiting' => ['saved'], 'addedEarlier' => ['a'], 'addedLater' => ['b', 'sticky late'],
        ]);
        self::assertSame(
            ['sticky late', 'saved'],
            $r['end'],
            'refused, added before and after: both gone; a sticky one added late stays'
            . ' (core cannot remove one message) and blocks nothing'
        );
        $r = $this->guard(self::ON, self::PRERENDER, ['addedLater' => ['licence']]);
        self::assertSame(
            [[], ['licence']],
            [$r['flags'], $r['end']],
            'allowed, one added after the guard: it stays for the prepared page, as on a normal page load'
        );
        $r = $this->guard(self::ON, self::PRERENDER, ['loggedIn' => false, 'addedEarlier' => ['licence']]);
        self::assertSame(
            [self::refused('no-session'), []],
            [$r['response'], $r['end']],
            'not signed in, one added before the guard: gone'
        );
        $r = $this->guard(self::ON, [], ['waiting' => ['saved'], 'addedLater' => ['licence']]);
        self::assertSame(
            [[], ['saved', 'licence']],
            [$r['messages'], $r['end']],
            'a normal request: the messages are never asked for, nothing is taken back'
        );
        $r = $this->guard(
            [SelfCheck::XML_ADMIN_ENABLED => true],
            self::PRERENDER,
            ['waiting' => ['saved'], 'addedLater' => ['licence']]
        );
        self::assertSame(
            [[], ['saved', 'licence']],
            [$r['messages'], $r['end']],
            'switch off: the messages are never asked for, nothing is taken back'
        );
    }

    public function testAnErrorWhileDecidingIsARefusal(): void
    {
        // Any error while deciding is a refusal.
        $r = $this->guard(self::ON, self::PRERENDER, ['layoutThrows' => true]);
        self::assertSame(
            [self::NO_DISPATCH, self::refused('error')],
            [$r['flags'], $r['response']],
            'layout throws: refused with reason error'
        );
        $r = $this->guard(self::ON, self::PRERENDER, ['messagesThrow' => true]);
        self::assertSame(
            [self::NO_DISPATCH, self::refused('error')],
            [$r['flags'], $r['response']],
            'messages cannot be read: refused with reason error, nothing escapes'
        );
    }

    public function testReasonHeaderName(): void
    {
        self::assertSame('X-Rustpack-Prerender', GuardPrerender::HEADER, 'the reason header name');
    }

    public function testALayoutUpdateThatIsNotMergeCountsAsNoPage(): void
    {
        // only Magento's own Merge can say whether the action has a page layout; any other kind: no page
        $r = $this->guard(self::ON, self::PRERENDER, ['merge' => false]);
        self::assertSame(
            [self::NO_DISPATCH, self::refused('no-page')],
            [$r['flags'], $r['response']],
            'new: a layout update that is not Merge: refused as no-page'
        );
    }
}
