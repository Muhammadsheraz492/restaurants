import { api } from '@/lib/http';

const unwrap = (r) => r.data.data;

/** Client for the Kitchen Display + station admin API (/api/v1/kitchen/*). */
export const KitchenApi = {
    // One-shot board bootstrap: stations, ageing thresholds, today's open tickets.
    board: (params = {}) => api.get('/v1/kitchen/board', { params }).then(unwrap),

    // Stations (admin)
    stations: () => api.get('/v1/kitchen/stations').then(unwrap),
    stationIndex: (params) => api.get('/v1/kitchen/stations', { params }).then((r) => r.data),
    station: (id) => api.get(`/v1/kitchen/stations/${id}`).then(unwrap),
    createStation: (p) => api.post('/v1/kitchen/stations', p).then(unwrap),
    updateStation: (id, p) => api.put(`/v1/kitchen/stations/${id}`, p).then(unwrap),
    deleteStation: (id) => api.delete(`/v1/kitchen/stations/${id}`),

    // Item → station routing map
    stationMenuItems: (id) => api.get(`/v1/kitchen/stations/${id}/menu-items`).then(unwrap),
    syncStationMenuItems: (id, menuItemIds) =>
        api.put(`/v1/kitchen/stations/${id}/menu-items`, { menu_item_ids: menuItemIds }).then(unwrap),

    // Tickets
    tickets: (params = {}) => api.get('/v1/kitchen/tickets', { params }).then(unwrap),
    start: (id) => api.post(`/v1/kitchen/tickets/${id}/start`).then(unwrap),
    bump: (id) => api.post(`/v1/kitchen/tickets/${id}/bump`).then(unwrap),
    recall: (id) => api.post(`/v1/kitchen/tickets/${id}/recall`).then(unwrap),

    // Reports (Phase 5). `ticketReport` returns the whole envelope — the rows
    // plus the tab counts, station list and range averages in `meta`.
    ticketReport: (params) => api.get('/v1/reports/kitchen-tickets', { params }).then((r) => r.data),
    prepTimeByStation: (params) => api.get('/v1/reports/prep-time-by-station', { params }).then(unwrap),
    prepTimeByItem: (params) => api.get('/v1/reports/prep-time-by-item', { params }).then(unwrap),
};
