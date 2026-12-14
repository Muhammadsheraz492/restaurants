import { api } from '@/lib/http';

const unwrap = (r) => r.data.data;

/** Fiscalisation: registration, the submission log and reconciliation. */
export const FiscalApi = {
    profile: () => api.get('/v1/fiscal/profile').then((r) => r.data),
    saveProfile: (p) => api.put('/v1/fiscal/profile', p).then((r) => r.data),
    invoices: (params) => api.get('/v1/fiscal/invoices', { params }).then((r) => r.data),
    retry: (id) => api.post(`/v1/fiscal/invoices/${id}/retry`).then((r) => r.data),
    reconciliation: (params) => api.get('/v1/fiscal/reconciliation', { params }).then((r) => r.data),
};

/** Aggregators: setup and SKU mapping. Ingestion is server-to-server. */
export const AggregatorApi = {
    // Full envelope: `meta.kpis` counts every partner, not just the filtered ones.
    list: (params) => api.get('/v1/aggregators', { params }).then((r) => r.data),
    create: (p) => api.post('/v1/aggregators', p).then(unwrap),
    update: (id, p) => api.put(`/v1/aggregators/${id}`, p).then(unwrap),
    remove: (id) => api.delete(`/v1/aggregators/${id}`),
    skus: (id) => api.get(`/v1/aggregators/${id}/skus`).then(unwrap),
    addSku: (id, p) => api.post(`/v1/aggregators/${id}/skus`, p).then(unwrap),
    removeSku: (id, skuId) => api.delete(`/v1/aggregators/${id}/skus/${skuId}`),
};

export const FISCAL_STATUSES = {
    pending: { label: 'Pending', chip: 'badge-warning' },
    submitted: { label: 'Filed', chip: 'badge-success' },
    failed: { label: 'Failed', chip: 'badge-danger' },
    skipped: { label: 'Not registered', chip: 'badge-outline' },
};
