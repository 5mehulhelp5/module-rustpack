<?php
declare(strict_types=1);

namespace Storeframe\Rustpack\Plugin;

use Magento\Deploy\Service\DeployStaticContent;
use Storeframe\Rustpack\Model\Build\BundleBuilder;

/**
 * After Magento's static content deploy: starts the rustpack build (Model/Build/BundleBuilder.php)
 * with the options of the deploy. Never fails the deploy.
 */
class BuildBundles
{
    /**
     * Constructor.
     *
     * @param BundleBuilder $bundleBuilder
     */
    public function __construct(private readonly BundleBuilder $bundleBuilder)
    {
    }

    /**
     * Runs the build after Magento's static content deploy and returns its result unchanged.
     *
     * @param DeployStaticContent $subject
     * @param mixed $result
     * @param array<string,mixed> $options
     * @return mixed
     */
    public function afterDeploy(DeployStaticContent $subject, $result, array $options)
    {
        $this->bundleBuilder->build($options);
        return $result;
    }
}
