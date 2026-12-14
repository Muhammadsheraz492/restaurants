<script setup>
import { ref, computed, onMounted } from 'vue';
import { SettingsApi } from '@/lib/settings';
import { SUBSCRIPTION_STATUS, CYCLE_LABEL, fmtDate } from '@/lib/platform';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import { CreditCard, Clock, Package, ReceiptText, Lock, Check, X, Mail, Phone, AlertTriangle } from 'lucide-vue-next';
import DataTable from '@/components/DataTable.vue';
import { autoHideRef } from '@/lib/autoHide';

/**
 * The restaurant's own view of its subscription. Read-only: renewals and
 * plan changes are made by the platform, so this page says what the plan is,
 * how long is left, what is switched on, and who to call.
 */
const data = ref(null);
const loading = ref(true);
const error = autoHideRef('');

onMounted(async () => {
    try {
        data.value = await SettingsApi.billing();
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load the subscription.';
    } finally {
        loading.value = false;
    }
});

const sub = computed(() => data.value?.subscription || null);
const access = computed(() => data.value?.access || {});
const plan = computed(() => data.value?.plan || null);
const status = computed(() => SUBSCRIPTION_STATUS[sub.value?.status] || { label: sub.value?.status || 'None', chip: 'badge-outline' });
const enabled = computed(() => (data.value?.modules || []).filter((m) => m.enabled));
const disabled = computed(() => (data.value?.modules || []).filter((m) => !m.enabled));

const standing = computed(() => {
    const s = sub.value;
    if (!s) return { text: 'No subscription is set up for this restaurant yet.', tone: 'danger' };
    const d = s.days_remaining;
    const days = (n) => `${n} day${n === 1 ? '' : 's'}`;
    switch (s.status) {
        case 'trialing':
            return { text: `You are on a free trial of ${s.plan?.name}. ${days(s.trial_days_remaining)} left${s.has_paid_period ? ', then your paid period begins' : ''}.`, tone: s.trial_days_remaining <= 3 ? 'warning' : 'info' };
        case 'active':
            return { text: `Your ${CYCLE_LABEL[s.billing_cycle]?.toLowerCase()} subscription is active — ${days(d)} left, renews on ${fmtDate(s.ends_at)}.`, tone: d <= 7 ? 'warning' : 'ok' };
        case 'grace':
            return { text: `Your subscription ended on ${fmtDate(s.ends_at)}. You have until ${fmtDate(s.grace_ends_at)} to renew before the account is locked.`, tone: 'danger' };
        case 'expired':
            return { text: `Your subscription expired on ${fmtDate(s.expired_at || s.ends_at)}. Contact support to renew.`, tone: 'danger' };
        case 'suspended':
            return { text: 'This account is suspended. Contact support.', tone: 'danger' };
        default:
            return { text: s.status, tone: 'muted' };
    }
});
const TONE = {
    ok: 'border-emerald-200 bg-emerald-50 text-emerald-800',
    info: 'border-sky-200 bg-sky-50 text-sky-800',
    warning: 'border-amber-300 bg-amber-50 text-amber-800',
    danger: 'border-destructive/40 bg-destructive/5 text-destructive',
    muted: 'bg-muted/40 text-muted-foreground',
};
const limitText = (v) => (v === null || v === undefined ? 'Unlimited' : v);
// Invoices and subscription history (shared DataTable, which pages itself).
const invoiceColumns = [
    { key: 'number', label: 'Number' },
    { key: 'period', label: 'Period' },
    { key: 'amount', label: 'Amount', numeric: true },
    { key: 'status', label: 'Status' },
    { key: 'issued_at', label: 'Issued' },
    { key: 'paid_at', label: 'Paid' },
];
const historyColumns = [
    { key: 'plan', label: 'Plan' },
    { key: 'status', label: 'Status' },
    { key: 'billing_cycle', label: 'Period' },
    { key: 'starts_at', label: 'From' },
    { key: 'ends_at', label: 'To' },
    { key: 'price', label: 'Price', numeric: true },
];

</script>

<template>
    <div class="space-y-6">
        <div>
            <h1 class="text-2xl font-semibold tracking-tight">Subscription</h1>
            <p class="text-sm text-muted-foreground">Your plan, how long is left, the modules you have and your invoices</p>
        </div>

        <p v-if="error" class="rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive">{{ error }}</p>
        <p v-if="loading" class="text-muted-foreground">Loading…</p>

        <template v-else-if="data">
            <div class="rounded-xl border px-4 py-3 text-sm" :class="TONE[standing.tone]">
                <div class="flex items-start gap-2">
                    <AlertTriangle v-if="standing.tone === 'danger'" class="mt-0.5 size-4 shrink-0" />
                    <Clock v-else class="mt-0.5 size-4 shrink-0" />
                    <p class="font-medium">{{ standing.text }}</p>
                </div>
            </div>

            <KpiGrid>
                <KpiCard label="Plan" :value="plan?.name || '—'" :sub="sub ? `${sub.price_formatted} / ${CYCLE_LABEL[sub.billing_cycle]?.toLowerCase()}` : 'No plan'" :icon="CreditCard" :loading="loading" />
                <KpiCard label="Days left" :value="sub?.days_remaining ?? '—'" :sub="sub ? `Ends ${fmtDate(sub.ends_at)}` : ''" :icon="Clock" :tone="sub && sub.days_remaining <= 7 ? 'warning' : 'info'" :loading="loading" />
                <KpiCard label="Modules" :value="enabled.length" :sub="`${disabled.length} not on your plan`" :icon="Package" tone="brand" :loading="loading" />
                <KpiCard label="Invoices" :value="data.invoices.length" sub="One per paid period" :icon="ReceiptText" tone="muted" :loading="loading" />
            </KpiGrid>

            <div class="grid gap-6 lg:grid-cols-3">
                <div class="space-y-6 lg:col-span-2">
                    <div class="card">
                        <h2 class="mb-3 text-base font-semibold">Current subscription</h2>
                        <dl v-if="sub" class="grid gap-4 text-sm sm:grid-cols-3">
                            <div><dt class="text-xs text-muted-foreground">Plan</dt><dd class="font-medium">{{ sub.plan?.name }} <span :class="status.chip">{{ status.label }}</span></dd></div>
                            <div><dt class="text-xs text-muted-foreground">Period</dt><dd class="font-medium">{{ CYCLE_LABEL[sub.billing_cycle] }}</dd></div>
                            <div><dt class="text-xs text-muted-foreground">Price</dt><dd class="font-medium">{{ sub.price_formatted }}</dd></div>
                            <div><dt class="text-xs text-muted-foreground">Started</dt><dd class="font-medium">{{ fmtDate(sub.starts_at) }}</dd></div>
                            <div v-if="sub.trial_ends_at"><dt class="text-xs text-muted-foreground">Trial ends</dt><dd class="font-medium">{{ fmtDate(sub.trial_ends_at) }}</dd></div>
                            <div><dt class="text-xs text-muted-foreground">Ends</dt><dd class="font-medium">{{ fmtDate(sub.ends_at) }}</dd></div>
                            <div><dt class="text-xs text-muted-foreground">Reference</dt><dd class="font-mono text-xs">{{ sub.code }}</dd></div>
                        </dl>
                        <p v-else class="text-sm text-muted-foreground">No subscription yet.</p>

                        <div v-if="plan?.limits" class="mt-4 grid gap-3 rounded-lg border bg-muted/30 p-3 text-sm sm:grid-cols-3">
                            <div><p class="text-xs text-muted-foreground">Branches</p><p class="font-medium">{{ limitText(plan.limits.max_branches) }}</p></div>
                            <div><p class="text-xs text-muted-foreground">Users</p><p class="font-medium">{{ limitText(plan.limits.max_users) }}</p></div>
                            <div><p class="text-xs text-muted-foreground">Terminals</p><p class="font-medium">{{ limitText(plan.limits.max_terminals) }}</p></div>
                        </div>
                    </div>

                    <div>
                        <h2 class="mb-2 font-semibold">Invoices</h2>
                        <DataTable :columns="invoiceColumns" :rows="data.invoices" :page-size="10" :page-sizes="[10, 25, 50]" max-height="" item-label="invoices" empty="No invoices.">
                            <template #cell-number="{ row: inv }"><span class="font-mono text-xs">{{ inv.number }}</span></template>
                            <template #cell-period="{ row: inv }"><span class="whitespace-nowrap text-xs text-muted-foreground">{{ fmtDate(inv.period_start) }} → {{ fmtDate(inv.period_end) }}</span></template>
                            <template #cell-amount="{ row: inv }">{{ inv.amount_formatted }}</template>
                            <template #cell-status="{ row: inv }"><span :class="{ paid: 'badge-success', pending: 'badge-warning', overdue: 'badge-danger', void: 'badge-outline' }[inv.status] || 'badge'">{{ inv.status }}</span></template>
                            <template #cell-issued_at="{ row: inv }"><span class="whitespace-nowrap text-muted-foreground">{{ fmtDate(inv.issued_at) }}</span></template>
                            <template #cell-paid_at="{ row: inv }"><span class="whitespace-nowrap text-muted-foreground">{{ fmtDate(inv.paid_at) }}</span></template>
                        </DataTable>
                    </div>

                    <div>
                        <h2 class="mb-2 font-semibold">History</h2>
                        <DataTable :columns="historyColumns" :rows="data.history" :page-size="10" :page-sizes="[10, 25, 50]" max-height="" item-label="subscriptions" empty="No history yet.">
                            <template #cell-plan="{ row: s }"><span class="font-medium">{{ s.plan?.name || '—' }}</span></template>
                            <template #cell-status="{ row: s }"><span :class="(SUBSCRIPTION_STATUS[s.status] || {}).chip || 'badge-outline'">{{ (SUBSCRIPTION_STATUS[s.status] || {}).label || s.status }}</span></template>
                            <template #cell-billing_cycle="{ row: s }">{{ CYCLE_LABEL[s.billing_cycle] }}</template>
                            <template #cell-starts_at="{ row: s }"><span class="whitespace-nowrap">{{ fmtDate(s.starts_at) }}</span></template>
                            <template #cell-ends_at="{ row: s }"><span class="whitespace-nowrap">{{ fmtDate(s.ends_at) }}</span></template>
                            <template #cell-price="{ row: s }">{{ s.price_formatted }}</template>
                        </DataTable>
                    </div>
                </div>

                <div class="space-y-6">
                    <div class="card">
                        <h2 class="mb-3 flex items-center gap-2 text-base font-semibold"><Package class="size-4 text-muted-foreground" /> Your modules</h2>
                        <div class="space-y-1.5">
                            <div v-for="m in enabled" :key="m.slug" class="flex items-center gap-2 rounded-lg border border-emerald-200 bg-emerald-50/50 px-3 py-2 text-sm">
                                <Lock v-if="m.is_core" class="size-3.5 text-muted-foreground" /><Check v-else class="size-3.5 text-emerald-600" />
                                <span class="flex-1">{{ m.name }}</span>
                            </div>
                        </div>
                        <template v-if="disabled.length">
                            <p class="mb-1.5 mt-4 text-xs font-semibold uppercase tracking-wide text-muted-foreground">Not on your plan</p>
                            <div class="space-y-1.5">
                                <div v-for="m in disabled" :key="m.slug" class="flex items-center gap-2 rounded-lg border px-3 py-2 text-sm text-muted-foreground">
                                    <X class="size-3.5" /><span class="flex-1">{{ m.name }}</span>
                                </div>
                            </div>
                        </template>
                    </div>

                    <div class="card text-sm">
                        <h2 class="mb-2 text-base font-semibold">Renew or change plan</h2>
                        <p class="text-muted-foreground">Renewals and plan changes are handled by our team.</p>
                        <p class="mt-2 flex items-center gap-2"><Mail class="size-4 text-muted-foreground" /> <a :href="`mailto:${data.support_email}`" class="underline">{{ data.support_email }}</a></p>
                        <p v-if="data.support_phone" class="mt-1 flex items-center gap-2"><Phone class="size-4 text-muted-foreground" />
                            <a :href="`tel:${data.support_phone.replace(/\s/g, '')}`" class="underline">{{ data.support_phone }}</a>
                        </p>
                    </div>
                </div>
            </div>
        </template>
    </div>
</template>
