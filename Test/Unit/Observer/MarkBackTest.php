<?php
declare(strict_types=1);

/**
 * Standalone check of Observer/MarkBack.php (no PHPUnit, no Magento needed): with the switch
 * rustpack/admin/prerender, the address a Back button goes to is written behind the button as
 * inert JSON; any other button, any other click code, and the switch off give nothing.
 *   php app/code/Storeframe/Rustpack/Test/Unit/Observer/MarkBackTest.php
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

        public function hasData(string $key): bool
        {
            return isset($this->data[$key]);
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

namespace Magento\Framework\View\Helper {
    class SecureHtmlRenderer
    {
        public bool $throws = false;

        public function renderTag(string $tag, array $attrs, ?string $content, bool $escape): string
        {
            if ($this->throws) {
                throw new \RuntimeException('renderer not available');
            }
            $html = '<' . $tag;
            foreach ($attrs as $k => $v) {
                $html .= ' ' . $k . '="' . htmlspecialchars((string) $v) . '"';
            }
            return $html . '>' . ($escape ? htmlspecialchars((string) $content) : $content) . '</' . $tag . '>';
        }
    }
}

namespace Magento\Backend\Block\Widget {
    /** As the core block: the click code is the data key `on_click`, else `onclick`. */
    class Button extends \Magento\Framework\DataObject
    {
        public function getOnClick()
        {
            return $this->getData('on_click') ?: $this->getData('onclick');
        }
    }
}

namespace Magento\Ui\Component\Control {
    /** As the core block, line for line: `on_click` when set, else one navigation to its `url`, else to getUrl(). */
    class Button extends \Magento\Framework\DataObject
    {
        public function getOnClick()
        {
            if ($this->hasData('on_click')) {
                return $this->getData('on_click');
            } else {
                $url = $this->hasData('url') ? $this->getData('url') : $this->getUrl();
                if (!empty($url)) {
                    return sprintf("location.href = '%s';", $url);
                }

                return null;
            }
        }

        /** The core block builds this from its `path` data; here it is that address or nothing. */
        public function getUrl()
        {
            return (string) $this->getData('path_url');
        }
    }
}

namespace {
    use Magento\Backend\Block\Widget\Button as WidgetButton;
    use Magento\Framework\App\CacheInterface;
    use Magento\Framework\App\Config\ScopeConfigInterface;
    use Magento\Framework\App\State;
    use Magento\Framework\App\View\Deployment\Version\StorageInterface;
    use Magento\Framework\DataObject;
    use Magento\Framework\Event\Observer;
    use Magento\Framework\Filesystem;
    use Magento\Framework\View\Helper\SecureHtmlRenderer;
    use Magento\Ui\Component\Control\Button as UiButton;
    use Storeframe\Rustpack\Model\SelfCheck;
    use Storeframe\Rustpack\Observer\MarkBack;

    require_once __DIR__ . '/../../../Model/SelfCheck.php';
    require_once __DIR__ . '/../../../Observer/MarkBack.php';

    $failures = 0;
    $checks = 0;
    $check = static function (string $name, mixed $expected, mixed $actual) use (&$failures, &$checks): void {
        $checks++;
        if ($expected !== $actual) {
            $failures++;
            fwrite(STDERR, sprintf("FAIL %s\n  expected %s\n  actual   %s\n", $name, var_export($expected, true), var_export($actual, true)));
        }
    };

    /** A block of no button class; asking it for click code would be a fatal error. */
    class OtherBlock extends DataObject
    {
    }

    const BUTTON_HTML = '<button id="back" class="back">Back</button><script>/* listener */</script>';
    const URL = 'https://shop.test/a/b/';
    const ON = [SelfCheck::XML_ADMIN_ENABLED => true, SelfCheck::XML_PRERENDER => true];

    /**
     * Renders one block through the observer and returns what was written behind its markup.
     *
     * @param array<string, bool> $flags config path => on
     */
    $mark = static function (array $flags, object $block, bool $rendererThrows = false): string {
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
        $renderer = new SecureHtmlRenderer();
        $renderer->throws = $rendererThrows;
        $transport = new DataObject(['html' => BUTTON_HTML]);
        (new MarkBack($selfCheck, $renderer))->execute(new Observer(new DataObject(['block' => $block, 'transport' => $transport])));
        $html = (string) $transport->getData('html');
        return str_starts_with($html, BUTTON_HTML) ? substr($html, strlen(BUTTON_HTML)) : 'BUTTON CHANGED: ' . $html;
    };
    /** The address in a mark, or null when the output is not exactly one mark. */
    $address = static function (string $added): ?string {
        return preg_match('#^<script type="application/json" data-rustpack="back">([^<]*)</script>\z#', $added, $m) ? json_decode($m[1]) : null;
    };
    $href = "location.href = '" . URL . "';";
    $setLocation = "setLocation('" . URL . "')";

    // A Back button of each core class, with each of the two shapes of click code: one mark with the address.
    $check('widget button, location.href', URL, $address($mark(ON, new WidgetButton(['class' => 'back', 'on_click' => $href]))));
    $check('widget button, setLocation', URL, $address($mark(ON, new WidgetButton(['class' => 'back', 'onclick' => $setLocation]))));
    $check('UI button, location.href from its url', URL, $address($mark(ON, new UiButton(['class' => 'back', 'url' => URL]))));
    $check('UI button, neither on_click nor url: location.href from getUrl()', URL, $address($mark(ON, new UiButton(['class' => 'back', 'path_url' => URL]))));
    $check('UI button, setLocation', URL, $address($mark(ON, new UiButton(['class' => 'back', 'on_click' => $setLocation]))));
    $check('the mark as written', '<script type="application/json" data-rustpack="back">"https:\/\/shop.test\/a\/b\/"</script>',
        $mark(ON, new UiButton(['class' => 'back', 'url' => URL])));
    $check('back among other classes', URL, $address($mark(ON, new WidgetButton(['class' => 'action-secondary back scalable', 'on_click' => $href]))));
    $check('window.location.href, spaces, no semicolon', URL, $address($mark(ON, new WidgetButton(['class' => 'back', 'on_click' => " window.location.href='" . URL . "' "]))));
    $check('setLocation with spaces and a semicolon', URL, $address($mark(ON, new WidgetButton(['class' => 'back', 'on_click' => "setLocation( '" . URL . "' );"]))));
    $check('an address with a query and an ampersand is kept, written safely', ['https://shop.test/a/?x=1&y=2', false],
        [$address($added = $mark(ON, new WidgetButton(['class' => 'back', 'on_click' => "setLocation('https://shop.test/a/?x=1&y=2')"]))), str_contains($added, '&y')]);

    // A class without the word `back`: nothing.
    $check('class save', '', $mark(ON, new WidgetButton(['class' => 'save primary', 'on_click' => $href])));
    $check('class backup (not the word back)', '', $mark(ON, new WidgetButton(['class' => 'backup', 'on_click' => $href])));
    $check('class go-back (not the word back)', '', $mark(ON, new WidgetButton(['class' => 'go-back', 'on_click' => $href])));
    $check('no class', '', $mark(ON, new UiButton(['url' => URL])));

    // Click code that is anything else than one navigation to a quoted address: nothing.
    $other = [
        'two statements' => "location.href = '" . URL . "'; doSomething();",
        'a statement before' => "save(); setLocation('" . URL . "')",
        'a function call' => "deleteConfirm('Are you sure?', '" . URL . "')",
        'a call as the address' => "setLocation(getBackUrl())",
        'a quote inside' => "location.href = 'https://shop.test/a'b/';",
        'a backslash inside' => "location.href = 'https://shop.test/a\\'b/';",
        'a double-quoted address' => 'location.href = "' . URL . '";',
        'a tag inside' => "location.href = 'https://shop.test/</script>';",
        'a space inside' => "location.href = 'https://shop.test/a b/';",
        'string concatenation' => "location.href = '" . URL . "' + id;",
        'empty address' => "location.href = '';",
        'no click code' => null,
    ];
    foreach ($other as $name => $code) {
        $check('click code, ' . $name . ': nothing', '', $mark(ON, new WidgetButton(['class' => 'back', 'on_click' => $code])));
    }

    // Switch off, rustpack disabled, another block class: nothing.
    $check('switch off', '', $mark([SelfCheck::XML_ADMIN_ENABLED => true], new WidgetButton(['class' => 'back', 'on_click' => $href])));
    $check('switch on, rustpack disabled', '', $mark([SelfCheck::XML_PRERENDER => true], new UiButton(['class' => 'back', 'url' => URL])));
    $check('another block class', '', $mark(ON, new OtherBlock(['class' => 'back', 'on_click' => $href])));

    // An error while writing the mark leaves the button as it was.
    $check('renderer throws: nothing', '', $mark(ON, new WidgetButton(['class' => 'back', 'on_click' => $href]), true));

    echo $checks - $failures . " of $checks checks passed\n";
    exit($failures === 0 ? 0 : 1);
}
