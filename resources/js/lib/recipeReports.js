import { api } from '@/lib/http';

/** Recipe cost, ingredient usage and profitability reports. */
export const RecipeReportsApi = {
    index: (params) => api.get('/v1/reports/recipe-reports', { params }).then((response) => response.data),
};
