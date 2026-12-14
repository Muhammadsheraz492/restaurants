import { api } from '@/lib/http';

const unwrap = (r) => r.data.data;

/** Client for the cashier / ordering API (/api/v1/*). */
export const OrderingApi = {
    // Cached menu for the register grid
    menu: () => api.get('/v1/menu').then((r) => r.data),
    // What each variant sells for right now, live price rules applied.
    menuPrices: (orderType) => api.get('/v1/menu/prices', { params: { order_type: orderType } }).then(unwrap),

    // Payment methods (tender types)
    paymentMethods: () => api.get('/v1/payment-methods').then(unwrap),
    createPaymentMethod: (p) => api.post('/v1/payment-methods', p).then(unwrap),
    updatePaymentMethod: (id, p) => api.put(`/v1/payment-methods/${id}`, p).then(unwrap),
    deletePaymentMethod: (id) => api.delete(`/v1/payment-methods/${id}`),

    // Orders
    // Full envelope: the sales table needs meta.counts for its status tabs.
    orderList: (params = {}) => api.get('/v1/orders', { params }).then((r) => r.data),
    orders: (params = {}) => api.get('/v1/orders', { params }).then(unwrap),
    order: (id) => api.get(`/v1/orders/${id}`).then(unwrap),
    openOrder: (p, config = {}) => api.post('/v1/orders', p, config).then(unwrap),
    updateOrder: (id, p, config = {}) => api.put(`/v1/orders/${id}`, p, config).then(unwrap),
    confirm: (id, data = {}, config = {}) => api.post(`/v1/orders/${id}/confirm`, data, config).then(unwrap),
    // A delivery order leaves with a rider, unpaid — cash on delivery.
    sendOut: (id, data, config = {}) => api.post(`/v1/orders/${id}/send-out`, data, config).then(unwrap),
    handOver: (id) => api.post(`/v1/orders/${id}/hand-over`).then(unwrap),
    /** Phase 8: sell a combo — components become one line each. */
    addCombo: (id, p, config = {}) => api.post(`/v1/orders/${id}/combo`, p, config).then(unwrap),
    pay: (id, p, config = {}) => api.post(`/v1/orders/${id}/pay`, p, config).then((r) => r.data),
    voidOrder: (id, p, config = {}) => api.post(`/v1/orders/${id}/void`, p, config).then(unwrap),
    discount: (id, p, config = {}) => api.post(`/v1/orders/${id}/discount`, p, config).then(unwrap),
    reprint: (id, p, config = {}) => api.post(`/v1/orders/${id}/reprint`, p, config).then((r) => r.data),
    voidItem: (orderId, itemId, p, config = {}) => api.post(`/v1/orders/${orderId}/items/${itemId}/void`, p, config).then(unwrap),
    priceOverride: (orderId, itemId, p, config = {}) => api.post(`/v1/orders/${orderId}/items/${itemId}/price-override`, p, config).then(unwrap),

    // Reports
    salesOverview: (params) => api.get('/v1/reports/sales-overview', { params }).then((r) => r.data),
    salesByMenuItem: (params) => api.get('/v1/reports/sales-by-menu-item', { params }).then(unwrap),
    salesByCategory: (params) => api.get('/v1/reports/sales-by-category', { params }).then(unwrap),
    salesByCustomer: (params) => api.get('/v1/reports/sales-by-customer', { params }).then(unwrap),
    salesByChannel: (params) => api.get('/v1/reports/sales-by-channel', { params }).then(unwrap),
    dailySales: (params) => api.get('/v1/reports/daily-sales', { params }).then(unwrap),
    salesByPaymentMethod: (params) => api.get('/v1/reports/sales-by-payment-method', { params }).then(unwrap),
    voidsByCashier: (params) => api.get('/v1/reports/voids-by-cashier', { params }).then(unwrap),
    discountsByCashier: (params) => api.get('/v1/reports/discounts-by-cashier', { params }).then(unwrap),
    menuReport: (params) => api.get('/v1/reports/menu-reports', { params }).then((r) => r.data),
};
