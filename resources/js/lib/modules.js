/**
 * Which plan module a screen belongs to. Mirrors config/billing.php
 * `module_routes`: the longest matching route-name prefix wins, and anything
 * unlisted is core (the till, the menu, settings, the dashboard).
 */
const MODULE_ROUTES = {
    'tables': 'tables',
    'kds': 'kitchen',
    'delivery': 'delivery',
    'customers': 'customers',
    'pricing': 'pricing',
    'inventory': 'inventory',
    'catalogue.recipes': 'inventory',
    'catalogue.inventory': 'inventory',
    'reports.inventory': 'inventory',
    'reports.recipes': 'inventory',
    'reports.customers': 'customers',
    'reports.suppliers': 'purchasing',
    'reports.purchases': 'purchasing',
    'purchasing': 'purchasing',
    'hr': 'hr',
    'accounting': 'accounting',
    'reports.suite': 'reports',
    'integrations': 'integrations',
    'settings.branches': 'multi_branch',
};

const PREFIXES = Object.keys(MODULE_ROUTES).sort((a, b) => b.length - a.length);

/** The module slug a route name needs, or null when it is core. */
export function moduleForRoute(name) {
    if (!name) return null;
    for (const prefix of PREFIXES) {
        if (name === prefix || name.startsWith(prefix + '.')) return MODULE_ROUTES[prefix];
    }
    return null;
}

/** Screens that must stay reachable when the subscription has run out. */
export const BLOCKED_SAFE_ROUTES = ['account-blocked', 'settings.subscription', 'settings.profile', 'settings.password', 'no-access', 'not-found'];
