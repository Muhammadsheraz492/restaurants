
const APP_NAME = import.meta.env.VITE_APP_NAME || 'RMS';

const PAGES = {
    // Guest
    'login': ['Sign in', 'Sign in to your restaurant\'s point of sale.'],
    'password.forgot': ['Forgot password', 'Get a link to reset your password.'],
    'password.reset': ['Reset password', 'Choose a new password for your account.'],
    'no-access': ['No access', 'You do not have permission to open this page.'],
    'not-found': ['Page not found', 'The page you were looking for does not exist.'],

    // Tenant
    'dashboard': ['Dashboard', 'Today\'s sales, orders and kitchen at a glance.'],

    'pos.register': ['POS Terminal', 'Take orders, send them to the kitchen and charge them.'],
    'pos.session': ['Petty cash', 'Open the drawer, count cash and close the shift.'],
    'pos.history': ['Sale history', 'Every bill rung up, with its payments and receipt.'],
    'pos.sales.show': ['Sale', 'One bill: its lines, payments, kitchen tickets and receipt.'],

    'tables.plan': ['Floor plan', 'Seat guests, take the order, then settle and free the table.'],
    'tables.manage': ['Floors & tables', 'Set up floors and the tables on each.'],

    'kds.board': ['Kitchen display', 'Tickets as they are fired, cooking and ready.'],
    'kds.stations': ['Kitchen stations', 'Which station makes what.'],
    'kds.stations.show': ['Kitchen station', 'One station\'s items and routing.'],

    'customers.index': ['Customers', 'Customers, their accounts and loyalty.'],
    'customers.show': ['Customer', 'One customer: orders, statement, addresses and points.'],
    'delivery.board': ['Delivery board', 'Assign riders, send orders out and settle the cash.'],
    'delivery.setup': ['Zones & riders', 'Delivery zones, fees and the riders on duty.'],
    'delivery.rider': ['Rider', 'One rider: their runs, timings and the cash they are carrying.'],

    'pricing.rules': ['Price rules', 'Happy hours, bundles and automatic discounts.'],
    'pricing.rules.show': ['Price rule', 'One pricing rule and where it applies.'],
    'pricing.combos': ['Combos', 'Meal deals sold as one item.'],
    'pricing.combos.show': ['Combo', 'One combo: its slots, options and price.'],

    'catalogue.menu-items': ['Menu items', 'Everything on the menu, with prices and availability.'],
    'catalogue.menu-items.create': ['New menu item', 'Add a dish, its variants and modifiers.'],
    'catalogue.menu-items.edit': ['Edit menu item', 'Change a dish, its variants and modifiers.'],
    'catalogue.menu-items.show': ['Menu item', 'One dish: variants, recipes and sales.'],
    'catalogue.recipes': ['Recipes', 'What each dish is made of and what it costs.'],
    'catalogue.categories': ['Categories', 'How the menu is grouped at the till.'],
    'catalogue.modifier-groups': ['Modifiers', 'Add-on groups and the options in each.'],
    'catalogue.modifier-groups.create': ['New modifier group', 'Add a group of options customers can choose.'],
    'catalogue.modifier-groups.edit': ['Edit modifier group', 'Change a group of options and where it applies.'],
    'catalogue.inventory': ['Inventory items', 'Ingredients and stock items, with units and costs.'],
    'catalogue.inventory.show': ['Inventory item', 'One stock item: levels, movements and suppliers.'],
    'catalogue.units': ['Units', 'Units and how they convert.'],
    'catalogue.taxes': ['Taxes', 'Tax rates and whether they are included in prices.'],

    'inventory.stock': ['Stock levels', 'What is on hand, by item and branch.'],
    'inventory.stock.show': ['Stock item', 'One item\'s stock across branches and batches.'],
    'inventory.movements': ['Stock movements', 'Every receipt, use, waste and adjustment.'],
    'inventory.counts': ['Stock counts', 'Physical counts and the variances they found.'],
    'inventory.counts.sheet': ['Count sheet', 'Enter the counted quantities.'],
    'reports.inventory': ['Inventory reports', 'Usage, waste and valuation.'],
    'reports.recipes': ['Recipe reports', 'Recipe cost, ingredient usage and profitability.'],
    'reports.customers': ['Customer reports', 'Customer balances, statements, receipts and buying activity.'],
    'reports.suppliers': ['Supplier reports', 'Supplier balances, statements, payments and purchasing activity.'],
    'reports.purchases': ['Purchase reports', 'Received purchases and supplier returns in one report.'],

    'purchasing.suppliers': ['Suppliers', 'Who you buy from and what you owe them.'],
    'purchasing.suppliers.show': ['Supplier', 'One supplier: orders, receipts and ledger.'],
    'purchasing.orders': ['Purchase orders', 'Orders placed with suppliers.'],
    'purchasing.orders.create': ['New purchase order', 'Order stock from a supplier.'],
    'purchasing.orders.edit': ['Edit purchase order', 'Change a purchase order before it is received.'],
    'purchasing.receipts': ['Deliveries', 'Deliveries received into stock.'],
    'purchasing.receipts.create': ['Receive a delivery', 'Book a delivery into stock.'],
    'purchasing.payments': ['Supplier payments', 'Payments made against supplier bills.'],
    'purchasing.returns': ['Purchase returns', 'Stock sent back to suppliers.'],
    'purchasing.returns.create': ['Return goods', 'Return stock to a supplier.'],

    'hr.employees': ['Staff', 'Staff, roles and pay.'],
    'hr.employees.create': ['New employee', 'Create a complete employee profile.'],
    'hr.employees.edit': ['Edit employee', 'Update employee information.'],
    'hr.employees.show': ['Employee', 'Employee profile, salary and work history.'],
    'hr.attendance': ['Attendance', 'Who clocked in, and when.'],
    'hr.attendance.report': ['Attendance report', 'Per-employee attendance totals for a period.'],
    'hr.attendance.employee': ['Employee attendance', 'One employee\'s attendance for a period.'],
    'hr.attendance.show': ['Attendance record', 'One day of attendance, and how it was measured.'],
    'hr.attendance.settings': ['Attendance settings', 'Business hours and the check-in, check-out and overtime rules.'],
    'hr.shifts': ['Shifts', 'The shifts staff are rostered on.'],
    'hr.shifts.planner': ['Shift planner', 'Who works which shift, week by week.'],
    'hr.payroll': ['Payroll', 'Pay runs and payslips.'],
    'hr.payroll.new': ['New payroll run', 'Choose the period and the staff to pay.'],
    'hr.payroll.run': ['Payroll run', 'One pay run and its payslips.'],
    'hr.payroll.edit': ['Edit payroll run', 'Adjust a draft pay run before it is approved.'],
    'hr.payroll.settings': ['Payroll settings', 'How pay runs are worked out and posted.'],
    'hr.salary-components': ['Salary components', 'Allowances and deductions, and who gets which.'],
    'hr.advances': ['Advances & loans', 'Money advanced to staff, and what is still to recover.'],
    'hr.commissions': ['Commission', 'What each employee earned on sales and deliveries.'],
    'hr.commissions.employee': ['Employee commissions', 'One employee\'s commission entries for a period.'],

    'accounting.expenses': ['Expenses', 'Bills and outgoings, and how they were paid.'],
    'accounting.accounts': ['Chart of accounts', 'The accounts the books are kept in.'],
    'accounting.journal': ['Journal entries', 'Every double entry the system has posted.'],
    'accounting.general-ledger': ['General ledger', 'Every posted debit and credit by account.'],
    'accounting.capital': ['Capital', 'Owner contributions and drawings.'],
    'accounting.trial-balance': ['Trial balance', 'Debits and credits by account.'],
    'accounting.balance-sheet': ['Balance sheet', 'Assets, liabilities and equity.'],
    'accounting.profit-loss': ['Profit & loss', 'Revenue, cost of sales and expenses.'],
    'accounting.cash-flow': ['Cash flow', 'Where cash came from and went.'],
    'reports.suite': ['Report suite', 'Sales, products, staff and more.'],
    'reports.sales': ['Sales reports', 'Sales by day, hour, item and tender.'],
    'reports.menu': ['Menu reports', 'Menu items, categories, profitability, modifiers, combos and trends.'],
    'reports.operations': ['Operations report', 'Tables, delivery and kitchen performance in one view.'],

    'integrations.fiscal': ['Fiscal invoicing', 'FBR invoicing and its status.'],
    'integrations.aggregators': ['Aggregators', 'Orders from delivery platforms.'],

    'settings.users': ['Users', 'Who can sign in, and as what.'],
    'settings.roles': ['Roles & permissions', 'What each role is allowed to do.'],
    'settings.roles.create': ['New role', 'Create a role and pick its permissions.'],
    'settings.roles.edit': ['Edit role', 'Change what a role is allowed to do.'],
    'settings.roles.show': ['Role', 'One role and its permissions.'],
    'settings.branches': ['Branches', 'Your outlets and their details.'],
    'settings.profile': ['Profile', 'Your name and email address.'],
    'settings.password': ['Password', 'Set a new password for your account.'],
    'settings.subscription': ['Subscription', 'Your plan, how long is left, the modules you have and your invoices.'],
    'account-blocked': ['Account unavailable', 'Your subscription has run out or the account is suspended.'],
    'settings.appearance': ['Appearance', 'Your business name, logo, colours and receipt.'],
    'settings.pos': ['Point of sale', 'Till defaults every order follows.'],

    // Platform
    'platform.dashboard': ['Platform', 'Tenants, plans and usage across the platform.'],
    'platform.tenants': ['Tenants', 'Every restaurant on the platform.'],
    'platform.tenants.create': ['New tenant', 'Provision a new restaurant.'],
    'platform.tenant': ['Tenant', 'One restaurant\'s plan, usage and users.'],
    'platform.tenant.edit': ['Edit tenant', 'Change a restaurant\'s plan and details.'],
    'platform.plans': ['Plans', 'Subscription plans and their limits.'],
    'platform.plans.create': ['New plan', 'Create a subscription plan.'],
    'platform.plans.edit': ['Edit plan', 'Change a subscription plan.'],
};

export function pageTitleFor(route) {
    return route?.meta?.title || PAGES[route?.name]?.[0] || '';
}

export function pageDescriptionFor(route) {
    return route?.meta?.description || PAGES[route?.name]?.[1] || `${APP_NAME} — restaurant point of sale.`;
}

let brand = APP_NAME;
let currentTitle = '';

export function setBrand(name) {
    brand = (name || '').trim() || APP_NAME;
    writeTitle();
}

function writeTitle() {
    document.title = currentTitle ? `${currentTitle} · ${brand}` : brand;
}

export function setPageTitle(title) {
    currentTitle = (title || '').trim();
    writeTitle();
}

function setMeta(name, content) {
    let tag = document.head.querySelector(`meta[name="${name}"]`);
    if (!tag) {
        tag = document.createElement('meta');
        tag.setAttribute('name', name);
        document.head.appendChild(tag);
    }
    tag.setAttribute('content', content);
}

/** Called after every navigation. */
export function applyPageMeta(route) {
    currentTitle = pageTitleFor(route);
    writeTitle();
    setMeta('description', pageDescriptionFor(route));
}
