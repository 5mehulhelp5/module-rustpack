<?php
declare(strict_types=1);

namespace Storeframe\Rustpack\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\View\Design\Theme\ThemeProviderInterface;
use Magento\Framework\View\DesignInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Which deployed themes and languages pages are really served on, so that the static content
 * deploy builds bundles for those only. A page on a theme or language without bundles loads the
 * normal Magento way, so a wrong answer costs speed, never a page.
 * Storefront: the theme of every store view (with the area's default where none is set), the
 * themes of its design exceptions, of scheduled design changes and of a custom design set on a
 * CMS page, a category or a product; the language of every store view.
 * Admin: every deployed theme (which one a page uses can be decided by other code while the page
 * is built, so no setting says it), in the default language and the interface language of every
 * active admin user.
 * Whenever something cannot be read or understood, or the switch `rustpack/build/unused` is on,
 * the answer is "not known" and the deploy builds everything, as it did before.
 * The answer is read from the database the deploy is connected to. A deploy that runs against
 * another database (a build machine) reads that one's store views and users, and nothing here
 * can tell: such a setup needs `rustpack/build/unused` on.
 */
class InUse
{
    /** Also build bundles for themes and languages that are not in use; default scope, default off. */
    public const XML_BUILD_UNUSED = 'rustpack/build/unused';

    private const ADMIN = 'adminhtml';
    private const STOREFRONT = 'frontend';

    /**
     * Why the last answer was "not known".
     *
     * @var string
     */
    private string $why = '';

    /**
     * @param ScopeConfigInterface $scopeConfig
     * @param StoreManagerInterface $storeManager
     * @param ResourceConnection $resource
     * @param ThemeProviderInterface $themeProvider
     * @param DesignInterface $design
     */
    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly StoreManagerInterface $storeManager,
        private readonly ResourceConnection $resource,
        private readonly ThemeProviderInterface $themeProvider,
        private readonly DesignInterface $design
    ) {
    }

    /**
     * The themes (`Vendor/theme`) and languages in use in an area, as keys; null when not known.
     * `themes` null means every deployed theme of the area (the admin).
     *
     * @param string $area
     * @return array{themes: array<string, true>|null, locales: array<string, true>}|null
     */
    public function of(string $area): ?array
    {
        $this->why = '';
        try {
            if ($this->scopeConfig->isSetFlag(self::XML_BUILD_UNUSED)) {
                $this->unknown(self::XML_BUILD_UNUSED . ' is on');
                return null;
            }
            $use = $area === self::ADMIN ? $this->admin() : $this->storefront();
        } catch (\Throwable $e) {
            $this->unknown('not readable: ' . substr($e->getMessage(), 0, 200));
            return null;
        }
        if ($use !== null && ($use['themes'] === [] || !$use['locales'])) {
            $this->unknown('no theme or no language found');
            return null;
        }
        return $use;
    }

    /**
     * Why the last `of()` answered null.
     *
     * @return string
     */
    public function why(): string
    {
        return $this->why;
    }

    /**
     * Records why the answer is "not known"; the caller then answers null.
     *
     * @param string $why
     * @return void
     */
    private function unknown(string $why): void
    {
        $this->why = $why;
    }

    /**
     * The storefront themes and languages of every store view and of the design data.
     *
     * @return array{themes: array<string, true>, locales: array<string, true>}|null
     */
    private function storefront(): ?array
    {
        $themes = [];
        $locales = [];
        foreach ($this->storeManager->getStores() as $store) {
            $id = $store->getId();
            $themes[] = $this->design->getConfigurationDesignTheme(self::STOREFRONT, ['store' => $id]);
            $exceptions = $this->scopeConfig->getValue(
                'design/theme/ua_regexp',
                ScopeInterface::SCOPE_STORE,
                $id
            );
            if (is_string($exceptions) && $exceptions !== '') {
                $exceptions = json_decode($exceptions, true);
                if (!is_array($exceptions)) {
                    $this->unknown('design exceptions of store view ' . $store->getCode() . ' not readable');
                    return null;
                }
            }
            foreach ((array) $exceptions as $exception) {
                $themes[] = is_array($exception) ? ($exception['value'] ?? null) : null;
            }
            $locales[(string) $this->scopeConfig->getValue(
                'general/locale/code',
                ScopeInterface::SCOPE_STORE,
                $id
            )] = true;
        }
        $themes = $this->paths(array_merge($themes, $this->designsInData()), self::STOREFRONT);
        unset($locales['']);
        return ['themes' => $themes, 'locales' => $locales];
    }

    /**
     * The admin languages: the default one and the interface language of every active admin user.
     *
     * @return array{themes: null, locales: array<string, true>}
     */
    private function admin(): array
    {
        $locales = [(string) $this->scopeConfig->getValue('general/locale/code') => true];
        $connection = $this->resource->getConnection();
        $users = $this->resource->getTableName('admin_user');
        if ($connection->isTableExists($users)) {
            foreach ($connection->fetchCol(
                $connection->select()->distinct()->from($users, ['interface_locale'])->where('is_active = ?', 1)
            ) as $locale) {
                $locales[(string) $locale] = true;
            }
        }
        unset($locales['']);
        return ['themes' => null, 'locales' => $locales];
    }

    /**
     * Theme ids that data may put a storefront page on.
     *
     * Scheduled design changes, and the custom design of a CMS page, a category or a product
     * (every entity type that has the attribute).
     *
     * @return array<int, mixed>
     */
    private function designsInData(): array
    {
        $connection = $this->resource->getConnection();
        $ids = [];
        $table = $this->resource->getTableName('design_change');
        if ($connection->isTableExists($table)) {
            $ids[] = $connection->fetchCol($connection->select()->distinct()->from($table, ['design']));
        }
        $table = $this->resource->getTableName('cms_page');
        if ($connection->isTableExists($table) && $connection->tableColumnExists($table, 'custom_theme')) {
            $ids[] = $connection->fetchCol(
                $connection->select()->distinct()->from($table, ['custom_theme'])->where('custom_theme IS NOT NULL')
            );
        }
        $attributes = $this->resource->getTableName('eav_attribute');
        $types = $this->resource->getTableName('eav_entity_type');
        if ($connection->isTableExists($attributes) && $connection->isTableExists($types)) {
            $rows = $connection->fetchAll(
                $connection->select()
                    ->from(['a' => $attributes], ['attribute_id', 'backend_type'])
                    ->join(['t' => $types], 't.entity_type_id = a.entity_type_id', ['entity_table'])
                    ->where('a.attribute_code = ?', 'custom_design')
            );
            foreach ($rows as $row) {
                if (!preg_match('#^[a-z0-9_]+\z#', (string) $row['entity_table'])
                    || !preg_match('#^[a-z]+\z#', (string) $row['backend_type'])
                    || $row['backend_type'] === 'static'
                ) {
                    continue;
                }
                $table = $this->resource->getTableName($row['entity_table'] . '_' . $row['backend_type']);
                if ($connection->isTableExists($table)) {
                    $ids[] = $connection->fetchCol(
                        $connection->select()->distinct()->from($table, ['value'])
                            ->where('attribute_id = ?', (int) $row['attribute_id'])
                            ->where('value IS NOT NULL')
                    );
                }
            }
        }
        return $ids ? array_merge(...$ids) : [];
    }

    /**
     * `Vendor/theme` of every theme of `$area` in `$themes`, which holds theme ids and theme paths
     * as the configuration stores them. An id that names no theme of the area is left out; a value
     * that is neither an id nor a theme path is not understood, and the whole answer is "not known".
     *
     * @param array<int,mixed> $themes
     * @param string $area
     * @return array<string, true>
     */
    private function paths(array $themes, string $area): array
    {
        $paths = [];
        foreach (array_unique(array_filter(
            array_map('strval', array_filter($themes, 'is_scalar')),
            static fn(string $t): bool => $t !== ''
        )) as $theme) {
            if (ctype_digit($theme)) {
                $model = $this->themeProvider->getThemeById((int) $theme);
                if ((string) $model->getArea() !== $area) {
                    continue;
                }
                $theme = (string) $model->getThemePath();
            } elseif (str_starts_with($theme, $area . '/')) {
                $theme = substr($theme, strlen($area) + 1);
            }
            if (preg_match('#^[A-Za-z0-9_]+/[A-Za-z0-9_.-]+\z#', $theme) !== 1) {
                throw new \RuntimeException('theme value "' . substr($theme, 0, 60) . '" not understood');
            }
            $paths[$theme] = true;
        }
        return $paths;
    }
}
