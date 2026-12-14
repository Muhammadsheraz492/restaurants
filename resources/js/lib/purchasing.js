import { api, postCashPayout } from '@/lib/http';

const base = '/v1/purchasing';
const unwrap = (r) => r.data.data;

/**
 * Client for the purchasing API (/api/v1/purchasing/*).
 *
 * One document does the buying: a purchase order moves draft -> confirmed ->
 * partially received -> received. Receiving is what moves stock and raises what
 * the supplier is owed; buying is always on credit, and the money is settled
 * later against the supplier's running balance.
 *
 * Money is whole paisa on the wire; quantities are in purchase units (the
 * server converts them to each item's base unit).
 */
export const PurchasingApi = {
    // Suppliers. `suppliersWithMeta` keeps the KPI block the index row needs;
    // `suppliers` stays list-only for the pickers that just want the options.
    suppliers: (params) => api.get(`${base}/suppliers`, { params }).then(unwrap),
    suppliersWithMeta: (params) => api.get(`${base}/suppliers`, { params }).then((r) => r.data),
    supplierFilters: () => api.get(`${base}/suppliers/filters`).then(unwrap),
    supplier: (id) => api.get(`${base}/suppliers/${id}`).then(unwrap),
    createSupplier: (p) => api.post(`${base}/suppliers`, p).then(unwrap),
    updateSupplier: (id, p) => api.put(`${base}/suppliers/${id}`, p).then(unwrap),
    deleteSupplier: (id) => api.delete(`${base}/suppliers/${id}`),
    // The supplier statement — every event that moved what we owe them.
    supplierStatement: (id, params) => api.get(`${base}/suppliers/${id}/statement`, { params }).then((r) => r.data),
    supplierDocuments: (id) => api.get(`${base}/suppliers/${id}/documents`).then(unwrap),
    supplierReport: (params) => api.get('/v1/reports/supplier-reports', { params }).then((r) => r.data),
    purchaseReport: (params) => api.get('/v1/reports/purchase-reports', { params }).then((r) => r.data),

    // Purchase orders — the whole buying flow
    purchaseOrders: (params) => api.get(`${base}/purchase-orders`, { params }).then(unwrap),
    purchaseOrdersWithMeta: (params) => api.get(`${base}/purchase-orders`, { params }).then((r) => r.data),
    purchaseOrder: (id) => api.get(`${base}/purchase-orders/${id}`).then(unwrap),
    createPurchaseOrder: (p) => api.post(`${base}/purchase-orders`, p).then(unwrap),
    updatePurchaseOrder: (id, p) => api.put(`${base}/purchase-orders/${id}`, p).then(unwrap),
    deletePurchaseOrder: (id) => api.delete(`${base}/purchase-orders/${id}`),
    confirmPurchaseOrder: (id) => api.post(`${base}/purchase-orders/${id}/confirm`).then(unwrap),
    revertPurchaseOrder: (id) => api.post(`${base}/purchase-orders/${id}/revert`).then(unwrap),
    cancelPurchaseOrder: (id, p) => api.post(`${base}/purchase-orders/${id}/cancel`, p).then(unwrap),

    // Deliveries — moves stock, recalculates average cost, raises the payable
    goodsReceipts: (params) => api.get(`${base}/goods-receipts`, { params }).then(unwrap),
    goodsReceiptsWithMeta: (params) => api.get(`${base}/goods-receipts`, { params }).then((r) => r.data),
    goodsReceipt: (id) => api.get(`${base}/goods-receipts/${id}`).then(unwrap),
    createGoodsReceipt: (p) => api.post(`${base}/goods-receipts`, p).then(unwrap),

    // Returns — goods going back to a supplier. Drafts hold intent only;
    // confirming is what moves stock and credits the supplier.
    purchaseReturns: (params) => api.get(`${base}/purchase-returns`, { params }).then(unwrap),
    purchaseReturnsWithMeta: (params) => api.get(`${base}/purchase-returns`, { params }).then((r) => r.data),
    purchaseReturn: (id) => api.get(`${base}/purchase-returns/${id}`).then(unwrap),
    // What the return screen may offer for one supplier (id + search term).
    returnableItems: (supplierId, q) =>
        api.get(`${base}/purchase-returns/returnable`, { params: { supplier_id: supplierId, q } }).then(unwrap),
    createPurchaseReturn: (p) => api.post(`${base}/purchase-returns`, p).then(unwrap),
    updatePurchaseReturn: (id, p) => api.put(`${base}/purchase-returns/${id}`, p).then(unwrap),
    deletePurchaseReturn: (id) => api.delete(`${base}/purchase-returns/${id}`),
    confirmPurchaseReturn: (id) => api.post(`${base}/purchase-returns/${id}/confirm`).then((r) => r.data),

    // Settling up — always against the supplier's running balance
    supplierPayments: (params) => api.get(`${base}/supplier-payments`, { params }).then((r) => r.data),
    createSupplierPayment: (p) => postCashPayout(`${base}/supplier-payments`, p).then(unwrap),
    reverseSupplierPayment: (id, p) => api.post(`${base}/supplier-payments/${id}/reverse`, p).then(unwrap),
};

/** Purchase-order status → display label. */
export const PO_STATUSES = {
    draft: 'Draft',
    confirmed: 'Confirmed',
    partially_received: 'Partially received',
    received: 'Received',
    cancelled: 'Cancelled',
};

/** Status → badge class. Live documents stand out, finished ones recede. */
export const PO_STATUS_TONE = {
    draft: 'badge-outline',
    confirmed: 'badge',
    partially_received: 'badge-warning',
    received: 'badge-success',
    cancelled: 'badge-danger',
};

export const PAYMENT_METHODS = {
    cash: 'Cash',
    bank: 'Bank transfer',
    cheque: 'Cheque',
    other: 'Other',
};

/**
 * Supplier-statement event → display label.
 *
 * Direction follows the accounts-payable convention, so the statement ties back
 * to the Accounts Payable control account: a CREDIT is the debt going up
 * (goods received), a DEBIT is it coming down (a payment, a return).
 */
export const SUPPLIER_EVENTS = {
    goods_receipt: 'Goods received',
    payment: 'Payment',
    opening_balance: 'Opening balance',
    return: 'Return',
    adjustment: 'Adjustment',
};

/** How each statement event is tinted in the ledger table. */
export const SUPPLIER_EVENT_TONE = {
    goods_receipt: 'badge-warning',
    payment: 'badge-success',
    opening_balance: 'badge-outline',
    return: 'badge-success',
    adjustment: 'badge-outline',
};

/** The return lifecycle: draft holds intent, confirmed is history. */
export const RETURN_STATUSES = {
    draft: 'Draft',
    confirmed: 'Confirmed',
};

export const RETURN_STATUS_TONE = {
    draft: 'badge-outline',
    confirmed: 'badge-success',
};

/** Why goods went back. Drives the filter and the badge on a return. */
export const RETURN_REASONS = {
    damaged: 'Damaged',
    expired: 'Expired or short-dated',
    wrong_item: 'Wrong item',
    short_delivery: 'Short delivery',
    quality: 'Quality rejected',
    other: 'Other',
};

export const RETURN_REASON_TONE = {
    damaged: 'badge-danger',
    expired: 'badge-warning',
    wrong_item: 'badge-warning',
    short_delivery: 'badge-outline',
    quality: 'badge-danger',
    other: 'badge-outline',
};
