import { reactive, ref } from 'vue';
import { useRoute } from 'vue-router';
import { loadPageSize, savePageSize } from '@/lib/pageSizePref';

/**
 * A list the SERVER pages — the counterpart of usePaged for screens whose
 * data outgrows one response (sales, customers, the stock ledger…).
 *
 *   const list = useServerList((params) => Api.list({ ...filters, ...params }));
 *   <DataTable :rows="list.rows" :server="list.state" @change="list.change" />
 *
 * `fetcher` receives { page, per_page, sort?, dir? } and must resolve to the
 * raw response body: `{ data, meta: { pagination, … } }`. The whole body is
 * kept in `list.body`, so a screen still reads its KPIs and counts from meta.
 * A filter change calls `list.reload()` to start again at page 1.
 */
export function useServerList(fetcher, { perPage = 25, key = 'list' } = {}) {
    // The viewer's "N per page" survives a refresh (see pageSizePref).
    const route = useRoute();
    const sizeScope = route ? `${route.path}|server:${key}` : null;
    const defaultPerPage = perPage;
    perPage = loadPageSize(sizeScope, perPage);

    const rows = ref([]);
    const body = ref(null);
    const loading = ref(false);
    const state = reactive({ page: 1, perPage, total: 0, lastPage: 1, sort: null, dir: 'asc' });

    // Only the latest request may land: a slow page 1 must not overwrite a
    // quick page 2 that the viewer asked for after it.
    let ticket = 0;

    async function load() {
        const mine = ++ticket;
        loading.value = true;
        try {
            const params = { page: state.page, per_page: state.perPage };
            if (state.sort) Object.assign(params, { sort: state.sort, dir: state.dir });

            const result = await fetcher(params);
            if (mine !== ticket) return result;

            body.value = result;
            rows.value = result?.data ?? [];
            const p = result?.meta?.pagination;
            state.total = p?.total ?? rows.value.length;
            state.lastPage = p?.last_page ?? 1;
            state.page = p?.page ?? state.page;

            return result;
        } finally {
            if (mine === ticket) loading.value = false;
        }
    }

    /** DataTable's `change`: a new page, page size or sort. */
    function change(next) {
        Object.assign(state, {
            page: next.page ?? state.page,
            perPage: next.perPage ?? state.perPage,
            sort: 'sort' in next ? next.sort : state.sort,
            dir: next.dir ?? state.dir,
        });
        if (next.perPage) savePageSize(sizeScope, state.perPage, defaultPerPage);
        return load();
    }

    /** Filters changed: the old page number means nothing any more. */
    function reload() {
        state.page = 1;
        return load();
    }

    return reactive({ rows, body, loading, state, load, change, reload });
}
