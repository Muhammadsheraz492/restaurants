import { api } from '@/lib/http';

const unwrap = (r) => r.data.data;

/** Customers, loyalty, delivery zones/riders/runs, and the Phase 9 reports. */
export const CustomersApi = {
    // Customers — phone is the key. `listWithMeta` keeps the KPI block the
    // index row needs; `list` stays list-only for the pickers.
    list: (params) => api.get('/v1/customers', { params }).then(unwrap),
    listWithMeta: (params) => api.get('/v1/customers', { params }).then((r) => r.data),
    filters: () => api.get('/v1/customers/filters').then(unwrap),
    /** The till's one-hop lookup. Returns the full envelope: data may be null. */
    lookup: (payload) => api.post('/v1/customers/lookup', payload).then((r) => r.data),
    show: (id) => api.get(`/v1/customers/${id}`).then(unwrap),
    create: (p) => api.post('/v1/customers', p).then(unwrap),
    update: (id, p) => api.put(`/v1/customers/${id}`, p).then(unwrap),
    remove: (id) => api.delete(`/v1/customers/${id}`),
    history: (id) => api.get(`/v1/customers/${id}/history`).then(unwrap),
    customerReport: (params) => api.get('/v1/reports/customer-reports', { params }).then((r) => r.data),

    // The account half — the statement, the bills behind it, and money in.
    statement: (id, params) => api.get(`/v1/customers/${id}/statement`, { params }).then((r) => r.data),
    documents: (id) => api.get(`/v1/customers/${id}/documents`).then(unwrap),
    receipts: (params) => api.get('/v1/customer-payments', { params }).then((r) => r.data),
    createReceipt: (p) => api.post('/v1/customer-payments', p).then(unwrap),
    reverseReceipt: (id, p) => api.post(`/v1/customer-payments/${id}/reverse`, p).then(unwrap),

    // Addresses
    addAddress: (id, p) => api.post(`/v1/customers/${id}/addresses`, p).then(unwrap),
    updateAddress: (id, addressId, p) => api.put(`/v1/customers/${id}/addresses/${addressId}`, p).then(unwrap),
    deleteAddress: (id, addressId) => api.delete(`/v1/customers/${id}/addresses/${addressId}`),

    // Loyalty
    loyalty: (id) => api.get(`/v1/customers/${id}/loyalty`).then((r) => r.data),
    redeem: (id, p) => api.post(`/v1/customers/${id}/loyalty/redeem`, p).then(unwrap),
    adjustPoints: (id, p) => api.post(`/v1/customers/${id}/loyalty/adjust`, p).then(unwrap),
};

export const DeliveryApi = {
    zones: (params) => api.get('/v1/delivery/zones', { params }).then(unwrap),
    createZone: (p) => api.post('/v1/delivery/zones', p).then(unwrap),
    updateZone: (id, p) => api.put(`/v1/delivery/zones/${id}`, p).then(unwrap),
    deleteZone: (id) => api.delete(`/v1/delivery/zones/${id}`),

    riderEmployees: (params) => api.get('/v1/delivery/rider-employees', { params }).then(unwrap),
    riders: (params) => api.get('/v1/delivery/riders', { params }).then(unwrap),
    rider: (id, params) => api.get(`/v1/delivery/riders/${id}`, { params }).then(unwrap),
    createRider: (p) => api.post('/v1/delivery/riders', p).then(unwrap),
    updateRider: (id, p) => api.put(`/v1/delivery/riders/${id}`, p).then(unwrap),
    settlementOrders: (id) => api.get(`/v1/delivery/riders/${id}/settlement`).then(unwrap),
    settleRider: (id, payload = {}) => api.post(`/v1/delivery/riders/${id}/settle`, payload).then(unwrap),

    runs: (params) => api.get('/v1/delivery/runs', { params }).then((r) => r.data),
    createRun: (p) => api.post('/v1/delivery/runs', p).then(unwrap),
    assign: (id, p) => api.post(`/v1/delivery/runs/${id}/assign`, p).then(unwrap),
    updateRunZone: (id, p) => api.put(`/v1/delivery/runs/${id}/zone`, p).then(unwrap),
    dispatch: (id) => api.post(`/v1/delivery/runs/${id}/dispatch`).then(unwrap),
    deliver: (id, p) => api.post(`/v1/delivery/runs/${id}/deliver`, p).then(unwrap),
    fail: (id, p) => api.post(`/v1/delivery/runs/${id}/fail`, p).then(unwrap),

    // Reports
    repeatCustomers: (params) => api.get('/v1/reports/repeat-customers', { params }).then((r) => r.data),
    deliveryTimeByZone: (params) => api.get('/v1/reports/delivery-time-by-zone', { params }).then((r) => r.data),
    riderSettlement: (params) => api.get('/v1/reports/rider-settlement', { params }).then((r) => r.data),
    codOutstanding: (params) => api.get('/v1/reports/cod-outstanding', { params }).then((r) => r.data),
};

/** Delivery status → label + chip classes for the board. */
export const DELIVERY_STATUSES = {
    pending: { label: 'Pending', chip: 'badge-outline' },
    assigned: { label: 'Assigned', chip: 'badge-warning' },
    out: { label: 'On the road', chip: 'badge-warning' },
    delivered: { label: 'Delivered', chip: 'badge-success' },
    failed: { label: 'Failed', chip: 'badge-danger' },
};

/**
 * Minutes as something readable on a delivery screen.
 *
 * A run that left last night is a four-figure number of minutes, which nobody
 * can read at a glance — past an hour it reads as hours, and past a day as
 * days, so "still out since yesterday" is obvious from the cell alone.
 */
export function formatDuration(minutes) {
    if (minutes === null || minutes === undefined || Number.isNaN(Number(minutes))) return '—';

    const total = Math.max(0, Math.round(Number(minutes)));
    if (total < 60) return `${total} min`;

    const hours = Math.floor(total / 60);
    const mins = total % 60;
    if (hours < 24) return mins ? `${hours}h ${mins}m` : `${hours}h`;

    const days = Math.floor(hours / 24);

    return `${days}d ${hours % 24}h`;
}

/** How money arrived against a tab. Mirrors CustomerPayment::METHODS. */
export const RECEIPT_METHODS = {
    cash: 'Cash',
    bank: 'Bank transfer',
    cheque: 'Cheque',
    card: 'Card',
    other: 'Other',
};

/**
 * Customer-statement event -> display label.
 *
 * Direction follows the accounts-RECEIVABLE convention, the mirror of the
 * supplier ledger's, so the statement ties back to the Accounts Receivable
 * control account: a DEBIT is the debt going up (a meal put on the tab, an
 * opening balance they owed), a CREDIT is it coming down (a receipt, a refund,
 * a write-off).
 */
export const CUSTOMER_EVENTS = {
    sale: 'Sale on account',
    payment: 'Receipt',
    opening_balance: 'Opening balance',
    refund: 'Refund',
    write_off: 'Write-off',
    adjustment: 'Adjustment',
};

/** How each statement event is tinted in the ledger table. */
export const CUSTOMER_EVENT_TONE = {
    sale: 'badge-warning',
    payment: 'badge-success',
    opening_balance: 'badge-outline',
    refund: 'badge-success',
    write_off: 'badge-danger',
    adjustment: 'badge-outline',
};

export const LOYALTY_TYPES = {
    earn: 'Earned',
    redeem: 'Redeemed',
    expire: 'Expired',
    adjust: 'Adjusted',
};
