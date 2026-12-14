<script setup>
import { localToday } from '@/lib/dates';
import { ref, computed, onMounted, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import {
    PricingApi,
    DISCOUNT_TYPES,
    RULE_SCOPES,
    CONDITION_TYPES,
    WEEKDAYS,
    ORDER_TYPES,
    describeCondition,
} from '@/lib/pricing';
import { CatalogueApi } from '@/lib/catalogue';
import { useMoney } from '@/composables/useMoney';
import DataTable from '@/components/DataTable.vue';
import NumberInput from '@/components/NumberInput.vue';
import FilterBar from '@/components/FilterBar.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import RowActions from '@/components/RowActions.vue';
import SearchableSelect from '@/components/SearchableSelect.vue';
import DatePicker from '@/components/DatePicker.vue';
import TimePicker from '@/components/TimePicker.vue';
import {
    Plus, Pencil, Trash2, X, Zap, Eye, Tags, Percent, Loader2, PiggyBank, Check,
} from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

/**
 * Price rules — happy hours and deals.
 *
 * A rule does not write a discount onto the line: it lowers the price and
 * records itself, so what it has GIVEN AWAY is the gap from the menu price
 * snapshotted at the sale. That number, and whether the rule is firing right
 * now, are the two things this screen exists to answer.
 */
const { format } = useMoney();
const route = useRoute();
const router = useRouter();

const rows = ref([]);
const kpis = ref(null);
const loading = ref(true);
const error = autoHideRef('');
// The preview dialog reports its own failures in place, not on the page behind it.
const previewError = autoHideRef('');
const categories = ref([]);
const menuItems = ref([]);

const filters = ref({ q: '', scope: '', is_active: '' });

const fields = [
    { key: 'q', type: 'search', placeholder: 'Rule name, code or description…' },
    {
        key: 'scope',
        type: 'select',
        label: 'Applies to',
        any: 'Any scope',
        options: Object.entries(RULE_SCOPES).map(([value, label]) => ({ value, label })),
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
    [categories.value, menuItems.value] = await Promise.all([
        CatalogueApi.categories(),
        CatalogueApi.menuItems(),
    ]);
    await load();
});

async function load() {
    loading.value = true;
    try {
        const res = await PricingApi.rules({
            q: filters.value.q || undefined,
            scope: filters.value.scope || undefined,
            is_active: filters.value.is_active === '' ? undefined : filters.value.is_active,
        });
        rows.value = res.data;
        kpis.value = res.meta?.kpis ?? null;

        // The rule page's Edit button comes back here with ?edit=<id>.
        const wanted = route.query.edit;
        if (wanted) {
            const rule = rows.value.find((r) => String(r.id) === String(wanted));
            if (rule) openForm(rule);
            // Leave ?edit= in the URL while the dialog is open: the layout keys
            // the page by its full URL, so stripping it now would remount this
            // screen and throw the freshly opened dialog away. It is cleared
            // once the dialog closes (see the watcher below).
            else router.replace({ name: 'pricing.rules' });
        }
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load price rules.';
    } finally {
        loading.value = false;
    }
}

const columns = [
    { key: 'name', label: 'Rule', sortable: true },
    { key: 'scope', label: 'Applies to', muted: true, sortable: true },
    { key: 'discount_value', label: 'Discount', align: 'right', numeric: true, sortable: true },
    { key: 'conditions', label: 'When' },
    { key: 'usage', label: 'Orders', align: 'right', numeric: true, value: (r) => r.usage?.orders ?? 0, sortable: true },
    { key: 'giveaway', label: 'Given away', align: 'right', numeric: true, value: (r) => r.usage?.giveaway ?? 0, sortable: true },
    { key: 'priority', label: 'Priority', align: 'right', numeric: true, sortable: true },
    { key: 'is_active', label: 'Status' },
];

/** Percent rules carry a plain number; money rules are stored in paisa. */
const valueLabel = (r) =>
    r.discount_type === 'percent' ? `${r.discount_value}%` : format(r.discount_value);

function targetLabel(r) {
    if (!r.target_type) return null;
    const list = r.target_type === 'category' ? categories.value : menuItems.value;

    return list.find((o) => o.id === r.target_id)?.name ?? (r.target_type === 'category' ? 'a category' : 'an item');
}

function openShow(rule) {
    router.push({ name: 'pricing.rules.show', params: { id: rule.id } });
}

/* ---- Create / edit ------------------------------------------------------ */

const blank = () => ({
    name: '',
    code: '',
    description: '',
    scope: 'item',
    target_type: '',
    target_id: '',
    discount_type: 'percent',
    discount_value: 10,
    priority: 100,
    stackable: false,
    is_active: true,
    conditions: [],
});

const form = ref({ open: false, id: null, data: blank() });
const busy = ref(false);
const formError = autoHideRef('');

function openForm(rule = null) {
    formError.value = '';
    if (!rule) {
        form.value = { open: true, id: null, data: blank() };

        return;
    }
    form.value = {
        open: true,
        id: rule.id,
        data: {
            ...blank(),
            ...rule,
            target_type: rule.target_type ?? '',
            target_id: rule.target_id ?? '',
            // Money values are stored as paisa; edit them in rupees.
            discount_value: rule.discount_type === 'percent' ? rule.discount_value : rule.discount_value / 100,
            conditions: JSON.parse(JSON.stringify(rule.conditions || [])),
        },
    };
}

const scopeOptions = Object.entries(RULE_SCOPES).map(([value, label]) => ({ value, label }));

const discountOptions = Object.entries(DISCOUNT_TYPES).map(([value, label]) => ({ value, label }));

const targetTypeOptions = [
    { value: '', label: 'Everything' },
    { value: 'category', label: 'A category' },
    { value: 'menu_item', label: 'One menu item' },
];

const conditionOptions = Object.entries(CONDITION_TYPES).map(([value, label]) => ({ value, label }));

const orderTypeOptions = Object.entries(ORDER_TYPES).map(([value, label]) => ({ value, label }));

const targetOptions = computed(() => {
    const list = form.value.data.target_type === 'category' ? categories.value : menuItems.value;

    return list.map((o) => ({ value: o.id, label: o.name, hint: o.category || '' }));
});

const conditionToAdd = ref('');

function addCondition(type) {
    if (!type) return;
    const defaults = {
        day_of_week: { days: [] },
        time_window: { from: '15:00', to: '18:00' },
        date_range: { from: '', to: '' },
        order_type: { types: [] },
        min_spend: { amount_rs: 0 },
    };
    form.value.data.conditions.push({ type, payload: { ...defaults[type] } });
    conditionToAdd.value = '';
}

function removeCondition(i) {
    form.value.data.conditions.splice(i, 1);
}

function toggleIn(list, value) {
    const i = list.indexOf(value);
    if (i === -1) list.push(value);
    else list.splice(i, 1);
}

async function save() {
    busy.value = true;
    formError.value = '';
    const d = form.value.data;
    try {
        const payload = {
            name: d.name,
            code: d.code || null,
            description: d.description || null,
            scope: d.scope,
            target_type: d.scope === 'item' && d.target_type ? d.target_type : null,
            target_id: d.scope === 'item' && d.target_type ? Number(d.target_id) || null : null,
            discount_type: d.discount_type,
            // Percent goes as-is; money converts back to paisa.
            discount_value:
                d.discount_type === 'percent'
                    ? Number(d.discount_value)
                    : Math.round(Number(d.discount_value) * 100),
            priority: Number(d.priority) || 100,
            stackable: !!d.stackable,
            is_active: !!d.is_active,
            conditions: d.conditions.map((c) => ({
                type: c.type,
                payload:
                    c.type === 'min_spend'
                        ? { amount: Math.round(Number(c.payload.amount_rs ?? c.payload.amount / 100 ?? 0) * 100) }
                        : c.payload,
            })),
        };

        if (form.value.id) await PricingApi.updateRule(form.value.id, payload);
        else await PricingApi.createRule(payload);

        form.value.open = false;
        await load();
    } catch (e) {
        formError.value =
            Object.values(e.response?.data?.errors || {})[0]?.[0] ||
            e.response?.data?.message ||
            'Could not save the rule.';
    } finally {
        busy.value = false;
    }
}

/* ---- Delete ------------------------------------------------------------- */

// A rule that has priced a sale is retired, not deleted: the sold lines point
// at it and the audit trail has to survive. The server decides which happens.
const deleting = ref(null);
const notice = autoHideRef('');

async function confirmDelete() {
    busy.value = true;
    error.value = '';
    try {
        const res = await PricingApi.deleteRule(deleting.value.id);
        notice.value = res?.data?.message || '';
        deleting.value = null;
        await load();
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not delete that rule.';
        deleting.value = null;
    } finally {
        busy.value = false;
    }
}

/* ---- What's live now ---------------------------------------------------- */

const preview = ref({ open: false, loading: false, item: [], order: [], meta: {} });

const nowTime = () => new Date().toTimeString().slice(0, 5);
const todayIso = () => {
    const d = new Date();

    return localToday();
};

const previewForm = ref({ date: todayIso(), time: nowTime(), order_type: 'dine_in', subtotal_rs: 0 });

async function runPreview() {
    preview.value.open = true;
    preview.value.loading = true;
    previewError.value = '';
    try {
        const res = await PricingApi.preview({
            at: `${previewForm.value.date} ${previewForm.value.time}:00`,
            business_date: previewForm.value.date,
            order_type: previewForm.value.order_type,
            subtotal: Math.round(Number(previewForm.value.subtotal_rs) * 100),
        });
        preview.value.item = res.data.item;
        preview.value.order = res.data.order;
        preview.value.meta = res.meta;
    } catch (e) {
        previewError.value = e.response?.data?.message || 'Could not run that preview.';
    } finally {
        preview.value.loading = false;
    }
}

function resetPreviewToNow() {
    previewForm.value.date = todayIso();
    previewForm.value.time = nowTime();
    runPreview();
}

const previewRules = computed(() => [
    { scope: 'Item rules', rules: preview.value.item },
    { scope: 'Order rules', rules: preview.value.order },
]);

// The detail page's Edit button arrives with ?edit=<id>; drop it once the
// dialog is closed so a refresh does not reopen it.
watch(() => form.value.open, (isOpen) => {
    if (!isOpen && route.query.edit) router.replace({ name: 'pricing.rules' });
});
</script>

<template>
    <div>
        <div class="mb-6 flex flex-wrap items-end justify-between gap-3">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight">Price rules</h1>
                <p class="text-sm text-muted-foreground">
                    Happy hours and deals. The price is locked onto the line when it is added.
                </p>
            </div>
            <div class="flex gap-2">
                <button class="btn-outline" @click="resetPreviewToNow"><Zap class="size-4" /> What's live now</button>
                <button class="btn-primary" @click="openForm()"><Plus class="size-4" /> New rule</button>
            </div>
        </div>

        <KpiGrid v-if="kpis" :cols="4">
            <KpiCard label="Rules" :value="kpis.total" tone="brand" :icon="Tags" :sub="`${kpis.live} live`" />
            <KpiCard
                label="Firing now"
                :value="kpis.firing_now"
                :tone="kpis.firing_now ? 'success' : 'muted'"
                :icon="Zap"
                sub="for a dine-in order this moment"
            />
            <KpiCard label="Ever used" :value="kpis.used" tone="info" :icon="Percent" sub="have priced a sale" />
            <KpiCard
                label="Given away"
                :value="kpis.given_away"
                money
                tone="warning"
                emphasise
                :icon="PiggyBank"
                sub="menu price less what was charged"
            />
        </KpiGrid>

        <FilterBar v-model="filters" :fields="fields" @change="load" />

        <p v-if="error" class="mb-4 rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive">{{ error }}</p>
        <p v-if="notice" class="mb-4 rounded-lg border border-amber-300/60 bg-amber-50 px-4 py-2.5 text-sm text-amber-800">{{ notice }}</p>

        <DataTable
            :columns="columns"
            :rows="rows"
            :loading="loading"
            actions
            item-label="rules"
            empty="No price rules match these filters."
            :on-row-click="openShow"
        >
            <template #cell-name="{ row: r }">
                <div class="flex items-center gap-2">
                    <span class="font-medium text-foreground">{{ r.name }}</span>
                    <span v-if="r.firing_now" class="badge badge-success">Firing now</span>
                </div>
                <div v-if="r.description" class="text-xs text-muted-foreground">{{ r.description }}</div>
            </template>

            <template #cell-scope="{ row: r }">
                {{ RULE_SCOPES[r.scope] }}
                <span v-if="targetLabel(r)" class="block text-xs">{{ targetLabel(r) }}</span>
            </template>

            <template #cell-discount_value="{ row: r }">
                <span class="font-medium">{{ valueLabel(r) }}</span>
                <span class="block text-xs text-muted-foreground">{{ DISCOUNT_TYPES[r.discount_type] }}</span>
            </template>

            <template #cell-conditions="{ row: r }">
                <span v-if="!r.conditions.length" class="text-muted-foreground">Always on</span>
                <span v-for="c in r.conditions" :key="c.id" class="badge badge-outline mr-1">
                    {{ describeCondition(c) }}
                </span>
            </template>

            <template #cell-usage="{ row: r }">
                <span v-if="r.usage.orders" class="tabular-nums">{{ r.usage.orders }}</span>
                <span v-else class="text-muted-foreground">—</span>
            </template>

            <template #cell-giveaway="{ row: r }">
                <span v-if="r.usage.giveaway" class="tabular-nums">{{ format(r.usage.giveaway) }}</span>
                <span v-else class="text-muted-foreground">—</span>
            </template>

            <template #cell-priority="{ row: r }">
                {{ r.priority }}
                <span v-if="r.stackable" class="block text-xs text-muted-foreground">stacks</span>
            </template>

            <template #cell-is_active="{ row: r }">
                <span class="badge" :class="r.is_active ? 'badge-success' : 'badge-outline'">
                    {{ r.is_active ? 'Live' : 'Off' }}
                </span>
            </template>

            <template #actions="{ row: r }">
                <RowActions>
                    <template #default="{ close }">
                        <button class="menu-item" @click="close(); openShow(r)"><Eye class="size-4" /> View rule</button>
                        <button class="menu-item" @click="close(); openForm(r)"><Pencil class="size-4" /> Edit</button>
                        <div class="my-1 h-px bg-border"></div>
                        <button class="menu-item text-destructive hover:text-destructive" @click="close(); deleting = r">
                            <Trash2 class="size-4" /> {{ r.usage?.orders ? 'Retire' : 'Delete' }}
                        </button>
                    </template>
                </RowActions>
            </template>
        </DataTable>

        <!-- Rule form -->
        <teleport to="body">
            <div v-if="form.open" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="form.open = false"></div>
                <div class="card relative z-10 flex max-h-[calc(100svh-2rem)] sm:max-h-[88vh] w-full max-w-2xl flex-col">
                    <div class="flex items-start justify-between border-b pb-4">
                        <div>
                            <h2 class="text-lg font-semibold text-foreground">{{ form.id ? 'Edit rule' : 'New price rule' }}</h2>
                            <p class="mt-0.5 text-sm text-muted-foreground">
                                A rule only ever lowers a price — one that would raise it is ignored.
                            </p>
                        </div>
                        <div class="flex shrink-0 items-center gap-2">
                            <button class="btn-ghost hidden !h-8 sm:inline-flex" @click="form.open = false">Cancel</button>
                            <button class="btn-primary hidden !h-8 sm:inline-flex" :disabled="busy || !form.data.name" @click="save">
                                <Loader2 v-if="busy" class="size-4 animate-spin" /> {{ busy ? 'Saving…' : 'Save rule' }}
                            </button>
                            <button class="btn-ghost !h-8 !w-8 !px-0" @click="form.open = false"><X class="size-4" /></button>
                        </div>
                    </div>

                    <div class="mt-4 min-h-0 flex-1 space-y-4 overflow-y-auto pr-1">
                        <div class="grid gap-3 sm:grid-cols-2">
                            <div class="sm:col-span-2">
                                <label class="label">Name</label>
                                <input v-model="form.data.name" class="input" placeholder="Happy hour — 20% off drinks" />
                            </div>
                            <div class="sm:col-span-2">
                                <label class="label">Description</label>
                                <input v-model="form.data.description" class="input" placeholder="Optional — what this deal is for" />
                            </div>
                            <div>
                                <label class="label">Applies to</label>
                                <SearchableSelect v-model="form.data.scope" :options="scopeOptions" :clearable="false" />
                            </div>
                            <div>
                                <label class="label">Priority (lower wins first)</label>
                                <NumberInput v-model="form.data.priority" min="0" step="1" />
                            </div>

                            <template v-if="form.data.scope === 'item'">
                                <div>
                                    <label class="label">Limit to</label>
                                    <SearchableSelect
                                        v-model="form.data.target_type"
                                        :options="targetTypeOptions"
                                        :clearable="false"
                                        @change="form.data.target_id = ''"
                                    />
                                </div>
                                <div v-if="form.data.target_type">
                                    <label class="label">{{ form.data.target_type === 'category' ? 'Category' : 'Menu item' }}</label>
                                    <SearchableSelect
                                        v-model="form.data.target_id"
                                        :options="targetOptions"
                                        :clearable="false"
                                        placeholder="Search…"
                                    />
                                </div>
                            </template>

                            <div>
                                <label class="label">Discount type</label>
                                <SearchableSelect v-model="form.data.discount_type" :options="discountOptions" :clearable="false" />
                            </div>
                            <div>
                                <label class="label">
                                    {{ form.data.discount_type === 'percent' ? 'Percent off (%)' : 'Amount (Rs)' }}
                                </label>
                                <NumberInput v-model="form.data.discount_value" step="0.01" min="0" :max="form.data.discount_type === 'percent' ? 100 : undefined" />
                            </div>

                            <label class="flex items-center gap-2 text-sm">
                                <input v-model="form.data.stackable" type="checkbox" class="size-4 rounded border-input" />
                                Can stack with other rules
                            </label>
                            <label class="flex items-center gap-2 text-sm">
                                <input v-model="form.data.is_active" type="checkbox" class="size-4 rounded border-input" />
                                Live
                            </label>
                        </div>

                        <!-- Conditions -->
                        <div class="rounded-lg border p-3">
                            <div class="mb-2 flex flex-wrap items-end justify-between gap-2">
                                <div>
                                    <h3 class="font-medium text-foreground">When it applies</h3>
                                    <p class="text-xs text-muted-foreground">All conditions must hold. No conditions = always on.</p>
                                </div>
                                <div class="w-full sm:w-48">
                                    <SearchableSelect
                                        v-model="conditionToAdd"
                                        :options="conditionOptions"
                                        :clearable="false"
                                        placeholder="Add condition…"
                                        @change="addCondition"
                                    />
                                </div>
                            </div>

                            <p v-if="!form.data.conditions.length" class="py-3 text-center text-sm text-muted-foreground">
                                Always on.
                            </p>

                            <div v-for="(c, i) in form.data.conditions" :key="i" class="mb-2 rounded-md border bg-muted/30 p-2">
                                <div class="flex items-center justify-between">
                                    <span class="text-sm font-medium">{{ CONDITION_TYPES[c.type] }}</span>
                                    <button class="btn-ghost !h-7 !w-7 !px-0 text-destructive" @click="removeCondition(i)"><Trash2 class="size-4" /></button>
                                </div>

                                <div v-if="c.type === 'day_of_week'" class="mt-2 flex flex-wrap gap-1">
                                    <button
                                        v-for="d in WEEKDAYS"
                                        :key="d.value"
                                        class="tab"
                                        :class="(c.payload.days || []).includes(d.value) ? 'tab-active' : ''"
                                        @click="toggleIn(c.payload.days, d.value)"
                                    >{{ d.label }}</button>
                                </div>

                                <div v-else-if="c.type === 'time_window'" class="mt-2 flex flex-wrap items-end gap-2">
                                    <div class="w-36"><label class="label">From</label><TimePicker v-model="c.payload.from" class="[&>button]:!h-8" :clearable="false" /></div>
                                    <div class="w-36"><label class="label">To</label><TimePicker v-model="c.payload.to" class="[&>button]:!h-8" :clearable="false" /></div>
                                    <p class="pb-2 text-xs text-muted-foreground">Wall clock. A window may cross midnight.</p>
                                </div>

                                <div v-else-if="c.type === 'date_range'" class="mt-2 flex flex-wrap items-end gap-2">
                                    <div class="w-48"><label class="label">From</label><DatePicker v-model="c.payload.from" :max="c.payload.to || ''" /></div>
                                    <div class="w-48"><label class="label">To</label><DatePicker v-model="c.payload.to" :min="c.payload.from || ''" /></div>
                                    <p class="pb-2 text-xs text-muted-foreground">Use this for Ramadan-style overrides.</p>
                                </div>

                                <div v-else-if="c.type === 'order_type'" class="mt-2 flex flex-wrap gap-1">
                                    <button
                                        v-for="(l, k) in ORDER_TYPES"
                                        :key="k"
                                        class="tab"
                                        :class="(c.payload.types || []).includes(k) ? 'tab-active' : ''"
                                        @click="toggleIn(c.payload.types, k)"
                                    >{{ l }}</button>
                                </div>

                                <div v-else-if="c.type === 'min_spend'" class="mt-2">
                                    <label class="label">Minimum spend (Rs)</label>
                                    <NumberInput v-model="c.payload.amount_rs" step="0.01" min="0" class="!h-8 w-40" align="left" />
                                </div>
                            </div>
                        </div>
                    </div>

                    <p v-if="formError" class="mt-3 text-sm text-destructive">{{ formError }}</p>

                    <!-- Phone footer: the actions the header carries on a desk. -->
                    <div class="mt-3 flex justify-end gap-2 border-t pt-3 sm:hidden">
                        <button class="btn-ghost" @click="form.open = false">Cancel</button>
                        <button class="btn-primary" :disabled="busy || !form.data.name" @click="save">
                            <Loader2 v-if="busy" class="size-4 animate-spin" /> {{ busy ? 'Saving…' : 'Save rule' }}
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
                    <h2 class="text-lg font-semibold text-foreground">{{ deleting.usage.orders ? 'Retire' : 'Delete' }} {{ deleting.name }}?</h2>
                    <p class="mt-1 text-sm text-muted-foreground">
                        <template v-if="deleting.usage.orders">
                            This rule priced {{ deleting.usage.orders }} order(s), so it will be
                            <strong>switched off</strong> rather than deleted — those bills point at it and the
                            audit trail has to survive.
                        </template>
                        <template v-else>
                            It has never priced a sale, so it goes for good along with its conditions.
                        </template>
                    </p>
                    <div class="mt-6 flex flex-wrap justify-end gap-2">
                        <button class="btn-ghost" @click="deleting = null">Cancel</button>
                        <button class="btn-destructive" :disabled="busy" @click="confirmDelete">
                            <Loader2 v-if="busy" class="size-4 animate-spin" />
                            {{ deleting.usage.orders ? 'Retire' : 'Delete' }}
                        </button>
                    </div>
                </div>
            </div>
        </teleport>

        <!-- What's live now -->
        <teleport to="body">
            <div v-if="preview.open" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="preview.open = false"></div>
                <div class="card relative z-10 flex max-h-[calc(100svh-2rem)] sm:max-h-[85vh] w-full max-w-2xl flex-col overflow-hidden">
                    <div class="flex items-start justify-between gap-4 border-b pb-4">
                        <div class="min-w-0">
                            <h2 class="text-lg font-semibold text-foreground">What's live now</h2>
                            <p class="mt-0.5 text-sm text-muted-foreground">
                                Every live rule, and for the ones that are not firing — which condition stopped it.
                            </p>
                        </div>
                        <button class="btn-ghost !h-8 !w-8 !px-0" @click="preview.open = false"><X class="size-4" /></button>
                    </div>

                    <!-- The moment being tested. A rule can be checked against a
                         future night without waiting for it. -->
                    <div class="flex flex-wrap items-end gap-2 py-3">
                        <div>
                            <label class="label">Date</label>
                            <DatePicker v-model="previewForm.date" class="w-44" :clearable="false" @change="runPreview" />
                        </div>
                        <div>
                            <label class="label">Time</label>
                            <TimePicker v-model="previewForm.time" class="w-32" :clearable="false" @change="runPreview" />
                        </div>
                        <div class="w-36">
                            <label class="label">Order type</label>
                            <SearchableSelect
                                v-model="previewForm.order_type"
                                :options="orderTypeOptions"
                                :clearable="false"
                                @change="runPreview"
                            />
                        </div>
                        <div>
                            <label class="label">Spend (Rs)</label>
                            <NumberInput v-model="previewForm.subtotal_rs" min="0" class="w-28" @change="runPreview" />
                        </div>
                        <button class="btn-outline" @click="resetPreviewToNow">Now</button>
                    </div>

                    <p v-if="previewError" class="mb-3 rounded-md border border-destructive/20 bg-destructive/10 px-3 py-2 text-sm text-destructive">{{ previewError }}</p>
                    <div class="min-h-0 flex-1 overflow-y-auto">
                        <p v-if="preview.loading" class="flex items-center gap-2 py-8 text-sm text-muted-foreground">
                            <Loader2 class="size-4 animate-spin" /> Checking…
                        </p>

                        <template v-else>
                            <div v-for="group in previewRules" :key="group.scope" class="mb-4">
                                <h3 class="mb-2 text-xs font-medium uppercase tracking-wide text-muted-foreground">
                                    {{ group.scope }}
                                </h3>

                                <p v-if="!group.rules.length" class="rounded-lg border border-dashed px-3 py-4 text-center text-sm text-muted-foreground">
                                    No live rules of this kind.
                                </p>

                                <div
                                    v-for="r in group.rules"
                                    :key="r.id"
                                    class="mb-2 rounded-lg border p-3"
                                    :class="r.fires ? 'border-emerald-300 bg-emerald-50/50' : ''"
                                >
                                    <div class="flex flex-wrap items-center justify-between gap-2">
                                        <div class="flex items-center gap-2">
                                            <Check v-if="r.fires" class="size-4 text-emerald-600" />
                                            <X v-else class="size-4 text-muted-foreground" />
                                            <span class="font-medium text-foreground">{{ r.name }}</span>
                                            <span class="badge badge-outline">
                                                {{ r.discount_type === 'percent' ? r.discount_value + '%' : format(r.discount_value) }}
                                            </span>
                                        </div>
                                        <span class="text-xs text-muted-foreground">
                                            priority {{ r.priority }}<template v-if="r.stackable"> · stacks</template>
                                        </span>
                                    </div>

                                    <p v-if="!r.conditions.length" class="mt-1 text-xs text-muted-foreground">
                                        No conditions — always on.
                                    </p>
                                    <div v-else class="mt-2 flex flex-wrap gap-1">
                                        <span
                                            v-for="(c, ci) in r.conditions"
                                            :key="ci"
                                            class="badge"
                                            :class="c.passes ? 'badge-success' : 'badge-danger'"
                                        >
                                            {{ CONDITION_TYPES[c.type] }}: {{ describeCondition(c) }}
                                        </span>
                                    </div>
                                </div>
                            </div>

                            <p class="pb-1 text-xs text-muted-foreground">
                                Business day {{ preview.meta.business_date }} · {{ preview.meta.at }} ·
                                {{ preview.meta.firing }} firing<template v-if="preview.meta.inactive">
                                    · {{ preview.meta.inactive }} switched off and not shown</template>
                            </p>
                        </template>
                    </div>
                </div>
            </div>
        </teleport>
    </div>
</template>
