import { api } from '@/lib/http';

const base = '/v1/catalogue';
const unwrap = (r) => r.data.data;

/** Client for the tenant catalogue API (/api/v1/catalogue/*). */
export const CatalogueApi = {
    // Units of measure. A unit is a BASE or is built from one, and carries its
    // own conversion factor — { data, meta: { dimensions, base_units, kpis } }.
    units: (params) => api.get(`${base}/units`, { params }).then((r) => r.data),
    createUnit: (p) => api.post(`${base}/units`, p).then(unwrap),
    updateUnit: (id, p) => api.put(`${base}/units/${id}`, p).then(unwrap),
    deleteUnit: (id) => api.delete(`${base}/units/${id}`),

    // Categories
    // Just the list, for the pickers that only need names.
    categories: () => api.get(`${base}/categories`).then(unwrap),
    // The management screen also wants the filters' meta and the KPI counts:
    // { data, meta: { parents, kpis } }.
    categoryIndex: (params) => api.get(`${base}/categories`, { params }).then((r) => r.data),
    createCategory: (p) => api.post(`${base}/categories`, p).then(unwrap),
    updateCategory: (id, p) => api.put(`${base}/categories/${id}`, p).then(unwrap),
    deleteCategory: (id) => api.delete(`${base}/categories/${id}`),

    // Taxes
    taxes: () => api.get(`${base}/taxes`).then(unwrap),
    // The management screen also wants the filters' results and the KPI counts.
    taxIndex: (params) => api.get(`${base}/taxes`, { params }).then((r) => r.data),
    createTax: (p) => api.post(`${base}/taxes`, p).then(unwrap),
    updateTax: (id, p) => api.put(`${base}/taxes/${id}`, p).then(unwrap),
    deleteTax: (id) => api.delete(`${base}/taxes/${id}`),

    // Inventory items
    inventoryItems: () => api.get(`${base}/inventory-items`).then(unwrap),
    // The management screen also wants the filters' results and the KPI counts.
    inventoryItemIndex: (params) => api.get(`${base}/inventory-items`, { params }).then((r) => r.data),
    // One item in full: details, the batches on the shelf, and its ledger.
    inventoryItem: (id) => api.get(`${base}/inventory-items/${id}`).then(unwrap),
    createInventoryItem: (p) => api.post(`${base}/inventory-items`, p).then(unwrap),
    updateInventoryItem: (id, p) => api.put(`${base}/inventory-items/${id}`, p).then(unwrap),
    deleteInventoryItem: (id) => api.delete(`${base}/inventory-items/${id}`),

    // Modifier groups
    modifierGroups: () => api.get(`${base}/modifier-groups`).then(unwrap),
    modifierGroupIndex: (params) => api.get(`${base}/modifier-groups`, { params }).then((r) => r.data),
    modifierGroup: (id) => api.get(`${base}/modifier-groups/${id}`).then(unwrap),
    createModifierGroup: (p) => api.post(`${base}/modifier-groups`, p).then(unwrap),
    updateModifierGroup: (id, p) => api.put(`${base}/modifier-groups/${id}`, p).then(unwrap),
    deleteModifierGroup: (id) => api.delete(`${base}/modifier-groups/${id}`),

    // Menu items
    menuItems: (params = {}) => api.get(`${base}/menu-items`, { params }).then(unwrap),
    menuItemIndex: (params) => api.get(`${base}/menu-items`, { params }).then((r) => r.data),
    menuItem: (id) => api.get(`${base}/menu-items/${id}`).then(unwrap),
    createMenuItem: (p) => api.post(`${base}/menu-items`, p).then(unwrap),
    updateMenuItem: (id, p) => api.put(`${base}/menu-items/${id}`, p).then(unwrap),
    deleteMenuItem: (id) => api.delete(`${base}/menu-items/${id}`),
    // Copies variants, their recipes and the modifier groups; arrives inactive.
    duplicateMenuItem: (id) => api.post(`${base}/menu-items/${id}/duplicate`).then(unwrap),

    // Recipes
    // Every variant that could carry a recipe, and whether it does.
    recipes: (params) => api.get(`${base}/recipes`, { params }).then((r) => r.data),
    variantRecipe: (variantId) => api.get(`${base}/variants/${variantId}/recipe`).then(unwrap),
    saveVariantRecipe: (variantId, p) => api.put(`${base}/variants/${variantId}/recipe`, p).then(unwrap),
    modifierRecipe: (modifierId) => api.get(`${base}/modifiers/${modifierId}/recipe`).then(unwrap),
    saveModifierRecipe: (modifierId, p) => api.put(`${base}/modifiers/${modifierId}/recipe`, p).then(unwrap),
};
