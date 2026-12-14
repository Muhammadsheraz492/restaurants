<script setup>
import { ref, computed, onMounted, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { PricingApi } from '@/lib/pricing';
import { useMoney } from '@/composables/useMoney';
import DataTable from '@/components/DataTable.vue';
import NumberInput from '@/components/NumberInput.vue';
import FilterBar from '@/components/FilterBar.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import RowActions from '@/components/RowActions.vue';
import SearchableSelect from '@/components/SearchableSelect.vue';
import ImageUpload from '@/components/ImageUpload.vue';
import {
    Plus, Pencil, Trash2, X, Eye, Tags, ShoppingBag, Receipt, PiggyBank, Loader2,
} from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

/**
 * Combos — one fixed price; the guest picks the components at the till and each
 * still costs its own recipe, so food cost and stock stay exact.
 *
 * A combo is stored as one order line PER chosen component (joined by
 * combo_line_key), so a combo's usage below counts deals sold on the distinct
 * keys rather than on lines. The "given away" figure is what the deal saved
 * the guest — the gap between the components' menu prices and their shares of
 * the fixed price — the number a combo is judged by.
 */
const { format } = useMoney();
const route = useRoute();
const router = useRouter();

const rows = ref([]);
const kpis = ref(null);
const loading = ref(true);
const error = autoHideRef('');
const notice = autoHideRef('');

// Both come down with the combos payload. A slot option is a specific VARIANT
// ("Pizza (Large)"), not a menu item — that is what lets a sold combo resolve
// its own recipe and food cost.
//
// Each slot holds one fixed menu item (variant) and how many of it come in.
const categories = ref([]);
const variants = ref([]);

const rs = (paisa) => 'Rs ' + (Number(paisa) / 100).toFixed(2);

const filters = ref({ q: '', category_id: '', is_active: '' });

const fields = [
    { key: 'q', type: 'search', placeholder: 'Combo name, code or description…' },
    {
        key: 'category_id',
        type: 'select',
        label: 'Category',
        any: 'Any category',
        options: [],
    },
    {
        key: 'is_active',
        type: 'select',
        label: 'Status',
        any: 'Any status',
        options: [
            { value: '1', label: 'Live' },
            { value: '0', label: 'Off' },
        ],
    },
];

onMounted(async () => {
    // The category filter is a plain list too, so it fills from the same
    // payload the combo slugs travel with.
    const payload = await load();
    fields.find((f) => f.key === 'category_id').options = (payload?.meta?.categories || []).map((c) => ({
        value: c.id,
        label: c.name,
    }));
});

async function load() {
    loading.value = true;
    error.value = '';
    try {
        const payload = await PricingApi.combos({
            q: filters.value.q || undefined,
            category_id: filters.value.category_id || undefined,
            is_active: filters.value.is_active === '' ? undefined : filters.value.is_active,
        });
        rows.value = payload.data;
        kpis.value = payload.meta?.kpis ?? null;
        variants.value = payload.meta?.variants || [];
        categories.value = payload.meta?.categories || [];

        // The combo page's Edit button comes back here with ?edit=<id>.
        const wanted = route.query.edit;
        if (wanted) {
            const combo = rows.value.find((c) => String(c.id) === String(wanted));
            if (combo) openForm(combo);
            // Leave ?edit= in the URL while the dialog is open: the layout keys
            // the page by its full URL, so stripping it now would remount this
            // screen and throw the freshly opened dialog away. It is cleared
            // once the dialog closes (see the watcher below).
            else router.replace({ name: 'pricing.combos' });
        }

        return payload;
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load combos.';
    } finally {
        loading.value = false;
    }
}

const columns = [
    { key: 'name', label: 'Combo', sortable: true },
    { key: 'slots', label: 'Items' },
    { key: 'ala_carte', label: 'À la carte (cheapest)', align: 'right', numeric: true, value: (c) => alaCarte(c) },
    { key: 'price', label: 'Combo price', align: 'right', numeric: true, sortable: true },
    { key: 'sold', label: 'Sold', align: 'right', numeric: true, value: (c) => c.usage?.sold ?? 0, sortable: true },
    { key: 'revenue', label: 'Charged', align: 'right', numeric: true, value: (c) => c.usage?.revenue ?? 0, sortable: true },
    { key: 'is_active', label: 'Status' },
];

/**
 * What the components would cost bought separately, taking the CHEAPEST
 * option in every slot — the smallest saving a guest can get. The column
 * header says so, because a guest who picks dearer options saves more.
 */
function alaCarte(combo) {
    return (combo.slots || []).reduce((sum, s) => {
        const cheapest = (s.options || []).reduce(
            (min, o) => Math.min(min, o.price + o.price_delta),
            Infinity
        );
        return sum + (Number.isFinite(cheapest) ? cheapest * (s.min_choices || 1) : 0);
    }, 0);
}

function openShow(combo) {
    router.push({ name: 'pricing.combos.show', params: { id: combo.id } });
}

/* ---- Builder ------------------------------------------------------------ */
const blank = () => ({
    name: '',
    code: '',
    description: '',
    // Stored path of the deal photo, plus the URL an existing deal loaded with.
    image: null,
    image_url: null,
    price_rs: 0,
    category_id: '',
    is_active: true,
    sort_order: 0,
    // A combo is a fixed list of menu items, each with how many of it come in.
    items: [blankItem()],
    // Set when an older combo with pick-one choices is opened.
    flattened: false,
});

const blankItem = () => ({ menu_item_variant_id: '', quantity: 1 });

const form = ref({ open: false, id: null, data: blank() });
const busy = ref(false);
const formError = autoHideRef('');
const formNotice = autoHideRef('');

function openForm(combo = null) {
    formError.value = '';
    formNotice.value = '';
    if (!combo) {
        form.value = { open: true, id: null, data: blank() };
        return;
    }
    form.value = {
        open: true,
        id: combo.id,
        data: {
            ...blank(),
            ...combo,
            price_rs: combo.price / 100,
            category_id: combo.category_id ?? '',
            // Older combos let the guest pick between options. Choices no
            // longer exist, so every option becomes a fixed item.
            flattened: (combo.slots || []).some((s) => (s.options || []).length > 1),
            items: (combo.slots || []).flatMap((s) =>
                (s.options || []).map((o) => ({
                    menu_item_variant_id: o.menu_item_variant_id,
                    quantity: s.quantity ?? 1,
                }))
            ),
        },
    };
}

function addItem() {
    form.value.data.items.push(blankItem());
}
function removeItem(i) {
    form.value.data.items.splice(i, 1);
}

/** What the items in the form cost bought separately. */
const priceOfVariant = computed(() => Object.fromEntries(variants.value.map((v) => [String(v.id), Number(v.price) || 0])));
const formAlaCarte = computed(() =>
    form.value.data.items.reduce(
        (sum, it) => sum + (priceOfVariant.value[String(it.menu_item_variant_id)] ?? 0) * (Number(it.quantity) || 0),
        0
    )
);
const formPriceCents = computed(() => Math.round(Number(form.value.data.price_rs || 0) * 100));
const formDifference = computed(() => formAlaCarte.value - formPriceCents.value);
const unitPrice = (it) => priceOfVariant.value[String(it.menu_item_variant_id)] ?? 0;
const lineTotal = (it) => unitPrice(it) * (Number(it.quantity) || 0);
const formCostsMore = computed(() => formAlaCarte.value > 0 && Math.round(Number(form.value.data.price_rs || 0) * 100) > formAlaCarte.value);

const variantOptions = computed(() =>
    variants.value.map((v) => ({ value: v.id, label: v.label }))
);

const categoryOptions = computed(() =>
    categories.value.map((c) => ({ value: c.id, label: c.name }))
);

const duplicateItems = computed(() => {
    const ids = form.value.data.items.map((i) => i.menu_item_variant_id).filter(Boolean);

    return ids.length !== new Set(ids).size;
});

// At least one real item, each with a quantity, none listed twice.
const valid = computed(
    () =>
        form.value.data.name &&
        form.value.data.items.length > 0 &&
        !duplicateItems.value &&
        form.value.data.items.every((i) => i.menu_item_variant_id && Number(i.quantity) >= 1)
);

async function save() {
    busy.value = true;
    formError.value = '';
    const d = form.value.data;
    try {
        const payload = {
            name: d.name,
            code: d.code || null,
            description: d.description || null,
            image: d.image || null,
            price: Math.round(Number(d.price_rs) * 100),
            category_id: d.category_id ? Number(d.category_id) : null,
            is_active: !!d.is_active,
            sort_order: Number(d.sort_order) || 0,
            // Every item is its own fixed line; the server names it.
            slots: d.items.map((it) => ({
                name: '',
                min_choices: 1,
                max_choices: 1,
                quantity: Number(it.quantity) || 1,
                options: [{ menu_item_variant_id: Number(it.menu_item_variant_id), price_delta: 0 }],
            })),
        };

        if (form.value.id) await PricingApi.updateCombo(form.value.id, payload);
        else await PricingApi.createCombo(payload);

        form.value.open = false;
        notice.value = form.value.id ? 'Combo updated.' : 'Combo created.';
        await load();
    } catch (e) {
        formError.value =
            Object.values(e.response?.data?.errors || {})[0]?.[0] ||
            e.response?.data?.message ||
            'Could not save the combo.';
    } finally {
        busy.value = false;
    }
}

/* ---- Delete ------------------------------------------------------------- */

// A combo that has been sold is retired, not deleted: the sold lines point at
// it and the audit trail has to survive. The server decides which happens.
const deleting = ref(null);

async function confirmDelete() {
    busy.value = true;
    error.value = '';
    try {
        const res = await PricingApi.deleteCombo(deleting.value.id);
        notice.value = res?.data?.message || '';
        deleting.value = null;
        await load();
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not delete that combo.';
        deleting.value = null;
    } finally {
        busy.value = false;
    }
}
// Items inside a combo (shared DataTable).
const itemColumns = [
    { key: 'menu_item_variant_id', label: 'Menu item' },
    { key: 'price', label: 'Price', align: 'right', width: 'w-28' },
    { key: 'quantity', label: 'Qty', align: 'right', width: 'w-24' },
    { key: 'line_total', label: 'Total', align: 'right', width: 'w-32' },
];

// The detail page's Edit button arrives with ?edit=<id>; drop it once the
// dialog is closed so a refresh does not reopen it.
watch(() => form.value.open, (isOpen) => {
    if (!isOpen && route.query.edit) router.replace({ name: 'pricing.combos' });
});
</script>

<template>
    <div>
        <div class="mb-6 flex flex-wrap items-end justify-between gap-3">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight">Combos</h1>
                <p class="text-sm text-muted-foreground">
                    One fixed price; the guest picks the components at the till and each still costs its own recipe
                </p>
            </div>
            <button class="btn-primary" @click="openForm()"><Plus class="size-4" /> New combo</button>
        </div>

        <KpiGrid v-if="kpis" :cols="4">
            <KpiCard label="Combos" :value="kpis.total" tone="brand" :icon="Tags" :sub="`${kpis.live} live`" />
            <KpiCard label="Ever sold" :value="kpis.used" tone="info" :icon="ShoppingBag" sub="have priced a sale" />
            <KpiCard label="Deals sold" :value="kpis.sold" tone="success" :icon="Receipt" sub="times a guest picked one" />
            <KpiCard
                label="Given away"
                :value="kpis.giveaway"
                money
                tone="warning"
                emphasise
                :icon="PiggyBank"
                sub="menu price less what was charged"
            />
        </KpiGrid>

        <FilterBar v-model="filters" :fields="fields" @change="load" />

        <p v-if="error" class="mb-4 rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive">{{ error }}</p>
        <p v-if="notice" class="mb-4 rounded-lg border border-emerald-300/60 bg-emerald-50 px-4 py-2.5 text-sm text-emerald-800">{{ notice }}</p>

        <DataTable
            :columns="columns"
            :rows="rows"
            :loading="loading"
            actions
            item-label="combos"
            empty="No combos match these filters."
            :on-row-click="openShow"
        >
            <template #cell-name="{ row: c }">
                <div class="flex items-center gap-2">
                    <img
                        v-if="c.image_url"
                        :src="c.image_url"
                        alt=""
                        class="size-9 shrink-0 rounded-md object-cover" />
                    <div class="min-w-0">
                        <span class="font-medium text-foreground">{{ c.name }}</span>
                        <span v-if="c.category" class="ml-1 text-xs text-muted-foreground">{{ c.category }}</span>
                        <div v-if="c.description" class="truncate text-xs text-muted-foreground">{{ c.description }}</div>
                    </div>
                </div>
            </template>

            <template #cell-slots="{ row: c }">
                <span v-for="s in c.slots" :key="s.id" class="badge badge-outline mr-1">
                    {{ s.name }}{{ s.options.length === 1 && (s.quantity ?? 1) > 1 ? ` × ${s.quantity}` : '' }}
                </span>
            </template>

            <template #cell-ala_carte="{ row: c }">
                <span class="text-muted-foreground">{{ format(alaCarte(c)) }}</span>
                <span v-if="alaCarte(c) > 0 && c.price > alaCarte(c)" class="ml-1 badge badge-danger" title="The deal costs more than buying these items separately">costs more</span>
            </template>

            <template #cell-price="{ row: c }">
                <span class="font-medium tabular-nums">{{ format(c.price) }}</span>
            </template>

            <template #cell-sold="{ row: c }">
                <span v-if="c.usage.sold" class="tabular-nums">{{ c.usage.sold }}</span>
                <span v-else class="text-muted-foreground">—</span>
            </template>

            <template #cell-revenue="{ row: c }">
                <span v-if="c.usage.revenue" class="tabular-nums">{{ format(c.usage.revenue) }}</span>
                <span v-else class="text-muted-foreground">—</span>
            </template>

            <template #cell-is_active="{ row: c }">
                <span class="badge" :class="c.is_active ? 'badge-success' : 'badge-outline'">
                    {{ c.is_active ? 'Live' : 'Off' }}
                </span>
            </template>

            <template #actions="{ row: c }">
                <RowActions>
                    <template #default="{ close }">
                        <button class="menu-item" @click="close(); openShow(c)"><Eye class="size-4" /> View combo</button>
                        <button class="menu-item" @click="close(); openForm(c)"><Pencil class="size-4" /> Edit</button>
                        <div class="my-1 h-px bg-border"></div>
                        <button class="menu-item text-destructive hover:text-destructive" @click="close(); deleting = c">
                            <Trash2 class="size-4" /> {{ c.usage?.sold ? 'Retire' : 'Delete' }}
                        </button>
                    </template>
                </RowActions>
            </template>
        </DataTable>

        <!-- Combo builder -->
        <teleport to="body">
            <div v-if="form.open" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="form.open = false"></div>
                <div class="card relative z-10 flex max-h-[calc(100svh-2rem)] sm:max-h-[88vh] w-full max-w-3xl flex-col">
                    <div class="flex items-start justify-between border-b pb-4">
                        <div>
                            <h2 class="text-lg font-semibold text-foreground">{{ form.id ? 'Edit combo' : 'New combo' }}</h2>
                            <p class="mt-0.5 text-sm text-muted-foreground">
                                One fixed price. Every component still costs its own recipe.
                            </p>
                        </div>
                        <div class="flex shrink-0 items-center gap-2">
                            <button class="btn-ghost hidden !h-8 sm:inline-flex" @click="form.open = false">Cancel</button>
                            <button class="btn-primary hidden !h-8 sm:inline-flex" :disabled="busy || !valid" @click="save">
                                <Loader2 v-if="busy" class="size-4 animate-spin" /> {{ busy ? 'Saving…' : 'Save combo' }}
                            </button>
                            <button class="btn-ghost !h-8 !w-8 !px-0" @click="form.open = false"><X class="size-4" /></button>
                        </div>
                    </div>

                    <div class="mt-4 min-h-0 flex-1 space-y-4 overflow-y-auto pr-1">
                        <div class="grid gap-3 sm:grid-cols-2">
                            <div>
                                <label class="label">Name</label>
                                <input v-model="form.data.name" class="input" placeholder="Family Deal" />
                            </div>
                            <div>
                                <label class="label">Category</label>
                                <SearchableSelect
                                    v-model="form.data.category_id"
                                    :options="categoryOptions"
                                    placeholder="No category"
                                    any-label="No category"
                                />
                            </div>
                            <div class="sm:col-span-2">
                                <label class="label">Description</label>
                                <input v-model="form.data.description" class="input" />
                            </div>
                            <div class="sm:col-span-2">
                                <!-- Shown on the deal tile in the till's combo picker. -->
                                <ImageUpload v-model="form.data.image" :url="form.data.image_url" folder="combos" label="Deal photo" />
                            </div>
                            <label class="flex items-center gap-2 text-sm">
                                <input v-model="form.data.is_active" type="checkbox" class="size-4 rounded border-input" /> Live
                            </label>
                        </div>

                        <div class="rounded-lg border p-3">
                            <div class="mb-2 flex flex-wrap items-start justify-between gap-2">
                                <div class="min-w-0 flex-1 basis-64">
                                    <h3 class="font-medium text-foreground">Items in this combo</h3>
                                    <p class="text-xs text-muted-foreground">Pick each menu item and variant, and how many of it the combo includes.</p>
                                </div>
                                <button class="btn-outline !h-8" :disabled="!variants.length" @click="addItem"><Plus class="size-4" /> Add item</button>
                            </div>

                            <p v-if="form.data.flattened" class="mb-2 rounded-md bg-amber-500/10 px-2 py-1.5 text-xs text-amber-700">
                                This combo used to let guests pick between options. Every option is listed as a fixed item
                                now — remove the ones you do not want before saving.
                            </p>

                            <DataTable :columns="itemColumns" :rows="form.data.items" :page-size="0" max-height="" actions item-label="items" empty="No items yet.">
                                <template #cell-menu_item_variant_id="{ row: it }">
                                    <SearchableSelect
                                        v-model="it.menu_item_variant_id"
                                        :options="variantOptions"
                                        :disabled="!variants.length"
                                        placeholder="Select an item…"
                                    />
                                </template>
                                <template #cell-price="{ row: it }">
                                    <span class="tabular-nums text-muted-foreground">{{ it.menu_item_variant_id ? format(unitPrice(it)) : '—' }}</span>
                                </template>
                                <template #cell-line_total="{ row: it }">
                                    <span class="font-medium tabular-nums">{{ it.menu_item_variant_id ? format(lineTotal(it)) : '—' }}</span>
                                </template>
                                <template #cell-quantity="{ row: it }">
                                    <NumberInput v-model="it.quantity" min="1" max="50" step="1" class="!h-8 w-20" align="center" />
                                </template>
                                <template #actions="{ row: it }">
                                    <button class="btn-ghost !h-8 !w-8 !px-0 text-destructive" @click="removeItem(form.data.items.indexOf(it))"><Trash2 class="size-4" /></button>
                                </template>
                                <template #footer>
                                    <tr class="border-t bg-muted/40">
                                        <td colspan="3" class="px-3 py-2 text-right text-sm text-muted-foreground">All items bought separately</td>
                                        <td class="px-3 py-2 text-right tabular-nums">{{ format(formAlaCarte) }}</td>
                                        <td></td>
                                    </tr>
                                </template>
                            </DataTable>
                            <p v-if="duplicateItems" class="mt-2 rounded-md bg-destructive/10 px-2 py-1.5 text-xs text-destructive">
                                The same item is listed twice. Raise its Qty instead.
                            </p>
                            <p v-if="!variants.length" class="mt-2 text-xs text-muted-foreground">
                                There are no active menu items yet. Add them under Catalogue → Menu items first.
                            </p>
                        </div>

                        <!-- Pricing: the items add up, then the combo gets its own price. -->
                        <div class="rounded-lg border bg-muted/30 p-3">
                            <h3 class="mb-2 font-medium text-foreground">Combo price</h3>
                            <div class="grid items-end gap-3 sm:grid-cols-3">
                                <div>
                                    <p class="label">Items total</p>
                                    <p class="flex h-9 items-center text-lg font-semibold tabular-nums">{{ format(formAlaCarte) }}</p>
                                </div>
                                <div>
                                    <label class="label">Combo price (Rs)</label>
                                    <NumberInput v-model="form.data.price_rs" step="0.01" min="0" />
                                </div>
                                <div>
                                    <p class="label">{{ formCostsMore ? 'Costs more by' : 'Guest saves' }}</p>
                                    <p class="flex h-9 items-center text-lg font-semibold tabular-nums"
                                        :class="formCostsMore ? 'text-destructive' : 'text-emerald-600'">
                                        {{ formAlaCarte > 0 ? format(Math.abs(formDifference)) : '—' }}
                                    </p>
                                </div>
                            </div>
                        </div>
                    </div>

                    <p v-if="formError" class="mt-3 text-sm text-destructive">{{ formError }}</p>
                    <p v-if="formNotice" class="mt-3 text-sm text-emerald-600">{{ formNotice }}</p>

                    <!-- Phone footer: the actions the header carries on a desk. -->
                    <div class="mt-3 flex justify-end gap-2 border-t pt-3 sm:hidden">
                        <button class="btn-ghost" @click="form.open = false">Cancel</button>
                        <button class="btn-primary" :disabled="busy || !valid" @click="save">
                            <Loader2 v-if="busy" class="size-4 animate-spin" /> {{ busy ? 'Saving…' : 'Save combo' }}
                        </button>
                    </div>
                </div>
            </div>
        </teleport>

        <!-- Delete -->
        <teleport to="body">
            <div v-if="deleting" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="deleting = null"></div>
                <div class="card relative z-10 sm:max-h-[calc(100svh-2rem)] w-full max-w-sm sm:overflow-y-auto">
                    <h2 class="text-lg font-semibold text-foreground">{{ deleting.usage.sold ? 'Retire' : 'Delete' }} {{ deleting.name }}?</h2>
                    <p class="mt-1 text-sm text-muted-foreground">
                        <template v-if="deleting.usage.sold">
                            This combo has been sold {{ deleting.usage.sold }} time(s), so it will be
                            <strong>switched off</strong> rather than deleted — those bills point at it and the
                            audit trail has to survive.
                        </template>
                        <template v-else>
                            It has never been sold, so it goes for good along with its slots.
                        </template>
                    </p>
                    <div class="mt-6 flex flex-wrap justify-end gap-2">
                        <button class="btn-ghost" @click="deleting = null">Cancel</button>
                        <button class="btn-destructive" :disabled="busy" @click="confirmDelete">
                            <Loader2 v-if="busy" class="size-4 animate-spin" />
                            {{ deleting.usage.sold ? 'Retire' : 'Delete' }}
                        </button>
                    </div>
                </div>
            </div>
        </teleport>
    </div>
</template>
