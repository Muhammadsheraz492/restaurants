<script setup>
import { computed, onMounted, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useAuthStore } from '@/stores/auth';
import SidebarLayout from '@/layouts/SidebarLayout.vue';
import FloatVerificationGate from '@/components/FloatVerificationGate.vue';
import SubscriptionBanner from '@/components/SubscriptionBanner.vue';
import { moduleForRoute } from '@/lib/modules';
import { LayoutDashboard, CalendarDays, UtensilsCrossed, FolderTree, SlidersHorizontal, Boxes, Ruler, Percent, ShoppingCart, BarChart3, Activity, Wallet, ChefHat, Network, Warehouse, ReceiptText, LayoutGrid, Grid2x2, Tags, Layers, Users, Bike, MapPin, UserCog, CalendarClock, Banknote, Calculator, BookOpen, FileBarChart, Plug, ShieldCheck, ArrowLeftRight, ClipboardList, Truck, FileText, Receipt, Building2, PackageSearch, Settings, KeyRound, Palette, Undo2, PackageCheck, ScrollText, Scale, Landmark, TrendingUp, PiggyBank, CreditCard, Coins, HandCoins, MonitorCog } from 'lucide-vue-next';

const router = useRouter();
const route = useRoute();
const auth = useAuthStore();
const isTerminal = computed(() => route.name === 'pos.register');
const pageContextKey = computed(() => {
    const branchId = auth.user && Object.prototype.hasOwnProperty.call(auth.user, 'current_branch_id')
        ? auth.user.current_branch_id
        : auth.user?.branch_id ?? null;

    // The PATH, not the full path: list filters live in the query string, and
    // keying on it rebuilt the page — reload, lost focus in the search box —
    // on every keystroke. A different record (/menu-items/5 → /6) is a
    // different path, so it still gets a fresh page.
    return `${route.path}:${branchId ?? 'all'}`;
});

onMounted(() => {
    if (!auth.user) auth.fetchMe();
});

async function logout() {
    await auth.logout();
    router.replace({ name: 'login' });
}

// A drawer waiting to be counted blocks everything until it is. Re-check on
// each navigation so a manager opening one mid-session reaches the cashier
// without them having to sign in again.
const floatGate = ref(null);
router.afterEach(() => floatGate.value?.check());

// Nav grows as later phases land. Each group carries its own icon: the sidebar
// collapses groups into a single row, so the icon is what identifies a section
// while it is closed. A one-item group renders as a plain link.
//
// Every item's route `name` is also its permission module, so an item is shown
// only when the signed-in role holds `{name}.view` — the same string the API's
// `perm:` middleware checks. Nothing appears in the sidebar that the user
// would be bounced out of on click.
const allGroups = [
    {
        label: 'Dashboard',
        icon: LayoutDashboard,
        items: [{ name: 'dashboard', label: 'Dashboard', icon: LayoutDashboard, exact: true }],
    },
    {
        label: 'Point of sale',
        icon: ShoppingCart,
        items: [
            // "Register" is trade jargon; the screens are named for what the
            // user does there. Route names stay pos.register / pos.session.
            { name: 'pos.register', label: 'POS Terminal', icon: ShoppingCart },
            { name: 'pos.session', label: 'Petty cash', icon: Wallet },
            { name: 'pos.history', label: 'Sale history', icon: ReceiptText },
        ],
    },
    {
        label: 'Tables',
        icon: LayoutGrid,
        items: [
            { name: 'tables.plan', label: 'Floor plan', icon: LayoutGrid, exact: true },
            { name: 'tables.manage', label: 'Floors & tables', icon: Grid2x2 },
        ],
    },
    {
        label: 'Customers & delivery',
        icon: Users,
        items: [
            { name: 'customers.index', label: 'Customers', icon: Users },
            { name: 'delivery.board', label: 'Delivery board', icon: Bike, exact: true },
            { name: 'delivery.setup', label: 'Zones & riders', icon: MapPin },
        ],
    },
    {
        label: 'Pricing & deals',
        icon: Tags,
        items: [
            { name: 'pricing.rules', label: 'Price rules', icon: Tags },
            { name: 'pricing.combos', label: 'Combos', icon: Layers },
        ],
    },
    {
        label: 'Catalogue',
        icon: UtensilsCrossed,
        items: [
            { name: 'catalogue.menu-items', label: 'Menu items', icon: UtensilsCrossed },
            { name: 'catalogue.categories', label: 'Categories', icon: FolderTree },
            { name: 'catalogue.modifier-groups', label: 'Modifiers', icon: SlidersHorizontal },
            { name: 'catalogue.recipes', label: 'Recipes', icon: ChefHat },
            { name: 'catalogue.inventory', label: 'Inventory items', icon: Boxes },
            { name: 'catalogue.units', label: 'Units', icon: Ruler },
            { name: 'catalogue.taxes', label: 'Taxes', icon: Percent },
        ],
    },
    {
        label: 'Kitchen',
        icon: ChefHat,
        items: [
            { name: 'kds.board', label: 'Kitchen display', icon: ChefHat, exact: true },
            { name: 'kds.stations', label: 'Kitchen stations', icon: Network },
        ],
    },
    {
        label: 'Inventory',
        icon: Warehouse,
        items: [
            { name: 'inventory.stock', label: 'Stock levels', icon: Warehouse },
            // Wastage lives here now, as a movement type.
            { name: 'inventory.movements', label: 'Stock movements', icon: ArrowLeftRight },
            { name: 'inventory.counts', label: 'Stock counts', icon: ClipboardList },
        ],
    },
    {
        label: 'Staff & payroll',
        icon: UserCog,
        items: [
            { name: 'hr.employees', label: 'Staff', icon: UserCog },
            { name: 'hr.attendance', label: 'Attendance', icon: CalendarClock },
            { name: 'hr.shifts.planner', label: 'Shift planner', icon: CalendarDays },
            { name: 'hr.payroll', label: 'Payroll', icon: Banknote },
            { name: 'hr.commissions', label: 'Commission', icon: Coins },
            { name: 'hr.advances', label: 'Advances & loans', icon: HandCoins },
            { name: 'hr.salary-components', label: 'Salary components', icon: Layers },
        ],
    },
    {
        label: 'Purchasing',
        icon: ClipboardList,
        items: [
            { name: 'purchasing.suppliers', label: 'Suppliers', icon: Truck },
            { name: 'purchasing.orders', label: 'Purchase orders', icon: FileText },
            { name: 'purchasing.receipts', label: 'Deliveries', icon: PackageCheck },
            { name: 'purchasing.returns', label: 'Purchase returns', icon: Undo2 },
            { name: 'purchasing.payments', label: 'Supplier payments', icon: Receipt },
        ],
    },
    {
        label: 'Accounting',
        icon: Calculator,
        items: [
            { name: 'accounting.accounts', label: 'Chart of accounts', icon: BookOpen },
            { name: 'accounting.journal', label: 'Journal entries', icon: ScrollText },
            { name: 'accounting.general-ledger', label: 'General ledger', icon: FileBarChart },
            { name: 'accounting.capital', label: 'Capital', icon: PiggyBank },
            { name: 'accounting.expenses', label: 'Expenses', icon: Calculator },
            { name: 'accounting.trial-balance', label: 'Trial balance', icon: Scale },
            { name: 'accounting.balance-sheet', label: 'Balance sheet', icon: Landmark },
            { name: 'accounting.profit-loss', label: 'Profit & loss', icon: TrendingUp },
            { name: 'accounting.cash-flow', label: 'Cash flow', icon: Banknote },
        ],
    },
    {
        label: 'Reports',
        icon: FileBarChart,
        items: [
            { name: 'reports.suite', label: 'Report suite', icon: FileBarChart },
            { name: 'reports.sales', label: 'Sales reports', icon: BarChart3 },
            { name: 'reports.menu', label: 'Menu reports', icon: UtensilsCrossed },
            { name: 'reports.operations', label: 'Operations report', icon: Activity },
            { name: 'reports.recipes', label: 'Recipe reports', icon: ChefHat },
            { name: 'reports.inventory', label: 'Inventory reports', icon: PackageSearch },
            { name: 'reports.customers', label: 'Customer reports', icon: Users },
            { name: 'reports.suppliers', label: 'Supplier reports', icon: Truck },
            { name: 'reports.purchases', label: 'Purchase reports', icon: ShoppingCart },
        ],
    },
    {
        label: 'Integrations',
        icon: Plug,
        items: [
            { name: 'integrations.fiscal', label: 'Fiscal invoicing', icon: ShieldCheck },
            { name: 'integrations.aggregators', label: 'Aggregators', icon: Plug },
        ],
    },
    {
        label: 'Settings',
        icon: Settings,
        items: [
            { name: 'settings.branches', label: 'Branches', icon: Building2 },
            { name: 'settings.appearance', label: 'Appearance', icon: Palette },
            { name: 'settings.pos', label: 'Point of sale', icon: MonitorCog },
            { name: 'settings.users', label: 'Users', icon: Users },
            { name: 'settings.roles', label: 'Roles & permissions', icon: KeyRound },
            { name: 'settings.subscription', label: 'Subscription', icon: CreditCard },
        ],
    },
];

// Screens that live behind a parent module's permission — the two accounting
// screens both sit under the single `accounting.ledger` module, so a role that
// can see the ledger sees both, and the sidebar never offers a screen whose
// API would refuse it.
const NAV_PERMISSION = {
    // The ledger screen reads the same stock the levels screen does.
    'inventory.movements': 'inventory.stock',
    'hr.shifts.planner': 'hr.shifts',
    // Payroll-related screens have their own grants rather than inheriting
    // access from the Staff screen.
    'hr.advances': 'hr.advances',
    'hr.salary-components': 'hr.salary-components',
    'accounting.accounts': 'accounting.ledger',
    'accounting.journal': 'accounting.ledger',
    'accounting.general-ledger': 'accounting.reports',
    'accounting.capital': 'accounting.ledger',
    'accounting.trial-balance': 'accounting.reports',
    'accounting.balance-sheet': 'accounting.reports',
    'accounting.profit-loss': 'accounting.reports',
    'accounting.cash-flow': 'accounting.reports',
    'pos.session': ['pos.session.view', 'pos.supervision.view'],
    'reports.operations': ['reports.tables.view', 'reports.delivery.view', 'reports.promotions.view', 'reports.kitchen.view'],
};

function moduleForNavItem(item) {
    if (item.name === 'settings.branches') return 'multi_branch';

    return moduleForRoute(item.name);
}

// Hide what this role cannot open, and what the plan does not include, and
// drop a section once it has nothing left. An `ungated` item (your own
// password, the subscription page) is for everyone.
const groups = computed(() =>
    allGroups
        .map((group) => ({ ...group, items: group.items.filter((item) =>
                auth.hasModule(moduleForNavItem(item))
                && (item.ungated || (Array.isArray(NAV_PERMISSION[item.name])
                    ? auth.canAny(NAV_PERMISSION[item.name])
                    : auth.can(`${NAV_PERMISSION[item.name] ?? item.name}.view`))),
            ),
        }))
        .filter((group) => group.items.length > 0)
);
</script>

<template>
    <SidebarLayout
        v-if="!isTerminal"
        :brand="auth.tenant?.name || 'Restaurant POS'"
        :subtitle="auth.tenant?.status ? auth.tenant.status.charAt(0).toUpperCase() + auth.tenant.status.slice(1) : ''"
        :groups="groups"
        :user-name="auth.user?.name || ''"
        :user-email="auth.user?.email || ''"
        @logout="logout"
    >
        <SubscriptionBanner />
        <router-view :key="pageContextKey" />
    </SidebarLayout>

    <!-- The cashier terminal is intentionally full-screen: its own compact
         POS header replaces the administration sidebar. -->
    <router-view v-else :key="pageContextKey" />

    <!-- A cashier handed a drawer must count it before selling: the wall goes
         up on the POS terminal only, never over the back office. -->
    <FloatVerificationGate ref="floatGate" :blocking="route.name === 'pos.register'" @logout="logout" />
</template>
