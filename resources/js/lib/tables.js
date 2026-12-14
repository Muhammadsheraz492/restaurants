import { api } from '@/lib/http';

const base = '/v1/tables';
const unwrap = (r) => r.data.data;

/**
 * Client for table service (req Phase 7): the floor plan, the waiter flow
 * (seat → order → kitchen → bill → settle), and split bills.
 *
 * `plan` returns the full envelope because its meta carries the free/occupied
 * counts the floor screen shows alongside the tables.
 */
export const TablesApi = {
    // Floor plan
    plan: (params) => api.get(`${base}/plan`, { params }).then((r) => r.data),
    floors: (params) => api.get(`${base}/floors`, { params }).then(unwrap),
    createFloor: (p) => api.post(`${base}/floors`, p).then(unwrap),
    updateFloor: (id, p) => api.put(`${base}/floors/${id}`, p).then(unwrap),
    deleteFloor: (id) => api.delete(`${base}/floors/${id}`),

    // Tables
    tables: (params) => api.get(base, { params }).then(unwrap),
    createTable: (p) => api.post(base, p).then(unwrap),
    updateTable: (id, p) => api.put(`${base}/${id}`, p).then(unwrap),
    deleteTable: (id) => api.delete(`${base}/${id}`),
    /** Bulk-save dragged positions: [{ id, x, y }] as percentages. */
    savePositions: (tables) => api.put(`${base}/positions`, { tables }).then((r) => r.data),

    // Visits (table sessions)
    sessions: (params) => api.get('/v1/table-sessions', { params }).then(unwrap),
    session: (id) => api.get(`/v1/table-sessions/${id}`).then(unwrap),
    seat: (p) => api.post('/v1/table-sessions', p).then(unwrap),
    updateSession: (id, p) => api.put(`/v1/table-sessions/${id}`, p).then(unwrap),
    transferTable: (id, p) => api.post(`/v1/table-sessions/${id}/transfer-table`, p).then(unwrap),
    transferWaiter: (id, p) => api.post(`/v1/table-sessions/${id}/transfer-waiter`, p).then(unwrap),
    merge: (id, p) => api.post(`/v1/table-sessions/${id}/merge`, p).then(unwrap),
    closeSession: (id) => api.post(`/v1/table-sessions/${id}/close`).then(unwrap),

    // Split bills, nested under an order
    splits: (orderId) => api.get(`/v1/orders/${orderId}/splits`).then(unwrap),
    splitEvenly: (orderId, people) => api.post(`/v1/orders/${orderId}/splits/evenly`, { people }).then(unwrap),
    splitByItem: (orderId, groups) => api.post(`/v1/orders/${orderId}/splits/by-item`, { groups }).then(unwrap),
    paySplit: (orderId, splitId, p = {}) => api.post(`/v1/orders/${orderId}/splits/${splitId}/pay`, p).then(unwrap),
    clearSplits: (orderId) => api.delete(`/v1/orders/${orderId}/splits`),

    // Reports
    turnTime: (params) => api.get('/v1/reports/table-turn-time', { params }).then((r) => r.data),
    salesByWaiter: (params) => api.get('/v1/reports/sales-by-waiter', { params }).then((r) => r.data),
    averageCoverValue: (params) => api.get('/v1/reports/average-cover-value', { params }).then((r) => r.data),
};

/** Table status → label + the colour it paints on the plan. */
export const TABLE_STATUSES = {
    free: { label: 'Free', dot: 'bg-emerald-500', chip: 'border-emerald-200 bg-emerald-50 text-emerald-700' },
    seated: { label: 'Seated', dot: 'bg-primary', chip: 'border-primary/20 bg-primary/10 text-primary' },
    ordered: { label: 'Ordered', dot: 'bg-brand', chip: 'border-brand/20 bg-brand/10 text-brand' },
    billed: { label: 'Paid', dot: 'bg-emerald-500', chip: 'border-emerald-300 bg-emerald-100 text-emerald-800' },
};
