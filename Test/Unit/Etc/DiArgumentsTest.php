<?php
declare(strict_types=1);

namespace Storeframe\Rustpack\Test\Unit\Etc;

use PHPUnit\Framework\TestCase;

/**
 * Every constructor argument the module's di.xml files set on one of the module's own classes names
 * a parameter of that class's constructor, and an object argument (or the class its `\Proxy` stands
 * for) fits the parameter's type. Magento ignores an argument whose name matches no parameter, so a
 * renamed or moved parameter would silently get the default object instead.
 */
class DiArgumentsTest extends TestCase
{
    private const OWN = 'Storeframe\\Rustpack\\';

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
                    if ($xsiType === 'object' && !is_a((string) $object, $params[$name], true)) {
                        $stale[] = $file . ' ' . $class . ' $' . $name . ': ' . $object . ' is no ' . $params[$name];
                    }
                }
            }
        }
        self::assertNotEmpty($set, 'the module sets constructor arguments');
        self::assertSame([], $stale, 'every di.xml argument names a constructor parameter of its class');
    }
}
