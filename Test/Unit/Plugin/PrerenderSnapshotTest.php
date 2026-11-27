<?php
declare(strict_types=1);

/**
 * Standalone check of Plugin/PrerenderSnapshot.php and Model/PrerenderMessages.php (no PHPUnit, no
 * Magento needed): around a request the browser marks as a prerender the waiting messages are
 * remembered, and after a refusal only what the request added is taken back; any other request
 * touches nothing; no failure escapes. The collection stand-in follows core's rules (messages
 * kept by type, clear() leaves sticky ones, no way to remove one message).
 *   php app/code/Storeframe/Rustpack/Test/Unit/Plugin/PrerenderSnapshotTest.php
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

    interface RequestInterface
    {
    }

    interface FrontControllerInterface
    {
    }
}

namespace Magento\Framework\App\Request {
    class Http implements \Magento\Framework\App\RequestInterface
    {
        public int $asked = 0;

        /** @param array<string, string> $headers */
        public function __construct(private readonly array $headers = [], private readonly bool $throws = false)
        {
        }

        public function getHeader(string $name, $default = false)
        {
            $this->asked++;
            if ($this->throws) {
                throw new \RuntimeException('request not readable');
            }
            return $this->headers[$name] ?? $default;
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
}

namespace Magento\Framework\Message {
    interface ManagerInterface
    {
        public function getMessages(bool $clear = false);
    }

    class StandInMessage
    {
        public function __construct(public readonly string $text, public readonly string $type = 'error', private bool $sticky = false)
        {
        }

        public function getType(): string
        {
            return $this->type;
        }

        public function getIsSticky(): bool
        {
            return $this->sticky;
        }

        public function setIsSticky(bool $sticky = true): self
        {
            $this->sticky = $sticky;
            return $this;
        }
    }

    /** Core's Collection, the methods used: kept by type, clear() leaves sticky messages. */
    class StandInCollection
    {
        /** @var array<string, StandInMessage[]> */
        private array $messages = [];
        public int $cleared = 0;
        public bool $clearThrows = false;

        public function addMessage(StandInMessage $message): self
        {
            $this->messages[$message->getType()][] = $message;
            return $this;
        }

        public function clear(): self
        {
            $this->cleared++;
            if ($this->clearThrows) {
                throw new \RuntimeException('collection not writable');
            }
            foreach ($this->messages as $type => $messages) {
                foreach ($messages as $id => $message) {
                    if (!$message->getIsSticky()) {
                        unset($this->messages[$type][$id]);
                    }
                }
                if (empty($this->messages[$type])) {
                    unset($this->messages[$type]);
                }
            }
            return $this;
        }

        public function getItems(): array
        {
            $result = [];
            foreach ($this->messages as $messages) {
                $result = array_merge($result, $messages);
            }
            return $result;
        }
    }
}

namespace {
    use Magento\Framework\App\CacheInterface;
    use Magento\Framework\App\Config\ScopeConfigInterface;
    use Magento\Framework\App\FrontControllerInterface;
    use Magento\Framework\App\Request\Http as HttpRequest;
    use Magento\Framework\App\RequestInterface;
    use Magento\Framework\App\State;
    use Magento\Framework\App\View\Deployment\Version\StorageInterface;
    use Magento\Framework\Filesystem;
    use Magento\Framework\Message\ManagerInterface;
    use Magento\Framework\Message\StandInCollection;
    use Magento\Framework\Message\StandInMessage;
    use Storeframe\Rustpack\Model\PrerenderGuard;
    use Storeframe\Rustpack\Model\PrerenderMessages;
    use Storeframe\Rustpack\Model\SelfCheck;
    use Storeframe\Rustpack\Plugin\PrerenderSnapshot;

    require_once __DIR__ . '/../../../Model/SelfCheck.php';
    require_once __DIR__ . '/../../../Model/PrerenderGuard.php';
    require_once __DIR__ . '/../../../Model/PrerenderMessages.php';
    require_once __DIR__ . '/../../../Plugin/PrerenderSnapshot.php';

    $failures = 0;
    $checks = 0;
    $check = static function (string $name, mixed $expected, mixed $actual) use (&$failures, &$checks): void {
        $checks++;
        if ($expected !== $actual) {
            $failures++;
            fwrite(STDERR, sprintf("FAIL %s\n  expected %s\n  actual   %s\n", $name, var_export($expected, true), var_export($actual, true)));
        }
    };

    const PRERENDER = ['Sec-Purpose' => 'prefetch;prerender', 'Sec-Fetch-Dest' => 'document'];
    const ON = [SelfCheck::XML_ADMIN_ENABLED => true, SelfCheck::XML_PRERENDER => true];

    /** A session's message manager over one collection; counts every look. */
    $manager = static function (StandInCollection $collection, bool $throws = false): ManagerInterface {
        return new class($collection, $throws) implements ManagerInterface {
            /** @var bool[] the `clear` argument of every call */
            public array $calls = [];

            public function __construct(private readonly StandInCollection $collection, public bool $throws)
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
    };
    $selfCheck = static function (array $flags): SelfCheck {
        $config = new class($flags) implements ScopeConfigInterface {
            public int $asked = 0;

            public function __construct(private readonly array $flags)
            {
            }

            public function isSetFlag(string $path): bool
            {
                $this->asked++;
                return !empty($this->flags[$path]);
            }
        };
        return new SelfCheck($config, new State(), new Filesystem(), new class implements StorageInterface {
        }, new class implements CacheInterface {
        });
    };
    $texts = static fn(StandInCollection $c): array => array_map(static fn(StandInMessage $m): string => $m->text, $c->getItems());
    $front = new class implements FrontControllerInterface {
    };

    // --- the model: what counts
    $c = new StandInCollection();
    $m = $manager($c);
    $holder = new PrerenderMessages($m);
    $check('nothing waits: 0', 0, $holder->pending());
    $c->addMessage(new StandInMessage('password', 'notice', true));
    $check('a sticky notice does not count', 0, $holder->pending());
    $c->addMessage(new StandInMessage('saved', 'success'));
    $c->addMessage(new StandInMessage('failed'));
    $check('one-time messages count, of every type', 2, $holder->pending());
    $late = new StandInMessage('made sticky after it was added', 'notice');
    $c->addMessage($late);
    $late->setIsSticky();
    $check('sticky is read when counting (core marks its notice after adding it)', 2, $holder->pending());
    $check('counting never clears', [0, false], [$c->cleared, in_array(true, $m->calls, true)]);

    // --- the model: a refusal takes back what the request added, and only that
    $c = new StandInCollection();
    $sticky = new StandInMessage('password', 'notice', true);
    $saved = new StandInMessage('saved', 'success');
    $failed = new StandInMessage('failed');
    $c->addMessage($sticky)->addMessage($saved)->addMessage($failed);
    $holder = new PrerenderMessages($manager($c));
    $holder->snapshot();
    $c->addMessage(new StandInMessage('licence'));
    $c->addMessage(new StandInMessage('failed')); // the same text as an earlier one, another message
    $holder->snapshot(); // a second look (the guard's) does not move the "before"
    $check('before the refusal: five wait, four of them one-time', [5, 4], [count($c->getItems()), $holder->pending()]);
    $holder->refuse();
    $check('after the refusal: the three from before, the same objects', [$sticky, $saved, $failed], $c->getItems());
    $check('after the refusal: two one-time messages wait', 2, $holder->pending());
    $c->addMessage(new StandInMessage('licence again'));
    $holder->settle();
    $check('added after the refusal: gone at the end of the request', ['password', 'saved', 'failed'], $texts($c));
    $cleared = $c->cleared;
    $holder->settle();
    $check('nothing new: the collection is not rewritten', $cleared, $c->cleared);

    // --- no refusal: nothing is taken back
    $c = new StandInCollection();
    $holder = new PrerenderMessages($manager($c));
    $holder->snapshot();
    $c->addMessage(new StandInMessage('licence'));
    $holder->settle();
    $check('not refused: what the request added stays', [['licence'], 0], [$texts($c), $c->cleared]);

    // --- a sticky message added during a refused request stays, an earlier sticky one is never dropped
    $c = new StandInCollection();
    $c->addMessage($sticky);
    $holder = new PrerenderMessages($manager($c));
    $holder->snapshot();
    $c->addMessage(new StandInMessage('new sticky', 'notice', true));
    $holder->refuse();
    $check('only a sticky one was added: nothing rewritten', [['password', 'new sticky'], 0], [$texts($c), $c->cleared]);
    $c->addMessage(new StandInMessage('licence'));
    $holder->settle();
    $check('a one-time one added too: it goes, both sticky ones stay', ['password', 'new sticky'], $texts($c));

    // --- no early look (the plugin did not run): the guard's own look is the "before"
    $c = new StandInCollection();
    $c->addMessage(new StandInMessage('added before the guard'));
    $holder = new PrerenderMessages($manager($c));
    $check('no early look: what waits at the guard counts', 1, $holder->pending());
    $holder->refuse();
    $c->addMessage(new StandInMessage('added after the guard'));
    $holder->settle();
    $check('no early look: only what came after the guard is taken back', ['added before the guard'], $texts($c));

    // --- failures: unknown "before" means the guard must refuse; nothing escapes, nothing is rewritten
    $c = new StandInCollection();
    $c->addMessage($saved);
    $m = $manager($c, true);
    $holder = new PrerenderMessages($m);
    $holder->snapshot();
    $m->throws = false;
    $thrown = null;
    try {
        $holder->pending();
    } catch (\RuntimeException $e) {
        $thrown = get_class($e);
    }
    $check('the first look failed: counting throws, so the guard refuses', 'RuntimeException', $thrown);
    $c->addMessage(new StandInMessage('licence'));
    $holder->refuse();
    $holder->settle();
    $check('the first look failed: nothing is taken back, nothing escapes', [['saved', 'licence'], 0], [$texts($c), $c->cleared]);

    $c = new StandInCollection();
    $c->addMessage($saved);
    $holder = new PrerenderMessages($manager($c));
    $holder->snapshot();
    $c->addMessage(new StandInMessage('licence'));
    $c->clearThrows = true;
    $holder->refuse();
    $holder->settle();
    $check('the collection cannot be rewritten: nothing escapes', ['saved', 'licence'], $texts($c));

    // --- the state does not live past the request
    $c = new StandInCollection();
    $holder = new PrerenderMessages($manager($c));
    $holder->snapshot();
    $holder->refuse();
    $holder->_resetState();
    $c->addMessage(new StandInMessage('next request'));
    $holder->settle();
    $check('after a reset: no refusal is remembered', ['next request'], $texts($c));
    $holder->snapshot();
    $c->addMessage(new StandInMessage('added'));
    $holder->refuse();
    $check('after a reset: a new "before" is taken', ['next request'], $texts($c));

    // --- the plugin: only a prerender with the switch on looks at the session
    /** @return array{calls: bool[], end: string[], headers: int, result: mixed} */
    $request = static function (array $flags, RequestInterface $req, bool $refuse, bool $throws = false) use ($manager, $selfCheck, $front, $texts): array {
        $c = new StandInCollection();
        $c->addMessage(new StandInMessage('saved', 'success'));
        $m = $manager($c, $throws);
        $holder = new PrerenderMessages($m);
        $plugin = new PrerenderSnapshot($selfCheck($flags), new PrerenderGuard(), $holder);
        $plugin->beforeDispatch($front, $req);
        $afterBefore = $m->calls;
        $c->addMessage(new StandInMessage('licence')); // a predispatch observer
        if ($refuse) {
            $holder->refuse(); // the guard
        }
        $c->addMessage(new StandInMessage('later')); // a predispatch observer after the guard
        $result = $plugin->afterDispatch($front, 'the result');
        return ['before' => $afterBefore, 'calls' => $m->calls, 'end' => $texts($c), 'headers' => $req instanceof HttpRequest ? $req->asked : 0, 'result' => $result];
    };
    $r = $request(ON, new HttpRequest(PRERENDER), true);
    $check('prerender, on: one look before the request, not the clearing call', [false], $r['before']);
    $check('prerender, on, refused: only what waited before is left', ['saved'], $r['end']);
    $check('the result is passed on as it is', 'the result', $r['result']);
    $r = $request(ON, new HttpRequest(PRERENDER), false);
    $check('prerender, on, let through: one look, nothing taken back', [[false], ['saved', 'licence', 'later']], [$r['calls'], $r['end']]);
    $r = $request(ON, new HttpRequest([]), false);
    $check('normal request: two header reads at most, the session is never looked at', [true, [], ['saved', 'licence', 'later']], [$r['headers'] <= 2, $r['calls'], $r['end']]);
    $r = $request(ON, new HttpRequest(['Sec-Purpose' => 'prefetch;prerender', 'Sec-Fetch-Dest' => 'empty']), false);
    $check('a request from inside a prepared page: the session is never looked at', [], $r['calls']);
    $r = $request([SelfCheck::XML_ADMIN_ENABLED => true], new HttpRequest(PRERENDER), false);
    $check('switch off: the session is never looked at', [[], ['saved', 'licence', 'later']], [$r['calls'], $r['end']]);
    $r = $request([SelfCheck::XML_PRERENDER => true], new HttpRequest(PRERENDER), false);
    $check('rustpack disabled: the session is never looked at', [], $r['calls']);
    $r = $request(ON, new class implements RequestInterface {
    }, false);
    $check('a request object of another kind: nothing', [], $r['calls']);
    $r = $request(ON, new HttpRequest(PRERENDER, true), false);
    $check('the request cannot be read: nothing escapes, nothing looked at', [[], 'the result'], [$r['calls'], $r['result']]);
    $r = $request(ON, new HttpRequest(PRERENDER), true, true);
    $check('the session cannot be read: nothing escapes, nothing taken back', [['saved', 'licence', 'later'], 'the result'], [$r['end'], $r['result']]);

    // the normal request does not even ask for the switch
    $config = new class implements ScopeConfigInterface {
        public int $asked = 0;

        public function isSetFlag(string $path): bool
        {
            $this->asked++;
            return true;
        }
    };
    $sc = new SelfCheck($config, new State(), new Filesystem(), new class implements StorageInterface {
    }, new class implements CacheInterface {
    });
    $plugin = new PrerenderSnapshot($sc, new PrerenderGuard(), new PrerenderMessages($manager(new StandInCollection())));
    $plugin->beforeDispatch($front, new HttpRequest([]));
    $plugin->afterDispatch($front, null);
    $check('normal request: the switch is not read', 0, $config->asked);

    echo $checks - $failures . " of $checks checks passed\n";
    exit($failures === 0 ? 0 : 1);
}
