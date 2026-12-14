<?php

return [
    // Days a subscription stays in "grace" after its paid period ends before
    // it expires and the tenant is locked out. Zero expires it straight away.
    'grace_days' => (int) env('BILLING_GRACE_DAYS', 3),

    // Days a cancelled (soft-deleted) tenant is retained before it is purged
    // by the scheduled job.
    'retention_days' => (int) env('BILLING_RETENTION_DAYS', 30),

    // Default trial length used when a plan does not specify one.
    'default_trial_days' => (int) env('BILLING_TRIAL_DAYS', 14),

    'warn_days' => [7, 3, 1],

    'support_email' => env('BILLING_SUPPORT_EMAIL', 'support@sheraian.com'),
    'support_phone' => env('BILLING_SUPPORT_PHONE'),

    'limits' => ['max_branches', 'max_users', 'max_terminals'],

    'legacy_flags' => [
        'kitchen_display' => 'kitchen',
        'delivery' => 'delivery',
        'loyalty' => 'customers',
        'inventory' => 'inventory',
        'multi_branch' => 'multi_branch',
    ],
    'flags' => ['kitchen_display', 'delivery', 'loyalty', 'inventory', 'multi_branch'],

    'modules' => [
        [
            'slug' => 'pos',
            'name' => 'Point of sale',
            'core' => true,
            'icon' => 'ShoppingCart',
            'description' => 'The till, register sessions, sales history and sales reports.'
        ],
        [
            'slug' => 'catalogue',
            'name' => 'Menu & catalogue',
            'core' => true,
            'icon' => 'UtensilsCrossed',
            'description' => 'Menu items, categories, modifiers, units and taxes.'
        ],
        [
            'slug' => 'settings',
            'name' => 'Users & settings',
            'core' => true,
            'icon' => 'Settings',
            'description' => 'Users, roles, branches and appearance.'
        ],

        [
            'slug' => 'tables',
            'name' => 'Tables & floor plan',
            'icon' => 'LayoutGrid',
            'description' => 'Dine-in: floor plan, table visits, splits and table reports.'
        ],
        [
            'slug' => 'kitchen',
            'name' => 'Kitchen display',
            'icon' => 'ChefHat',
            'description' => 'Kitchen display board, stations and prep-time reports.'
        ],
        [
            'slug' => 'delivery',
            'name' => 'Delivery',
            'icon' => 'Bike',
            'description' => 'Zones, riders, the delivery board and cash on delivery.'
        ],
        [
            'slug' => 'customers',
            'name' => 'Customers & loyalty',
            'icon' => 'Users',
            'description' => 'Customer accounts, credit, statements and loyalty points.'
        ],
        [
            'slug' => 'pricing',
            'name' => 'Pricing & deals',
            'icon' => 'Tags',
            'description' => 'Price rules, happy hours, combos and promotion reports.'
        ],
        [
            'slug' => 'inventory',
            'name' => 'Inventory & recipes',
            'icon' => 'Warehouse',
            'description' => 'Stock levels, movements, counts, recipes and inventory reports.'
        ],
        [
            'slug' => 'purchasing',
            'name' => 'Purchasing',
            'icon' => 'ClipboardList',
            'description' => 'Suppliers, purchase orders, deliveries, returns and payments.'
        ],
        [
            'slug' => 'hr',
            'name' => 'Staff & payroll',
            'icon' => 'UserCog',
            'description' => 'Employees, attendance and payroll.'
        ],
        [
            'slug' => 'accounting',
            'name' => 'Accounting',
            'icon' => 'Calculator',
            'description' => 'Chart of accounts, journal, expenses and financial statements.'
        ],
        [
            'slug' => 'reports',
            'name' => 'Reports',
            'icon' => 'FileBarChart',
            'description' => 'Sales, operations, cashier, tax and performance reports.'
        ],
        [
            'slug' => 'integrations',
            'name' => 'Integrations',
            'icon' => 'Plug',
            'description' => 'Fiscal invoicing (FBR) and delivery aggregators.'
        ],
        [
            'slug' => 'multi_branch',
            'name' => 'Multiple branches',
            'icon' => 'Building2',
            'description' => 'Run more than one outlet under the same account.'
        ],
    ],

    'module_routes' => [
        'tables' => 'tables',
        'reports.tables' => 'tables',
        'kds' => 'kitchen',
        'delivery' => 'delivery',
        'reports.delivery' => 'delivery',
        'customers' => 'customers',
        'pricing' => 'pricing',
        'reports.promotions' => 'pricing',
        'inventory' => 'inventory',
        'catalogue.recipes' => 'inventory',
        'catalogue.inventory' => 'inventory',
        'reports.inventory' => 'inventory',
        'reports.recipes' => 'inventory',
        'purchasing' => 'purchasing',
        'hr' => 'hr',
        'accounting' => 'accounting',
        'reports.suite' => 'reports',
        'integrations' => 'integrations',
    ],
];