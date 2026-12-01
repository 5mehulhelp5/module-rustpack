<?php
declare(strict_types=1);

namespace Storeframe\Rustpack\Test\Unit\Plugin;

use Magento\Framework\View\Asset\File\FallbackContext;
use Magento\Framework\View\Asset\Repository as AssetRepository;
use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponent\ContentType\ContentTypeFactory;
use Magento\Framework\View\Element\UiComponent\DataProvider\DataProviderInterface;
use Magento\Ui\Component\Listing;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Storeframe\Rustpack\Model\SelfCheck;
use Storeframe\Rustpack\Plugin\GridDataOnce;

/**
 * Plugin/GridDataOnce.php: the master switch and the feature's own switch are read before the
 * context is checked, so a page with the feature off costs no check; the answer is the same as when
 * the context was checked first.
 */
class GridDataOnceTest extends TestCase
{
    /**
     * Whether the feature applies to a stock listing, and how often the context was checked.
     *
     * @param bool $admin
     * @param bool $switch
     * @param bool $applied
     * @return array{0: bool, 1: int}
     */
    private function applies(bool $admin, bool $switch, bool $applied): array
    {
        $selfCheck = $this->getMockBuilder(SelfCheck::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['isAdminEnabled', 'switches', 'settingsProblem', 'context'])
            ->getMock();
        $selfCheck->method('isAdminEnabled')->willReturn($admin);
        $selfCheck->method('switches')->willReturn(
            array_replace(array_fill_keys(SelfCheck::TRANSFORMS, true), [GridDataOnce::NAME => $switch])
        );
        $selfCheck->method('settingsProblem')->willReturn(null);
        $checks = 0;
        $selfCheck->method('context')->willReturnCallback(static function () use (&$checks, $applied): array {
            $checks++;
            return ['ok' => true, 'transforms' => [GridDataOnce::NAME => ['applied' => $applied]]];
        });
        $static = $this->createStub(FallbackContext::class);
        $static->method('getPath')->willReturn('adminhtml/Magento/backend/en_US');
        $assets = $this->createStub(AssetRepository::class);
        $assets->method('getStaticViewFileContext')->willReturn($static);
        $provider = $this->createStub(DataProviderInterface::class);
        $provider->method('getConfigData')->willReturn(['component' => GridDataOnce::PROVIDER]);
        $context = $this->createStub(ContextInterface::class);
        $context->method('getDataProvider')->willReturn($provider);
        $plugin = new GridDataOnce($selfCheck, $assets, $this->createStub(LoggerInterface::class));
        $listing = new Listing($context, [], [], $this->createStub(ContentTypeFactory::class));
        return [$plugin->applies($listing), $checks];
    }

    public function testSwitchesAreReadBeforeTheContextIsChecked(): void
    {
        $seen = [];
        foreach ([true, false] as $admin) {
            foreach ([true, false] as $switch) {
                foreach ([true, false] as $applied) {
                    $seen[sprintf('admin %d switch %d applied %d', $admin, $switch, $applied)]
                        = $this->applies($admin, $switch, $applied);
                }
            }
        }
        self::assertSame(
            [
                'admin 1 switch 1 applied 1' => [true, 1],
                'admin 1 switch 1 applied 0' => [false, 1],
                'admin 1 switch 0 applied 1' => [false, 0],
                'admin 1 switch 0 applied 0' => [false, 0],
                'admin 0 switch 1 applied 1' => [false, 0],
                'admin 0 switch 1 applied 0' => [false, 0],
                'admin 0 switch 0 applied 1' => [false, 0],
                'admin 0 switch 0 applied 0' => [false, 0],
            ],
            $seen,
            'new: the feature acts only when switched on and applied (as before); switched off, no context check'
        );
    }
}
