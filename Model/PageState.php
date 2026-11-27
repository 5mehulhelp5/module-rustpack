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

    /** @var bool */
    private bool $placed = false;

    /**
     * Stores what the injection wrote into the page.
     *
     * @param array<string,mixed> $page context, store, page (manifest key), bundles (id => ids),
     *     requirejs / config (file names below the context), fallback (path below the context),
     *     fallbackTag (the rendered script tag)
     * @return void
     */
    public function set(array $page): void
    {
        $this->page = $page;
        $this->placed = false;
    }

    /**
     * What the injection wrote into the page, or null.
     *
     * @return array<string, mixed>|null
     */
    public function get(): ?array
    {
        return $this->page;
    }

    /**
     * True once: the fallback tag is written into the head a single time.
     *
     * @return bool
     */
    public function claimPlacement(): bool
    {
        if ($this->page === null || $this->placed) {
            return false;
        }
        return $this->placed = true;
    }

    /**
     * @inheritdoc
     */
    public function _resetState(): void
    {
        $this->page = null;
        $this->placed = false;
    }
}
