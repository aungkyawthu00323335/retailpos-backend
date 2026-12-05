<?php

namespace App\Support;

/**
 * Single Source of Truth (SSOT) for RetailPOS Module-by-Module RBAC Permissions.
 *
 * Centralizes:
 *  - Canonical 11-module ERP permission hierarchy (matching active sidebar screens 1:1)
 *  - Strict key validation & normalization (prevents garbage/phantom key injection)
 *  - Legacy alias translation (for seamless backward compatibility with older roles/clients)
 *  - Standard default role presets (with Separation of Duties)
 */
final class PermissionCatalog
{
    /**
     * Sensitive executive reports excluded from generic `reports.view` fallback.
     *
     * @var array<int, string>
     */
    public const SENSITIVE_REPORTS = [
        'profit_loss',
        'commercial_tax',
    ];

    /**
     * Bidirectional singular/plural module aliases accepted during authorization & normalization.
     *
     * @var array<string, string>
     */
    public const MODULE_ALIASES = [
        'outlet' => 'outlets',
        'outlets' => 'outlet',
        'currency' => 'currencies',
        'currencies' => 'currency',
        'voucher_setting' => 'voucher_settings',
        'voucher_settings' => 'voucher_setting',
        'sale_return' => 'sale_returns',
        'sale_returns' => 'sale_return',
        'purchase_return' => 'purchase_returns',
        'purchase_returns' => 'purchase_return',
        'customer_group' => 'customer_groups',
        'customer_groups' => 'customer_group',
        'supplier_category' => 'supplier_categories',
        'supplier_categories' => 'supplier_category',
        'expense_category' => 'expense_categories',
        'expense_categories' => 'expense_category',
        'product_category' => 'product_categories',
        'product_categories' => 'product_category',
        'sub_category' => 'sub_categories',
        'sub_categories' => 'sub_category',
        'variation' => 'variations',
        'variations' => 'variation',
        'brand' => 'brands',
        'brands' => 'brand',
        'unit' => 'units',
        'units' => 'unit',
    ];

    /**
     * Singular-to-canonical plural normalization map applied when persisting permissions.
     *
     * @var array<string, string>
     */
    private const CANONICAL_MODULE_MAP = [
        'outlet' => 'outlets',
        'currency' => 'currencies',
        'voucher_setting' => 'voucher_settings',
        'sale_return' => 'sale_returns',
        'purchase_return' => 'purchase_returns',
        'customer_group' => 'customer_groups',
        'supplier_category' => 'supplier_categories',
        'expense_category' => 'expense_categories',
        'product_category' => 'product_categories',
        'sub_category' => 'sub_categories',
        'variation' => 'variations',
        'brand' => 'brands',
        'unit' => 'units',
    ];

    /**
     * Legacy redundant permission keys mapped cleanly to their canonical replacement on save.
     *
     * @var array<string, string>
     */
    private const LEGACY_KEY_TO_CANONICAL = [
        'pos.create' => 'pos.checkout',
        'sales.refund' => 'sale_returns.pay',
        'reports.profit_loss' => 'report_profit_loss.view',
        'reports.commercial_tax' => 'report_commercial_tax.view',
        'reports.sales' => 'report_sales.view',
        'reports.purchases' => 'report_purchases.view',
        'reports.stock' => 'report_stock.view',
        'reports.stock_alert' => 'report_stock_alert.view',
        'reports.stock_ledger' => 'report_stock_ledger.view',
        'reports.cashier_audit' => 'report_cashier_audit.view',
        'reports.expense' => 'report_expense.view',
        'reports.top_selling' => 'report_top_selling.view',
        'reports.dead_stock' => 'report_dead_stock.view',
        'reports.cash_flow' => 'report_cash_flow.view',
        'reports.register' => 'report_register.view',
        'reports.z_report' => 'report_z_report.view',
        'reports.ar_aging' => 'report_ar_aging.view',
        'reports.ap_aging' => 'report_ap_aging.view',
        'reports.product_margins' => 'report_product_margins.view',
        'reports.sales_return' => 'report_sales_return.view',
        'reports.purchase_return' => 'report_purchase_return.view',
        'reports.customer' => 'report_customer.view',
        'reports.supplier' => 'report_supplier.view',
    ];

    /** @var array<int, array<string, mixed>>|null */
    private static ?array $cachedModules = null;

    /** @var array<int, array<string, mixed>>|null */
    private static ?array $cachedFlatCatalog = null;

    /** @var array<string, true>|null */
    private static ?array $cachedCanonicalKeySet = null;

    /** @var array<string, true>|null */
    private static ?array $cachedReportScreenIds = null;

    /**
     * Ordered 11-module RBAC hierarchy (every entry maps 1:1 to active ERP screens & API routes).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function modules(): array
    {
        if (self::$cachedModules !== null) {
            return self::$cachedModules;
        }

        $reportRows = [
            ['report_profit_loss', 'Manage Profit & Loss (P&L)', true],
            ['report_sales', 'Manage Sales Report', false],
            ['report_purchases', 'Manage Purchase Report', false],
            ['report_stock', 'Manage Stock Report', false],
            ['report_stock_alert', 'Manage Low Stock Report', false],
            ['report_top_selling', 'Manage Top Selling Products', false],
            ['report_customer', 'Manage Customer Report', false],
            ['report_supplier', 'Manage Supplier Report', false],
            ['report_expense', 'Manage Expense Report', false],
            ['report_sales_return', 'Manage Sales Return Report', false],
            ['report_purchase_return', 'Manage Purchase Return Report', false],
            ['report_register', 'Manage Register Report', false],
            ['report_z_report', 'Manage Z-Report (End of Day)', false],
            ['report_cash_flow', 'Manage Cash Flow Statement', false],
            ['report_ar_aging', 'Manage AR Aging (Customer)', false],
            ['report_ap_aging', 'Manage AP Aging (Supplier)', false],
            ['report_stock_ledger', 'Manage Stock Movement Ledger', false],
            ['report_product_margins', 'Manage Product Margins', false],
            ['report_dead_stock', 'Manage Dead & Slow Stock', false],
            ['report_cashier_audit', 'Manage Cashier Audit', false],
            ['report_commercial_tax', 'Manage Commercial Tax (VAT)', true],
        ];

        $reportScreens = [
            [
                'id' => 'reports',
                'name' => 'Manage Reports',
                'module' => 'Reports',
                'actions' => ['view'],
                'special_actions' => [
                    [
                        'key' => 'export',
                        'label' => 'Export Reports',
                        'description' => 'Export permitted reports to Excel, CSV, or PDF',
                    ],
                ],
            ],
        ];

        foreach ($reportRows as [$id, $name, $isSensitive]) {
            $reportScreens[] = [
                'id' => $id,
                'name' => $name,
                'module' => 'Reports',
                'sensitive' => $isSensitive,
                'actions' => ['view'],
                'special_actions' => [],
            ];
        }

        $rawModules = [
            [
                'key' => 'dashboard',
                'name' => 'Dashboard',
                'order' => 1,
                'screens' => [
                    [
                        'id' => 'dashboard',
                        'name' => 'Manage Dashboard',
                        'module' => 'Dashboard',
                        'actions' => ['view'],
                        'special_actions' => [],
                    ],
                ],
            ],
            [
                'key' => 'products',
                'name' => 'Products',
                'order' => 2,
                'screens' => [
                    [
                        'id' => 'products',
                        'name' => 'Manage Products',
                        'module' => 'Products',
                        'actions' => ['view', 'create', 'update', 'delete'],
                        'special_actions' => [
                            ['key' => 'view_cost', 'label' => 'View Cost Price', 'description' => 'Access confidential procurement cost & margin data'],
                            ['key' => 'export', 'label' => 'Export Catalog', 'description' => 'Download master catalog to Excel/CSV'],
                            ['key' => 'import', 'label' => 'Import Products', 'description' => 'Bulk import product catalog via Excel'],
                        ],
                    ],
                    [
                        'id' => 'barcode',
                        'name' => 'Manage Print Barcode',
                        'module' => 'Products',
                        'actions' => ['view', 'create'],
                        'special_actions' => [],
                    ],
                    [
                        'id' => 'product_categories',
                        'name' => 'Manage Product Categories',
                        'module' => 'Products',
                        'actions' => ['view', 'create', 'update', 'delete'],
                        'special_actions' => [],
                    ],
                    [
                        'id' => 'sub_categories',
                        'name' => 'Manage Sub Categories',
                        'module' => 'Products',
                        'actions' => ['view', 'create', 'update', 'delete'],
                        'special_actions' => [],
                    ],
                    [
                        'id' => 'variations',
                        'name' => 'Manage Variations',
                        'module' => 'Products',
                        'actions' => ['view', 'create', 'update', 'delete'],
                        'special_actions' => [],
                    ],
                    [
                        'id' => 'brands',
                        'name' => 'Manage Brands',
                        'module' => 'Products',
                        'actions' => ['view', 'create', 'update', 'delete'],
                        'special_actions' => [],
                    ],
                    [
                        'id' => 'units',
                        'name' => 'Manage Units',
                        'module' => 'Products',
                        'actions' => ['view', 'create', 'update', 'delete'],
                        'special_actions' => [],
                    ],
                ],
            ],
            [
                'key' => 'adjustments',
                'name' => 'Adjustments',
                'order' => 3,
                'screens' => [
                    [
                        'id' => 'adjustments',
                        'name' => 'Manage Adjustments',
                        'module' => 'Adjustments',
                        'actions' => ['view', 'create', 'update', 'delete'],
                        'special_actions' => [
                            ['key' => 'approve', 'label' => 'Approve Adjustment', 'description' => 'Authorize stock variance write-offs'],
                            ['key' => 'export', 'label' => 'Export Adjustments', 'description' => 'Export stock adjustments log'],
                        ],
                    ],
                ],
            ],
            [
                'key' => 'quotations',
                'name' => 'Quotations',
                'order' => 4,
                'screens' => [
                    [
                        'id' => 'quotations',
                        'name' => 'Manage Quotations',
                        'module' => 'Quotations',
                        'actions' => ['view', 'create', 'update', 'delete'],
                        'special_actions' => [
                            ['key' => 'convert_sale', 'label' => 'Convert to Sale', 'description' => 'Convert accepted quotation directly to sale order'],
                            ['key' => 'export', 'label' => 'Export Quotations', 'description' => 'Export price quotes database'],
                        ],
                    ],
                ],
            ],
            [
                'key' => 'purchases',
                'name' => 'Purchases',
                'order' => 5,
                'screens' => [
                    [
                        'id' => 'purchases',
                        'name' => 'Manage Purchases',
                        'module' => 'Purchases',
                        'actions' => ['view', 'create', 'update', 'delete'],
                        'special_actions' => [
                            ['key' => 'pay', 'label' => 'Record AP Payment', 'description' => 'Post supplier invoice accounts payable payments'],
                            ['key' => 'export', 'label' => 'Export Purchases', 'description' => 'Export supplier purchase orders and invoices'],
                        ],
                    ],
                    [
                        'id' => 'purchase_returns',
                        'name' => 'Manage Purchase Returns',
                        'module' => 'Purchases',
                        'actions' => ['view', 'create', 'update', 'delete'],
                        'special_actions' => [
                            ['key' => 'pay', 'label' => 'Record Refund / Payment', 'description' => 'Record refund received from supplier'],
                            ['key' => 'export', 'label' => 'Export Returns', 'description' => 'Export purchase returns log'],
                        ],
                    ],
                ],
            ],
            [
                'key' => 'sales_pos',
                'name' => 'Sales & POS',
                'order' => 6,
                'screens' => [
                    [
                        'id' => 'sales',
                        'name' => 'Manage Sales',
                        'module' => 'Sales & POS',
                        'actions' => ['view', 'create', 'update', 'delete'],
                        'special_actions' => [
                            ['key' => 'void', 'label' => 'Void Sale', 'description' => 'Void completed receipts and reverse drawer totals'],
                            ['key' => 'pay', 'label' => 'Record Payment', 'description' => 'Record customer order payment settlement'],
                            ['key' => 'export', 'label' => 'Export Sales', 'description' => 'Export sales transactions database'],
                        ],
                    ],
                    [
                        'id' => 'pos',
                        'name' => 'Manage Pos Screen',
                        'module' => 'Sales & POS',
                        'actions' => ['view'],
                        'special_actions' => [
                            ['key' => 'checkout', 'label' => 'POS Checkout', 'description' => 'Process point of sale checkout & submit transactions'],
                            ['key' => 'discount', 'label' => 'Discount & Price Override', 'description' => 'Apply discounts and override unit prices in POS'],
                        ],
                    ],
                    [
                        'id' => 'cash_register',
                        'name' => 'Manage Cash Register & Shifts',
                        'module' => 'Sales & POS',
                        'actions' => ['view'],
                        'special_actions' => [
                            ['key' => 'open_close', 'label' => 'Open & Close Shift', 'description' => 'Start shift & submit till closing counts'],
                            ['key' => 'view_expected', 'label' => 'View Expected Cash', 'description' => 'Show expected cash amount at shift close'],
                        ],
                    ],
                    [
                        'id' => 'sale_returns',
                        'name' => 'Manage Sales Returns',
                        'module' => 'Sales & POS',
                        'actions' => ['view', 'create', 'update', 'delete'],
                        'special_actions' => [
                            ['key' => 'pay', 'label' => 'Record Refund', 'description' => 'Record customer sales return refund settlement'],
                            ['key' => 'export', 'label' => 'Export Sales Returns', 'description' => 'Export customer sales returns log'],
                        ],
                    ],
                ],
            ],
            [
                'key' => 'transfers',
                'name' => 'Transfers',
                'order' => 7,
                'screens' => [
                    [
                        'id' => 'transfers',
                        'name' => 'Manage Transfers',
                        'module' => 'Transfers',
                        'actions' => ['view', 'create', 'update', 'delete'],
                        'special_actions' => [
                            ['key' => 'receive', 'label' => 'Receive Inbound', 'description' => 'Acknowledge and restock inter-branch shipments'],
                            ['key' => 'pay', 'label' => 'Record Payment', 'description' => 'Post transfer shipping/handling payment settlements'],
                            ['key' => 'export', 'label' => 'Export Transfers', 'description' => 'Export inter-branch transfer logs'],
                        ],
                    ],
                ],
            ],
            [
                'key' => 'expenses',
                'name' => 'Expenses',
                'order' => 8,
                'screens' => [
                    [
                        'id' => 'expenses',
                        'name' => 'Manage Expenses',
                        'module' => 'Expenses',
                        'actions' => ['view', 'create', 'update', 'delete'],
                        'special_actions' => [
                            ['key' => 'pay', 'label' => 'Record Payment', 'description' => 'Post expense payments'],
                            ['key' => 'export', 'label' => 'Export Expenses', 'description' => 'Export operational expenses log'],
                        ],
                    ],
                    [
                        'id' => 'expense_categories',
                        'name' => 'Manage Expense Categories',
                        'module' => 'Expenses',
                        'actions' => ['view', 'create', 'update', 'delete'],
                        'special_actions' => [],
                    ],
                ],
            ],
            [
                'key' => 'peoples',
                'name' => 'Peoples',
                'order' => 9,
                'screens' => [
                    [
                        'id' => 'customers',
                        'name' => 'Manage Customers',
                        'module' => 'Peoples',
                        'actions' => ['view', 'create', 'update', 'delete'],
                        'special_actions' => [
                            ['key' => 'export', 'label' => 'Export Customers', 'description' => 'Download CRM customer database'],
                            ['key' => 'import', 'label' => 'Import Customers', 'description' => 'Bulk import customer accounts from Excel/CSV'],
                        ],
                    ],
                    [
                        'id' => 'customer_groups',
                        'name' => 'Manage Customer Groups',
                        'module' => 'Peoples',
                        'actions' => ['view', 'create', 'update', 'delete'],
                        'special_actions' => [],
                    ],
                    [
                        'id' => 'suppliers',
                        'name' => 'Manage Suppliers',
                        'module' => 'Peoples',
                        'actions' => ['view', 'create', 'update', 'delete'],
                        'special_actions' => [
                            ['key' => 'export', 'label' => 'Export Suppliers', 'description' => 'Download supplier contact directory'],
                            ['key' => 'import', 'label' => 'Import Suppliers', 'description' => 'Bulk import supplier contacts from Excel/CSV'],
                        ],
                    ],
                    [
                        'id' => 'supplier_categories',
                        'name' => 'Manage Supplier Categories',
                        'module' => 'Peoples',
                        'actions' => ['view', 'create', 'update', 'delete'],
                        'special_actions' => [],
                    ],
                    [
                        'id' => 'users',
                        'name' => 'Manage Users',
                        'module' => 'Peoples',
                        'actions' => ['view', 'create', 'update', 'delete'],
                        'special_actions' => [],
                    ],
                    [
                        'id' => 'roles',
                        'name' => 'Manage Roles/Permissions',
                        'module' => 'Peoples',
                        'actions' => ['view', 'create', 'update', 'delete'],
                        'special_actions' => [],
                    ],
                ],
            ],
            [
                'key' => 'reports',
                'name' => 'Reports',
                'order' => 10,
                'screens' => $reportScreens,
            ],
            [
                'key' => 'settings',
                'name' => 'Settings',
                'order' => 11,
                'screens' => [
                    [
                        'id' => 'outlets',
                        'name' => 'Manage Warehouses & Outlets',
                        'module' => 'Settings',
                        'actions' => ['view', 'create', 'update', 'delete'],
                        'special_actions' => [],
                    ],
                    [
                        'id' => 'currencies',
                        'name' => 'Manage Currency',
                        'module' => 'Settings',
                        'actions' => ['view', 'create', 'update', 'delete'],
                        'special_actions' => [],
                    ],
                    [
                        'id' => 'payment_methods',
                        'name' => 'Manage Payment Methods',
                        'module' => 'Settings',
                        'actions' => ['view', 'create', 'update', 'delete'],
                        'special_actions' => [],
                    ],
                    [
                        'id' => 'prefix_settings',
                        'name' => 'Manage Prefix Settings',
                        'module' => 'Settings',
                        'actions' => ['view', 'update'],
                        'special_actions' => [],
                    ],
                    [
                        'id' => 'voucher_settings',
                        'name' => 'Manage Voucher Settings',
                        'module' => 'Settings',
                        'actions' => ['view', 'update'],
                        'special_actions' => [],
                    ],
                    [
                        'id' => 'general_settings',
                        'name' => 'Manage General Settings',
                        'module' => 'Settings',
                        'actions' => ['view', 'update'],
                        'special_actions' => [],
                    ],
                ],
            ],
        ];

        foreach ($rawModules as &$mod) {
            $count = 0;
            foreach ($mod['screens'] as $screen) {
                $count += count($screen['actions']) + count($screen['special_actions']);
            }
            $mod['total_actions'] = $count;
        }
        unset($mod);

        return self::$cachedModules = $rawModules;
    }

    /**
     * Flat list of all screens in canonical module order (backward-compatible with GET /api/roles/permissions).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function flatCatalog(): array
    {
        if (self::$cachedFlatCatalog !== null) {
            return self::$cachedFlatCatalog;
        }

        $flat = [];
        foreach (self::modules() as $module) {
            foreach ($module['screens'] as $screen) {
                $flat[] = $screen;
            }
        }

        return self::$cachedFlatCatalog = $flat;
    }

    /**
     * O(1) lookup set of every canonical permission key (`module.action`).
     *
     * @return array<string, true>
     */
    public static function canonicalKeySet(): array
    {
        if (self::$cachedCanonicalKeySet !== null) {
            return self::$cachedCanonicalKeySet;
        }

        $set = [];
        $reportIds = [];
        foreach (self::flatCatalog() as $screen) {
            $id = (string) $screen['id'];
            if (str_starts_with($id, 'report_')) {
                $reportIds[$id] = true;
            }
            foreach ($screen['actions'] as $action) {
                $set["{$id}.{$action}"] = true;
            }
            foreach ($screen['special_actions'] as $special) {
                if (is_array($special) && !empty($special['key'])) {
                    $set["{$id}.{$special['key']}"] = true;
                }
            }
        }

        self::$cachedReportScreenIds = $reportIds;
        return self::$cachedCanonicalKeySet = $set;
    }

    /**
     * Ordered list of every canonical permission key.
     *
     * @return array<int, string>
     */
    public static function allCanonicalKeys(): array
    {
        return array_keys(self::canonicalKeySet());
    }

    /**
     * Determine whether a raw permission token contains any wildcard (`*`).
     */
    public static function isWildcard(string $permission): bool
    {
        return str_contains(trim($permission), '*');
    }

    /**
     * Normalize a raw permission string to its canonical `screen.action` key.
     * Returns null if the key is unrecognized / invalid.
     */
    public static function normalizeKey(string $raw, bool $allowGlobalWildcard = false): ?string
    {
        $clean = strtolower(trim($raw));
        if ($clean === '') {
            return null;
        }

        if ($clean === '*') {
            return $allowGlobalWildcard ? '*' : null;
        }

        // Never allow partial/module wildcards (e.g., sales.*) through role persistence
        if (str_contains($clean, '*')) {
            return null;
        }

        // Convert colon separator (legacy `module:action`) to dot
        if (str_contains($clean, ':')) {
            $clean = str_replace(':', '.', $clean);
        }

        $parts = explode('.', $clean, 2);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            return null;
        }

        [$mod, $act] = $parts;
        if (isset(self::CANONICAL_MODULE_MAP[$mod])) {
            $mod = self::CANONICAL_MODULE_MAP[$mod];
        }
        $candidate = "{$mod}.{$act}";

        $validSet = self::canonicalKeySet();
        if (isset($validSet[$candidate])) {
            return $candidate;
        }

        // Map legacy redundant keys cleanly to their canonical equivalents
        if (isset(self::LEGACY_KEY_TO_CANONICAL[$candidate])) {
            $mapped = self::LEGACY_KEY_TO_CANONICAL[$candidate];
            return isset($validSet[$mapped]) ? $mapped : null;
        }

        // Map legacy per-report export keys (e.g. `report_sales.export`) to `reports.export`
        if ($act === 'export' && isset(self::$cachedReportScreenIds[$mod])) {
            return 'reports.export';
        }

        return null;
    }

    /**
     * Validate and normalize an incoming permissions payload.
     *
     * @param  array<int, mixed>  $rawPermissions
     * @return array{normalized: array<int, string>, invalid: array<int, string>, wildcards: array<int, string>}
     */
    public static function validateAndNormalize(array $rawPermissions, bool $allowGlobalWildcard = false): array
    {
        $normalized = [];
        $seen = [];
        $invalid = [];
        $wildcards = [];

        foreach ($rawPermissions as $raw) {
            if (!is_string($raw)) {
                $invalid[] = is_scalar($raw) ? (string) $raw : gettype($raw);
                continue;
            }

            $trimmed = trim($raw);
            if ($trimmed === '') {
                continue;
            }

            if (self::isWildcard($trimmed)) {
                if ($trimmed === '*' && $allowGlobalWildcard) {
                    if (!isset($seen['*'])) {
                        $seen['*'] = true;
                        $normalized[] = '*';
                    }
                } else {
                    $wildcards[] = $trimmed;
                }
                continue;
            }

            $canonical = self::normalizeKey($trimmed, false);
            if ($canonical === null) {
                $invalid[] = $trimmed;
                continue;
            }

            if (!isset($seen[$canonical])) {
                $seen[$canonical] = true;
                $normalized[] = $canonical;
            }
        }

        return [
            'normalized' => $normalized,
            'invalid' => array_values(array_unique($invalid)),
            'wildcards' => array_values(array_unique($wildcards)),
        ];
    }

    /**
     * Sanitize an existing legacy permissions array (e.g., from older DB rows),
     * dropping dead/phantom strings while preserving every valid canonical permission.
     *
     * @param  array<int, mixed>  $rawPermissions
     * @return array<int, string>
     */
    public static function sanitizeLegacy(array $rawPermissions, bool $allowGlobalWildcard = false): array
    {
        return self::validateAndNormalize($rawPermissions, $allowGlobalWildcard)['normalized'];
    }

    /**
     * Standard seeded role permission sets with Separation of Duties (SoD).
     *
     * @return array<string, array<int, string>>
     */
    public static function seededRolePermissions(): array
    {
        return [
            'super_admin' => ['*'],
            'store_manager' => [
                'dashboard.view',
                'products.view', 'products.create', 'products.update', 'products.delete', 'products.view_cost', 'products.export', 'products.import',
                'barcode.view', 'barcode.create',
                'product_categories.view', 'product_categories.create', 'product_categories.update', 'product_categories.delete',
                'sub_categories.view', 'sub_categories.create', 'sub_categories.update', 'sub_categories.delete',
                'variations.view', 'variations.create', 'variations.update', 'variations.delete',
                'brands.view', 'brands.create', 'brands.update', 'brands.delete',
                'units.view', 'units.create', 'units.update', 'units.delete',
                'adjustments.view', 'adjustments.create', 'adjustments.update', 'adjustments.delete', 'adjustments.approve', 'adjustments.export',
                'quotations.view', 'quotations.create', 'quotations.update', 'quotations.delete', 'quotations.convert_sale', 'quotations.export',
                'purchases.view', 'purchases.create', 'purchases.update', 'purchases.delete', 'purchases.pay', 'purchases.export',
                'purchase_returns.view', 'purchase_returns.create', 'purchase_returns.update', 'purchase_returns.delete', 'purchase_returns.pay', 'purchase_returns.export',
                'sales.view', 'sales.create', 'sales.update', 'sales.delete', 'sales.void', 'sales.pay', 'sales.export',
                'pos.view', 'pos.checkout', 'pos.discount',
                'cash_register.view', 'cash_register.open_close', 'cash_register.view_expected',
                'sale_returns.view', 'sale_returns.create', 'sale_returns.update', 'sale_returns.delete', 'sale_returns.pay', 'sale_returns.export',
                'transfers.view', 'transfers.create', 'transfers.update', 'transfers.delete', 'transfers.receive', 'transfers.pay', 'transfers.export',
                'expenses.view', 'expenses.create', 'expenses.update', 'expenses.pay', 'expenses.export',
                'expense_categories.view', 'expense_categories.create', 'expense_categories.update',
                'customers.view', 'customers.create', 'customers.update', 'customers.delete', 'customers.export', 'customers.import',
                'customer_groups.view', 'customer_groups.create', 'customer_groups.update', 'customer_groups.delete',
                'suppliers.view', 'suppliers.create', 'suppliers.update', 'suppliers.delete', 'suppliers.export', 'suppliers.import',
                'supplier_categories.view', 'supplier_categories.create', 'supplier_categories.update', 'supplier_categories.delete',
                'users.view', 'users.create', 'users.update',
                'roles.view',
                'reports.view', 'reports.export',
                'report_sales.view', 'report_purchases.view', 'report_stock.view', 'report_stock_alert.view',
                'report_stock_ledger.view', 'report_profit_loss.view', 'report_cashier_audit.view',
                'report_expense.view', 'report_top_selling.view', 'report_register.view', 'report_z_report.view',
                'report_customer.view', 'report_supplier.view',
            ],
            'cashier' => [
                'dashboard.view',
                'pos.view', 'pos.checkout',
                'cash_register.view', 'cash_register.open_close',
                'sales.view', 'sales.create',
                'sale_returns.view', 'sale_returns.create',
                'customers.view', 'customers.create',
                'products.view', 'barcode.view',
                'report_sales.view', 'report_cashier_audit.view',
            ],
            'inventory_clerk' => [
                'dashboard.view',
                'products.view', 'products.create', 'products.update',
                'barcode.view', 'barcode.create',
                'product_categories.view', 'product_categories.create', 'product_categories.update',
                'sub_categories.view', 'sub_categories.create', 'sub_categories.update',
                'variations.view', 'variations.create', 'variations.update',
                'brands.view', 'brands.create', 'brands.update',
                'units.view', 'units.create', 'units.update',
                'adjustments.view', 'adjustments.create', 'adjustments.update',
                'transfers.view', 'transfers.create', 'transfers.update', 'transfers.receive',
                'purchases.view', 'purchases.create', 'purchases.update',
                'purchase_returns.view', 'purchase_returns.create',
                'suppliers.view', 'suppliers.create', 'suppliers.update',
                'supplier_categories.view',
                'report_stock.view', 'report_stock_alert.view', 'report_stock_ledger.view', 'report_dead_stock.view',
            ],
            'accountant' => [
                'dashboard.view',
                'products.view', 'products.view_cost', 'products.export',
                'expenses.view', 'expenses.create', 'expenses.update', 'expenses.pay', 'expenses.export',
                'expense_categories.view', 'expense_categories.create', 'expense_categories.update',
                'sales.view', 'sales.pay', 'sales.export',
                'sale_returns.view', 'sale_returns.pay', 'sale_returns.export',
                'purchases.view', 'purchases.pay', 'purchases.export',
                'purchase_returns.view', 'purchase_returns.pay', 'purchase_returns.export',
                'transfers.view', 'transfers.pay', 'transfers.export',
                'cash_register.view', 'cash_register.view_expected',
                'customers.view', 'customers.export',
                'suppliers.view', 'suppliers.export',
                'currencies.view', 'payment_methods.view',
                'reports.view', 'reports.export',
                'report_sales.view', 'report_purchases.view', 'report_expense.view',
                'report_profit_loss.view', 'report_cash_flow.view',
                'report_ar_aging.view', 'report_ap_aging.view', 'report_product_margins.view',
                'report_cashier_audit.view', 'report_register.view', 'report_z_report.view',
                'report_sales_return.view', 'report_purchase_return.view',
                'report_commercial_tax.view', 'report_customer.view', 'report_supplier.view',
            ],
        ];
    }
}
