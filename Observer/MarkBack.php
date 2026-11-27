<?php
declare(strict_types=1);

namespace Storeframe\Rustpack\Observer;

use Magento\Backend\Block\Widget\Button as WidgetButton;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\View\Helper\SecureHtmlRenderer;
use Magento\Ui\Component\Control\Button as UiButton;
use Storeframe\Rustpack\Model\SelfCheck;

/**
 * Switch rustpack/admin/prerender. Magento writes a button's click code into a separate script,
 * so the page's markup does not say where Back goes. For a button of one of the two core button
 * blocks that has the class `back` and whose click code is nothing but one navigation to a quoted
 * address, this writes that address behind the button as inert JSON for fallback.js. Any other
 * button, or any other click code, gets nothing. The button itself is not changed.
 */
class MarkBack implements ObserverInterface
{
    private const NAVIGATION = '#^\s*(?:(?:window\.)?location\.href\s*=\s*|setLocation\(\s*)'
        . '\'([^\'\\\\<>\s]+)\'\s*\)?\s*;?\s*\z#';

    /**
     * @param SelfCheck $selfCheck
     * @param SecureHtmlRenderer $secureRenderer
     */
    public function __construct(
        private readonly SelfCheck $selfCheck,
        private readonly SecureHtmlRenderer $secureRenderer
    ) {
    }

    /**
     * @inheritdoc
     */
    public function execute(Observer $observer): void
    {
        $block = $observer->getEvent()->getData('block');
        if (!($block instanceof WidgetButton || $block instanceof UiButton)
            || !$this->selfCheck->isPrerenderEnabled()
        ) {
            return;
        }
        try {
            if (!preg_match('#(?:^|\s)back(?:\s|\z)#', (string) $block->getData('class'))
                || !preg_match(self::NAVIGATION, (string) $block->getOnClick(), $m)
            ) {
                return;
            }
            $json = json_encode(
                $m[1],
                JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR
            );
            $transport = $observer->getEvent()->getData('transport');
            $transport->setData('html', (string) $transport->getData('html')
                . $this->secureRenderer->renderTag(
                    'script',
                    ['type' => 'application/json', 'data-rustpack' => 'back'],
                    $json,
                    false
                ));
        } catch (\Throwable $e) {
            return; // no mark: the page is as without the switch
        }
    }
}
