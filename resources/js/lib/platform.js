import { platformApi } from '@/lib/http';

/**
 * Thin wrapper over the /api/platform endpoints used by the super-admin area.
 */
export const PlatformApi = {
    // Metrics
    metrics: () => platformApi.get('/platform/metrics').then((r) => r.data.data),
    listModules: () => platformApi.get('/platform/modules').then((r) => r.data.data),

    // Plans
    listPlans: () => platformApi.get('/platform/plans').then((r) => r.data.data),
    getPlan: (id) => platformApi.get(`/platform/plans/${id}`).then((r) => r.data.data),
    createPlan: (payload) => platformApi.post('/platform/plans', payload).then((r) => r.data.data),
    updatePlan: (id, payload) => platformApi.put(`/platform/plans/${id}`, payload).then((r) => r.data.data),
    deletePlan: (id) => platformApi.delete(`/platform/plans/${id}`),

    // Tenants
    listTenants: (params = {}) => platformApi.get('/platform/tenants', { params }).then((r) => r.data),
    getTenant: (id) => platformApi.get(`/platform/tenants/${id}`).then((r) => r.data.data),
    createTenant: (payload) => platformApi.post('/platform/tenants', payload).then((r) => r.data.data),
    updateTenant: (id, payload) => platformApi.put(`/platform/tenants/${id}`, payload).then((r) => r.data.data),
    activateTenant: (id) => platformApi.post(`/platform/tenants/${id}/activate`).then((r) => r.data.data),
    suspendTenant: (id, reason) => platformApi.post(`/platform/tenants/${id}/suspend`, { reason }).then((r) => r.data.data),
    reactivateTenant: (id) => platformApi.post(`/platform/tenants/${id}/reactivate`).then((r) => r.data.data),
    cancelTenant: (id, reason) => platformApi.post(`/platform/tenants/${id}/cancel`, { reason }).then((r) => r.data.data),
    deleteTenant: (id) => platformApi.delete(`/platform/tenants/${id}`),


    // Subscriptions & invoices
    assignPlan: (id, payload) => platformApi.post(`/platform/tenants/${id}/subscription`, payload).then((r) => r.data.data),
    renewSubscription: (id, payload = {}) => platformApi.post(`/platform/tenants/${id}/subscription/renew`, payload).then((r) => r.data.data),
    extendTrial: (id, days) => platformApi.post(`/platform/tenants/${id}/subscription/extend-trial`, { days }).then((r) => r.data.data),
    endSubscription: (id, reason) => platformApi.post(`/platform/tenants/${id}/subscription/end`, { reason }).then((r) => r.data.data),
    listInvoices: (id) => platformApi.get(`/platform/tenants/${id}/invoices`).then((r) => r.data.data),
};

/** Labels and chip classes for subscription / tenant statuses, shared by every platform screen. */
export const SUBSCRIPTION_STATUS = {
    trialing: { label: 'Trial', chip: 'badge border-sky-200 bg-sky-50 text-sky-700' },
    active: { label: 'Active', chip: 'badge-success' },
    grace: { label: 'Grace period', chip: 'badge-warning' },
    expired: { label: 'Expired', chip: 'badge-danger' },
    suspended: { label: 'Suspended', chip: 'badge-warning' },
    cancelled: { label: 'Replaced', chip: 'badge-outline' },
};

export const TENANT_STATUS = {
    trial: { label: 'Trial', chip: 'badge border-sky-200 bg-sky-50 text-sky-700' },
    active: { label: 'Active', chip: 'badge-success' },
    expired: { label: 'Expired', chip: 'badge-danger' },
    suspended: { label: 'Suspended', chip: 'badge-warning' },
    cancelled: { label: 'Cancelled', chip: 'badge-outline' },
};

export const CYCLE_LABEL = { monthly: 'Monthly', yearly: 'Yearly', custom: 'Custom period' };

export const fmtDate = (iso) => (iso ? new Date(iso).toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' }) : '—');
