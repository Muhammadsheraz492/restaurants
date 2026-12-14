<script setup>
import { ref, computed, onMounted } from 'vue';
import { useRouter } from 'vue-router';
import { PlatformApi } from '@/lib/platform';
import RowActions from '@/components/RowActions.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import FilterBar from '@/components/FilterBar.vue';
import { Pencil, Trash2, Star, Layers, Users, Clock, Package } from 'lucide-vue-next';
import DataTable from '@/components/DataTable.vue';
import { autoHideRef } from '@/lib/autoHide';

const router = useRouter();

const plans = ref([]);
const modules = ref([]);
const loading = ref(true);
const busy = ref(false);
const error = autoHideRef('');
const confirmDelete = ref(null);

onMounted(load);

async function load() {
    loading.value = true;
    error.value = '';
    try {
        [plans.value, modules.value] = await Promise.all([PlatformApi.listPlans(), PlatformApi.listModules()]);
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load plans and modules.';
    } finally {
        loading.value = false;
    }
}

/* ---- Filter + page ------------------------------------------------------- */
// The list is small and arrives whole, so filtering and paging stay here.
const filters = ref({ q: '', status: '', trial: '', visibility: '' });
const fields = [
    { key: 'q', type: 'search', placeholder: 'Plan name or description…' },
    { key: 'status', type: 'select', label: 'Status', any: 'All statuses', options: [{ value: 'active', label: 'Active' }, { value: 'inactive', label: 'Inactive' }] },
    { key: 'trial', type: 'select', label: 'Trial', any: 'All plans', options: [{ value: 'yes', label: 'With a trial' }, { value: 'no', label: 'No trial' }] },
    { key: 'visibility', type: 'select', label: 'Visibility', any: 'All plans', options: [{ value: 'public', label: 'Public' }, { value: 'private', label: 'Private' }] },
];

const filtered = computed(() => {
    const q = filters.value.q.trim().toLowerCase();
    return plans.value.filter((p) => {
        if (q && !`${p.name} ${p.description || ''}`.toLowerCase().includes(q)) return false;
        if (filters.value.status && p.is_active !== (filters.value.status === 'active')) return false;
        if (filters.value.trial && Boolean(p.has_trial && p.trial_days) !== (filters.value.trial === 'yes')) return false;
        if (filters.value.visibility && Boolean(p.is_public) !== (filters.value.visibility === 'public')) return false;
        return true;
    });
});
const filtersActive = computed(() => Object.values(filters.value).some((v) => v !== ''));

const optionalCount = computed(() => modules.value.filter((m) => !m.is_core).length);
const activePlans = computed(() => plans.value.filter((p) => p.is_active).length);
const subscribed = computed(() => plans.value.reduce((s, p) => s + (p.subscriptions_count || 0), 0));

function limitText(v) {
    if (v === null) return '∞';
    if (v === undefined || v === 0) return '—';
    return v;
}

async function remove(plan) {
    if (confirmDelete.value !== plan.id) {
        confirmDelete.value = plan.id;
        return;
    }
    busy.value = true;
    error.value = '';
    try {
        await PlatformApi.deletePlan(plan.id);
        confirmDelete.value = null;
        await load();
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not delete that plan.';
    } finally {
        busy.value = false;
    }
}
// Plans list (shared DataTable, which pages itself).
const planColumns = [
    { key: 'name', label: 'Plan' },
    { key: 'monthly', label: 'Monthly' },
    { key: 'yearly', label: 'Yearly' },
    { key: 'trial', label: 'Trial' },
    { key: 'limits', label: 'Limits' },
    { key: 'tenants', label: 'Tenants' },
    { key: 'status', label: 'Status' },
];

</script>

<template>
    <div class="space-y-6">
        <div class="flex flex-wrap items-end justify-between gap-4">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight">Plans</h1>
                <p class="text-sm text-muted-foreground">What each plan costs, its trial, and the modules it includes</p>
            </div>
            <button class="btn-primary" @click="router.push({ name: 'platform.plans.create' })">New plan</button>
        </div>

        <p v-if="error" class="rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive">{{ error }}</p>

        <KpiGrid>
            <KpiCard label="Plans" :value="plans.length" :sub="`${activePlans} active`" :icon="Layers" :loading="loading" />
            <KpiCard label="Subscriptions" :value="subscribed" sub="Across every plan, all time" :icon="Users" tone="info" :loading="loading" />
            <KpiCard label="Optional modules" :value="optionalCount" :sub="`+ ${modules.length - optionalCount} core in every plan`" :icon="Package" tone="brand" :loading="loading" />
            <KpiCard label="With a trial" :value="plans.filter((p) => p.has_trial).length" sub="Plans that offer trial days" :icon="Clock" tone="warning" :loading="loading" />
        </KpiGrid>

        <FilterBar v-model="filters" :fields="fields" />

        <p v-if="loading" class="text-muted-foreground">Loading…</p>

        <DataTable
            v-else
            :columns="planColumns"
            :rows="filtered"
            :page-size="10"
            :page-sizes="[10, 25, 50]"
            max-height=""
            actions
            item-label="plans"
            :empty="filtersActive ? 'No plans match these filters.' : 'No plans yet.'"
        >
            <template #cell-name="{ row: plan }">
                <div class="flex items-center gap-2 font-medium text-foreground">
                    {{ plan.name }}
                    <Star v-if="plan.is_popular" class="size-3.5 fill-amber-400 text-amber-400" title="Most popular" />
                </div>
                <div v-if="plan.description" class="max-w-64 truncate text-xs text-muted-foreground">{{ plan.description }}</div>
            </template>
            <template #cell-monthly="{ row: plan }">{{ plan.price_formatted }}</template>
            <template #cell-yearly="{ row: plan }">{{ plan.price_yearly_formatted }}</template>
            <template #cell-trial="{ row: plan }">{{ plan.has_trial && plan.trial_days ? `${plan.trial_days} days` : '—' }}</template>
            <template #cell-limits="{ row: plan }">
                <span class="text-xs text-muted-foreground">
                    {{ limitText(plan.limits?.max_branches) }} branch · {{ limitText(plan.limits?.max_users) }} users · {{ limitText(plan.limits?.max_terminals) }} tills
                </span>
            </template>
            <template #cell-tenants="{ row: plan }">{{ plan.subscriptions_count ?? 0 }}</template>
            <template #cell-status="{ row: plan }">
                <div class="flex items-center gap-1.5">
                    <span :class="plan.is_active ? 'badge-success' : 'badge-outline'">{{ plan.is_active ? 'Active' : 'Inactive' }}</span>
                    <span v-if="plan.is_public" class="badge-outline">Public</span>
                </div>
            </template>
            <template #actions="{ row: plan }">
                <RowActions>
                    <template #default="{ close }">
                        <button class="menu-item" @click="close(); router.push({ name: 'platform.plans.edit', params: { id: plan.id } })">
                            <Pencil class="size-4" /> Edit
                        </button>
                        <div class="my-1 h-px bg-border"></div>
                        <button class="menu-item text-destructive hover:text-destructive" :disabled="busy" @click="remove(plan)">
                            <Trash2 class="size-4" /> {{ confirmDelete === plan.id ? 'Confirm delete?' : 'Delete' }}
                        </button>
                    </template>
                </RowActions>
            </template>
        </DataTable>
    </div>
</template>
