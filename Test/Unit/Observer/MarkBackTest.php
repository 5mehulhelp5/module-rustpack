<?php
declare(strict_types=1);

namespace Storeframe\Rustpack\Test\Unit\Observer;

use Magento\Backend\Block\Widget\Button as WidgetButton;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\State;
use Magento\Framework\App\View\Deployment\Version\StorageInterface;
use Magento\Framework\DataObject;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Framework\Filesystem;
use Magento\Framework\View\Helper\SecureHtmlRenderer;
use Magento\Ui\Component\Control\Button as UiButton;
use PHPUnit\Framework\TestCase;
use Storeframe\Rustpack\Model\SelfCheck;
use Storeframe\Rustpack\Observer\MarkBack;

/**
 * Observer/MarkBack.php: with the switch rustpack/admin/prerender, the address a Back button goes to
 * is written behind the button as inert JSON; any other button, any other click code, and the switch
 * off give nothing. The buttons are the two real core button blocks with their own getOnClick() (only
 * the constructor is replaced); a UI button's getUrl() is the address in its `path_url` data.
 */
class MarkBackTest extends TestCase
{
    private const BUTTON_HTML = '<button id="back" class="back">Back</button><script>/* listener */</script>';
    private const URL = 'https://shop.test/a/b/';
    private const ON = [SelfCheck::XML_ADMIN_ENABLED => true, SelfCheck::XML_PRERENDER => true];

    /** @var string */
    private string $href;

    /** @var string */
    private string $setLocation;

    protected function setUp(): void
    {
        $this->href = "location.href = '" . self::URL . "';";
        $this->setLocation = "setLocation('" . self::URL . "')";
    }

    /**
     * A core widget button block with the given data.
     *
     * @param array<string, mixed> $data
     * @return WidgetButton
     */
    private function widget(array $data): WidgetButton
    {
        return new class ($data) extends WidgetButton {
            /**
             * The core constructor wants a block context; only the data matters here.
             *
             * @param array<string, mixed> $data
             */
            public function __construct(array $data)
            {
                $this->_data = $data;
            }
        };
    }

    /**
     * A core UI control button block with the given data; getUrl() gives its `path_url` data.
     *
     * @param array<string, mixed> $data
     * @return UiButton
     */
    private function ui(array $data): UiButton
    {
        return new class ($data) extends UiButton {
            /**
             * The core constructor wants a block context; only the data matters here.
             *
             * @param array<string, mixed> $data
             */
            public function __construct(array $data)
            {
                $this->_data = $data;
            }

            /**
             * The core block builds this from its `path` data; here it is that address or nothing.
             *
             * @param string $route
             * @param array $params
             * @return string
             */
            public function getUrl($route = '', $params = [])
            {
                return (string) $this->getData('path_url');
            }
        };
    }

    /**
     * Renders one block through the observer and returns what was written behind its markup.
     *
     * @param array<string, bool> $flags config path => on
     * @param object $block
     * @param bool $rendererThrows
     * @return string
     */
    private function mark(array $flags, object $block, bool $rendererThrows = false): string
    {
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('isSetFlag')->willReturnCallback(
            static fn($path): bool => !empty($flags[$path])
        );
        $selfCheck = new SelfCheck(
            $config,
            $this->createStub(State::class),
            $this->createStub(Filesystem::class),
            $this->createStub(StorageInterface::class),
            $this->createStub(CacheInterface::class)
        );
        $renderer = $this->createStub(SecureHtmlRenderer::class);
        $renderer->method('renderTag')->willReturnCallback(
            static function (string $tag, array $attrs, ?string $content, bool $escape) use ($rendererThrows): string {
                if ($rendererThrows) {
                    throw new \RuntimeException('renderer not available');
                }
                $html = '<' . $tag;
                foreach ($attrs as $k => $v) {
                    $html .= ' ' . $k . '="' . htmlspecialchars((string) $v) . '"';
                }
                return $html . '>' . ($escape ? htmlspecialchars((string) $content) : $content) . '</' . $tag . '>';
            }
        );
        $transport = new DataObject(['html' => self::BUTTON_HTML]);
        $observer = new Observer(['event' => new Event(['block' => $block, 'transport' => $transport])]);
        (new MarkBack($selfCheck, $renderer))->execute($observer);
        $html = (string) $transport->getData('html');
        return str_starts_with($html, self::BUTTON_HTML)
            ? substr($html, strlen(self::BUTTON_HTML))
            : 'BUTTON CHANGED: ' . $html;
    }

    /**
     * The address in a mark, or null when the output is not exactly one mark.
     *
     * @param string $added
     * @return string|null
     */
    private static function address(string $added): ?string
    {
        return preg_match('#^<script type="application/json" data-rustpack="back">([^<]*)</script>\z#', $added, $m)
            ? json_decode($m[1])
            : null;
    }

    public function testBackButtonOfEachCoreClassGetsOneMark(): void
    {
        // A Back button of each core class, with each of the two shapes of click code: one mark with the address.
        self::assertSame(
            self::URL,
            self::address($this->mark(self::ON, $this->widget(['class' => 'back', 'on_click' => $this->href]))),
            'widget button, location.href'
        );
        self::assertSame(
            self::URL,
            self::address($this->mark(self::ON, $this->widget(['class' => 'back', 'onclick' => $this->setLocation]))),
            'widget button, setLocation'
        );
        self::assertSame(
            self::URL,
            self::address($this->mark(self::ON, $this->ui(['class' => 'back', 'url' => self::URL]))),
            'UI button, location.href from its url'
        );
        self::assertSame(
            self::URL,
            self::address($this->mark(self::ON, $this->ui(['class' => 'back', 'path_url' => self::URL]))),
            'UI button, neither on_click nor url: location.href from getUrl()'
        );
        self::assertSame(
            self::URL,
            self::address($this->mark(self::ON, $this->ui(['class' => 'back', 'on_click' => $this->setLocation]))),
            'UI button, setLocation'
        );
        self::assertSame(
            '<script type="application/json" data-rustpack="back">"https:\/\/shop.test\/a\/b\/"</script>',
            $this->mark(self::ON, $this->ui(['class' => 'back', 'url' => self::URL])),
            'the mark as written'
        );
        self::assertSame(
            self::URL,
            self::address($this->mark(
                self::ON,
                $this->widget(['class' => 'action-secondary back scalable', 'on_click' => $this->href])
            )),
            'back among other classes'
        );
        self::assertSame(
            self::URL,
            self::address($this->mark(
                self::ON,
                $this->widget(['class' => 'back', 'on_click' => " window.location.href='" . self::URL . "' "])
            )),
            'window.location.href, spaces, no semicolon'
        );
        self::assertSame(
            self::URL,
            self::address($this->mark(
                self::ON,
                $this->widget(['class' => 'back', 'on_click' => "setLocation( '" . self::URL . "' );"])
            )),
            'setLocation with spaces and a semicolon'
        );
        $added = $this->mark(
            self::ON,
            $this->widget(['class' => 'back', 'on_click' => "setLocation('https://shop.test/a/?x=1&y=2')"])
        );
        self::assertSame(
            ['https://shop.test/a/?x=1&y=2', false],
            [self::address($added), str_contains($added, '&y')],
            'an address with a query and an ampersand is kept, written safely'
        );
    }

    public function testClassWithoutTheWordBackGetsNothing(): void
    {
        // A class without the word `back`: nothing.
        self::assertSame(
            '',
            $this->mark(self::ON, $this->widget(['class' => 'save primary', 'on_click' => $this->href])),
            'class save'
        );
        self::assertSame(
            '',
            $this->mark(self::ON, $this->widget(['class' => 'backup', 'on_click' => $this->href])),
            'class backup (not the word back)'
        );
        self::assertSame(
            '',
            $this->mark(self::ON, $this->widget(['class' => 'go-back', 'on_click' => $this->href])),
            'class go-back (not the word back)'
        );
        self::assertSame('', $this->mark(self::ON, $this->ui(['url' => self::URL])), 'no class');
    }

    public function testOtherClickCodeGetsNothing(): void
    {
        // Click code that is anything else than one navigation to a quoted address: nothing.
        $other = [
            'two statements' => "location.href = '" . self::URL . "'; doSomething();",
            'a statement before' => "save(); setLocation('" . self::URL . "')",
            'a function call' => "deleteConfirm('Are you sure?', '" . self::URL . "')",
            'a call as the address' => "setLocation(getBackUrl())",
            'a quote inside' => "location.href = 'https://shop.test/a'b/';",
            'a backslash inside' => "location.href = 'https://shop.test/a\\'b/';",
            'a double-quoted address' => 'location.href = "' . self::URL . '";',
            'a tag inside' => "location.href = 'https://shop.test/</script>';",
            'a space inside' => "location.href = 'https://shop.test/a b/';",
            'string concatenation' => "location.href = '" . self::URL . "' + id;",
            'empty address' => "location.href = '';",
            'no click code' => null,
        ];
        foreach ($other as $name => $code) {
            self::assertSame(
                '',
                $this->mark(self::ON, $this->widget(['class' => 'back', 'on_click' => $code])),
                'click code, ' . $name . ': nothing'
            );
        }
    }

    public function testSwitchOffDisabledOrAnotherBlockGetsNothing(): void
    {
        // Switch off, rustpack disabled, another block class: nothing.
        self::assertSame(
            '',
            $this->mark(
                [SelfCheck::XML_ADMIN_ENABLED => true],
                $this->widget(['class' => 'back', 'on_click' => $this->href])
            ),
            'switch off'
        );
        self::assertSame(
            '',
            $this->mark([SelfCheck::XML_PRERENDER => true], $this->ui(['class' => 'back', 'url' => self::URL])),
            'switch on, rustpack disabled'
        );
        // a block of no button class; asking it for click code would be a fatal error
        self::assertSame(
            '',
            $this->mark(self::ON, new DataObject(['class' => 'back', 'on_click' => $this->href])),
            'another block class'
        );
    }

    public function testRendererErrorLeavesTheButtonAsItWas(): void
    {
        // An error while writing the mark leaves the button as it was.
        self::assertSame(
            '',
            $this->mark(self::ON, $this->widget(['class' => 'back', 'on_click' => $this->href]), true),
            'renderer throws: nothing'
        );
    }
}
