<?php
declare(strict_types=1);

namespace Storeframe\Rustpack\Model;

use Magento\Framework\App\Cache\StateInterface as CacheState;
use Magento\Framework\View\LayoutInterface;

/**
 * Outside production mode, the full page cache (built-in or Varnish) would keep a page with the
 * bundle links it had when it was stored: the check of the bundles' source files runs only when
 * Magento renders the page, so an edited script stayed hidden behind a stored page. While that cache
 * type is enabled, a page the cache may store (its layout is cacheable) gets no bundles; pages it
 * never stores (checkout, customer account, admin) keep them. In production mode nothing here acts:
 * the mode is asked first and the cache state is never read.
 */
class DevPageCache
{
    /** The full page cache type (Magento\PageCache\Model\Cache\Type::TYPE_IDENTIFIER). */
    public const CACHE_TYPE = 'full_page';

    public const WARNING = 'developer mode with full_page cache on: cacheable pages load files the normal way;'
        . ' turn the page cache off while editing JS';

    /**
     * @param SelfCheck $selfCheck
     * @param CacheState $cacheState
     */
    public function __construct(
        private readonly SelfCheck $selfCheck,
        private readonly CacheState $cacheState
    ) {
    }

    /**
     * True outside production mode while the full page cache type is enabled.
     *
     * @return bool
     */
    public function isOn(): bool
    {
        return $this->selfCheck->developerMode() && $this->cacheState->isEnabled(self::CACHE_TYPE);
    }

    /**
     * True when the page of `$layout` gets no bundles: outside production mode, with the full page
     * cache on, a page the cache may store.
     *
     * @param LayoutInterface $layout
     * @return bool
     */
    public function keepsBundlesOff(LayoutInterface $layout): bool
    {
        return $this->isOn() && $layout->isCacheable();
    }
}
