<?php
declare(strict_types=1);

namespace Storeframe\Rustpack\Plugin;

use Magento\Framework\View\Page\Config\Renderer;
use Psr\Log\LoggerInterface;
use Storeframe\Rustpack\Model\PageState;
use Storeframe\Rustpack\Model\ResponseCheck;

/**
 * Storefront only (etc/frontend/di.xml). Writes the fallback.js tag directly behind the
 * `require.js` tag in the head as Magento rendered it, after the asset collection was grouped and
 * sorted, so its place does not depend on how other code arranged the page's assets. Magento has
 * no event at this point; this is an after-plugin on the head renderer. Acts only on a page that
 * got the storefront injection (Model/PageState), once. When the `require.js` tag is not found the
 * head is left as it is and the final-response check steps the page type back.
 */
class PlaceFallback
{
    /**
     * Constructor.
     *
     * @param PageState $pageState
     * @param ResponseCheck $responseCheck
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly PageState $pageState,
        private readonly ResponseCheck $responseCheck,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Writes the fallback.js tag directly behind the `require.js` tag of the rendered head.
     *
     * @param Renderer $subject
     * @param mixed $result
     * @return mixed
     */
    public function afterRenderAssets(Renderer $subject, $result)
    {
        $page = $this->pageState->get();
        if ($page === null || !is_string($result) || $result === '') {
            return $result;
        }
        try {
            foreach ($this->responseCheck->scripts($result)['scripts'] as $script) {
                $path = (string) strtok((string) ($script['attrs']['src'] ?? ''), '?#');
                if ($path !== '' && str_ends_with($path, '/' . $page['requirejs'])) {
                    if (!$this->pageState->claimPlacement()) {
                        return $result;
                    }
                    return substr($result, 0, $script['end']) . "\n" . $page['fallbackTag']
                        . substr($result, $script['end']);
                }
            }
        } catch (\Throwable $e) {
            $this->logger->error('rustpack: fallback.js not placed: ' . $e->getMessage());
        }
        return $result;
    }
}
