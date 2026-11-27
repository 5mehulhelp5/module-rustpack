<?php
declare(strict_types=1);

namespace Storeframe\Rustpack\Test\Unit\Observer\Fixture;

use Magento\Framework\App\Config\ScopeConfigInterface;

/**
 * The configuration of a Shop: a store-scope read takes the `path|store` value first, then the plain
 * path; every read is noted in Shop::$asked. It holds no defaults: an unset path is null.
 */
class ShopConfig implements ScopeConfigInterface
{
    /**
     * @param Shop $shop
     */
    public function __construct(private readonly Shop $shop)
    {
    }

    /**
     * @inheritdoc
     */
    public function isSetFlag($path, $scopeType = ScopeConfigInterface::SCOPE_TYPE_DEFAULT, $scopeCode = null)
    {
        return !empty($this->getValue($path, $scopeType, $scopeCode));
    }

    /**
     * @inheritdoc
     */
    public function getValue($path, $scopeType = ScopeConfigInterface::SCOPE_TYPE_DEFAULT, $scopeCode = null)
    {
        $this->shop->asked[] = [$path, $scopeType, $scopeCode];
        $store = $scopeType === 'store' ? ($scopeCode ?? $this->shop->store) : null;
        return $this->shop->config[$path . '|' . $store] ?? $this->shop->config[$path] ?? null;
    }
}
