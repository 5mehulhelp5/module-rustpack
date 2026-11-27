<?php
declare(strict_types=1);

namespace Storeframe\Rustpack\Model;

use Magento\Framework\ObjectManager\ResetAfterRequestInterface;

/**
 * What the storefront injection wrote into the page of the current request, for the two steps that
 * come after it: placing fallback.js in the rendered head and checking the final response.
 * Empty on every request that got no injection (and always in the admin).
 */
class PageState implements ResetAfterRequestInterface
{
    /** @var array<string, mixed>|null */
    private ?array $page = null;

    private bool $placed = false;

    /**
     * @param array<string, mixed> $page context, store, page (manifest key), bundles (id => ids),
     *     requirejs / config (file names below the context), fallback (path below the context),
     *     fallbackTag (the rendered script tag)
     */
    public function set(array $page): void
    {
        $this->page = $page;
        $this->placed = false;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function get(): ?array
    {
        return $this->page;
    }

    /** True once: the fallback tag is written into the head a single time. */
    public function claimPlacement(): bool
    {
        if ($this->page === null || $this->placed) {
            return false;
        }
        return $this->placed = true;
    }

    public function _resetState(): void
    {
        $this->page = null;
        $this->placed = false;
    }
}
