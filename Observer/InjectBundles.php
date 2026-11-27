<?php
declare(strict_types=1);

namespace Storeframe\Rustpack\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\View\Element\AbstractBlock;
use Psr\Log\LoggerInterface;
use Storeframe\Rustpack\Model\Inject\Injector;
use Storeframe\Rustpack\Model\SelfCheck;

/**
 * Admin (etc/adminhtml/events.xml) and storefront (etc/frontend/events.xml): after the `require.js`
 * block renders, appends what Model/Inject/Injector.php returns for the page, while rustpack is
 * switched on for the admin or the storefront. A failing injection is logged and adds nothing.
 */
class InjectBundles implements ObserverInterface
{
    /**
     * @param SelfCheck $selfCheck
     * @param LoggerInterface $logger
     * @param Injector $injector
     */
    public function __construct(
        private readonly SelfCheck $selfCheck,
        private readonly LoggerInterface $logger,
        private readonly Injector $injector
    ) {
    }

    /**
     * @inheritdoc
     */
    public function execute(Observer $observer): void
    {
        $block = $observer->getEvent()->getData('block');
        if (!$block instanceof AbstractBlock || $block->getNameInLayout() !== 'require.js') {
            return;
        }
        if (!$this->selfCheck->isAdminEnabled() && !$this->selfCheck->isStorefrontEnabled()) {
            return;
        }
        try {
            $script = $this->injector->inject($block);
        } catch (\Throwable $e) {
            $this->logger->error('rustpack: injection skipped: ' . $e->getMessage());
            return;
        }
        if ($script !== null) {
            $transport = $observer->getEvent()->getData('transport');
            $transport->setData('html', (string) $transport->getData('html') . $script);
        }
    }
}
