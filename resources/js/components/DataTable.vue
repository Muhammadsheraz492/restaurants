<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { ArrowDown, ArrowUp, ChevronsUpDown } from 'lucide-vue-next';
import Pagination from '@/components/Pagination.vue';
import { registerExporter, unregisterExporter } from '@/lib/reportExport';
import { useRoute } from 'vue-router';
import { loadPageSize, savePageSize } from '@/lib/pageSizePref';

/**
 * The index table.
 *
 * Every list screen was hand-writing the same <thead>/<tbody>, which is why
 * alignment, empty states and "loading…" all drifted apart between pages. This
 * takes a column schema instead, so a table gets sorting, a sticky head and
 * foot, pagination, a real empty state and a loading skeleton for free.
 *
 *   <DataTable :columns="columns" :rows="rows" :loading="loading">
 *       <template #head-name="{ column }">…</template>   (optional header content)
 *       <template #cell-name="{ row }">…</template>
 *       <template #actions="{ row }">…</template>
 *   </DataTable>
 *
 * Column shape:
 *   key       required; also names the `#cell-<key>` slot
 *   label     header text
 *   align     'left' (default) | 'right' | 'center'
 *   sortable  allow sorting on this column
 *   numeric   render tabular figures (implies right alignment)
 *   value     (row) => the raw value, when it is not simply row[key]
 *   width     a Tailwind width class for the column
 *   headerClass / cellClass   extra classes on the column's <th> / <td>
 *   muted     render the default cell in muted text
 *   sortKey   in server mode, the key the server sorts this column by; a
 *             column without one is not sortable there
 *
 * Server mode (`server` set — see useServerList): `rows` is already one
 * page of the whole result, so the table neither slices nor sorts it. Page,
 * page size and sort changes are emitted as `change` for the caller to fetch.
 */
const props = defineProps({
    columns: { type: Array, required: true },
    rows: { type: Array, default: () => [] },
    loading: { type: Boolean, default: false },
    empty: { type: String, default: 'Nothing to show here yet.' },
    // Adds a trailing actions column bound to the `#actions` slot.
    actions: { type: Boolean, default: false },
    // Called with the row when a body row is clicked. Rows become focusable
    // and get a pointer cursor only when this is set.
    onRowClick: { type: Function, default: null },
    // Row key. A column key, or a function.
    rowKey: { type: [String, Function], default: 'id' },
    // Skeleton rows to draw while loading.
    skeletonRows: { type: Number, default: 5 },
    rowClass: { type: [String, Function], default: '' },
    tableClass: { type: String, default: '' },
    fullRow: { type: Function, default: null },
    rowType: { type: Function, default: null },

    /* ---- Sticky head/foot + pagination ---------------------------------- */

    // A Tailwind max-height class caps the body and gives the table its own
    // scrollbar, which the head and foot then stick to. The default is no
    // cap: the table runs to its natural height and the PAGE scrolls, because
    // a capped table inside a scrolling page put two scrollbars side by side.
    // Pass a cap only where a table must stay a fixed size (a dialog, a panel).
    maxHeight: { type: String, default: '' },
    // Rows per page. 0 shows everything and hides the bar.
    pageSize: { type: Number, default: 25 },
    pageSizes: { type: Array, default: () => [25, 50, 100] },
    // Plural noun for the pagination count.
    itemLabel: { type: String, default: 'rows' },

    // { page, perPage, total, lastPage, sort, dir } when the server pages.
    server: { type: Object, default: null },
});

const emit = defineEmits(['change']);

const sort = ref({ key: null, dir: 'asc' });
const page = ref(1);
// The page size a viewer picks is remembered per screen (and per table, by
// its item label), so a refresh keeps "50 per page". Server lists remember
// theirs in useServerList, which owns their state.
const route = useRoute();
const sizeScope = route ? `${route.path}|${props.itemLabel}` : null;
const perPage = ref(props.pageSize ? loadPageSize(sizeScope, props.pageSize, props.pageSizes) : props.pageSize);

const visible = computed(() => props.columns.filter((c) => !c.hidden));

const serverMode = computed(() => props.server !== null);
const canSort = (column) => (serverMode.value ? !!column.sortKey : !!column.sortable);
// What the header shows as sorted: the server's own state in server mode.
const activeSort = computed(() =>
    serverMode.value
        ? { key: props.columns.find((c) => c.sortKey && c.sortKey === props.server.sort)?.key ?? null, dir: props.server.dir || 'asc' }
        : sort.value,
);
const sticky = computed(() => props.maxHeight !== '');

function align(column) {
    if (column.align === 'right' || column.numeric) return 'text-right';
    if (column.align === 'center') return 'text-center';

    return 'text-left';
}

function raw(row, column) {
    return typeof column.value === 'function' ? column.value(row) : row[column.key];
}

function keyFor(row, index) {
    if (typeof props.rowKey === 'function') return props.rowKey(row);

    return row[props.rowKey] ?? index;
}

function toggleSort(column) {
    if (!canSort(column)) return;

    if (serverMode.value) {
        const current = props.server.sort === column.sortKey ? props.server.dir : null;
        // asc → desc → back to the server's own order, as below.
        const next = current === null ? 'asc' : current === 'asc' ? 'desc' : null;
        emit('change', { page: 1, perPage: props.server.perPage, sort: next ? column.sortKey : null, dir: next || 'asc' });
        return;
    }

    if (sort.value.key === column.key) {
        // Third click clears the sort and hands the order back to the server,
        // which is usually the meaningful one (newest first).
        if (sort.value.dir === 'desc') sort.value = { key: null, dir: 'asc' };
        else sort.value = { key: column.key, dir: 'desc' };
    } else {
        sort.value = { key: column.key, dir: 'asc' };
    }

    page.value = 1;
}

const sorted = computed(() => {
    if (serverMode.value || !sort.value.key) return props.rows;

    const column = props.columns.find((c) => c.key === sort.value.key);
    if (!column) return props.rows;

    const factor = sort.value.dir === 'asc' ? 1 : -1;

    // Copy first: sorting props.rows in place would mutate the caller's array.
    return [...props.rows].sort((a, b) => {
        const x = raw(a, column);
        const y = raw(b, column);

        if (x === y) return 0;
        if (x === null || x === undefined) return 1;
        if (y === null || y === undefined) return -1;

        if (typeof x === 'number' && typeof y === 'number') return (x - y) * factor;

        return String(x).localeCompare(String(y), undefined, { numeric: true }) * factor;
    });
});

const total = computed(() => (serverMode.value ? props.server.total : sorted.value.length));
const lastPage = computed(() => {
    if (serverMode.value) return Math.max(1, props.server.lastPage || 1);

    return perPage.value ? Math.max(1, Math.ceil(total.value / perPage.value)) : 1;
});

const paged = computed(() => {
    if (serverMode.value || !perPage.value) return sorted.value;

    const start = (page.value - 1) * perPage.value;

    return sorted.value.slice(start, start + perPage.value);
});

// A filter that shrinks the list can strand the viewer on a page that no
// longer exists, which reads as "my data vanished".
watch([total, perPage], () => {
    if (!serverMode.value && page.value > lastPage.value) page.value = lastPage.value;
});

// A fresh result set always starts at the top.
watch(() => props.rows, () => {
    if (!serverMode.value) page.value = 1;
});

// The bar drives the server's page in server mode, its own slice otherwise.
const barPage = computed({
    get: () => (serverMode.value ? props.server.page : page.value),
    set: (value) => {
        if (serverMode.value) emit('change', { ...props.server, page: value });
        else page.value = value;
    },
});
const barPerPage = computed({
    get: () => (serverMode.value ? props.server.perPage : perPage.value),
    set: (value) => {
        if (serverMode.value) emit('change', { ...props.server, page: 1, perPage: value });
        else {
            perPage.value = value;
            savePageSize(sizeScope, value, props.pageSize);
        }
    },
});

const colspan = computed(() => visible.value.length + (props.actions ? 1 : 0));

const root = ref(null);
const scroller = ref(null);
const moreToRight = ref(false);
function measure() {
    const el = scroller.value;
    moreToRight.value = !!el && el.scrollLeft + el.clientWidth < el.scrollWidth - 4;
}
let resizeWatch = null;
onMounted(() => {
    measure();
    resizeWatch = new ResizeObserver(measure);
    if (scroller.value) resizeWatch.observe(scroller.value);
});
onMounted(() => registerExporter(root.value, {
    async expand() {
        if (serverMode.value || !perPage.value) return null;

        const previous = { perPage: perPage.value, page: page.value };
        perPage.value = 0;
        await nextTick();

        return () => {
            perPage.value = previous.perPage;
            page.value = previous.page;
        };
    },
}));
onBeforeUnmount(() => {
    resizeWatch?.disconnect();
    unregisterExporter(root.value);
});
watch(() => props.rows, () => nextTick(measure));
</script>

<template>
    <div ref="root" class="table-card table-card-modern" data-export-table>
        <!-- The scroll container. Sticky head/foot stick against THIS, which
             is why it needs the height cap. -->
        <div ref="scroller" class="table-scroll" :class="[maxHeight, sticky ? 'table-scroll-capped' : '']" @scroll.passive="measure">
            <table class="tbl tbl-modern" :class="[sticky ? 'tbl-sticky' : '', tableClass]">
                <thead>
                    <tr>
                        <th
                            v-for="column in visible"
                            :key="column.key"
                            :class="[align(column), column.width || '', column.headerClass || '']"
                        >
                            <slot :name="`head-${column.key}`" :column="column">
                            <button
                                v-if="canSort(column)"
                                type="button"
                                class="inline-flex items-center gap-1 transition-colors hover:text-foreground"
                                :class="activeSort.key === column.key ? 'text-foreground' : ''"
                                @click="toggleSort(column)"
                            >
                                {{ column.label }}
                                <ArrowUp v-if="activeSort.key === column.key && activeSort.dir === 'asc'" class="size-3.5" />
                                <ArrowDown v-else-if="activeSort.key === column.key" class="size-3.5" />
                                <ChevronsUpDown v-else class="size-3.5 opacity-40" />
                            </button>
                            <template v-else>{{ column.label }}</template>
                            </slot>
                        </th>
                        <th v-if="actions" class="col-actions text-right"><span class="sr-only">Actions</span></th>
                    </tr>
                </thead>

                <tbody>
                    <!-- Skeleton rows keep the table at its real height while it
                         loads, so the page does not jump when the data lands.
                         The v-if lives on a <template> rather than on the <tr>
                         itself: Vue resolves v-if before v-for, so the two on
                         one element is an anti-pattern even where it happens to
                         work. -->
                    <template v-if="loading">
                        <tr v-for="n in skeletonRows" :key="`skeleton-${n}`">
                            <td v-for="column in visible" :key="column.key">
                                <div class="h-4 w-full max-w-40 animate-pulse rounded bg-muted"></div>
                            </td>
                            <td v-if="actions"></td>
                        </tr>
                    </template>

                    <tr v-else-if="!paged.length">
                        <td :colspan="colspan" class="h-24 text-center text-muted-foreground">
                            <slot name="empty">{{ empty }}</slot>
                        </td>
                    </tr>

                    <template v-else>
                        <tr
                            v-for="(row, index) in paged"
                            :key="keyFor(row, index)"
                            :class="[onRowClick ? 'cursor-pointer' : '', typeof rowClass === 'function' ? rowClass(row) : rowClass]"
                            :data-export-row="rowType ? rowType(row) || undefined : undefined"
                            @click="onRowClick && onRowClick(row)"
                        >
                            <td v-if="fullRow && fullRow(row)" :colspan="colspan" class="tbl-full-row">
                                <slot name="full-row" :row="row" />
                            </td>
                            <template v-else>
                            <td
                                v-for="column in visible"
                                :key="column.key"
                                :class="[align(column), column.numeric ? 'tabular-nums' : '', column.cellClass || '']"
                            >
                                <slot :name="`cell-${column.key}`" :row="row" :value="raw(row, column)">
                                    <span :class="column.muted ? 'text-muted-foreground' : ''">
                                        {{ raw(row, column) ?? '—' }}
                                    </span>
                                </slot>
                            </td>

                            <!-- Actions must not inherit the row click, or
                                 opening the menu would also navigate. -->
                            <td v-if="actions" class="col-actions text-right" @click.stop>
                                <slot name="actions" :row="row" />
                            </td>
                            </template>
                        </tr>
                    </template>
                </tbody>

                <!-- Totals stay in view while the body scrolls under them. -->
                <tfoot v-if="$slots.footer && paged.length" class="font-medium">
                    <slot name="footer" :rows="sorted" :page-rows="paged" />
                </tfoot>
            </table>
        </div>

        <Pagination
            v-if="(pageSize || serverMode) && !loading && total"
            class="table-pagination"
            v-model:page="barPage"
            v-model:per-page="barPerPage"
            :last-page="lastPage"
            :total="total"
            :page-sizes="pageSizes"
            :item-label="itemLabel"
        />
        <div
            v-if="moreToRight"
            aria-hidden="true"
            class="pointer-events-none absolute inset-y-0 w-8 bg-gradient-to-l from-card to-transparent"
            :class="actions ? 'right-12 sm:right-0' : 'right-0'"
        ></div>
    </div>
</template>
