<?php
declare(strict_types=1);

namespace Storeframe\Rustpack\Controller\Adminhtml\Report;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Storeframe\Rustpack\Model\ErrorCounter;
use Storeframe\Rustpack\Model\SelfCheck;

/**
 * Admin report endpoint of fallback.js: POST only, a logged-in admin whose role has any admin
 * resource (the default ADMIN_RESOURCE, Magento_Backend::admin) and its form key, all checked by the
 * backend action before dispatch. A fallback event goes to the error counter,
 * which counts fixed keys only. The request text is never echoed, and stored only as ids found
 * in the current manifest.
 */
class Index extends Action implements HttpPostActionInterface
{
    public function __construct(
        Context $context,
        private readonly JsonFactory $jsonFactory,
        private readonly ErrorCounter $counter,
        private readonly SelfCheck $selfCheck
    ) {
        parent::__construct($context);
    }

    public function execute(): Json
    {
        $request = $this->getRequest();
        $text = static fn($v): string => is_string($v) ? $v : '';
        $counted = $this->selfCheck->isAdminEnabled() && $this->counter->record(
            $text($request->getPost('ctx')),
            $text($request->getPost('bundle')),
            $text($request->getPost('trigger')),
            $request->getPost('ids')
        );
        return $this->jsonFactory->create()->setData(['counted' => $counted]);
    }
}
