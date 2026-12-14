import { createRouter, createWebHistory } from 'vue-router';
import { toast } from 'vue-sonner';
import { useAuthStore } from '@/stores/auth';
import { usePlatformAuthStore } from '@/stores/platformAuth';
import { restoreRememberedSession } from '@/lib/session';
import { applyPageMeta } from '@/lib/pageMeta';
import { moduleForRoute, BLOCKED_SAFE_ROUTES } from '@/lib/modules';
import { preloadDashboard } from '@/lib/dashboardBootstrap';

const routes = [
    // Login is the home page of the project. It lives at the root path and is
    // still reachable at /login for existing links and redirects.
    {
        path: '/',
        alias: '/login',
        name: 'login',
        component: () => import('@/pages/Login.vue'),
        meta: { guest: true },
    },
    // Password recovery — the emailed link lands on /reset-password?token=…&email=…
    {
        path: '/forgot-password',
        name: 'password.forgot',
        component: () => import('@/pages/ForgotPassword.vue'),
        meta: { guest: true },
    },
    {
        path: '/reset-password',
        name: 'password.reset',
        component: () => import('@/pages/ResetPassword.vue'),
        meta: { guest: true },
    },
    // Tenant area
    {
        path: '/app',
        component: () => import('@/layouts/TenantLayout.vue'),
        meta: { requiresAuth: true },
        children: [
            {
                path: '',
                name: 'dashboard',
                component: () => import('@/pages/Dashboard.vue'),
            },
            // Cashier / reports (Phase 3)
            {
                path: 'pos',
                name: 'pos.register',
                component: () => import('@/pages/pos/Register.vue'),
            },
            {
                path: 'pos/session',
                name: 'pos.session',
                // Your own drawer, or supervising everyone's.
                meta: { permissions: ['pos.session.view', 'pos.supervision.view'] },
                component: () => import('@/pages/pos/RegisterSession.vue'),
            },
            {
                path: 'pos/history',
                name: 'pos.history',
                component: () => import('@/pages/pos/SaleHistory.vue'),
            },
            {
                path: 'pos/history/:id',
                name: 'pos.sales.show',
                component: () => import('@/pages/pos/SaleShow.vue'),
            },
            // Fiscal & aggregators (Phase 11)
            {
                path: 'integrations/fiscal',
                name: 'integrations.fiscal',
                component: () => import('@/pages/integrations/Fiscal.vue'),
            },
            {
                path: 'integrations/aggregators',
                name: 'integrations.aggregators',
                component: () => import('@/pages/integrations/Aggregators.vue'),
            },
            // HR, payroll, accounting and the report suite (Phase 10)
            {
                path: 'hr/employees',
                name: 'hr.employees',
                component: () => import('@/pages/hr/Employees.vue'),
            },
            {
                path: 'hr/employees/create',
                name: 'hr.employees.create',
                meta: { permissions: ['hr.employees.create'] },
                component: () => import('@/pages/hr/EmployeeForm.vue'),
            },
            {
                path: 'hr/employees/:id/edit',
                name: 'hr.employees.edit',
                component: () => import('@/pages/hr/EmployeeForm.vue'),
            },
            {
                path: 'hr/employees/:id',
                name: 'hr.employees.show',
                component: () => import('@/pages/hr/EmployeeShow.vue'),
            },
            {
                path: 'hr/attendance',
                name: 'hr.attendance',
                component: () => import('@/pages/hr/Attendance.vue'),
            },
            {
                path: 'hr/attendance/report',
                name: 'hr.attendance.report',
                component: () => import('@/pages/hr/AttendanceReport.vue'),
            },
            {
                path: 'hr/attendance/settings',
                name: 'hr.attendance.settings',
                component: () => import('@/pages/hr/AttendanceSettings.vue'),
            },
            {
                path: 'hr/attendance/employee/:id',
                name: 'hr.attendance.employee',
                component: () => import('@/pages/hr/EmployeeAttendance.vue'),
            },
            {
                path: 'hr/attendance/:id(\\d+)',
                name: 'hr.attendance.show',
                component: () => import('@/pages/hr/AttendanceShow.vue'),
            },
            // Like inventory-pos: "Shifts" opens the planner, and the shift
            // definitions sit under it, so the one sidebar entry covers both.
            {
                path: 'hr/shifts',
                name: 'hr.shifts.planner',
                component: () => import('@/pages/hr/ShiftPlanner.vue'),
            },
            {
                path: 'hr/shifts/manage',
                name: 'hr.shifts',
                component: () => import('@/pages/hr/Shifts.vue'),
            },
            {
                path: 'hr/payroll',
                name: 'hr.payroll',
                component: () => import('@/pages/hr/Payroll.vue'),
            },
            {
                path: 'hr/payroll/new',
                name: 'hr.payroll.new',
                component: () => import('@/pages/hr/PayrollNew.vue'),
            },
            {
                path: 'hr/payroll/settings',
                name: 'hr.payroll.settings',
                component: () => import('@/pages/hr/PayrollSettings.vue'),
            },
            {
                path: 'hr/payroll/:id(\\d+)',
                name: 'hr.payroll.run',
                component: () => import('@/pages/hr/PayrollRun.vue'),
            },
            {
                // The same screen as a new run — changing who is in it is
                // exactly what you come back for.
                path: 'hr/payroll/:id(\\d+)/edit',
                name: 'hr.payroll.edit',
                component: () => import('@/pages/hr/PayrollNew.vue'),
            },
            {
                path: 'hr/salary-components',
                name: 'hr.salary-components',
                component: () => import('@/pages/hr/SalaryComponents.vue'),
            },
            {
                path: 'hr/advances',
                name: 'hr.advances',
                component: () => import('@/pages/hr/Advances.vue'),
            },
            {
                path: 'hr/commissions',
                name: 'hr.commissions',
                component: () => import('@/pages/hr/Commissions.vue'),
            },
            {
                path: 'hr/commissions/:id(\\d+)',
                name: 'hr.commissions.employee',
                component: () => import('@/pages/hr/CommissionShow.vue'),
            },
            {
                path: 'accounting/expenses',
                name: 'accounting.expenses',
                component: () => import('@/pages/accounting/Expenses.vue'),
            },
            {
                path: 'accounting/accounts',
                name: 'accounting.accounts',
                component: () => import('@/pages/accounting/ChartOfAccounts.vue'),
            },
            {
                path: 'accounting/journal',
                name: 'accounting.journal',
                component: () => import('@/pages/accounting/JournalEntries.vue'),
            },
            {
                path: 'accounting/capital',
                name: 'accounting.capital',
                component: () => import('@/pages/accounting/Capital.vue'),
            },
            {
                path: 'accounting/reports/general-ledger',
                name: 'accounting.general-ledger',
                component: () => import('@/pages/accounting/reports/GeneralLedgerReport.vue'),
            },
            {
                path: 'accounting/reports/trial-balance',
                name: 'accounting.trial-balance',
                component: () => import('@/pages/accounting/reports/TrialBalanceReport.vue'),
            },
            {
                path: 'accounting/reports/balance-sheet',
                name: 'accounting.balance-sheet',
                component: () => import('@/pages/accounting/reports/BalanceSheetReport.vue'),
            },
            {
                path: 'accounting/reports/profit-loss',
                name: 'accounting.profit-loss',
                component: () => import('@/pages/accounting/reports/ProfitLossReport.vue'),
            },
            {
                path: 'accounting/reports/cash-flow',
                name: 'accounting.cash-flow',
                component: () => import('@/pages/accounting/reports/CashFlowReport.vue'),
            },
            {
                path: 'reports/suite',
                name: 'reports.suite',
                component: () => import('@/pages/reports/ReportSuite.vue'),
            },
            // Customers, loyalty and delivery (Phase 9)
            {
                path: 'customers',
                name: 'customers.index',
                component: () => import('@/pages/customers/Customers.vue'),
            },
            {
                path: 'customers/:id',
                name: 'customers.show',
                component: () => import('@/pages/customers/CustomerShow.vue'),
            },
            {
                path: 'delivery',
                name: 'delivery.board',
                component: () => import('@/pages/delivery/DeliveryBoard.vue'),
                meta: { exact: true },
            },
            {
                path: 'delivery/setup',
                name: 'delivery.setup',
                component: () => import('@/pages/delivery/ZonesRiders.vue'),
            },
            {
                path: 'delivery/riders/:id',
                name: 'delivery.rider',
                component: () => import('@/pages/delivery/RiderShow.vue'),
                meta: { permissions: ['delivery.setup.view', 'delivery.board.view'] },
            },
            // Pricing, deals and combos (Phase 8)
            {
                path: 'pricing/rules',
                name: 'pricing.rules',
                component: () => import('@/pages/pricing/PriceRules.vue'),
            },
            {
                // After /pricing/rules so the list is not swallowed by the id.
                path: 'pricing/rules/:id',
                name: 'pricing.rules.show',
                component: () => import('@/pages/pricing/PriceRuleShow.vue'),
            },
            {
                path: 'pricing/combos',
                name: 'pricing.combos',
                component: () => import('@/pages/pricing/Combos.vue'),
            },
            {
                // One combo's detail and order history — after the list.
                path: 'pricing/combos/:id',
                name: 'pricing.combos.show',
                component: () => import('@/pages/pricing/ComboShow.vue'),
            },
            // Table service (Phase 7)
            {
                path: 'tables',
                name: 'tables.plan',
                component: () => import('@/pages/tables/FloorPlan.vue'),
            },
            {
                path: 'tables/manage',
                name: 'tables.manage',
                component: () => import('@/pages/tables/ManageTables.vue'),
            },
            {
                path: 'reports/sales',
                name: 'reports.sales',
                component: () => import('@/pages/reports/Sales.vue'),
            },
            {
                path: 'reports/menu',
                name: 'reports.menu',
                component: () => import('@/pages/reports/Menu.vue'),
            },
            {
                path: 'reports/operations',
                name: 'reports.operations',
                component: () => import('@/pages/reports/Operations.vue'),
                meta: { permissions: ['reports.tables.view', 'reports.delivery.view', 'reports.promotions.view', 'reports.kitchen.view'] },
            },
            {
                path: 'reports/recipes',
                name: 'reports.recipes',
                component: () => import('@/pages/reports/Recipes.vue'),
            },
            {
                path: 'reports/customers',
                name: 'reports.customers',
                component: () => import('@/pages/reports/Customers.vue'),
            },
            {
                path: 'reports/suppliers',
                name: 'reports.suppliers',
                component: () => import('@/pages/reports/Suppliers.vue'),
            },
            {
                path: 'reports/purchases',
                name: 'reports.purchases',
                component: () => import('@/pages/reports/Purchases.vue'),
            },
            // Kitchen display (Phase 5)
            {
                path: 'kds',
                name: 'kds.board',
                component: () => import('@/pages/kds/Board.vue'),
            },
            {
                path: 'kds/stations',
                name: 'kds.stations',
                component: () => import('@/pages/kds/Stations.vue'),
            },
            {
                path: 'kds/stations/:id',
                name: 'kds.stations.show',
                component: () => import('@/pages/kds/StationShow.vue'),
            },
            // Catalogue (Phase 2)
            {
                path: 'catalogue/menu-items',
                name: 'catalogue.menu-items',
                component: () => import('@/pages/catalogue/MenuItems.vue'),
            },
            {
                path: 'catalogue/menu-items/create',
                name: 'catalogue.menu-items.create',
                meta: { permissions: ['catalogue.menu-items.create'] },
                component: () => import('@/pages/catalogue/MenuItemForm.vue'),
            },
            {
                path: 'catalogue/menu-items/:id/edit',
                name: 'catalogue.menu-items.edit',
                component: () => import('@/pages/catalogue/MenuItemForm.vue'),
            },
            {
                // Declared after /create and /:id/edit so neither is swallowed.
                path: 'catalogue/menu-items/:id',
                name: 'catalogue.menu-items.show',
                component: () => import('@/pages/catalogue/MenuItemShow.vue'),
            },
            {
                // Recipes get a screen of their own: every sellable variant and
                // whether its cost is known.
                path: 'catalogue/recipes',
                name: 'catalogue.recipes',
                component: () => import('@/pages/catalogue/Recipes.vue'),
            },
            {
                path: 'catalogue/categories',
                name: 'catalogue.categories',
                component: () => import('@/pages/catalogue/Categories.vue'),
            },
            {
                path: 'catalogue/modifier-groups',
                name: 'catalogue.modifier-groups',
                component: () => import('@/pages/catalogue/ModifierGroups.vue'),
            },
            {
                path: 'catalogue/modifier-groups/create',
                name: 'catalogue.modifier-groups.create',
                meta: { permissions: ['catalogue.modifier-groups.create'] },
                component: () => import('@/pages/catalogue/ModifierGroupForm.vue'),
            },
            {
                path: 'catalogue/modifier-groups/:id/edit',
                name: 'catalogue.modifier-groups.edit',
                component: () => import('@/pages/catalogue/ModifierGroupForm.vue'),
            },
            {
                // One item's details, batches and ledger. Same page the stock
                // section shows, reached from the catalogue and gated by it.
                path: 'catalogue/inventory/:id',
                name: 'catalogue.inventory.show',
                component: () => import('@/pages/inventory/StockItemShow.vue'),
            },
            {
                path: 'catalogue/inventory',
                name: 'catalogue.inventory',
                component: () => import('@/pages/catalogue/InventoryItems.vue'),
            },
            {
                path: 'catalogue/units',
                name: 'catalogue.units',
                component: () => import('@/pages/catalogue/Units.vue'),
            },
            {
                path: 'catalogue/taxes',
                name: 'catalogue.taxes',
                component: () => import('@/pages/catalogue/Taxes.vue'),
            },
            // Inventory (Phase 6a + 6c)
            {
                path: 'inventory/stock',
                name: 'inventory.stock',
                component: () => import('@/pages/inventory/StockLevels.vue'),
            },
            {
                // The stock ledger as its own screen. Wastage is a movement
                // type here now, so the old wastage screen has gone. Declared
                // before stock/:id so /movements never matches it as an id.
                path: 'inventory/movements',
                name: 'inventory.movements',
                component: () => import('@/pages/inventory/StockMovements.vue'),
            },
            {
                // One item's batches, ledger and details.
                path: 'inventory/stock/:id',
                name: 'inventory.stock.show',
                component: () => import('@/pages/inventory/StockItemShow.vue'),
            },
            {
                path: 'inventory/counts',
                name: 'inventory.counts',
                component: () => import('@/pages/inventory/StockCounts.vue'),
            },
            {
                path: 'inventory/counts/:id',
                name: 'inventory.counts.sheet',
                component: () => import('@/pages/inventory/StockCountSheet.vue'),
            },
            {
                path: 'reports/inventory',
                name: 'reports.inventory',
                component: () => import('@/pages/reports/Inventory.vue'),
            },
            // Purchasing — PO -> GRN -> Bill (Phase 6b). Static paths are declared
            // before parameterised ones so /create never matches an :id route.
            {
                path: 'purchasing/suppliers',
                name: 'purchasing.suppliers',
                component: () => import('@/pages/purchasing/Suppliers.vue'),
            },
            {
                path: 'purchasing/suppliers/:id',
                name: 'purchasing.suppliers.show',
                component: () => import('@/pages/purchasing/SupplierShow.vue'),
            },
            {
                path: 'purchasing/orders',
                name: 'purchasing.orders',
                component: () => import('@/pages/purchasing/PurchaseOrders.vue'),
            },
            {
                path: 'purchasing/orders/create',
                name: 'purchasing.orders.create',
                meta: { permissions: ['purchasing.orders.create'], requiresSpecificBranch: true },
                component: () => import('@/pages/purchasing/PurchaseOrderForm.vue'),
            },
            {
                path: 'purchasing/orders/:id',
                name: 'purchasing.orders.show',
                component: () => import('@/pages/purchasing/PurchaseOrderForm.vue'),
            },
            {
                path: 'purchasing/orders/:id/edit',
                name: 'purchasing.orders.edit',
                meta: { requiresSpecificBranch: true },
                component: () => import('@/pages/purchasing/PurchaseOrderForm.vue'),
            },
            {
                path: 'purchasing/receipts',
                name: 'purchasing.receipts',
                component: () => import('@/pages/purchasing/GoodsReceipts.vue'),
            },
            {
                path: 'purchasing/receipts/create',
                name: 'purchasing.receipts.create',
                meta: { permissions: ['purchasing.receipts.receive'], requiresSpecificBranch: true },
                component: () => import('@/pages/purchasing/GoodsReceiptForm.vue'),
            },
            {
                path: 'purchasing/payments',
                name: 'purchasing.payments',
                component: () => import('@/pages/purchasing/SupplierPayments.vue'),
            },
            {
                path: 'purchasing/returns',
                name: 'purchasing.returns',
                component: () => import('@/pages/purchasing/PurchaseReturns.vue'),
            },
            {
                path: 'purchasing/returns/create',
                name: 'purchasing.returns.create',
                meta: { permissions: ['purchasing.returns.create'], requiresSpecificBranch: true },
                component: () => import('@/pages/purchasing/PurchaseReturnForm.vue'),
            },
            // Settings — staff logins and the permission matrix. Only a tenant
            // admin reaches these by default; an admin hands them to someone
            // else by granting settings.users / settings.roles to a role.
            {
                path: 'settings',
                redirect: { name: 'settings.profile' },
            },
            {
                path: 'settings/profile',
                name: 'settings.profile',
                meta: { navigationGroup: 'User settings', navigationGroupRoute: 'settings.profile', navigationLabel: 'Profile' },
                component: () => import('@/pages/settings/Profile.vue'),
            },
            {
                path: 'settings/users',
                name: 'settings.users',
                component: () => import('@/pages/settings/Users.vue'),
            },
            {
                path: 'settings/branches',
                name: 'settings.branches',
                component: () => import('@/pages/settings/Branches.vue'),
            },
            // Your own password: open to every signed-in user (see UNGATED).
            {
                path: 'settings/password',
                name: 'settings.password',
                meta: { navigationGroup: 'User settings', navigationGroupRoute: 'settings.profile', navigationLabel: 'Password' },
                component: () => import('@/pages/settings/Password.vue'),
            },
            // The plan, how long is left, the modules and the invoices. Gated by
            // settings.subscription; still reachable while the tenant is locked out.
            {
                path: 'settings/subscription',
                name: 'settings.subscription',
                component: () => import('@/pages/settings/Subscription.vue'),
            },
            {
                path: 'account-blocked',
                name: 'account-blocked',
                component: () => import('@/pages/AccountBlocked.vue'),
            },
            {
                path: 'settings/appearance',
                name: 'settings.appearance',
                component: () => import('@/pages/settings/Appearance.vue'),
            },
            {
                path: 'settings/point-of-sale',
                name: 'settings.pos',
                component: () => import('@/pages/settings/PointOfSale.vue'),
            },
            {
                path: 'settings/roles',
                name: 'settings.roles',
                component: () => import('@/pages/settings/Roles.vue'),
            },
            {
                path: 'settings/roles/create',
                name: 'settings.roles.create',
                meta: { permissions: ['settings.roles.create'] },
                component: () => import('@/pages/settings/RoleForm.vue'),
            },
            {
                path: 'settings/roles/:id/edit',
                name: 'settings.roles.edit',
                component: () => import('@/pages/settings/RoleForm.vue'),
            },
            {
                path: 'settings/roles/:id',
                name: 'settings.roles.show',
                component: () => import('@/pages/settings/RoleShow.vue'),
            },
            // Where the guard sends someone whose role does not cover the
            // screen they asked for.
            {
                path: 'no-access',
                name: 'no-access',
                component: () => import('@/pages/NoAccess.vue'),
            },
        ],
    },

    // Platform area (super admins sign in via the unified /login)
    {
        path: '/platform',
        component: () => import('@/layouts/PlatformLayout.vue'),
        meta: { requiresPlatformAuth: true },
        children: [
            {
                path: '',
                name: 'platform.dashboard',
                component: () => import('@/pages/platform/Dashboard.vue'),
            },
            {
                path: 'tenants',
                name: 'platform.tenants',
                component: () => import('@/pages/platform/Tenants.vue'),
            },
            {
                path: 'tenants/create',
                name: 'platform.tenants.create',
                component: () => import('@/pages/platform/TenantCreate.vue'),
            },
            {
                path: 'tenants/:id/edit',
                name: 'platform.tenant.edit',
                component: () => import('@/pages/platform/TenantEdit.vue'),
            },
            {
                path: 'tenants/:id',
                name: 'platform.tenant',
                component: () => import('@/pages/platform/TenantDetail.vue'),
                props: true,
            },
            {
                path: 'plans',
                name: 'platform.plans',
                component: () => import('@/pages/platform/Plans.vue'),
            },
            {
                path: 'plans/create',
                name: 'platform.plans.create',
                component: () => import('@/pages/platform/PlanForm.vue'),
            },
            {
                path: 'plans/:id/edit',
                name: 'platform.plans.edit',
                component: () => import('@/pages/platform/PlanForm.vue'),
            },
        ],
    },

    {
        path: '/:pathMatch(.*)*',
        name: 'not-found',
        component: () => import('@/pages/NotFound.vue'),
    },
];

const router = createRouter({
    history: createWebHistory(),
    routes,
});

/**
 * Route name -> permission module.
 *
 * The module keys in App\Support\Permissions were chosen to match these route
 * names one-for-one, so most routes need no entry here. Only the create/edit
 * sub-screens are listed, because they belong to their parent screen's module.
 */
const PERMISSION_MODULE = {
    'catalogue.menu-items.create': 'catalogue.menu-items',
    'catalogue.menu-items.edit': 'catalogue.menu-items',
    'catalogue.menu-items.show': 'catalogue.menu-items',
    'catalogue.modifier-groups.create': 'catalogue.modifier-groups',
    'catalogue.modifier-groups.edit': 'catalogue.modifier-groups',
    'inventory.counts.sheet': 'inventory.counts',
    'kds.stations.show': 'kds.stations',
    'pricing.rules.show': 'pricing.rules',
    'pricing.combos.show': 'pricing.combos',
    // The ledger and the item page read the same stock the levels screen does,
    // so they gate on the one stock module — no permissions sync needed.
    'inventory.movements': 'inventory.stock',
    'inventory.stock.show': 'inventory.stock',
    'catalogue.inventory.show': 'catalogue.inventory',
    'purchasing.orders.create': 'purchasing.orders',
    'purchasing.orders.edit': 'purchasing.orders',
    'purchasing.orders.show': 'purchasing.orders',
    'purchasing.receipts.create': 'purchasing.receipts',
    'purchasing.returns.create': 'purchasing.returns',
    'purchasing.suppliers.show': 'purchasing.suppliers',
    'customers.show': 'customers.index',
    'settings.roles.create': 'settings.roles',
    'settings.roles.edit': 'settings.roles',
    'settings.roles.show': 'settings.roles',
    'pos.sales.show': 'pos.history',
    'hr.employees.create': 'hr.employees',
    'hr.employees.edit': 'hr.employees',
    'hr.employees.show': 'hr.employees',
    'hr.shifts.planner': 'hr.shifts',
    'hr.attendance.report': 'hr.attendance',
    'hr.attendance.employee': 'hr.attendance',
    'hr.attendance.show': 'hr.attendance',
    'hr.attendance.settings': 'hr.attendance',
    // The accounting screens (two pages + four statements) all sit behind the
    // ledger and accounting reports are separate permission screens.
    'accounting.accounts': 'accounting.ledger',
    'accounting.journal': 'accounting.ledger',
    'accounting.general-ledger': 'accounting.reports',
    'accounting.capital': 'accounting.ledger',
    'accounting.trial-balance': 'accounting.reports',
    'accounting.balance-sheet': 'accounting.reports',
    'accounting.profit-loss': 'accounting.reports',
    'accounting.cash-flow': 'accounting.reports',
};

// Screens every signed-in user may open regardless of role: the error page,
// the locked-out page, and looking after your own profile and password.
const UNGATED = ['no-access', 'settings.profile', 'settings.password', 'account-blocked'];

/**
 * Where to send someone whose role does not cover the screen they asked for —
 * in the sidebar's own order, so they land on the most "front of house" thing
 * they are allowed to open. A cashier with no dashboard access should arrive at
 * the till, not at an error page.
 */
const LANDING_ORDER = [
    'dashboard',
    'pos.register',
    'tables.plan',
    'kds.board',
    'pos.session',
    'pos.history',
    'delivery.board',
    'customers.index',
    'inventory.stock',
    'purchasing.orders',
    'catalogue.menu-items',
    'hr.employees',
    'accounting.expenses',
    'reports.suite',
    'settings.users',
];

/** Can this user open this screen — on their plan, and allowed by their role? */
function canOpen(auth, route) {
    const module = moduleForRoute(route.name);
    if (module && !auth.hasModule(module)) return false;

    return roleAllows(auth, route);
}
function roleAllows(auth, route) {
    const permission = requiredPermission(route);
    if (!permission) return true;

    return Array.isArray(permission) ? auth.canAny(permission) : auth.can(permission);
}

/**
 * The first screen this user can actually open: the front-of-house order in
 * LANDING_ORDER first, then every other screen in the order the app declares
 * them, so a role built from any mix of permissions — only reports, say —
 * still lands on a page it can use rather than on an error.
 *
 * Screens that need an id (an order, a supplier) and the ones everybody has
 * (password, the error page) are never a landing page.
 */
function firstAllowedRoute(auth, router) {
    const tenantScreens = (router.options.routes.find((r) => r.path === '/app')?.children || [])
        .filter((r) => r.name && !r.path.includes(':') && !UNGATED.includes(r.name))
        .map((r) => r.name);

    for (const name of [...LANDING_ORDER, ...tenantScreens]) {
        if (canOpen(auth, router.resolve({ name }))) return name;
    }

    return null;
}

/**
 * Where this user starts: the dashboard when they may see it, otherwise the
 * first screen their role opens. Used after sign-in and wherever the app
 * offers a way "home".
 */
export function homeRoute() {
    const auth = useAuthStore();

    return { name: firstAllowedRoute(auth, router) || 'no-access' };
}

/**
 * The `{module}.view` permission a tenant route needs, or null if it needs none.
 * Mirrors the API's `perm:` middleware, so the SPA never routes somewhere the
 * request behind it would refuse.
 */
export function requiredPermission(route) {
    const name = route.name;

    if (!name || UNGATED.includes(name)) return null;
    if (!route.matched?.some((r) => r.meta?.requiresAuth)) return null;

    if (route.meta?.permissions) return route.meta.permissions;

    return `${PERMISSION_MODULE[name] ?? name}.view`;
}

function preloadRouteComponents(to) {
    for (const record of to.matched) {
        const component = record.components?.default;
        if (typeof component === 'function') Promise.resolve().then(component).catch(() => {});
    }

    if (to.name === 'dashboard') preloadDashboard().catch(() => {});
}
const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

/**
 * Load the signed-in user, signing out ONLY when the server says the session
 * is gone (401). "Too many requests" waits the Retry-After the server sent
 * and asks again; a dropped connection or a server error retries after a few
 * seconds. A busy server or a flaky network never logs anyone out.
 */
async function fetchMeUntilAnswered(auth) {
    for (let attempt = 0; ; attempt++) {
        try {
            return await auth.fetchMe();
        } catch (error) {
            const status = error?.response?.status;
            if (status === 401 || status === 419) throw error;

            const retryAfter = Number(error?.response?.headers?.['retry-after']);
            const seconds = status === 429 && retryAfter > 0
                ? Math.min(retryAfter, 60)
                : Math.min(2 ** attempt, 10);
            await wait(seconds * 1000);
        }
    }
}
function warmRouteComponents(to) {
    for (const record of to.matched) {
        for (const component of Object.values(record.components ?? {})) {
            if (typeof component !== 'function' || component.length > 0) continue;
            try {
                const loading = component();
                if (loading && typeof loading.catch === 'function') loading.catch(() => {});
            } catch (_) {
            }
        }
    }
}

router.beforeEach(async (to) => {

    const auth = useAuthStore();
    const platformAuth = usePlatformAuthStore();

    if (auth.isAuthenticated || platformAuth.isAuthenticated) {
        warmRouteComponents(to);
    }

    // A tab with no token may still belong to a remembered device: redeem
    // the remember-me cookie before deciding anyone has to sign in again.
    // Done once per page load (session.js caches the outcome).
    if (!auth.isAuthenticated && !platformAuth.isAuthenticated) {
        await restoreRememberedSession();
    }

    if (to.meta.requiresAuth) {
        if (!auth.isAuthenticated) {
            return { name: 'login', query: { redirect: to.fullPath } };
        }
        if (!auth.user) {
            try {
                await fetchMeUntilAnswered(auth);
            } catch (_) {
                // Token is stale/invalid — clear it so the guest guard on the
                // login page doesn't bounce us straight back here (redirect loop).
                auth.setToken(null);
                auth.user = null;
                return { name: 'login' };
            }
        }

        // A tenant whose subscription has run out (or was suspended) sees the
        // page that says so, and nothing else but its own billing screen.
        if (auth.isBlocked && !BLOCKED_SAFE_ROUTES.includes(to.name)) {
            return { name: 'account-blocked' };
        }
        if (!auth.isBlocked && to.name === 'account-blocked') {
            return homeRoute();
        }

        // them to the dashboard when they can open it keeps a stray link from
        // dumping them on an error page.
        if (!roleAllows(auth, to)) {
            const landing = firstAllowedRoute(auth, router);

            // Say why, rather than looking like a broken link. Home is not a
            // page anyone asked for by name, so landing elsewhere is silent.
            if (to.name !== 'dashboard') {
                toast.error("You don't have access to that page.", { id: 'error:no-page-access' });
            }

            // Only give up when the role really opens nothing at all.
            return landing && landing !== to.name ? { name: landing } : { name: 'no-access' };
        }
        const module = moduleForRoute(to.name);
        if (module && !auth.hasModule(module)) {
            return { name: 'no-access', query: { module, from: to.name } };
        }

        if (to.meta.requiresSpecificBranch && auth.currentBranch === null) {
            toast.error('Select a specific branch before opening this transaction page.', {
                id: 'error:specific-branch-required',
            });
            return false;
        }
    }

    if (to.meta.requiresPlatformAuth) {
        if (!platformAuth.isAuthenticated) {
            return { name: 'login' };
        }
        if (!platformAuth.admin) {
            try {
                await fetchMeUntilAnswered(platformAuth);
            } catch (_) {
                platformAuth.setToken(null);
                platformAuth.admin = null;
                return { name: 'login' };
            }
        }
    }

    // Bounce already-authenticated users away from the shared login screen,
    // sending them to whichever area they belong to (platform takes priority).
    if (to.meta.guest) {
        if (platformAuth.isAuthenticated) {
            return { name: 'platform.dashboard' };
        }
        if (auth.isAuthenticated) {
            return { name: 'dashboard' };
        }
    }

    if (to.meta.requiresAuth || to.meta.requiresPlatformAuth) preloadRouteComponents(to);

    return true;
});

// The tab names the screen — "Sale terminal · Demo Restaurant" — and carries
// a one-line description, once the destination is settled.
router.afterEach((to) => applyPageMeta(to));

export default router;
