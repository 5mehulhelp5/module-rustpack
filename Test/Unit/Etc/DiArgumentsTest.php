<?php
declare(strict_types=1);

namespace Storeframe\Rustpack\Test\Unit\Etc;

use PHPUnit\Framework\TestCase;

/**
 * Every constructor argument the module's di.xml files set on one of the module's own classes names
 * a parameter of that class's constructor, and an object argument (or the class its `\Proxy` stands
 * for) fits the parameter's type. Magento ignores an argument whose name matches no parameter, so a
 * renamed or moved parameter would silently get the default object instead. Also: the wiring the
 * module needs is there (the storefront must never create the admin URL model; starting bin/magento
 * must create no build collaborators; a production build never creates the developer-mode publisher;
 * that publisher links source files as Magento's developer mode does), and every observer and plugin
 * class the XML names exists.
 */
class DiArgumentsTest extends TestCase
{
    private const OWN = 'Storeframe\\Rustpack\\';

    /** Virtual types of Magento's app/etc/di.xml the module names, with the class each one is. */
    private const MAGENTO_VIRTUAL_TYPES = [
        'developerPublisher' => 'Magento\\Framework\\App\\View\\Asset\\Publisher',
    ];

    public function testEveryArgumentNamesAConstructorParameter(): void
    {
        $etc = dirname(__DIR__, 3) . '/etc';
        $set = [];
        $stale = [];
        foreach (['di.xml', 'frontend/di.xml', 'adminhtml/di.xml'] as $file) {
            $xml = simplexml_load_file($etc . '/' . $file);
            self::assertNotFalse($xml, $file . ' is readable XML');
            foreach ($xml->xpath('/config/type[arguments]') ?: [] as $type) {
                $class = (string) $type['name'];
                if (!str_starts_with($class, self::OWN)) {
                    continue;
                }
                $constructor = (new \ReflectionClass($class))->getConstructor();
                $params = [];
                foreach ($constructor ? $constructor->getParameters() : [] as $param) {
                    $named = $param->getType();
                    $params[$param->getName()] = $named instanceof \ReflectionNamedType ? $named->getName() : '';
                }
                foreach ($type->arguments->argument as $argument) {
                    $name = (string) $argument['name'];
                    $set[] = $file . ' ' . $class . ' $' . $name;
                    if (!isset($params[$name])) {
                        $stale[] = $file . ' ' . $class . ' $' . $name . ': no such parameter';
                        continue;
                    }
                    $xsiType = (string) $argument->attributes('http://www.w3.org/2001/XMLSchema-instance')['type'];
                    $object = preg_replace('/\\\\Proxy$/', '', trim((string) $argument));
                    $object = self::MAGENTO_VIRTUAL_TYPES[$object] ?? $object;
                    if ($xsiType === 'object' && !is_a((string) $object, $params[$name], true)) {
                        $stale[] = $file . ' ' . $class . ' $' . $name . ': ' . $object . ' is no ' . $params[$name];
                    }
                }
            }
        }
        self::assertNotEmpty($set, 'the module sets constructor arguments');
        self::assertSame([], $stale, 'every di.xml argument names a constructor parameter of its class');
    }

    public function testRequiredWiringIsSet(): void
    {
        $etc = dirname(__DIR__, 3) . '/etc';
        $wiring = [
            'frontend/di.xml Storeframe\Rustpack\Model\Inject\Injector $backendUrl'
                => 'Magento\Backend\Model\UrlInterface\Proxy',
            'di.xml Storeframe\Rustpack\Console\Command\Build $bundleBuilder'
                => 'Storeframe\Rustpack\Model\Build\BundleBuilder\Proxy',
            'di.xml Storeframe\Rustpack\Model\Build\BundleBuilder $sourcePublisher'
                => 'Storeframe\Rustpack\Model\Build\SourcePublisher\Proxy',
            'di.xml Storeframe\Rustpack\Model\Build\SourcePublisher $publisher' => 'developerPublisher',
        ];
        $found = [];
        foreach ($wiring as $key => $object) {
            [$file, $class, $name] = explode(' ', $key);
            $xml = simplexml_load_file($etc . '/' . $file);
            $nodes = $xml === false ? [] : ($xml->xpath(sprintf(
                '/config/type[@name="%s"]/arguments/argument[@name="%s"]',
                $class,
                substr($name, 1)
            )) ?: []);
            $found[$key] = isset($nodes[0]) ? trim((string) $nodes[0]) : null;
        }
        self::assertSame($wiring, $found, 'the Proxy arguments the module needs are set where they belong');
    }

    public function testEveryObserverAndPluginClassExists(): void
    {
        $etc = dirname(__DIR__, 3) . '/etc';
        $named = [];
        $missing = [];
        $files = array_merge(
            glob($etc . '/{,*/}events.xml', GLOB_BRACE) ?: [],
            glob($etc . '/{,*/}di.xml', GLOB_BRACE) ?: []
        );
        foreach ($files as $path) {
            $xml = simplexml_load_file($path);
            self::assertNotFalse($xml, basename(dirname($path)) . '/' . basename($path) . ' is readable XML');
            $classes = [...($xml->xpath('//observer/@instance') ?: []), ...($xml->xpath('//plugin/@type') ?: [])];
            foreach ($classes as $attribute) {
                $class = (string) $attribute;
                $named[] = $class;
                if (!class_exists($class)) {
                    $missing[] = substr($path, strlen($etc) + 1) . ' ' . $class;
                }
            }
        }
        self::assertGreaterThanOrEqual(10, count($named), 'the module names its observers and plugins');
        self::assertSame([], $missing, 'every observer instance and plugin type is an existing class');
    }
}
