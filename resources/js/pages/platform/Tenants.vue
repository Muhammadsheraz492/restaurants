<script setup>
import { ref, computed, onMounted } from 'vue';
import { useRouter } from 'vue-router';
import { PlatformApi, TENANT_STATUS, SUBSCRIPTION_STATUS, CYCLE_LABEL, fmtDate } from '@/lib/platform';
import DataTable from '@/components/DataTable.vue';
import RowActions from '@/components/RowActions.vue';
import FilterBar from '@/components/FilterBar.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import { Eye, Pencil, Ban, RotateCcw, Building2, Clock, CheckCircle2, AlertTriangle } from 'lucide-vue-next';

const router = useRouter();
const tenants = ref([]);
const plans = ref([]);
const meta = ref({ counts: {} });
const loading = ref(true);
const busy = ref(false);
const filters = ref({ search: '', status: '', plan_id: '' });
const confirmCancelId = ref(null);

const columns = [
    { key: 'name', label: 'Tenant', sortable: true },
    { key: 'status', label: 'Status', sortable: true },
    { key: 'plan', label: 'Plan', value: (t) => t.plan?.name || '' , sortable: true },
    { key: 'subscription', label: 'Subscription' },
    { key: 'ends_at', label: 'Ends', sortable: true },
    { key: 'users_count', label: 'Users', align: 'right', numeric: true, sortable: true },
    { key: 'branches_count', label: 'Branches', align: 'right', numeric: true, sortable: true },
    { key: 'created_at', label: 'Created', value: (t) => fmtDate(t.created_at), muted: true, sortable: true },
];

const openTenant = (t) => router.push({ name: 'platform.tenant', params: { id: t.id } });

onMounted(async () => {
    plans.value = await PlatformApi.listPlans().catch(() => []);
    await load();
});

async function load() {
    loading.value = true;
    try {
        const res = await PlatformApi.listTenants(filters.value);
        tenants.value = res.data;
        meta.value = res.meta;
    } finally {
        loading.value = false;
    }
}

const counts = computed(() => meta.value.counts || {});
// The same bar every list in the app filters with.
const filterFields = computed(() => [
    { key: 'search', type: 'search', placeholder: 'Search name or slug…' },
    { key: 'status', type: 'select', label: 'Status', any: 'All statuses', options: Object.entries(TENANT_STATUS).map(([value, s]) => ({ value, label: s.label })) },
    { key: 'plan_id', type: 'select', label: 'Plan', any: 'All plans', options: plans.value.map((p) => ({ value: p.id, label: p.name })) },
]);
const tenantStatus = (t) => TENANT_STATUS[t.status] || { label: t.status, chip: 'badge-outline' };
const subStatus = (t) => SUBSCRIPTION_STATUS[t.subscription_status] || null;

/** "12 days left", "ends today", "ended 3 days ago". */
function remaining(t) {
    if (t.days_remaining === null || t.days_remaining === undefined) return '';
    if (t.days_remaining === 0) return t.subscription_status === 'expired' ? 'ended' : 'ends today';
    return `${t.days_remaining} day${t.days_remaining === 1 ? '' : 's'} left`;
}

async function cancel(t) {
    if (confirmCancelId.value !== t.id) {
        confirmCancelId.value = t.id;
        return;
    }
    busy.value = true;
    try {
        await PlatformApi.cancelTenant(t.id);
        confirmCancelId.value = null;
        await load();
    } finally {
        busy.value = false;
    }
}

async function reactivate(t) {
    busy.value = true;
    try {
        await PlatformApi.reactivateTenant(t.id);
        await load();
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <div class="space-y-6">
        <div class="flex flex-wrap items-end justify-between gap-4">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight">Tenants</h1>
                <p class="text-sm text-muted-foreground">Every restaurant on the platform, its plan and how long is left</p>
            </div>
            <button class="btn-primary" @click="router.push({ name: 'platform.tenants.create' })">New tenant</button>
        </div>

        <KpiGrid>
            <KpiCard label="Tenants" :value="counts.total ?? 0" :sub="`${counts.cancelled ?? 0} cancelled`" :icon="Building2" :loading="loading" />
            <KpiCard label="Active" :value="counts.active ?? 0" sub="On a paid subscription" :icon="CheckCircle2" tone="success" :loading="loading" />
            <KpiCard label="On trial" :value="counts.trial ?? 0" sub="Deciding" :icon="Clock" tone="info" :loading="loading" />
            <KpiCard label="Locked out" :value="(counts.expired ?? 0) + (counts.suspended ?? 0)" :sub="`${counts.expired ?? 0} expired · ${counts.suspended ?? 0} suspended`" :icon="AlertTriangle" tone="warning" :loading="loading" />
        </KpiGrid>

        <FilterBar v-model="filters" :fields="filterFields" class="!mb-0" @change="load" />

        <DataTable
            :columns="columns"
            :rows="tenants"
            :loading="loading"
            :on-row-click="openTenant"
            actions
            item-label="tenants"
            empty="No tenants match."
        >
            <template #cell-name="{ row: t }">
                <div class="font-medium text-foreground">{{ t.name }}</div>
                <div class="text-xs text-muted-foreground">{{ t.slug }}</div>
            </template>
            <template #cell-status="{ row: t }">
                <span :class="tenantStatus(t).chip">{{ tenantStatus(t).label }}</span>
            </template>
            <template #cell-plan="{ row: t }">
                <span v-if="t.plan" class="font-medium">{{ t.plan.name }}</span>
                <span v-else class="text-muted-foreground">—</span>
                <div v-if="t.billing_cycle" class="text-xs text-muted-foreground">{{ CYCLE_LABEL[t.billing_cycle] || t.billing_cycle }}</div>
            </template>
            <template #cell-subscription="{ row: t }">
                <span v-if="subStatus(t)" :class="subStatus(t).chip">{{ subStatus(t).label }}</span>
                <span v-else class="text-xs text-muted-foreground">None</span>
            </template>
            <template #cell-ends_at="{ row: t }">
                <div class="whitespace-nowrap">{{ fmtDate(t.ends_at) }}</div>
                <div class="text-xs" :class="t.days_remaining !== null && t.days_remaining <= 7 ? 'text-amber-600' : 'text-muted-foreground'">{{ remaining(t) }}</div>
            </template>
            <template #actions="{ row: t }">
                <RowActions>
                    <template #default="{ close }">
                        <button class="menu-item" @click="close(); openTenant(t)">
                            <Eye class="size-4" /> View details
                        </button>
                        <button class="menu-item" @click="close(); router.push({ name: 'platform.tenant.edit', params: { id: t.id } })">
                            <Pencil class="size-4" /> Edit
                        </button>
                        <div class="my-1 h-px bg-border"></div>
                        <button v-if="t.is_deleted" class="menu-item" :disabled="busy" @click="close(); reactivate(t)">
                            <RotateCcw class="size-4" /> Reactivate
                        </button>
                        <button v-else class="menu-item text-destructive hover:text-destructive" :disabled="busy" @click="cancel(t)">
                            <Ban class="size-4" /> {{ confirmCancelId === t.id ? 'Confirm cancel?' : 'Cancel' }}
                        </button>
                    </template>
                </RowActions>
            </template>
        </DataTable>
    </div>
</template>
