import { api } from '@/lib/http';

const unwrap = (r) => r.data.data;

/**
 * Client for the register-session / petty-cash API (/api/v1/register/*).
 *
 * The drawer is a two-person handshake:
 *
 *   open    (manager) open a drawer for a cashier with a set float  -> pending
 *   verify  (cashier) count the float and start the shift           -> open
 *   declare (cashier) submit the blind end-of-day count             -> awaiting_close
 *   close   (manager) verify the cash against expected and close    -> closed
 *
 * `close` and `xReport` return the full envelope ({ data: summary, print_job_id })
 * because the caller needs both the report and the queued print job id.
 */
export const RegisterApi = {
    // Sessions
    current: () => api.get('/v1/register/current').then(unwrap),
    sessions: (params = {}) => api.get('/v1/register/sessions', { params }).then(unwrap),
    session: (id) => api.get(`/v1/register/sessions/${id}`).then(unwrap),
    sources: () => api.get('/v1/register/sources').then(unwrap),
    staff: () => api.get('/v1/register/staff').then((r) => r.data),

    /** Manager: { cashier_id, opening_float, source_account_id?, terminal?, notes? } */
    open: (p) => api.post('/v1/register/sessions', p).then(unwrap),

    /** Cashier: { counted_float, notes? } */
    verify: (id, p) => api.post(`/v1/register/sessions/${id}/verify`, p).then(unwrap),

    /** Cashier: { declared_cash, notes? }. No expected figure comes back. */
    declare: (id, p) => api.post(`/v1/register/sessions/${id}/declare`, p).then((r) => r.data),

    /** Manager: { counted_cash?, notes? }. Omit counted_cash to accept the declaration. */
    close: (id, p) => api.post(`/v1/register/sessions/${id}/close`, p).then((r) => r.data),

    /** Manager: scrap a drawer the cashier never took up. */
    cancel: (id) => api.delete(`/v1/register/sessions/${id}`),

    xReport: (id, params = {}) => api.get(`/v1/register/sessions/${id}/x-report`, { params }).then((r) => r.data),

    // Append-only cash-drawer ledger
    movements: (id) => api.get(`/v1/register/sessions/${id}/movements`).then(unwrap),
    addMovement: (id, p) => api.post(`/v1/register/sessions/${id}/movements`, p).then(unwrap),

    // Reports
    cashVarianceByCashier: (params) => api.get('/v1/reports/cash-variance-by-cashier', { params }).then(unwrap),
};

/** Cash-movement types shared with the backend (CashMovement::types()). */
export const MOVEMENT_TYPES = [
    { value: 'cash_in', label: 'Cash in', direction: 'in' },
    { value: 'petty_cash_out', label: 'Petty cash out', direction: 'out' },
    { value: 'payout', label: 'Payout', direction: 'out' },
    { value: 'safe_drop', label: 'Safe drop', direction: 'out' },
    { value: 'refund', label: 'Refund', direction: 'out' },
];
