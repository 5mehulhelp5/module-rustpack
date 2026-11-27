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
 * Admin report endpoint of fallback.js: POST only, any logged-in admin session and its form key
 * (checked by the backend action before dispatch). A fallback event goes to the error counter,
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

    /**
     * Any logged-in admin may report: login is enforced by the backend authentication before
     * dispatch, the form key by the backend action; the endpoint only increments fixed counters,
     * so a role restriction would only undercount.
     */
    protected function _isAllowed(): bool
    {
        return true;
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
