<?php
declare(strict_types=1);

/**
 * Standalone check of Observer/GuardPrerender.php (no PHPUnit, no Magento needed): with the switch
 * rustpack/admin/prerender, a top-level request the browser marks as a prerender is refused with
 * an empty 409 unless the rule of Model/PrerenderGuard lets it run; off, nothing is touched.
 *   php app/code/Storeframe/Rustpack/Test/Unit/Observer/GuardPrerenderTest.php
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

    interface ActionInterface
    {
        public const FLAG_NO_DISPATCH = 'no-dispatch';
    }

    class ActionFlag
    {
        /** @var array<int, array{0: string, 1: string, 2: bool}> */
        public array $set = [];

        public function set(string $action, string $flag, bool $value): void
        {
            $this->set[] = [$action, $flag, $value];
        }
    }
}

namespace Magento\Framework\App\Action {
    use Magento\Framework\App\ActionInterface;

    interface HttpHeadActionInterface extends ActionInterface
    {
    }

    interface HttpGetActionInterface extends HttpHeadActionInterface
    {
    }

    interface HttpPostActionInterface extends ActionInterface
    {
    }
}

namespace Magento\Framework\App\Request {
    class Http
    {
        /** @param array<string, string> $headers */
        public function __construct(private readonly array $headers = [], private readonly string $fullActionName = 'Catalog_Product_Index')
        {
        }

        /** As Magento's: the value, or false when the request has no such header. */
        public function getHeader(string $name, $default = false)
        {
            return $this->headers[$name] ?? $default;
        }

        public function getFullActionName(): string
        {
            return $this->fullActionName;
        }
    }
}

namespace Magento\Framework\App\Response {
    class Http
    {
        /** @var string[] every call, in order */
        public array $calls = [];

        public function clearBody(): self
        {
            $this->calls[] = 'clearBody';
            return $this;
        }

        public function setHttpResponseCode(int $code): self
        {
            $this->calls[] = 'code ' . $code;
            return $this;
        }

        public function setHeader(string $name, string $value, bool $replace = false): self
        {
            $this->calls[] = 'header ' . $name . ': ' . $value . ($replace ? ' (replace)' : '');
            return $this;
        }
    }
}

namespace Magento\Framework\ObjectManager {
    interface ResetAfterRequestInterface
    {
    }
}

namespace Magento\Store\Model {
    interface ScopeInterface
    {
        public const SCOPE_STORE = 'store';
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

namespace Magento\Backend\Model\Auth {
    class Session
    {
        public int $asked = 0;

        public function __construct(private readonly bool $loggedIn)
        {
        }

        public function isLoggedIn(): bool
        {
            $this->asked++;
            return $this->loggedIn;
        }
    }
}

namespace Magento\Framework\Message {
    interface ManagerInterface
    {
        public function getMessages(bool $clear = false);
    }

    /** A message as core's: a text and the sticky mark. */
    class StandInMessage
    {
        public function __construct(public readonly string $text, private readonly bool $sticky = false)
        {
        }

        public function getIsSticky(): bool
        {
            return $this->sticky;
        }
    }

    /** The three methods of core's Collection that are used, with core's rule: clear() leaves sticky messages. */
    class StandInCollection
    {
        /** @var StandInMessage[] */
        private array $items = [];

        public function addMessage(StandInMessage $message): self
        {
            $this->items[] = $message;
            return $this;
        }

        public function clear(): self
        {
            $this->items = array_values(array_filter($this->items, static fn(StandInMessage $m): bool => $m->getIsSticky()));
            return $this;
        }

        public function getItems(): array
        {
            return $this->items;
        }
    }
}

namespace Magento\Framework\View {
    interface LayoutInterface
    {
        public function getUpdate();
    }
}

namespace {
    use Magento\Backend\Model\Auth\Session;
    use Magento\Framework\App\Action\HttpGetActionInterface;
    use Magento\Framework\App\Action\HttpPostActionInterface;
    use Magento\Framework\App\ActionFlag;
    use Magento\Framework\App\ActionInterface;
    use Magento\Framework\App\CacheInterface;
    use Magento\Framework\App\Config\ScopeConfigInterface;
    use Magento\Framework\App\Request\Http as HttpRequest;
    use Magento\Framework\App\Response\Http as HttpResponse;
    use Magento\Framework\App\State;
    use Magento\Framework\App\View\Deployment\Version\StorageInterface;
    use Magento\Framework\DataObject;
    use Magento\Framework\Event\Observer;
    use Magento\Framework\Filesystem;
    use Magento\Framework\Message\ManagerInterface;
    use Magento\Framework\View\LayoutInterface;
    use Magento\Framework\Message\StandInCollection;
    use Magento\Framework\Message\StandInMessage;
    use Storeframe\Rustpack\Model\PrerenderGuard;
    use Storeframe\Rustpack\Model\PrerenderMessages;
    use Storeframe\Rustpack\Model\SelfCheck;
    use Storeframe\Rustpack\Observer\GuardPrerender;

    require_once __DIR__ . '/../../../Model/SelfCheck.php';
    require_once __DIR__ . '/../../../Model/PrerenderGuard.php';
    require_once __DIR__ . '/../../../Model/PrerenderMessages.php';
    require_once __DIR__ . '/../../../Observer/GuardPrerender.php';

    $failures = 0;
    $checks = 0;
    $check = static function (string $name, mixed $expected, mixed $actual) use (&$failures, &$checks): void {
        $checks++;
        if ($expected !== $actual) {
            $failures++;
            fwrite(STDERR, sprintf("FAIL %s\n  expected %s\n  actual   %s\n", $name, var_export($expected, true), var_export($actual, true)));
        }
    };

    class GetOnlyAction implements HttpGetActionInterface
    {
    }

    class GetAndPostAction implements HttpGetActionInterface, HttpPostActionInterface
    {
    }

    class PlainAction implements ActionInterface
    {
    }

    const PRERENDER = ['Sec-Purpose' => 'prefetch;prerender', 'Sec-Fetch-Dest' => 'document'];
    const ON = [SelfCheck::XML_ADMIN_ENABLED => true, SelfCheck::XML_PRERENDER => true];

    /**
     * One request through the observer.
     *
     * @param array<string, bool> $flags config path => on
     * @param array<string, string> $headers
     * @param array{loggedIn?: bool, action?: ?object, page?: bool, messages?: int, layoutThrows?: bool, request?: object} $o
     * @return array{flags: array, response: string[], session: int, layout: string[], messages: array}
     */
    $run = static function (array $flags, array $headers, array $o = []): array {
        $config = new class($flags) implements ScopeConfigInterface {
            public function __construct(private readonly array $flags)
            {
            }

            public function isSetFlag(string $path): bool
            {
                return !empty($this->flags[$path]);
            }
        };
        $selfCheck = new SelfCheck($config, new State(), new Filesystem(), new class implements StorageInterface {
        }, new class implements CacheInterface {
        });
        $actionFlag = new ActionFlag();
        $response = new HttpResponse();
        $session = new Session($o['loggedIn'] ?? true);
        $collection = new StandInCollection();
        foreach ($o['waiting'] ?? array_fill(0, $o['messages'] ?? 0, 'one-time') as $text) {
            $collection->addMessage(new StandInMessage($text, str_starts_with($text, 'sticky')));
        }
        $messages = new class($collection, $o['messagesThrow'] ?? false) implements ManagerInterface {
            /** @var bool[] the `clear` argument of every call */
            public array $calls = [];

            public function __construct(private readonly StandInCollection $collection, private readonly bool $throws)
            {
            }

            public function getMessages(bool $clear = false)
            {
                $this->calls[] = $clear;
                if ($this->throws) {
                    throw new \RuntimeException('session not available');
                }
                return $this->collection;
            }
        };
        $holder = new PrerenderMessages($messages);
        if (isset($o['addedEarlier'])) {
            // the start of the request, then another predispatch observer that runs before the guard
            $holder->snapshot();
            foreach ($o['addedEarlier'] as $text) {
                $collection->addMessage(new StandInMessage($text, str_starts_with($text, 'sticky')));
            }
        }
        $layout = new class($o['page'] ?? true, $o['layoutThrows'] ?? false) implements LayoutInterface {
            /** @var string[] every handle asked for */
            public array $asked = [];

            public function __construct(private readonly bool $page, private readonly bool $throws)
            {
            }

            public function getUpdate()
            {
                if ($this->throws) {
                    throw new \RuntimeException('layout not available');
                }
                return new class($this) {
                    public function __construct(private readonly object $owner)
                    {
                    }

                    public function pageHandleExists($handle)
                    {
                        return $this->owner->exists($handle);
                    }
                };
            }

            public function exists(string $handle): bool
            {
                $this->asked[] = $handle;
                return $this->page;
            }
        };
        $observer = new GuardPrerender($selfCheck, new PrerenderGuard(), $actionFlag, $response, $session, $holder, $layout);
        $observer->execute(new Observer(new DataObject([
            'request' => $o['request'] ?? new HttpRequest($headers),
            'controller_action' => array_key_exists('action', $o) ? $o['action'] : new GetOnlyAction(),
        ])));
        $left = array_map(static fn(StandInMessage $m): string => $m->text, $collection->getItems());
        foreach ($o['addedLater'] ?? [] as $text) {
            // another predispatch observer that runs after the guard, then the end of the request
            $collection->addMessage(new StandInMessage($text, str_starts_with($text, 'sticky')));
        }
        $holder->settle();
        return ['flags' => $actionFlag->set, 'response' => $response->calls, 'session' => $session->asked, 'layout' => $layout->asked,
            'messages' => $messages->calls, 'left' => $left, 'end' => array_map(static fn(StandInMessage $m): string => $m->text, $collection->getItems())];
    };
    $refused = static fn(string $reason): array => ['clearBody', 'code 409', 'header X-Rustpack-Prerender: ' . $reason . ' (replace)'];
    $noDispatch = [['', 'no-dispatch', true]];
    $untouched = ['flags' => [], 'response' => [], 'session' => 0, 'layout' => [], 'messages' => [], 'left' => [], 'end' => []];

    // Switch off: nothing is touched, whatever the request says and whoever sends it.
    $check('switch off, prerender headers, not signed in: nothing touched', $untouched,
        $run([SelfCheck::XML_ADMIN_ENABLED => true], PRERENDER, ['loggedIn' => false]));
    $check('switch off, an action that would be refused: nothing touched', $untouched,
        $run([SelfCheck::XML_ADMIN_ENABLED => true], PRERENDER, ['action' => new PlainAction()]));
    $check('switch on, rustpack disabled: nothing touched', $untouched,
        $run([SelfCheck::XML_PRERENDER => true], PRERENDER, ['loggedIn' => false]));
    $check('nothing set at all: nothing touched', $untouched, $run([], PRERENDER, ['loggedIn' => false]));

    // Switch on, a request that is not a top-level prerender: nothing is touched.
    $check('on, normal page request: nothing touched', $untouched, $run(ON, [], ['loggedIn' => false, 'action' => new PlainAction()]));
    $check('on, prefetch only: nothing touched', $untouched, $run(ON, ['Sec-Purpose' => 'prefetch', 'Sec-Fetch-Dest' => 'document'], ['action' => new PlainAction()]));
    $check('on, a request from inside a prepared page (dest empty): nothing touched', $untouched,
        $run(ON, ['Sec-Purpose' => 'prefetch;prerender', 'Sec-Fetch-Dest' => 'empty'], ['action' => new PlainAction()]));
    $check('on, a request object of another kind: nothing touched', $untouched, $run(ON, PRERENDER, ['request' => new \stdClass(), 'loggedIn' => false]));

    // Not signed in: refused before the layout or the messages are looked at.
    $r = $run(ON, PRERENDER, ['loggedIn' => false]);
    $check('not signed in: the action does not run', $noDispatch, $r['flags']);
    $check('not signed in: empty 409 with the reason', $refused('no-session'), $r['response']);
    $check('not signed in: layout and messages never asked', [[], []], [$r['layout'], $r['messages']]);

    // Allowed: GET-only, a page layout of its own, signed in, no pending message.
    $r = $run(ON, PRERENDER);
    $check('allowed: the action runs', [], $r['flags']);
    $check('allowed: the response is untouched', [], $r['response']);
    $check('allowed: the page handle asked for is the lower-cased full action name', ['catalog_product_index'], $r['layout']);
    $check('allowed: messages are read, never through the clearing call', [true, false], [$r['messages'] !== [], in_array(true, $r['messages'], true)]);
    $r = $run(ON, ['Sec-Purpose' => 'prefetch;prerender']);
    $check('allowed, dest header absent: the action runs', [[], []], [$r['flags'], $r['response']]);

    // Refused by the rule.
    $r = $run(ON, PRERENDER, ['action' => new PlainAction()]);
    $check('no method interface: refused', [$noDispatch, $refused('not-get')], [$r['flags'], $r['response']]);
    $r = $run(ON, PRERENDER, ['action' => new GetAndPostAction()]);
    $check('GET and POST: refused', [$noDispatch, $refused('not-get-only')], [$r['flags'], $r['response']]);
    $r = $run(ON, PRERENDER, ['action' => null]);
    $check('no action object: refused', [$noDispatch, $refused('not-get')], [$r['flags'], $r['response']]);
    $r = $run(ON, PRERENDER, ['page' => false]);
    $check('no page layout: refused', [$noDispatch, $refused('no-page')], [$r['flags'], $r['response']]);
    $r = $run(ON, PRERENDER, ['messages' => 1]);
    $check('a pending message: refused', [$noDispatch, $refused('message')], [$r['flags'], $r['response']]);
    $check('a pending message: never read through the clearing call', false, in_array(true, $r['messages'], true));
    $check('a pending message: it still waits', [['one-time'], ['one-time']], [$r['left'], $r['end']]);

    // Sticky notices (core keeps them across every page render) do not block; one-time messages do.
    $r = $run(ON, PRERENDER, ['waiting' => ['sticky notice']]);
    $check('only a sticky notice waits: the action runs', [[], []], [$r['flags'], $r['response']]);
    $check('only a sticky notice waits: it still waits', ['sticky notice'], $r['end']);
    $r = $run(ON, PRERENDER, ['waiting' => ['sticky a', 'sticky b']]);
    $check('several sticky notices: the action runs', [[], []], [$r['flags'], $r['response']]);
    $r = $run(ON, PRERENDER, ['waiting' => ['sticky notice', 'saved']]);
    $check('a sticky notice and a one-time message: refused', [$noDispatch, $refused('message')], [$r['flags'], $r['response']]);
    $check('a sticky notice and a one-time message: both still wait', ['sticky notice', 'saved'], $r['end']);

    // A refusal leaves no new message behind: what other observers added in this request is taken back.
    $r = $run(ON, PRERENDER, ['addedEarlier' => ['licence']]);
    $check('added before the guard: refused (it is a one-time message that waits)', [$noDispatch, $refused('message')], [$r['flags'], $r['response']]);
    $check('added before the guard: gone right after the refusal', [], $r['left']);
    $r = $run(ON, PRERENDER, ['waiting' => ['sticky notice', 'saved'], 'addedEarlier' => ['licence'], 'action' => new PlainAction()]);
    $check('refused for another reason, one added before the guard: only that one is gone', ['sticky notice', 'saved'], $r['left']);
    $r = $run(ON, PRERENDER, ['waiting' => ['saved'], 'addedLater' => ['licence'], 'action' => new PlainAction()]);
    $check('refused, one added after the guard: gone at the end of the request, the earlier one waits', ['saved'], $r['end']);
    $r = $run(ON, PRERENDER, ['waiting' => ['saved'], 'addedEarlier' => ['a'], 'addedLater' => ['b', 'sticky late']]);
    $check('refused, added before and after: both gone; a sticky one added late stays (core cannot remove one message) and blocks nothing',
        ['sticky late', 'saved'], $r['end']);
    $r = $run(ON, PRERENDER, ['addedLater' => ['licence']]);
    $check('allowed, one added after the guard: it stays for the prepared page, as on a normal page load', [[], ['licence']], [$r['flags'], $r['end']]);
    $r = $run(ON, PRERENDER, ['loggedIn' => false, 'addedEarlier' => ['licence']]);
    $check('not signed in, one added before the guard: gone', [$refused('no-session'), []], [$r['response'], $r['end']]);
    $r = $run(ON, [], ['waiting' => ['saved'], 'addedLater' => ['licence']]);
    $check('a normal request: the messages are never asked for, nothing is taken back', [[], ['saved', 'licence']], [$r['messages'], $r['end']]);
    $r = $run([SelfCheck::XML_ADMIN_ENABLED => true], PRERENDER, ['waiting' => ['saved'], 'addedLater' => ['licence']]);
    $check('switch off: the messages are never asked for, nothing is taken back', [[], ['saved', 'licence']], [$r['messages'], $r['end']]);

    // Any error while deciding is a refusal.
    $r = $run(ON, PRERENDER, ['layoutThrows' => true]);
    $check('layout throws: refused with reason error', [$noDispatch, $refused('error')], [$r['flags'], $r['response']]);

    $r = $run(ON, PRERENDER, ['messagesThrow' => true]);
    $check('messages cannot be read: refused with reason error, nothing escapes', [$noDispatch, $refused('error')], [$r['flags'], $r['response']]);

    $check('the reason header name', 'X-Rustpack-Prerender', GuardPrerender::HEADER);

    echo $checks - $failures . " of $checks checks passed\n";
    exit($failures === 0 ? 0 : 1);
}
