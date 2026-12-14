import { api } from '@/lib/http';

const base = '/v1/reports/operations';

export const OperationsApi = {
    branches: (params = {}) => api.get(`${base}/branches`, { params }).then((r) => r.data.data),
    tables: (params = {}) => api.get(`${base}/tables`, { params }).then((r) => r.data.data),
    delivery: (params = {}) => api.get(`${base}/delivery`, { params }).then((r) => r.data.data),
    kitchen: (params = {}) => api.get(`${base}/kitchen`, { params }).then((r) => r.data.data),
};
