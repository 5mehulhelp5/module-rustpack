<?php
declare(strict_types=1);

namespace Storeframe\Rustpack\Test\Unit\Plugin\Fixture;

use Magento\Framework\Message\Collection;

/**
 * Core's message collection that counts its clear() calls and can be made to fail on one.
 */
class CountingMessageCollection extends Collection
{
    /** @var int */
    public int $cleared = 0;

    /** @var bool */
    public bool $clearThrows = false;

    /**
     * @inheritdoc
     */
    public function clear()
    {
        $this->cleared++;
        if ($this->clearThrows) {
            throw new \RuntimeException('collection not writable');
        }
        return parent::clear();
    }
}
