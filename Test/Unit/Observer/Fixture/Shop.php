<?php
declare(strict_types=1);

namespace Storeframe\Rustpack\Test\Unit\Observer\Fixture;

/**
 * One shop: configuration, cache and step-backs live across its requests; each request gets its own
 * page state, as in Magento. Plain state; StorefrontInjectionTest builds the services around it.
 */
class Shop
{
    /** The storefront context the deploy built bundles for. */
    public const CONTEXT = 'frontend/Acme/store/en_US';

    /** The admin context the deploy built bundles for. */
    public const ADMIN_CONTEXT = 'adminhtml/Acme/backend/en_US';

    /** @var array<string, mixed> config path, or `path|store`, => value */
    public array $config = [];

    /** @var array<string, string> */
    public array $cacheData = [];

    /** @var string */
    public string $version = '7';

    /** @var string */
    public string $store = 'nl';

    /** @var bool */
    public bool $min = true;

    /** @var bool */
    public bool $fallbackDeployed = true;

    /** @var bool */
    public bool $preload = true;

    /** @var array<string, string> SRI hashes by path; any hash also puts the integrity script on the page */
    public array $hashes = [];

    /** @var string[] */
    public array $log = [];

    /** @var list<array{0: string, 1: mixed, 2: mixed}> isSetFlag / getValue calls */
    public array $asked = [];

    /** @var array<string, mixed>|null a checked manifest of real size (cost measurement only) */
    public ?array $real = null;

    /** @var int How often the whole manifest was read and checked. */
    public int $manifestReads = 0;

    /** @var bool Another request holds the lock. */
    public bool $locked = false;

    /** @var string Magento's mode (State::MODE_*). */
    public string $mode = 'production';

    /** @var bool The full_page cache type is enabled. */
    public bool $fullPageCache = false;

    /** @var bool The page's layout is cacheable (the full page cache may store it). */
    public bool $cacheable = true;

    /** @var int How often the cache state was read. */
    public int $cacheStateReads = 0;

    /**
     * Forgets the cached page entries (as a cache flush does), keeps the step-backs.
     *
     * @return void
     */
    public function flushPages(): void
    {
        $this->cacheData = array_filter(
            $this->cacheData,
            static fn(string $k): bool => !str_starts_with($k, 'storeframe_rustpack_page_'),
            ARRAY_FILTER_USE_KEY
        );
    }
}
