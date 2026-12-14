import { api } from '@/lib/http';

const unwrap = (r) => r.data.data;

/**
 * Client for the inventory / stock API (/api/v1/inventory/*) plus the Phase 6
 * inventory reports (/api/v1/reports/*).
 *
 * `stockOnHand` returns the full envelope ({ data: rows, meta: { total_value } })
 * because the caller needs both the item rows and the grand valuation total;
 * the report calls do the same, since their meta carries the totals.
 */
export const InventoryApi = {
    // Stock levels (6a) — on-hand, valuation and what is running out
    stockOnHand: (params) => api.get('/v1/inventory/stock', { params }).then((r) => r.data),
    // One item's whole position: its batches, its ledger, its details.
    stockItem: (id) => api.get(`/v1/inventory/stock/items/${id}`).then(unwrap),
    adjustStock: (p) => api.post('/v1/inventory/stock/adjust', p).then(unwrap),
    itemMovements: (id) => api.get(`/v1/inventory/stock/items/${id}/movements`).then(unwrap),
    setReorderLevel: (id, p) => api.put(`/v1/inventory/stock/items/${id}/reorder-level`, p).then(unwrap),

    // The stock ledger as a screen: every movement, and recording one by hand
    // (wastage, breakage, a staff meal — each posts its cost to the journal).
    movements: (params) => api.get('/v1/inventory/movements', { params }).then((r) => r.data),
    movement: (id) => api.get(`/v1/inventory/movements/${id}`).then(unwrap),
    recordMovement: (p) => api.post('/v1/inventory/movements', p).then(unwrap),

    // Stock counts (6c) — open freezes theoretical, post writes corrections
    stockCounts: (params) => api.get('/v1/inventory/stock-counts', { params }).then((r) => r.data),
    stockCount: (id) => api.get(`/v1/inventory/stock-counts/${id}`).then(unwrap),
    openStockCount: (p) => api.post('/v1/inventory/stock-counts', p).then(unwrap),
    saveStockCount: (id, p) => api.put(`/v1/inventory/stock-counts/${id}`, p).then(unwrap),
    postStockCount: (id) => api.post(`/v1/inventory/stock-counts/${id}/post`).then(unwrap),
    cancelStockCount: (id) => api.post(`/v1/inventory/stock-counts/${id}/cancel`).then(unwrap),

    // Reports (6b + 6c)
    stockValuation: () => api.get('/v1/reports/stock-valuation').then((r) => r.data),
    theoreticalVsActual: (params) => api.get('/v1/reports/theoretical-vs-actual', { params }).then((r) => r.data),
    wastageByReason: (params) => api.get('/v1/reports/wastage-by-reason', { params }).then((r) => r.data),
    foodCostPercent: (params) => api.get('/v1/reports/food-cost-percent', { params }).then((r) => r.data),
    supplierPriceDrift: (params) => api.get('/v1/reports/supplier-price-drift', { params }).then((r) => r.data),
    payablesAgeing: (params) => api.get('/v1/reports/payables-ageing', { params }).then((r) => r.data),
    inventoryReport: (params) => api.get('/v1/reports/inventory-reports', { params }).then((r) => r.data),
};

/**
 * Movement type → display label (StockMovement::TYPE_LABELS). The server sends
 * its own labels with every list; this is the fallback and the source for the
 * pill colours below.
 */
export const STOCK_MOVEMENT_TYPES = {
    purchase: 'Purchase',
    purchase_return: 'Purchase return',
    sale: 'Sale',
    count_correction: 'Count correction',
    wastage: 'Wastage',
    damage: 'Damage',
    expired: 'Expired',
    staff_meal: 'Staff meal',
    complimentary: 'Complimentary',
    transfer: 'Transfer',
    adjustment: 'Adjustment',
    opening: 'Opening stock',
};

/** One colour per movement type, so the ledger reads at a glance. */
export const STOCK_MOVEMENT_PILLS = {
    purchase: 'bg-emerald-100 text-emerald-700',
    purchase_return: 'bg-orange-100 text-orange-700',
    sale: 'bg-sky-100 text-sky-700',
    count_correction: 'bg-violet-100 text-violet-700',
    wastage: 'bg-rose-100 text-rose-700',
    damage: 'bg-rose-100 text-rose-700',
    expired: 'bg-rose-100 text-rose-700',
    staff_meal: 'bg-amber-100 text-amber-700',
    complimentary: 'bg-fuchsia-100 text-fuchsia-700',
    transfer: 'bg-slate-100 text-slate-700',
    adjustment: 'bg-yellow-100 text-yellow-700',
    opening: 'bg-indigo-100 text-indigo-700',
};

/** Wastage reason code → display label (Wastage::reasonCodes()). */
export const WASTAGE_REASONS = {
    spoilage: 'Spoilage',
    breakage: 'Breakage',
    staff_meal: 'Staff meal',
    complaint: 'Complaint',
    training: 'Training',
    expiry: 'Expiry',
};

/** Payables-ageing bucket → display label. */
export const AGEING_BUCKETS = {
    current: 'Current',
    '1_30': '1–30 days',
    '31_60': '31–60 days',
    '61_90': '61–90 days',
    over_90: '90+ days',
};
