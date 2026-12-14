<script setup>
import { ref, onMounted, computed } from 'vue';
import { RouterLink } from 'vue-router';
import { PlatformApi } from '@/lib/platform';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import { Building2, TrendingUp, ReceiptText, Tags } from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

const metrics = ref(null);
const loading = ref(true);
const error = autoHideRef('');

onMounted(load);

async function load() {
    loading.value = true;
    error.value = '';
    try {
        metrics.value = await PlatformApi.metrics();
    } catch (e) {
        error.value = 'Failed to load metrics.';
    } finally {
        loading.value = false;
    }
}

const cards = computed(() => {
    if (!metrics.value) return [];
    const m = metrics.value;
    return [
        {
            label: 'Total tenants',
            value: m.tenants.total,
            sub: `${m.tenants.new_this_month} new this month`,
            icon: Building2,
        },
        { label: 'MRR', value: m.mrr_formatted, sub: 'Monthly recurring', icon: TrendingUp },
        {
            label: 'Outstanding',
            value: m.outstanding_invoices_formatted,
            sub: 'Unpaid invoices',
            icon: ReceiptText,
            danger: true,
        },
        { label: 'Plans', value: m.plans, sub: 'Available', icon: Tags },
    ];
});
</script>

<template>
    <div>
        <div class="mb-6">
            <h1 class="text-2xl font-semibold tracking-tight">Overview</h1>
            <p class="text-sm text-muted-foreground">Platform metrics and tenant health</p>
        </div>

        <p v-if="loading" class="text-muted-foreground">Loading…</p>
        <p v-else-if="error" class="text-destructive">{{ error }}</p>

        <div v-else class="space-y-6">
            <KpiGrid :cols="4">
                <KpiCard
                    v-for="c in cards"
                    :key="c.label"
                    :label="c.label"
                    :value="c.value"
                    :sub="c.sub"
                    :icon="c.icon"
                    :tone="c.danger ? 'danger' : 'primary'"
                    :emphasise="!!c.danger"
                />
            </KpiGrid>

            <div class="card">
                <h2 class="mb-4 text-base font-semibold text-foreground">Tenants by status</h2>
                <div class="grid grid-cols-2 gap-4 sm:grid-cols-5">
                    <div v-for="s in ['active', 'trial', 'expired', 'suspended', 'cancelled']" :key="s">
                        <p class="text-2xl font-bold text-foreground">{{ metrics.tenants[s] }}</p>
                        <p class="text-sm capitalize text-muted-foreground">{{ s }}</p>
                    </div>
                </div>
                <RouterLink :to="{ name: 'platform.tenants' }" class="btn-primary mt-4">Manage tenants</RouterLink>
            </div>
        </div>
    </div>
</template>
