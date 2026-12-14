<?php

namespace App\Support;

/**
 * The permission catalogue — the single source of truth for what a tenant role
 * can be granted.
 *
 * The shape mirrors the sidebar the user actually sees: a list of nav GROUPS
 * ("Point of sale", "Tables", …), each holding the MODULES that are the screens
 * inside it ("POS Terminal", "Cash drawer", …), and each module carrying the
 * ABILITIES that make sense for that screen.
 *
 * Abilities are named for what someone DOES, not for a database verb. "Delete a
 * POS Terminal" means nothing in a restaurant; "void a line" and "give a
 * discount" mean something an owner can reason about. Every ability here maps to
 * at least one real endpoint — nothing in this list is decorative.
 *
 * A permission name is always "{module}.{ability}", e.g. `pos.register.void_line`
 * or `tables.plan.merge`. Module keys match the Vue route names one-for-one so
 * the router guard, the sidebar filter and the API middleware all key off the
 * same string.
 *
 * `view` is the gate for reaching the screen at all; every other ability gates
 * an action on it. Granting an action without `view` is meaningless, so both the
 * UI and PermissionService add `view` automatically.
 */
class Permissions
{
    /** Every module has this one: it is what puts the screen in the sidebar. */
    public const VIEW = 'view';

    /** Fallback wording when a module does not label an ability itself. */
    public const ABILITY_LABELS = [
        'view' => 'View',
        'create' => 'Create',
        'edit' => 'Edit',
        'delete' => 'Delete',
        'export' => 'Export',
    ];

    /**
     * Permissions introduced to take over from older ones: new name => the
     * old names that used to grant the same thing.
     *
     * The first time a catalogue sync creates one of these, every role (and
     * user) holding any of the old names is given the new one, so nobody
     * loses a screen they could open before. It happens only then — once the
     * new permission exists, the two are independent and an admin's later
     * edits are never overridden.
     */
    public const CARRIED_OVER = [
        // Reports became their own group (the old kitchen one is retired).
        'reports.kitchen.view' => ['kds.reports.view'],
        'reports.menu.view' => ['reports.sales.view'],
        'reports.customers.view' => ['customers.index.view_ledger'],
        'reports.suppliers.view' => ['purchasing.suppliers.view_ledger'],
        'reports.purchases.view' => ['purchasing.receipts.view', 'purchasing.returns.view'],
        'hr.shifts.view' => ['hr.attendance.manage_shifts', 'hr.attendance.assign_roster'],
        'hr.shifts.create' => ['hr.attendance.manage_shifts'],
        'hr.shifts.edit' => ['hr.attendance.manage_shifts'],
        'hr.shifts.delete' => ['hr.attendance.manage_shifts'],
        'hr.shifts.assign' => ['hr.attendance.assign_roster'],
        'hr.attendance.edit' => ['hr.attendance.mark'],
        // Posting a run IS approving it — one step, renamed for what it means.
        'hr.payroll.approve' => ['hr.payroll.post'],
        'hr.payroll.settings' => ['hr.payroll.create'],
        'hr.commissions.view' => ['hr.payroll.view'],
        'hr.commissions.delete' => ['hr.employees.manage_pay'],
        'hr.salary-components.view' => ['hr.employees.view'],
        'hr.salary-components.manage' => ['hr.employees.manage_pay'],
        'hr.advances.view' => ['hr.employees.view'],
        'hr.advances.manage' => ['hr.employees.manage_pay'],
        'accounting.reports.view' => ['accounting.ledger.view'],
        'settings.pos.view' => ['settings.appearance.view'],
        'settings.pos.edit' => ['settings.appearance.edit'],
        'pos.payment.take' => ['pos.register.sell'],
        'catalogue.costs.view' => ['catalogue.recipes.view', 'inventory.stock.view', 'catalogue.inventory.view'],
    ];

    /**
     * The catalogue. Order matters — the UI renders groups in this order and it
     * matches TenantLayout's sidebar. Each module's `abilities` is an ordered
     * map of ability key => the words shown on its toggle.
     *
     * @return array<string, array{label: string, modules: array<string, array{label: string, abilities: array<string, string>}>}>
     */
    public static function tree(): array
    {
        return [
            'dashboard' => [
                'label' => 'Dashboard',
                'modules' => [
                    'dashboard' => [
                        'label' => 'Dashboard',
                        'abilities' => [
                            'view' => 'See the dashboard',
                        ],
                    ],
                ],
            ],

            'pos' => [
                'label' => 'Point of sale',
                'modules' => [
                    'pos.register' => [
                        'label' => 'POS Terminal',
                        'abilities' => [
                            'view' => 'Open the till',
                            'sell' => 'Ring up orders and send them to the kitchen',
                            'discount' => 'Give a manual discount',
                            'price_override' => 'Override a price',
                            'void_line' => 'Void a line',
                            'void_order' => 'Void a whole order',
                        ],
                    ],
                    // Its own switch, so a waiter can send orders without being
                    // able to charge them.
                    'pos.payment' => [
                        'label' => 'Take payment',
                        'abilities' => [
                            'take' => 'Charge orders and take payment',
                        ],
                    ],

                    // The drawer is deliberately TWO rows in this list, because it
                    // is two people's jobs: a cashier works their own drawer, and a
                    // manager opens it for them and closes it afterwards. Since the
                    // Roles screen grants a whole row at a time, one combined row
                    // would quietly hand a cashier the authority to open and close
                    // their own till — which is the thing the handshake prevents.
                    // NOTE: verifying the opening float is deliberately NOT a
                    // permission. A cashier handed a drawer must count it before
                    // the till will sell, so making it grantable would only give
                    // somebody a way to switch off a mandatory step. The endpoint
                    // is guarded by ownership instead — you may only verify a
                    // pending drawer that was opened for you.
                    'pos.session' => [
                        'label' => 'Cash drawer',
                        'abilities' => [
                            'view' => 'See own drawer',
                            'movement' => 'Record petty cash, payouts and drops',
                            'declare' => 'Declare the end-of-day count',
                        ],
                    ],

                    'pos.supervision' => [
                        'label' => 'Cash drawer supervision',
                        'abilities' => [
                            'view' => 'See every cashier’s drawer',
                            'open' => 'Open a drawer for a cashier',
                            'close' => 'Verify the cash and close a drawer',
                        ],
                    ],

                    'pos.history' => [
                        'label' => 'Sale history',
                        'abilities' => [
                            'view' => 'See own sales',
                            'reprint' => 'Reprint a receipt',
                        ],
                    ],

                    // Reading another cashier's sales, and reversing one, are
                    // supervisor powers rather than part of working the till.
                    'pos.history-all' => [
                        'label' => 'All cashiers’ sales',
                        'abilities' => [
                            'view' => 'See every cashier’s sales',
                            'void' => 'Void a completed sale',
                        ],
                    ],
                ],
            ],

            'tables' => [
                'label' => 'Tables',
                'modules' => [
                    'tables.plan' => [
                        'label' => 'Floor plan',
                        'abilities' => [
                            'view' => 'See the floor',
                            'seat' => 'Seat guests at a table',
                            'transfer' => 'Move a table or change its waiter',
                            'merge' => 'Merge tables',
                            'split' => 'Split a bill',
                            'close' => 'Settle and free the table',
                        ],
                    ],
                    'tables.manage' => [
                        'label' => 'Floors & tables',
                        'abilities' => [
                            'view' => 'See the layout',
                            'create' => 'Add floors and tables',
                            'edit' => 'Rename and resize',
                            'arrange' => 'Drag tables into position',
                            'delete' => 'Remove floors and tables',
                        ],
                    ],
                ],
            ],

            'customers' => [
                'label' => 'Customers & delivery',
                'modules' => [
                    'customers.index' => [
                        'label' => 'Customers',
                        'abilities' => [
                            'view' => 'Look customers up',
                            'create' => 'Add a customer',
                            'edit' => 'Edit details and addresses',
                            'delete' => 'Remove an address',
                            'view_ledger' => 'See balances and the customer statement',
                            'record_payment' => 'Receive money against a tab',
                            'adjust_balance' => 'Write off or correct a balance',
                            'redeem_points' => 'Redeem loyalty points',
                            'adjust_points' => 'Hand out or take back points',
                        ],
                    ],
                    'delivery.board' => [
                        'label' => 'Delivery board',
                        'abilities' => [
                            'view' => 'See the dispatch board',
                            'create' => 'Create a delivery run',
                            'assign' => 'Assign a rider',
                            'dispatch' => 'Send a rider out',
                            'complete' => 'Mark delivered or failed',
                            'settle' => 'Settle rider cash',
                        ],
                    ],
                    'delivery.setup' => [
                        'label' => 'Zones & riders',
                        'abilities' => [
                            'view' => 'See zones and riders',
                            'manage_zones' => 'Set up delivery zones',
                            'manage_riders' => 'Manage the rider list',
                            'delete' => 'Remove a zone',
                        ],
                    ],
                ],
            ],

            'pricing' => [
                'label' => 'Pricing & deals',
                'modules' => [
                    'pricing.rules' => [
                        'label' => 'Price rules',
                        'abilities' => [
                            'view' => 'See price rules',
                            'create' => 'Add a rule',
                            'edit' => 'Change a rule',
                            'delete' => 'Remove a rule',
                        ],
                    ],
                    'pricing.combos' => [
                        'label' => 'Combos',
                        'abilities' => [
                            'view' => 'See combos',
                            'create' => 'Build a combo',
                            'edit' => 'Change a combo',
                            'delete' => 'Remove a combo',
                        ],
                    ],
                ],
            ],

            'catalogue' => [
                'label' => 'Catalogue',
                'modules' => [
                    'catalogue.menu-items' => [
                        'label' => 'Menu items',
                        'abilities' => [
                            'view' => 'See the menu',
                            'create' => 'Add an item',
                            'edit' => 'Edit items and variants',
                            'change_price' => 'Change selling prices',
                            'delete' => 'Remove an item',
                        ],
                    ],
                    'catalogue.categories' => [
                        'label' => 'Categories',
                        'abilities' => [
                            'view' => 'See categories',
                            'create' => 'Add a category',
                            'edit' => 'Rename and reorder',
                            'delete' => 'Remove a category',
                        ],
                    ],
                    'catalogue.modifier-groups' => [
                        'label' => 'Modifiers',
                        'abilities' => [
                            'view' => 'See modifier groups',
                            'create' => 'Add a group',
                            'edit' => 'Change options and prices',
                            'delete' => 'Remove a group',
                        ],
                    ],
                    // Money is its own switch: the kitchen needs to know what goes
                    // into a dish, not what it sells for or what the shelf is worth.
                    'catalogue.costs' => [
                        'label' => 'Costs & margins',
                        'abilities' => [
                            'view' => 'See food cost, margins, prices and stock value',
                        ],
                    ],
                    'catalogue.recipes' => [
                        'label' => 'Recipes',
                        'abilities' => [
                            'view' => 'See recipes',
                            'edit' => 'Change what an item consumes',
                        ],
                    ],
                    'catalogue.inventory' => [
                        'label' => 'Inventory items',
                        'abilities' => [
                            'view' => 'See ingredients',
                            'create' => 'Add an ingredient',
                            'edit' => 'Edit units and costs',
                            'delete' => 'Remove an ingredient',
                        ],
                    ],
                    'catalogue.units' => [
                        'label' => 'Units',
                        'abilities' => [
                            'view' => 'See units',
                            'create' => 'Add units and conversions',
                            'edit' => 'Edit a unit',
                            'delete' => 'Remove units and conversions',
                        ],
                    ],
                    'catalogue.taxes' => [
                        'label' => 'Taxes',
                        'abilities' => [
                            'view' => 'See tax rates',
                            'create' => 'Add a tax',
                            'edit' => 'Change a rate',
                            'delete' => 'Remove a tax',
                        ],
                    ],
                ],
            ],

            'kitchen' => [
                'label' => 'Kitchen',
                'modules' => [
                    'kds.board' => [
                        'label' => 'Kitchen display',
                        'abilities' => [
                            'view' => 'See live tickets',
                            'start' => 'Start prepping a ticket',
                            'bump' => 'Bump a ticket',
                            'recall' => 'Recall a bumped ticket',
                        ],
                    ],
                    'kds.stations' => [
                        'label' => 'Stations',
                        'abilities' => [
                            'view' => 'See stations',
                            'create' => 'Add a station',
                            'edit' => 'Rename a station',
                            'route_items' => 'Choose which items go where',
                            'delete' => 'Remove a station',
                        ],
                    ],
                ],
            ],

            'inventory' => [
                'label' => 'Inventory',
                'modules' => [
                    'inventory.stock' => [
                        'label' => 'Stock on hand',
                        'abilities' => [
                            'view' => 'See stock on hand',
                            'adjust' => 'Adjust stock by hand',
                        ],
                    ],
                    'inventory.wastage' => [
                        'label' => 'Wastage',
                        'abilities' => [
                            'view' => 'See wastage records',
                            'record' => 'Record wastage',
                        ],
                    ],
                    'inventory.counts' => [
                        'label' => 'Stock counts',
                        'abilities' => [
                            'view' => 'See stock counts',
                            'start' => 'Start a count',
                            'enter' => 'Enter counted stock',
                            'post' => 'Post the variances',
                            'cancel' => 'Cancel a count',
                        ],
                    ],
                ],
            ],

            'purchasing' => [
                'label' => 'Purchasing',
                'modules' => [
                    'purchasing.suppliers' => [
                        'label' => 'Suppliers',
                        'abilities' => [
                            'view' => 'See suppliers',
                            'create' => 'Add a supplier',
                            'edit' => 'Edit terms, contacts and bank details',
                            'view_ledger' => 'See balances and the supplier statement',
                            'delete' => 'Remove a supplier',
                        ],
                    ],
                    'purchasing.orders' => [
                        'label' => 'Purchase orders',
                        'abilities' => [
                            'view' => 'See purchase orders',
                            'create' => 'Raise a draft order',
                            'edit' => 'Change a draft order',
                            'confirm' => 'Confirm an order to the supplier',
                            'cancel' => 'Cancel or delete an order',
                        ],
                    ],
                    'purchasing.receipts' => [
                        'label' => 'Goods receipts',
                        'abilities' => [
                            'view' => 'See deliveries',
                            'receive' => 'Receive stock against an order',
                        ],
                    ],
                    'purchasing.returns' => [
                        'label' => 'Purchase returns',
                        'abilities' => [
                            'view' => 'See returns to suppliers',
                            'create' => 'Draft and edit returns',
                            'confirm' => 'Confirm returns — move stock and credit the supplier',
                        ],
                    ],
                    'purchasing.payments' => [
                        'label' => 'Supplier payments',
                        'abilities' => [
                            'view' => 'See payments and what is owed',
                            'record' => 'Pay a supplier',
                            'reverse' => 'Reverse a payment',
                        ],
                    ],
                ],
            ],

            'hr' => [
                'label' => 'Staff & payroll',
                'modules' => [
                    'hr.employees' => [
                        'label' => 'Staff',
                        'abilities' => [
                            'view' => 'See staff records',
                            'create' => 'Add an employee',
                            'edit' => 'Edit an employee',
                            'manage_pay' => 'Set salary, advances and deductions',
                            'delete' => 'Retire an employee',
                        ],
                    ],
                    'hr.attendance' => [
                        'label' => 'Attendance',
                        'abilities' => [
                            'view' => 'See attendance and its report',
                            'mark' => 'Clock staff in and out, add attendance and leave',
                            'edit' => 'Correct or remove a record',
                            'settings' => 'Change the attendance settings',
                        ],
                    ],
                    'hr.shifts' => [
                        'label' => 'Shifts',
                        'abilities' => [
                            'view' => 'See shifts and the planner',
                            'create' => 'Add a shift',
                            'edit' => 'Change a shift',
                            'delete' => 'Remove a shift',
                            'assign' => 'Plan who works which shift',
                        ],
                    ],
                    'hr.payroll' => [
                        'label' => 'Payroll',
                        'abilities' => [
                            'view' => 'See payroll runs and payslips',
                            'create' => 'Start a payroll run',
                            'approve' => 'Approve a run and post it to the ledger',
                            'mark_paid' => 'Mark a run as paid',
                            'delete' => 'Delete a draft run',
                            'settings' => 'Change the payroll settings',
                        ],
                    ],
                    'hr.commissions' => [
                        'label' => 'Commission',
                        'abilities' => [
                            'view' => 'See the commission ledger',
                            'delete' => 'Withdraw an unpaid commission',
                        ],
                    ],
                    'hr.salary-components' => [
                        'label' => 'Salary components',
                        'abilities' => [
                            'view' => 'See salary components and assignments',
                            'manage' => 'Create, edit and assign components',
                        ],
                    ],
                    'hr.advances' => [
                        'label' => 'Advances & loans',
                        'abilities' => [
                            'view' => 'See advances and loans',
                            'manage' => 'Issue, repay and write off advances',
                        ],
                    ],
                ],
            ],

            'accounting' => [
                'label' => 'Accounting',
                'modules' => [
                    'accounting.expenses' => [
                        'label' => 'Expenses',
                        'abilities' => [
                            'view' => 'See expenses',
                            'record' => 'Record an expense',
                            'manage_categories' => 'Manage expense categories',
                        ],
                    ],
                    'accounting.ledger' => [
                        'label' => 'Accounts & journal',
                        'abilities' => [
                            'view' => 'See accounts and the journal',
                            'manage_accounts' => 'Manage the chart of accounts',
                            'post_journal' => 'Post a journal entry',
                        ],
                    ],
                    'accounting.reports' => [
                        'label' => 'Accounting reports',
                        'abilities' => [
                            'view' => 'See financial statements',
                        ],
                    ],
                ],
            ],

            'reports' => [
                'label' => 'Reports',
                'modules' => [
                    'reports.suite' => [
                        'label' => 'Report suite',
                        'abilities' => [
                            'view' => 'Run the reports',
                            'export' => 'Export to CSV',
                        ],
                    ],
                    'reports.sales' => [
                        'label' => 'Sales reports',
                        'abilities' => [
                            'view' => 'See sales reports',
                        ],
                    ],
                    'reports.menu' => [
                        'label' => 'Menu reports',
                        'abilities' => [
                            'view' => 'See menu item, category and profitability reports',
                        ],
                    ],

                    'reports.tables' => [
                        'label' => 'Operations — tables',
                        'abilities' => [
                            'view' => 'See table reports',
                        ],
                    ],
                    'reports.delivery' => [
                        'label' => 'Operations — delivery',
                        'abilities' => [
                            'view' => 'See delivery and rider reports',
                        ],
                    ],
                    'reports.promotions' => [
                        'label' => 'Operations — promotions',
                        'abilities' => [
                            'view' => 'See promotion reports',
                        ],
                    ],
                    'reports.kitchen' => [
                        'label' => 'Operations — kitchen',
                        'abilities' => [
                            'view' => 'See prep-time reports',
                        ],
                    ],

                    'reports.recipes' => [
                        'label' => 'Recipe reports',
                        'abilities' => [
                            'view' => 'See recipe cost and usage reports',
                        ],
                    ],
                    'reports.inventory' => [
                        'label' => 'Inventory reports',
                        'abilities' => [
                            'view' => 'See inventory reports',
                        ],
                    ],
                    'reports.customers' => [
                        'label' => 'Customer reports',
                        'abilities' => [
                            'view' => 'See customer balance and activity reports',
                        ],
                    ],
                    'reports.suppliers' => [
                        'label' => 'Supplier reports',
                        'abilities' => [
                            'view' => 'See supplier balance and activity reports',
                        ],
                    ],
                    'reports.purchases' => [
                        'label' => 'Purchase reports',
                        'abilities' => [
                            'view' => 'See received purchases and returns',
                        ],
                    ],
                ],
            ],

            'integrations' => [
                'label' => 'Integrations',
                'modules' => [
                    'integrations.fiscal' => [
                        'label' => 'Fiscal invoicing',
                        'abilities' => [
                            'view' => 'See the filing log',
                            'configure' => 'Set fiscal credentials',
                            'retry' => 'Retry a failed filing',
                        ],
                    ],
                    'integrations.aggregators' => [
                        'label' => 'Aggregators',
                        'abilities' => [
                            'view' => 'See aggregator accounts',
                            'create' => 'Connect an aggregator',
                            'edit' => 'Edit an aggregator',
                            'map_skus' => 'Map aggregator SKUs to menu items',
                            'delete' => 'Delete an aggregator or a SKU mapping',
                        ],
                    ],
                ],
            ],

            'settings' => [
                'label' => 'Settings',
                'modules' => [
                    'settings.users' => [
                        'label' => 'Users',
                        'abilities' => [
                            'view' => 'See staff logins',
                            'create' => 'Add a login',
                            'edit' => 'Edit a login and its roles',
                            'disable' => 'Disable or re-enable a login',
                        ],
                    ],
                    'settings.roles' => [
                        'label' => 'Roles & permissions',
                        'abilities' => [
                            'view' => 'See roles',
                            'create' => 'Create a role',
                            'edit' => 'Change what a role can reach',
                            'delete' => 'Delete a role',
                        ],
                    ],
                    'settings.branches' => [
                        'label' => 'Branches',
                        'abilities' => [
                            'view' => 'See the outlets',
                            'create' => 'Open a new branch',
                            'edit' => 'Edit branch details',
                            'close' => 'Close or re-open a branch',
                        ],
                    ],
                    'settings.appearance' => [
                        'label' => 'Appearance & receipt',
                        'abilities' => [
                            'view' => 'See the branding and receipt setup',
                            'edit' => 'Change the logo, colours and receipt wording',
                        ],
                    ],
                    'settings.pos' => [
                        'label' => 'Point of sale',
                        'abilities' => [
                            'view' => 'See the till defaults',
                            'edit' => 'Change the till defaults',
                        ],
                    ],
                    // The plan, what it includes, how long is left and the
                    // invoices. Reading only — plans are changed by the platform.
                    'settings.subscription' => [
                        'label' => 'Subscription',
                        'abilities' => [
                            'view' => 'See the plan, its modules and the invoices',
                        ],
                    ],
                    'settings.payment-methods' => [
                        'label' => 'Payment methods',
                        'abilities' => [
                            'view' => 'See tender types',
                            'create' => 'Add a tender type',
                            'edit' => 'Edit a tender type',
                            'delete' => 'Remove a tender type',
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * Every permission name in the catalogue, flat.
     *
     * @return array<int, string>
     */
    public static function all(): array
    {
        $names = [];

        foreach (self::tree() as $group) {
            foreach ($group['modules'] as $module => $definition) {
                foreach (array_keys($definition['abilities']) as $ability) {
                    $names[] = $module.'.'.$ability;
                }
            }
        }

        return $names;
    }

    /**
     * Flat map of module key => definition, with its group attached.
     *
     * @return array<string, array{group: string, group_label: string, label: string, abilities: array<string, string>}>
     */
    public static function modules(): array
    {
        $modules = [];

        foreach (self::tree() as $groupKey => $group) {
            foreach ($group['modules'] as $module => $definition) {
                $modules[$module] = $definition + [
                    'group' => $groupKey,
                    'group_label' => $group['label'],
                ];
            }
        }

        return $modules;
    }

    /** Does this permission name exist in the catalogue? */
    public static function exists(string $permission): bool
    {
        return in_array($permission, self::all(), true);
    }

    /**
     * Every permission belonging to one module.
     *
     * @return array<int, string>
     */
    public static function forModule(string $module): array
    {
        $definition = self::modules()[$module] ?? null;

        if (! $definition) {
            return [];
        }

        return array_map(
            fn (string $ability) => $module.'.'.$ability,
            array_keys($definition['abilities']),
        );
    }

    /**
     * Every permission belonging to one nav group.
     *
     * @return array<int, string>
     */
    public static function forGroup(string $group): array
    {
        $names = [];

        foreach (self::modules() as $module => $definition) {
            if ($definition['group'] === $group) {
                $names = array_merge($names, self::forModule($module));
            }
        }

        return $names;
    }

    /** Compose a permission name. */
    public static function p(string $module, string $ability): string
    {
        return $module.'.'.$ability;
    }

    /**
     * The starting permission set for each built-in role. A tenant admin can
     * change any of it afterwards — this is only what a freshly provisioned
     * tenant begins with, so the six standard roles are useful on day one.
     *
     * `admin` holds everything and bypasses the check entirely (see
     * AppServiceProvider's Gate::before), so it can never be locked out.
     *
     * @return array<int, string>
     */
    public static function defaultsForRole(string $role): array
    {
        return match ($role) {
            Roles::ADMIN => self::all(),

            Roles::MANAGER => array_values(array_merge(
                array_diff(
                    self::all(),
                    // A branch manager can run the complete restaurant, but
                    // branch ownership stays with the tenant owner.
                    self::forModule('settings.branches'),
                ),
            )),

            // A cashier works their own till and their own drawer: they verify
            // the float a manager set and declare the closing count, but never
            // open or close a session themselves.
            Roles::CASHIER => [
                self::p('dashboard', 'view'),
                self::p('pos.register', 'view'),
                self::p('pos.register', 'sell'),
                self::p('pos.payment', 'take'),
                self::p('pos.session', 'view'),
                self::p('pos.session', 'movement'),
                self::p('pos.session', 'declare'),
                self::p('pos.history', 'view'),
                self::p('pos.history', 'reprint'),
                self::p('tables.plan', 'view'),
                self::p('tables.plan', 'seat'),
                self::p('tables.plan', 'split'),
                self::p('tables.plan', 'close'),
                self::p('customers.index', 'view'),
                self::p('customers.index', 'create'),
                self::p('customers.index', 'edit'),
                // A bill can go on a tab at the till, so the cashier has to be
                // able to see what the tab already carries.
                self::p('customers.index', 'view_ledger'),
                self::p('customers.index', 'redeem_points'),
            ],

            Roles::KITCHEN => [
                self::p('kds.board', 'view'),
                self::p('kds.board', 'start'),
                self::p('kds.board', 'bump'),
                self::p('kds.board', 'recall'),
                self::p('kds.stations', 'view'),
                self::p('reports.kitchen', 'view'),
                self::p('catalogue.recipes', 'view'),
                self::p('inventory.stock', 'view'),
                self::p('inventory.wastage', 'view'),
                self::p('inventory.wastage', 'record'),
            ],

            Roles::WAITER => [
                self::p('dashboard', 'view'),
                self::p('tables.plan', 'view'),
                self::p('tables.plan', 'seat'),
                self::p('tables.plan', 'transfer'),
                self::p('tables.plan', 'merge'),
                self::p('tables.plan', 'split'),
                self::p('pos.register', 'view'),
                self::p('pos.register', 'sell'),
                self::p('pos.history', 'view'),
                self::p('customers.index', 'view'),
                self::p('customers.index', 'create'),
                self::p('kds.board', 'view'),
            ],

            Roles::STOREKEEPER => array_merge(
                [self::p('dashboard', 'view')],
                self::forGroup('inventory'),
                self::forGroup('purchasing'),
                [
                    self::p('catalogue.inventory', 'view'),
                    self::p('catalogue.inventory', 'edit'),
                    self::p('catalogue.units', 'view'),
                    self::p('catalogue.recipes', 'view'),
                    // Buying needs prices.
                    self::p('catalogue.costs', 'view'),
                    self::p('reports.inventory', 'view'),
                    self::p('reports.recipes', 'view'),
                    self::p('reports.suppliers', 'view'),
                    self::p('reports.purchases', 'view'),
                ],
            ),

            default => [],
        };
    }
}
