<?php
declare(strict_types=1);

namespace Storeframe\Rustpack\Test\Unit\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\View\Design\Theme\ThemeProviderInterface;
use Magento\Framework\View\Design\ThemeInterface;
use Magento\Framework\View\DesignInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Storeframe\Rustpack\Model\InUse;

/**
 * Model/InUse.php: which themes and languages count as in use, and when the answer is "not known".
 * One shop is held in the test's properties (configuration, store views, themes and tables); the
 * stubs read them when called, so a change after `inUse()` reaches an InUse built before it.
 */
class InUseTest extends TestCase
{
    /** @var array<string, mixed> config path, or `path|store id`, => value */
    private array $config = [];

    /** @var array<int, string> store view id => code */
    private array $stores = [];

    /** @var array<int, array{0: string, 1: string}> theme id => [area, Vendor/theme] */
    private array $themes = [];

    /** @var array<string, string> area => the area's default theme, as DI configures it */
    private array $defaults = [];

    /** @var array<string, list<array<string, mixed>>> tables as arrays of rows */
    private array $tables = [];

    /** @var bool whether the database cannot be reached */
    private bool $broken = false;

    /** @var string[] the tables read, in order */
    private array $queried = [];

    /** @var \SplObjectStorage<Select, \stdClass> what each select names: table, joined, columns, where */
    private \SplObjectStorage $selects;

    protected function setUp(): void
    {
        $this->config = [];
        $this->stores = [1 => 'nl', 2 => 'de'];
        $this->themes = [
            4 => ['frontend', 'Acme/store'],
            5 => ['frontend', 'Acme/phone'],
            6 => ['frontend', 'Acme/season'],
            7 => ['frontend', 'Acme/landing'],
            8 => ['frontend', 'Acme/gift'],
            9 => ['adminhtml', 'Acme/backend'],
        ];
        $this->defaults = ['frontend' => 'Acme/base', 'adminhtml' => 'Acme/backend'];
        $this->tables = [];
        $this->broken = false;
        $this->queried = [];
        $this->selects = new \SplObjectStorage();
    }

    /**
     * An InUse over stubs of the shop in the test's properties.
     *
     * @return InUse
     */
    private function inUse(): InUse
    {
        $config = $this->createStub(ScopeConfigInterface::class);
        $value = function ($path, $scopeType = 'default', $scopeCode = null) {
            return $this->config[$path . '|' . $scopeCode] ?? $this->config[$path] ?? null;
        };
        $config->method('getValue')->willReturnCallback($value);
        $config->method('isSetFlag')->willReturnCallback(
            static function ($path, $scopeType = 'default', $scopeCode = null) use ($value): bool {
                return !empty($value($path, $scopeType, $scopeCode));
            }
        );
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStores')->willReturnCallback(function (): array {
            $list = [];
            foreach ($this->stores as $id => $code) {
                $store = $this->createStub(StoreInterface::class);
                $store->method('getId')->willReturn($id);
                $store->method('getCode')->willReturn($code);
                $list[] = $store;
            }
            return $list;
        });
        $themes = $this->createStub(ThemeProviderInterface::class);
        $themes->method('getThemeById')->willReturnCallback(function ($themeId) {
            [$area, $path] = $this->themes[$themeId] ?? [null, null];
            $theme = $this->createStub(ThemeInterface::class);
            $theme->method('getArea')->willReturn($area);
            $theme->method('getThemePath')->willReturn($path);
            return $theme;
        });
        // as Magento's design model answers: the store view's theme, or else the area's default
        $design = $this->createStub(DesignInterface::class);
        $design->method('getConfigurationDesignTheme')->willReturnCallback(
            function ($area = null, array $params = []) {
                $theme = $area === 'frontend'
                    ? ($this->config['design/theme/theme_id|' . ($params['store'] ?? '')] ?? null)
                    : null;
                return $theme ?: $this->defaults[$area];
            }
        );
        return new InUse($config, $stores, $this->resource(), $themes, $design);
    }

    /**
     * A resource connection over the tables in `$this->tables`: a select is the table, its columns
     * and its conditions.
     *
     * @return ResourceConnection
     */
    private function resource(): ResourceConnection
    {
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('isTableExists')->willReturnCallback(
            fn($table, $schemaName = null): bool => isset($this->tables[$table])
        );
        $connection->method('tableColumnExists')->willReturnCallback(
            fn($table, $column, $schemaName = null): bool => array_key_exists($column, $this->tables[$table][0] ?? [])
        );
        $connection->method('select')->willReturnCallback(fn(): Select => $this->select());
        $connection->method('fetchAll')->willReturnCallback(
            fn($select, $bind = [], $fetchMode = null): array => $this->rows($select)
        );
        $connection->method('fetchCol')->willReturnCallback(
            fn($select, $bind = []): array => array_values(array_unique(
                array_map(static fn(array $r) => current($r), $this->rows($select)),
                SORT_REGULAR
            ))
        );
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getTableName')->willReturnArgument(0);
        $resource->method('getConnection')->willReturnCallback(function () use ($connection): AdapterInterface {
            if ($this->broken) {
                throw new \RuntimeException('no database');
            }
            return $connection;
        });
        return $resource;
    }

    /**
     * A select that records its table, joined table, columns and conditions.
     *
     * @return Select
     */
    private function select(): Select
    {
        $state = (object) ['table' => '', 'joined' => '', 'columns' => [], 'where' => []];
        $select = $this->createStub(Select::class);
        $select->method('distinct')->willReturn($select);
        $select->method('from')->willReturnCallback(
            static function ($name, $cols = '*', $schema = null) use ($state, $select): Select {
                $state->table = is_array($name) ? (string) current($name) : $name;
                $state->columns = $cols;
                return $select;
            }
        );
        $select->method('join')->willReturnCallback(
            static function ($name, $cond, $cols = '*', $schema = null) use ($state, $select): Select {
                $state->joined = (string) current($name);
                $state->columns = array_merge($state->columns, $cols);
                return $select;
            }
        );
        $select->method('where')->willReturnCallback(
            static function ($cond, $value = null, $type = null) use ($state, $select): Select {
                $state->where[] = [$cond, $value];
                return $select;
            }
        );
        $this->selects[$select] = $state;
        return $select;
    }

    /**
     * The rows a recorded select gives over `$this->tables`; notes the table as read.
     *
     * @param Select $select
     * @return list<array<string, mixed>>
     */
    private function rows(Select $select): array
    {
        $q = $this->selects[$select];
        $this->queried[] = $q->table;
        $rows = [];
        foreach ($this->tables[$q->table] as $row) {
            foreach ($q->where as [$condition, $value]) {
                $column = preg_replace('#^[a-z]\.#', '', (string) strtok($condition, ' '));
                if (str_contains($condition, 'IS NOT NULL')
                    ? $row[$column] === null
                    : (string) $row[$column] !== (string) $value
                ) {
                    continue 2;
                }
            }
            if ($q->joined !== '') {
                foreach ($this->tables[$q->joined] as $other) {
                    if ($other['entity_type_id'] === $row['entity_type_id']) {
                        $row += $other;
                    }
                }
            }
            $rows[] = array_intersect_key($row, array_flip($q->columns));
        }
        return $rows;
    }

    /**
     * The sorted theme and language names of an answer.
     *
     * @param array|null $use
     * @return array|null
     */
    private static function keys(?array $use): ?array
    {
        if ($use === null) {
            return null;
        }
        $themes = $use['themes'] === null ? null : array_keys($use['themes']);
        $locales = array_keys($use['locales']);
        if ($themes !== null) {
            sort($themes);
        }
        sort($locales);
        return [$themes, $locales];
    }

    public function testStorefrontStoreViewThemesAndLanguages(): void
    {
        // the theme and language of every store view; no theme set means the area's default
        $this->config = [
            'design/theme/theme_id|1' => '4',
            'general/locale/code|1' => 'nl_NL',
            'general/locale/code|2' => 'de_DE',
            'general/locale/code' => 'en_US',
        ];
        self::assertSame(
            [['Acme/base', 'Acme/store'], ['de_DE', 'nl_NL']],
            self::keys($this->inUse()->of('frontend')),
            'storefront: store view themes and languages'
        );
        self::assertSame([], $this->queried, 'storefront: no table, nothing asked of the data');
    }

    public function testStorefrontThemesThatDataCanPutAPageOn(): void
    {
        $this->config = [
            'design/theme/theme_id|1' => '4',
            'general/locale/code|1' => 'nl_NL',
            'general/locale/code|2' => 'de_DE',
            'general/locale/code' => 'en_US',
            'design/theme/ua_regexp|2' => json_encode(['_1' => ['regexp' => '/phone/i', 'value' => '5']]),
        ];
        $attribute = static fn(int $id, string $code, string $type, int $entityType): array => [
            'attribute_id' => $id, 'attribute_code' => $code, 'backend_type' => $type, 'entity_type_id' => $entityType,
        ];
        $this->tables = [
            'design_change' => [['design' => '6', 'store_id' => 1], ['design' => '6', 'store_id' => 2]],
            'cms_page' => [['custom_theme' => null], ['custom_theme' => '7']],
            'eav_entity_type' => [
                ['entity_type_id' => 3, 'entity_table' => 'catalog_category_entity'],
                ['entity_type_id' => 4, 'entity_table' => 'catalog_product_entity'],
                ['entity_type_id' => 9, 'entity_table' => 'odd table'],
            ],
            'eav_attribute' => [
                $attribute(60, 'custom_design', 'varchar', 3),
                $attribute(99, 'custom_design', 'varchar', 4),
                $attribute(98, 'name', 'varchar', 4),
                $attribute(97, 'custom_design', 'static', 4),
                $attribute(96, 'custom_design', 'varchar', 9),
            ],
            'catalog_product_entity_varchar' => [
                ['attribute_id' => 99, 'value' => '8'],
                ['attribute_id' => 99, 'value' => null],
                ['attribute_id' => 98, 'value' => '6'],
                ['attribute_id' => 99, 'value' => ''],
            ],
            'catalog_category_entity_varchar' => [
                ['attribute_id' => 60, 'value' => '4'],
                ['attribute_id' => 60, 'value' => '9'],
                ['attribute_id' => 60, 'value' => '12345'],
            ],
        ];
        self::assertSame(
            [
                ['Acme/base', 'Acme/gift', 'Acme/landing', 'Acme/phone', 'Acme/season', 'Acme/store'],
                ['de_DE', 'nl_NL'],
            ],
            self::keys($this->inUse()->of('frontend')),
            'storefront: design exception, scheduled change, custom design of a page, a category and a product'
        );
        self::assertFalse(
            isset($this->inUse()->of('frontend')['themes']['Acme/backend']),
            'storefront: an admin theme id and an unknown id in the data name no storefront theme'
        );
        self::assertFalse(
            in_array('odd table_varchar', $this->queried, true),
            'storefront: only tables of entity types that have the attribute are read'
        );
    }

    public function testStorefrontThemeStoredAsAPath(): void
    {
        // with or without the area in front
        $this->config = [
            'design/theme/theme_id|1' => 'frontend/Acme/store',
            'design/theme/theme_id|2' => 'Acme/phone',
            'general/locale/code' => 'en_US',
        ];
        self::assertSame(
            [['Acme/phone', 'Acme/store'], ['en_US']],
            self::keys($this->inUse()->of('frontend')),
            'storefront: theme paths'
        );
    }

    public function testNotKnown(): void
    {
        // the switch, unreadable design exceptions, no database, nothing found
        $this->config = [
            'design/theme/theme_id|1' => '4',
            'general/locale/code' => 'en_US',
            InUse::XML_BUILD_UNUSED => '1',
        ];
        $use = $this->inUse();
        self::assertSame(
            [null, null],
            [$use->of('frontend'), $use->of('adminhtml')],
            'switch on: not known, for both areas'
        );
        self::assertSame('rustpack/build/unused is on', $use->why(), 'switch on: the reason');
        $this->config = [
            'design/theme/theme_id|1' => '4',
            'general/locale/code' => 'en_US',
            'design/theme/ua_regexp|2' => 'a:1:{s:2:"_1";a:0:{}}',
        ];
        $use = $this->inUse();
        self::assertSame(
            [null, 'design exceptions of store view de not readable'],
            [$use->of('frontend'), $use->why()],
            'unreadable design exceptions: not known'
        );
        $this->config = ['design/theme/theme_id|1' => '4', 'general/locale/code' => 'en_US'];
        $this->broken = true;
        $use = $this->inUse();
        self::assertSame(
            [null, 'not readable: no database'],
            [$use->of('frontend'), $use->why()],
            'no database: not known'
        );
        $this->broken = false;
        self::assertSame(
            [true, ''],
            [$use->of('frontend') !== null, $use->why()],
            'readable again: known, and the reason is gone'
        );
        $this->config = ['design/theme/theme_id|1' => '4'];
        $use = $this->inUse();
        self::assertSame(
            [null, 'no theme or no language found'],
            [$use->of('frontend'), $use->why()],
            'no language found: not known'
        );
        $this->stores = [];
        $this->config = ['general/locale/code' => 'en_US'];
        self::assertNull($this->inUse()->of('frontend'), 'no store view: not known');
    }

    public function testThemeValueThatIsNeitherAnIdNorAPath(): void
    {
        // not understood, so not known
        $this->config = [
            'design/theme/theme_id|1' => '4',
            'design/theme/theme_id|2' => 'some words',
            'general/locale/code' => 'en_US',
        ];
        $use = $this->inUse();
        self::assertSame(
            [null, 'not readable: theme value "some words" not understood'],
            [$use->of('frontend'), $use->why()],
            'odd theme value in a store view: not known'
        );
        $this->config = ['design/theme/theme_id|1' => '4', 'general/locale/code' => 'en_US'];
        $this->defaults['frontend'] = '../x';
        self::assertNull($this->inUse()->of('frontend'), 'odd default theme: not known');
        $this->defaults['frontend'] = 'Acme/base';
        $this->tables = ['design_change' => [['design' => 'not a theme']]];
        self::assertNull($this->inUse()->of('frontend'), 'odd theme value in the data: not known');
        $this->tables = ['design_change' => [['design' => '12345']]];
        self::assertSame(
            [['Acme/base', 'Acme/store'], ['en_US']],
            self::keys($this->inUse()->of('frontend')),
            'an id that names no theme is left out, the rest stands'
        );
    }

    public function testAdmin(): void
    {
        // every deployed theme (themes null), in the default language and the languages of active users
        $this->config = ['general/locale/code' => 'en_US'];
        self::assertSame(
            [null, ['en_US']],
            self::keys($this->inUse()->of('adminhtml')),
            'admin, no user table: every theme, the default language'
        );
        $this->tables = ['admin_user' => [
            ['interface_locale' => 'de_DE', 'is_active' => 1],
            ['interface_locale' => 'fr_FR', 'is_active' => 0],
            ['interface_locale' => 'de_DE', 'is_active' => 1],
        ]];
        self::assertSame(
            [null, ['de_DE', 'en_US']],
            self::keys($this->inUse()->of('adminhtml')),
            'admin: every theme, default language and active users'
        );
        $this->config = [];
        $this->tables = ['admin_user' => [['interface_locale' => '', 'is_active' => 1]]];
        $use = $this->inUse();
        self::assertSame(
            [null, 'no theme or no language found'],
            [$use->of('adminhtml'), $use->why()],
            'admin, no language found: not known'
        );
        $this->broken = true;
        $use = $this->inUse();
        self::assertSame(
            [null, 'not readable: no database'],
            [$use->of('adminhtml'), $use->why()],
            'admin, no database: not known'
        );
    }
}
