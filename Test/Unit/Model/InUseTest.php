<?php
declare(strict_types=1);

/**
 * Standalone check (no PHPUnit, no Magento needed) of Model/InUse.php: which themes and languages
 * count as in use, and when the answer is "not known".
 *   php app/code/Storeframe/Rustpack/Test/Unit/Model/InUseTest.php
 * Exit code 0 when every case passes, 1 otherwise.
 */

namespace Magento\Framework\App\Config {
    interface ScopeConfigInterface
    {
        public function isSetFlag($path, $scopeType = 'default', $scopeCode = null);

        public function getValue($path, $scopeType = 'default', $scopeCode = null);
    }
}

namespace Magento\Framework\App {
    /** Stand-in: tables as arrays of rows; a select is the table, one column and its conditions. */
    class ResourceConnection
    {
        /** @var array<string, list<array<string, mixed>>> */
        public array $tables = [];
        public bool $broken = false;
        /** @var string[] */
        public array $queried = [];

        public function getTableName(string $name): string
        {
            return $name;
        }

        public function getConnection(): object
        {
            if ($this->broken) {
                throw new \RuntimeException('no database');
            }
            return new class($this) {
                public function __construct(private readonly ResourceConnection $db)
                {
                }

                public function isTableExists(string $table): bool
                {
                    return isset($this->db->tables[$table]);
                }

                public function tableColumnExists(string $table, string $column): bool
                {
                    return array_key_exists($column, $this->db->tables[$table][0] ?? []);
                }

                public function select(): object
                {
                    return new class {
                        public string $table = '';
                        public string $joined = '';
                        /** @var string[] */
                        public array $columns = [];
                        /** @var array<int, array{0: string, 1: mixed}> */
                        public array $where = [];

                        public function distinct(): self
                        {
                            return $this;
                        }

                        public function from($table, array $columns): self
                        {
                            $this->table = is_array($table) ? (string) current($table) : $table;
                            $this->columns = $columns;
                            return $this;
                        }

                        public function join(array $table, string $on, array $columns): self
                        {
                            $this->joined = (string) current($table);
                            $this->columns = array_merge($this->columns, $columns);
                            return $this;
                        }

                        public function where(string $condition, $value = null): self
                        {
                            $this->where[] = [$condition, $value];
                            return $this;
                        }
                    };
                }

                /** @return list<array<string, mixed>> */
                public function fetchAll(object $select): array
                {
                    $this->db->queried[] = $select->table;
                    $rows = [];
                    foreach ($this->db->tables[$select->table] as $row) {
                        foreach ($select->where as [$condition, $value]) {
                            $column = preg_replace('#^[a-z]\.#', '', (string) strtok($condition, ' '));
                            if (str_contains($condition, 'IS NOT NULL') ? $row[$column] === null : (string) $row[$column] !== (string) $value) {
                                continue 2;
                            }
                        }
                        if ($select->joined !== '') {
                            foreach ($this->db->tables[$select->joined] as $other) {
                                if ($other['entity_type_id'] === $row['entity_type_id']) {
                                    $row += $other;
                                }
                            }
                        }
                        $rows[] = array_intersect_key($row, array_flip($select->columns));
                    }
                    return $rows;
                }

                /** @return list<mixed> */
                public function fetchCol(object $select): array
                {
                    return array_values(array_unique(array_map(static fn(array $r): mixed => current($r), $this->fetchAll($select)), SORT_REGULAR));
                }
            };
        }
    }
}

namespace Magento\Framework\View {
    interface DesignInterface
    {
        public function getConfigurationDesignTheme($area = null, array $params = []);
    }
}

namespace Magento\Framework\View\Design\Theme {
    interface ThemeProviderInterface
    {
        public function getThemeById($themeId);
    }
}

namespace Magento\Store\Model {
    interface ScopeInterface
    {
        public const SCOPE_STORE = 'store';
    }

    interface StoreManagerInterface
    {
        public function getStores();
    }
}

namespace {
    use Magento\Framework\App\Config\ScopeConfigInterface;
    use Magento\Framework\App\ResourceConnection;
    use Magento\Framework\View\Design\Theme\ThemeProviderInterface;
    use Magento\Framework\View\DesignInterface;
    use Magento\Store\Model\StoreManagerInterface;
    use Storeframe\Rustpack\Model\InUse;

    require_once __DIR__ . '/../../../Model/InUse.php';

    $failures = 0;
    $checks = 0;
    $check = static function (string $name, mixed $expected, mixed $actual) use (&$failures, &$checks): void {
        $checks++;
        if ($expected !== $actual) {
            $failures++;
            fwrite(STDERR, sprintf("FAIL %s\n  expected %s\n  actual   %s\n", $name, var_export($expected, true), var_export($actual, true)));
        }
    };

    /** One shop: its configuration, store views, themes and tables. */
    final class World
    {
        /** @var array<string, mixed> config path, or `path|store id`, => value */
        public array $config = [];
        /** @var array<int, string> store view id => code */
        public array $stores = [1 => 'nl', 2 => 'de'];
        /** @var array<int, array{0: string, 1: string}> theme id => [area, Vendor/theme] */
        public array $themes = [4 => ['frontend', 'Acme/store'], 5 => ['frontend', 'Acme/phone'], 6 => ['frontend', 'Acme/season'],
            7 => ['frontend', 'Acme/landing'], 8 => ['frontend', 'Acme/gift'], 9 => ['adminhtml', 'Acme/backend']];
        /** @var array<string, string> area => the area's default theme, as DI configures it */
        public array $defaults = ['frontend' => 'Acme/base', 'adminhtml' => 'Acme/backend'];
        public ResourceConnection $db;
        public function __construct()
        {
            $this->db = new ResourceConnection();
        }

        public function inUse(): InUse
        {
            $world = $this;
            $config = new class($world) implements ScopeConfigInterface {
                public function __construct(private readonly World $world)
                {
                }

                public function isSetFlag($path, $scopeType = 'default', $scopeCode = null)
                {
                    return !empty($this->getValue($path, $scopeType, $scopeCode));
                }

                public function getValue($path, $scopeType = 'default', $scopeCode = null)
                {
                    return $this->world->config[$path . '|' . $scopeCode] ?? $this->world->config[$path] ?? null;
                }
            };
            $stores = new class($world) implements StoreManagerInterface {
                public function __construct(private readonly World $world)
                {
                }

                public function getStores()
                {
                    $stores = [];
                    foreach ($this->world->stores as $id => $code) {
                        $stores[] = new class($id, $code) {
                            public function __construct(private readonly int $id, private readonly string $code)
                            {
                            }

                            public function getId(): int
                            {
                                return $this->id;
                            }

                            public function getCode(): string
                            {
                                return $this->code;
                            }
                        };
                    }
                    return $stores;
                }
            };
            $themes = new class($world) implements ThemeProviderInterface {
                public function __construct(private readonly World $world)
                {
                }

                public function getThemeById($themeId)
                {
                    return new class($this->world->themes[$themeId] ?? [null, null]) {
                        public function __construct(private readonly array $theme)
                        {
                        }

                        public function getArea(): ?string
                        {
                            return $this->theme[0];
                        }

                        public function getThemePath(): ?string
                        {
                            return $this->theme[1];
                        }
                    };
                }
            };
            // as Magento's design model answers: the store view's theme, or else the area's default
            $design = new class($world) implements DesignInterface {
                public function __construct(private readonly World $world)
                {
                }

                public function getConfigurationDesignTheme($area = null, array $params = [])
                {
                    $theme = $area === 'frontend' ? ($this->world->config['design/theme/theme_id|' . ($params['store'] ?? '')] ?? null) : null;
                    return $theme ?: $this->world->defaults[$area];
                }
            };
            return new InUse($config, $stores, $world->db, $themes, $design);
        }
    }

    $keys = static function (?array $use): ?array {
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
    };

    // --- storefront: the theme and language of every store view; no theme set means the area's default
    $w = new World();
    $w->config = ['design/theme/theme_id|1' => '4', 'general/locale/code|1' => 'nl_NL', 'general/locale/code|2' => 'de_DE', 'general/locale/code' => 'en_US'];
    $check('storefront: store view themes and languages', [['Acme/base', 'Acme/store'], ['de_DE', 'nl_NL']], $keys($w->inUse()->of('frontend')));
    $check('storefront: no table, nothing asked of the data', [], $w->db->queried);

    // --- storefront: themes that data can put a page on
    $w->config['design/theme/ua_regexp|2'] = json_encode(['_1' => ['regexp' => '/phone/i', 'value' => '5']]);
    $w->db->tables = [
        'design_change' => [['design' => '6', 'store_id' => 1], ['design' => '6', 'store_id' => 2]],
        'cms_page' => [['custom_theme' => null], ['custom_theme' => '7']],
        'eav_entity_type' => [['entity_type_id' => 3, 'entity_table' => 'catalog_category_entity'], ['entity_type_id' => 4, 'entity_table' => 'catalog_product_entity'],
            ['entity_type_id' => 9, 'entity_table' => 'odd table']],
        'eav_attribute' => [
            ['attribute_id' => 60, 'attribute_code' => 'custom_design', 'backend_type' => 'varchar', 'entity_type_id' => 3],
            ['attribute_id' => 99, 'attribute_code' => 'custom_design', 'backend_type' => 'varchar', 'entity_type_id' => 4],
            ['attribute_id' => 98, 'attribute_code' => 'name', 'backend_type' => 'varchar', 'entity_type_id' => 4],
            ['attribute_id' => 97, 'attribute_code' => 'custom_design', 'backend_type' => 'static', 'entity_type_id' => 4],
            ['attribute_id' => 96, 'attribute_code' => 'custom_design', 'backend_type' => 'varchar', 'entity_type_id' => 9],
        ],
        'catalog_product_entity_varchar' => [['attribute_id' => 99, 'value' => '8'], ['attribute_id' => 99, 'value' => null], ['attribute_id' => 98, 'value' => '6'], ['attribute_id' => 99, 'value' => '']],
        'catalog_category_entity_varchar' => [['attribute_id' => 60, 'value' => '4'], ['attribute_id' => 60, 'value' => '9'], ['attribute_id' => 60, 'value' => '12345']],
    ];
    $check('storefront: design exception, scheduled change, custom design of a page, a category and a product', [
        ['Acme/base', 'Acme/gift', 'Acme/landing', 'Acme/phone', 'Acme/season', 'Acme/store'], ['de_DE', 'nl_NL']], $keys($w->inUse()->of('frontend')));
    $check('storefront: an admin theme id and an unknown id in the data name no storefront theme', false,
        isset($w->inUse()->of('frontend')['themes']['Acme/backend']));
    $check('storefront: only tables of entity types that have the attribute are read', false, in_array('odd table_varchar', $w->db->queried, true));

    // --- a theme stored as a path, with or without the area in front
    $w = new World();
    $w->config = ['design/theme/theme_id|1' => 'frontend/Acme/store', 'design/theme/theme_id|2' => 'Acme/phone', 'general/locale/code' => 'en_US'];
    $check('storefront: theme paths', [['Acme/phone', 'Acme/store'], ['en_US']], $keys($w->inUse()->of('frontend')));

    // --- not known: the switch, unreadable design exceptions, no database, nothing found
    $w = new World();
    $w->config = ['design/theme/theme_id|1' => '4', 'general/locale/code' => 'en_US', InUse::XML_BUILD_UNUSED => '1'];
    $use = $w->inUse();
    $check('switch on: not known, for both areas', [null, null], [$use->of('frontend'), $use->of('adminhtml')]);
    $check('switch on: the reason', 'rustpack/build/unused is on', $use->why());
    $w->config = ['design/theme/theme_id|1' => '4', 'general/locale/code' => 'en_US', 'design/theme/ua_regexp|2' => 'a:1:{s:2:"_1";a:0:{}}'];
    $use = $w->inUse();
    $check('unreadable design exceptions: not known', [null, 'design exceptions of store view de not readable'], [$use->of('frontend'), $use->why()]);
    $w->config = ['design/theme/theme_id|1' => '4', 'general/locale/code' => 'en_US'];
    $w->db->broken = true;
    $use = $w->inUse();
    $check('no database: not known', [null, 'not readable: no database'], [$use->of('frontend'), $use->why()]);
    $w->db->broken = false;
    $check('readable again: known, and the reason is gone', [true, ''], [$use->of('frontend') !== null, $use->why()]);
    $w->config = ['design/theme/theme_id|1' => '4'];
    $use = $w->inUse();
    $check('no language found: not known', [null, 'no theme or no language found'], [$use->of('frontend'), $use->why()]);
    $w->stores = [];
    $w->config = ['general/locale/code' => 'en_US'];
    $check('no store view: not known', null, $w->inUse()->of('frontend'));

    // --- a theme value that is neither an id nor a theme path: not understood, so not known
    $w = new World();
    $w->config = ['design/theme/theme_id|1' => '4', 'design/theme/theme_id|2' => 'some words', 'general/locale/code' => 'en_US'];
    $use = $w->inUse();
    $check('odd theme value in a store view: not known', [null, 'not readable: theme value "some words" not understood'], [$use->of('frontend'), $use->why()]);
    $w->config = ['design/theme/theme_id|1' => '4', 'general/locale/code' => 'en_US'];
    $w->defaults['frontend'] = '../x';
    $check('odd default theme: not known', null, $w->inUse()->of('frontend'));
    $w->defaults['frontend'] = 'Acme/base';
    $w->db->tables = ['design_change' => [['design' => 'not a theme']]];
    $check('odd theme value in the data: not known', null, $w->inUse()->of('frontend'));
    $w->db->tables = ['design_change' => [['design' => '12345']]];
    $check('an id that names no theme is left out, the rest stands', [['Acme/base', 'Acme/store'], ['en_US']], $keys($w->inUse()->of('frontend')));

    // --- admin: every deployed theme (themes null), in the default language and the languages of active users
    $w = new World();
    $w->config = ['general/locale/code' => 'en_US'];
    $check('admin, no user table: every theme, the default language', [null, ['en_US']], $keys($w->inUse()->of('adminhtml')));
    $w->db->tables = ['admin_user' => [['interface_locale' => 'de_DE', 'is_active' => 1], ['interface_locale' => 'fr_FR', 'is_active' => 0], ['interface_locale' => 'de_DE', 'is_active' => 1]]];
    $check('admin: every theme, default language and active users', [null, ['de_DE', 'en_US']], $keys($w->inUse()->of('adminhtml')));
    $w->config = [];
    $w->db->tables = ['admin_user' => [['interface_locale' => '', 'is_active' => 1]]];
    $use = $w->inUse();
    $check('admin, no language found: not known', [null, 'no theme or no language found'], [$use->of('adminhtml'), $use->why()]);
    $w->db->broken = true;
    $use = $w->inUse();
    $check('admin, no database: not known', [null, 'not readable: no database'], [$use->of('adminhtml'), $use->why()]);

    echo $checks - $failures . " of $checks checks passed\n";
    exit($failures === 0 ? 0 : 1);
}
