<?php
declare(strict_types=1);

namespace Storeframe\Rustpack\Controller\Adminhtml\Report;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\Http as HttpRequest;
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
    /**
     * Constructor.
     *
     * @param Context $context
     * @param JsonFactory $jsonFactory
     * @param ErrorCounter $counter
     * @param SelfCheck $selfCheck
     */
    public function __construct(
        Context $context,
        private readonly JsonFactory $jsonFactory,
        private readonly ErrorCounter $counter,
        private readonly SelfCheck $selfCheck
    ) {
        parent::__construct($context);
    }

    /**
     * @inheritdoc
     */
    public function execute(): Json
    {
        $request = $this->getRequest();
        // an admin request is always the HTTP one; anything else has no POST fields
        $post = static fn(string $name) => $request instanceof HttpRequest
            ? $request->getPost($name)
            : null;
        $text = static fn($v): string => is_string($v) ? $v : '';
        $counted = $this->selfCheck->isAdminEnabled() && $this->counter->record(
            $text($post('ctx')),
            $text($post('bundle')),
            $text($post('trigger')),
            $post('ids')
        );
        return $this->jsonFactory->create()->setData(['counted' => $counted]);
    }
}
