import { api } from '@/lib/http';

const unwrap = (r) => r.data.data;

/**
 * Roles & permissions, and the staff logins they are assigned to.
 *
 * `roles()` returns the whole screen in one call: the permission catalogue laid
 * out exactly as the sidebar is (groups → screens → abilities), plus every role
 * with what it currently holds.
 */
export const SettingsApi = {
    billing: () => api.get('/v1/billing').then(unwrap),
    // --- Roles -------------------------------------------------------------
    roles: (params) => api.get('/v1/settings/roles', { params }).then((r) => r.data),
    role: (id) => api.get(`/v1/settings/roles/${id}`).then(unwrap),
    // Full envelope: the show page needs `meta` for the totals it measures a
    // role against, which the edit form gets from the list call instead.
    roleDetail: (id) => api.get(`/v1/settings/roles/${id}`).then((r) => r.data),
    createRole: (p) => api.post('/v1/settings/roles', p).then(unwrap),
    updateRole: (id, p) => api.put(`/v1/settings/roles/${id}`, p).then(unwrap),
    deleteRole: (id) => api.delete(`/v1/settings/roles/${id}`),

    // --- Users -------------------------------------------------------------
    users: (params) => api.get('/v1/settings/users', { params }).then((r) => r.data),
    user: (id) => api.get(`/v1/settings/users/${id}`).then(unwrap),
    createUser: (p) => api.post('/v1/settings/users', p).then(unwrap),
    updateUser: (id, p) => api.put(`/v1/settings/users/${id}`, p).then(unwrap),
    disableUser: (id) => api.delete(`/v1/settings/users/${id}`),
    enableUser: (id) => api.post(`/v1/settings/users/${id}/restore`).then(unwrap),

    // --- Branches ----------------------------------------------------------
    // Full envelope: `meta.kpis` counts every outlet, not just the filtered ones.
    branches: (params) => api.get('/v1/settings/branches', { params }).then((r) => r.data),
    createBranch: (p) => api.post('/v1/settings/branches', p).then(unwrap),
    updateBranch: (id, p) => api.put(`/v1/settings/branches/${id}`, p).then(unwrap),
    // Closing keeps a branch that has traded; only an unused one is deleted, so
    // the reply carries the message explaining which happened.
    closeBranch: (id) => api.delete(`/v1/settings/branches/${id}`).then((r) => r.data),
    reopenBranch: (id) => api.post(`/v1/settings/branches/${id}/restore`).then(unwrap),

    // --- Appearance (logo, theme colours, receipt wording) ------------------
    // Your own password — not a settings.* permission, every signed-in user may.
    updateProfile: (p) => api.put('/v1/me/profile', p).then((r) => r.data),
    updatePassword: (p) => api.put('/v1/me/password', p).then(unwrap),

    appearance: () => api.get('/v1/settings/appearance').then(unwrap),
    receiptPreview: () => api.get('/v1/settings/appearance/receipt-preview').then(unwrap),
    updateBranding: (p) => api.put('/v1/settings/appearance/branding', p).then(unwrap),
    updateReceiptSettings: (p) => api.put('/v1/settings/appearance/receipt', p).then(unwrap),
    resetColours: () => api.post('/v1/settings/appearance/reset-colours').then(unwrap),

    // --- Point of sale (till defaults every order follows) ------------------
    // The till itself does NOT read these from here — a cashier holds no
    // settings permission — it takes them off the session payload.
    pos: () => api.get('/v1/settings/pos').then(unwrap),
    updatePos: (p) => api.put('/v1/settings/pos', p).then(unwrap),
};
