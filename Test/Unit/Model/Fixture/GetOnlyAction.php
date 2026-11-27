<?php
declare(strict_types=1);

namespace Storeframe\Rustpack\Test\Unit\Model\Fixture;

use Magento\Framework\App\Action\HttpGetActionInterface;

/**
 * A GET-only action that also carries an interface that has nothing to do with HTTP methods; a test
 * extends it to get an action whose method interface comes from a parent class.
 */
class GetOnlyAction implements HttpGetActionInterface, \Stringable
{
    /**
     * @inheritdoc
     */
    public function execute()
    {
        return null;
    }

    /**
     * @inheritdoc
     */
    public function __toString(): string
    {
        return self::class;
    }
}
