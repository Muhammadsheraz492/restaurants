import { api } from '@/lib/http';

const base = '/v1/pricing';
const unwrap = (r) => r.data.data;

/** Client for price rules, combos and the Phase 8 reports. */
export const PricingApi = {
    // Price rules
    rules: (params) => api.get(`${base}/price-rules`, { params }).then((r) => r.data),
    rule: (id) => api.get(`${base}/price-rules/${id}`).then(unwrap),
    createRule: (p) => api.post(`${base}/price-rules`, p).then(unwrap),
    updateRule: (id, p) => api.put(`${base}/price-rules/${id}`, p).then(unwrap),
    deleteRule: (id) => api.delete(`${base}/price-rules/${id}`),
    /** Dry run: which rules would fire for a given moment/order type/spend. */
    preview: (params) => api.get(`${base}/price-rules/preview`, { params }).then((r) => r.data),

    // Combos. Returns the full envelope — `meta` carries the variants a slot can
    // be filled with and the categories a combo can be filed under, so the
    // builder needs no catalogue permissions of its own.
    combos: (params) => api.get(`${base}/combos`, { params }).then((r) => r.data),
    combo: (id) => api.get(`${base}/combos/${id}`).then(unwrap),
    comboPreview: (id, p) => api.post(`${base}/combos/${id}/preview`, p).then(unwrap),
    createCombo: (p) => api.post(`${base}/combos`, p).then(unwrap),
    updateCombo: (id, p) => api.put(`${base}/combos/${id}`, p).then(unwrap),
    deleteCombo: (id) => api.delete(`${base}/combos/${id}`),

    // Reports
    promotionUptake: (params) => api.get('/v1/reports/promotion-uptake', { params }).then((r) => r.data),
    discountsBySource: (params) => api.get('/v1/reports/discounts-by-source', { params }).then((r) => r.data),
};

export const DISCOUNT_TYPES = {
    percent: 'Percentage off',
    amount: 'Amount off',
    fixed_price: 'Fixed price',
};

export const RULE_SCOPES = {
    item: 'Per item',
    order: 'Whole order',
};

export const CONDITION_TYPES = {
    day_of_week: 'Days of week',
    time_window: 'Time window',
    date_range: 'Date range',
    order_type: 'Order type',
    min_spend: 'Minimum spend',
};

export const WEEKDAYS = [
    { value: 1, label: 'Mon' },
    { value: 2, label: 'Tue' },
    { value: 3, label: 'Wed' },
    { value: 4, label: 'Thu' },
    { value: 5, label: 'Fri' },
    { value: 6, label: 'Sat' },
    { value: 7, label: 'Sun' },
];

export const ORDER_TYPES = {
    dine_in: 'Dine-in',
    takeaway: 'Takeaway',
    delivery: 'Delivery',
    self_order: 'Self-order',
};

/** Human summary of one condition, for the rules list. */
export function describeCondition(condition) {
    const p = condition.payload || {};
    switch (condition.type) {
        case 'day_of_week':
            return (p.days || [])
                .map((d) => WEEKDAYS.find((w) => w.value === Number(d))?.label ?? d)
                .join(', ');
        case 'time_window':
            return `${p.from ?? '00:00'}–${p.to ?? '23:59'}`;
        case 'date_range':
            return `${p.from ?? '…'} → ${p.to ?? '…'}`;
        case 'order_type':
            return (p.types || []).map((t) => ORDER_TYPES[t] ?? t).join(', ');
        case 'min_spend':
            return `Rs ${((p.amount ?? 0) / 100).toFixed(2)}+`;
        default:
            return '';
    }
}
