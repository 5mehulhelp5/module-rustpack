<?php
declare(strict_types=1);

namespace Storeframe\Rustpack\Test\Unit\Observer\Fixture;

use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\State;
use Magento\Framework\App\View\Deployment\Version\StorageInterface;
use Magento\Framework\Filesystem;
use Storeframe\Rustpack\Model\SelfCheck;

/**
 * The self-check of a Shop: its deploy version and a checked manifest built from its flags (core plus
 * the handles `page_one` and `page_two`, for the shop's two contexts only), with no files on disk.
 * The settings the admin depends on always hold; the storefront settings are read as in production.
 */
class ShopSelfCheck extends SelfCheck
{
    /**
     * @param Shop $shop
     * @param ScopeConfigInterface $scopeConfig
     * @param State $appState
     * @param Filesystem $filesystem
     * @param StorageInterface $versionStorage
     * @param CacheInterface $cache
     */
    public function __construct(
        private readonly Shop $shop,
        ScopeConfigInterface $scopeConfig,
        State $appState,
        Filesystem $filesystem,
        StorageInterface $versionStorage,
        CacheInterface $cache
    ) {
        parent::__construct($scopeConfig, $appState, $filesystem, $versionStorage, $cache);
    }

    /**
     * @inheritdoc
     */
    public function settingsProblem(): ?string
    {
        return null;
    }

    /**
     * @inheritdoc
     */
    public function deployedVersion(): string
    {
        return $this->shop->version;
    }

    /**
     * @inheritdoc
     */
    public function verifiedContext(string $context): array
    {
        $this->shop->manifestReads++;
        return $this->context($context);
    }

    /**
     * @inheritdoc
     */
    public function context(string $context, bool $useCache = true): array
    {
        if ($this->shop->real !== null) {
            return $this->shop->real;
        }
        $ext = $this->shop->min ? '.min.js' : '.js';
        $bundle = static fn(string $name, array $ids): array => [
            'id' => 'rustpack/' . $name,
            'file' => $name . $ext,
            'modules' => $ids,
            'paths' => [],
        ];
        return [
            'ok' => in_array($context, [Shop::CONTEXT, Shop::ADMIN_CONTEXT], true),
            'version' => $this->shop->version,
            'requirejs' => 'requirejs/require' . $ext,
            'fallback' => $this->shop->fallbackDeployed,
            'core' => $bundle('core.aaaa', ['jquery', 'underscore']),
            'handles' => [
                'page_one' => $bundle('page_one.bbbb', ['one/a']),
                'page_two' => $bundle('page_two.cccc', ['two/a']),
            ],
            'features' => ['preload' => $this->shop->preload, 'idle_prefetch' => true],
            'index' => true,
            'transforms' => [],
        ];
    }
}
