<?php
declare(strict_types=1);

namespace Storeframe\Rustpack\Plugin;

use Magento\Framework\App\FrontControllerInterface;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\RequestInterface;
use Psr\Log\LoggerInterface;
use Storeframe\Rustpack\Model\PrerenderGuard;
use Storeframe\Rustpack\Model\PrerenderMessages;
use Storeframe\Rustpack\Model\SelfCheck;

/**
 * Switch rustpack/admin/prerender (admin, etc/adminhtml/di.xml). Around the whole admin request:
 * before the front controller matches an action and runs the predispatch observers (in no fixed
 * order, the guard among them), a request the browser marks as a prerender has its waiting
 * messages remembered; after it, a refused one gets back what waited before. Any other request,
 * or the switch off: two header reads at most, no session and no message is touched. Nothing here
 * can throw: a failure only means the guard refuses; one while settling is logged.
 */
class PrerenderSnapshot
{
    /**
     * @param SelfCheck $selfCheck
     * @param PrerenderGuard $guard
     * @param PrerenderMessages $messages
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly SelfCheck $selfCheck,
        private readonly PrerenderGuard $guard,
        private readonly PrerenderMessages $messages,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Remember the waiting messages of a prerender request before the front controller dispatches it.
     *
     * @param FrontControllerInterface $subject
     * @param RequestInterface $request
     * @return void
     */
    public function beforeDispatch(FrontControllerInterface $subject, RequestInterface $request): void
    {
        try {
            if (!$request instanceof HttpRequest) {
                return;
            }
            $header = static fn(string $name): ?string => is_string($v = $request->getHeader($name)) ? $v : null;
            if ($this->guard->isPrerender($header('Sec-Purpose'), $header('Sec-Fetch-Dest'))
                && $this->selfCheck->isPrerenderEnabled()
            ) {
                $this->messages->snapshot();
            }
        } catch (\Throwable $e) {
            return; // no snapshot: the guard takes its own, or refuses
        }
    }

    /**
     * Settle the remembered messages after the front controller dispatched the request.
     *
     * @param FrontControllerInterface $subject
     * @param mixed $result
     * @return mixed
     */
    public function afterDispatch(FrontControllerInterface $subject, $result)
    {
        try {
            $this->messages->settle();
        } catch (\Throwable $e) {
            // the answer goes out as it is
            try {
                $this->logger->error('rustpack: prerender messages not settled: ' . $e->getMessage());
            } catch (\Throwable $logFailure) {
                // a log that cannot be written must not fail the request either
                unset($logFailure);
            }
        }
        return $result;
    }
}
