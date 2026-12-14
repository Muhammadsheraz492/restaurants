import { ref, computed, watch, unref, reactive } from 'vue';

/**
 * Client-side paging over a list that is already loaded, for tables that
 * are hand-written rather than built on DataTable. Returns a reactive
 * object so the template reads `x.rows` and v-models `x.page` directly:
 * <Pagination v-model:page="x.page" v-model:per-page="x.perPage" …>.
 *
 * @param {import('vue').Ref<Array>|Array} source  the full list
 * @param {number} pageSize
 */
export function usePaged(source, pageSize = 10) {
    const page = ref(1);
    const perPage = ref(pageSize);

    const total = computed(() => (unref(source) || []).length);
    const lastPage = computed(() => Math.max(1, Math.ceil(total.value / perPage.value)));
    const rows = computed(() => {
        const start = (page.value - 1) * perPage.value;
        return (unref(source) || []).slice(start, start + perPage.value);
    });
    // Offset of the first row on this page, so callers can tell "row 0 of
    // the whole list" apart from "row 0 of this page".
    const offset = computed(() => (page.value - 1) * perPage.value);

    // A reload or page-size change can strand the viewer on a page that no
    // longer exists; pull them back to the last real one.
    watch([total, perPage], () => {
        if (page.value > lastPage.value) page.value = lastPage.value;
    });

    return reactive({ page, perPage, rows, total, lastPage, offset });
}
