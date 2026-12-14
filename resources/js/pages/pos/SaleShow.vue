<script setup>
import { setPageTitle } from '@/lib/pageMeta';
import { ref, computed, onMounted } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { OrderingApi } from '@/lib/ordering';
import { printReceipt } from '@/lib/print';
import { useMoney } from '@/composables/useMoney';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import ReasonDialog from '@/components/ReasonDialog.vue';
import { useAuthStore } from '@/stores/auth';
import DataTable from '@/components/DataTable.vue';
import {
    ArrowLeft, Printer, CreditCard, Receipt, Wallet, Percent, Ban, User, ChefHat,
} from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

/**
 * One sale, in full.
 *
 * The history list can only say "#1033, Rs 2,400, completed". This is the
 * answer to every question asked about a bill after the guest has gone: what
 * was on it, what each line actually cost after a deal or a manager discount,
 * how it was paid, and who took it.
 */
const route = useRoute();
const router = useRouter();
const { format } = useMoney();
const auth = useAuthStore();
// The same abilities the void endpoint accepts.
const canVoid = computed(() => auth.can('pos.register.void_order') || auth.can('pos.history-all.void'));

const order = ref(null);
const loading = ref(true);
const error = autoHideRef('');
const notice = autoHideRef('');

const ORDER_TYPES = {
    dine_in: 'Dine-in',
    takeaway: 'Takeaway',
    delivery: 'Delivery',
    self_order: 'Self-order',
    aggregator: 'Aggregator',
};

const STATUS_BADGE = {
    completed: 'badge-success',
    voided: 'badge-danger',
    open: 'badge-warning',
};

onMounted(load);

async function load() {
    loading.value = true;
    error.value = '';
    try {
        order.value = await OrderingApi.order(route.params.id);
        setPageTitle(`Order #${order.value.order_number}`);
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load that sale.';
    } finally {
        loading.value = false;
    }
}

// Voided lines stay on the record — they are what a void reason refers to —
// but they are not part of what was sold, so they are shown struck through.
const lines = computed(() => order.value?.items ?? []);
const soldLines = computed(() => lines.value.filter((i) => !i.is_voided));
const itemCount = computed(() => soldLines.value.reduce((n, i) => n + i.quantity, 0));

const paid = computed(() => order.value?.amount_paid ?? 0);
const due = computed(() => Math.max(0, (order.value?.total ?? 0) - paid.value));

const changeGiven = computed(() =>
    (order.value?.payments ?? []).reduce((n, p) => n + (p.change || 0), 0),
);

function addonsOf(item) {
    return (item.modifiers || []).reduce(
        (n, m) => n + (m.price_delta || 0) * (m.quantity || 1),
        0,
    );
}

/* ---- Void --------------------------------------------------------------- */

// A completed sale is voided with its payment refunded, stock returned and
// its journal entry reversed; the server does all of that in one go.
const voiding = ref({ open: false, busy: false, error: '' });

async function voidSale({ reason }) {
    voiding.value.busy = true;
    voiding.value.error = '';
    try {
        await OrderingApi.voidOrder(order.value.id, { reason });
        voiding.value.open = false;
        notice.value = `Order #${order.value.order_number} voided and its payment refunded.`;
        await load();
    } catch (e) {
        voiding.value.error = e.response?.data?.message || 'Could not void this sale.';
    } finally {
        voiding.value.busy = false;
    }
}

/* ---- Reprint ------------------------------------------------------------ */

const approval = ref({ open: false, busy: false, error: '' });

async function reprint({ reason }) {
    approval.value.busy = true;
    approval.value.error = '';
    try {
        const res = await OrderingApi.reprint(order.value.id, { reason });
        approval.value.open = false;
        notice.value = `Reprint approved for order #${order.value.order_number}.`;
        if (res?.receipt) {
            printReceipt(res.receipt, { title: `Reprint #${order.value.order_number}` });
        }
    } catch (e) {
        approval.value.error = e.response?.data?.message || 'Could not reprint.';
    } finally {
        approval.value.busy = false;
    }
}

function resume() {
    router.push({ name: 'pos.register', query: { resume: order.value.id } });
}
// What was rung up (shared DataTable).
const lineColumns = [
    { key: 'name', label: 'Item' },
    { key: 'quantity', label: 'Qty', numeric: true, width: 'w-20' },
    { key: 'unit_price', label: 'Unit', numeric: true, width: 'w-28' },
    { key: 'line_total', label: 'Line total', numeric: true, width: 'w-28' },
];

</script>

<template>
    <div>
        <button class="btn-ghost mb-4 !px-2 text-muted-foreground" @click="router.back()">
            <ArrowLeft class="size-4" /> Back to sale history
        </button>

        <p v-if="error" class="rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive">
            {{ error }}
        </p>
        <p v-else-if="loading" class="text-muted-foreground">Loading…</p>

        <template v-else-if="order">
            <div class="mb-6 flex flex-wrap items-end justify-between gap-3">
                <div>
                    <div class="flex flex-wrap items-center gap-2">
                        <h1 class="text-2xl font-semibold tracking-tight">Order #{{ order.order_number }}</h1>
                        <span class="badge" :class="STATUS_BADGE[order.status] || 'badge-outline'">
                            {{ order.status }}
                        </span>
                        <span v-if="order.invoice" class="badge-outline">
                            Invoice {{ order.invoice.invoice_number }}
                        </span>
                    </div>
                    <p class="text-sm text-muted-foreground">
                        {{ ORDER_TYPES[order.order_type] || order.order_type }}
                        <template v-if="order.table_label"> · Table {{ order.table_label }}</template>
                        <template v-if="order.branch"> · {{ order.branch }}</template>
                        · {{ (order.completed_at || order.created_at || '').slice(0, 16) }}
                    </p>
                </div>
                <div class="flex items-center gap-2">
                    <button v-if="order.status === 'open'" class="btn-primary" @click="resume">
                        <CreditCard class="size-4" /> Resume &amp; settle
                    </button>
                    <button
                        v-else-if="order.status === 'completed'"
                        class="btn-outline"
                        @click="approval = { open: true, busy: false, error: '' }"
                    >
                        <Printer class="size-4" /> Reprint receipt
                    </button>
                    <button
                        v-if="order.status === 'completed' && canVoid"
                        class="btn-outline text-destructive"
                        @click="voiding = { open: true, busy: false, error: '' }"
                    >
                        <Ban class="size-4" /> Void sale
                    </button>
                </div>
            </div>

            <p v-if="notice" class="mb-4 rounded-lg border border-primary/30 bg-primary/5 px-4 py-2.5 text-sm text-primary">
                {{ notice }}
            </p>
            <p
                v-if="order.status === 'voided'"
                class="mb-4 flex items-start gap-2 rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-3 text-sm text-destructive"
            >
                <Ban class="mt-0.5 size-4 shrink-0" />
                <span>
                    Voided{{ order.voided_at ? ` on ${order.voided_at.slice(0, 16)}` : '' }}.
                    <span v-if="order.void_reason" class="font-medium">{{ order.void_reason }}</span>
                </span>
            </p>

            <KpiGrid :cols="4">
                <KpiCard label="Total" :value="order.total" money :icon="Receipt" tone="brand" :sub="`${itemCount} item(s)`" />
                <KpiCard label="Paid" :value="paid" money :icon="Wallet" tone="success" :sub="changeGiven ? `${format(changeGiven)} change given` : 'settled in full'" />
                <KpiCard
                    label="Balance due"
                    :value="due"
                    money
                    :icon="CreditCard"
                    :tone="due ? 'danger' : 'muted'"
                    :sub="due ? 'still owed' : 'nothing outstanding'"
                />
                <KpiCard
                    label="Discount"
                    :value="order.discount_total"
                    money
                    :icon="Percent"
                    :tone="order.discount_total ? 'warning' : 'muted'"
                    :sub="order.discount_reason || 'none applied'"
                />
            </KpiGrid>

            <div class="grid gap-4 lg:grid-cols-3">
                <!-- What was on it -->
                <div class="lg:col-span-2">
                    <h2 class="mb-3 text-lg font-semibold">What was on it</h2>
                    <DataTable
                        :columns="lineColumns"
                        :rows="lines"
                        :page-size="0"
                        max-height=""
                        :row-class="(item) => (item.is_voided ? 'opacity-50' : '')"
                        item-label="items"
                        empty="Nothing was rung up on this order."
                    >
                        <template #cell-name="{ row: item }">
                            <div class="font-medium text-foreground" :class="item.is_voided ? 'line-through' : ''">
                                {{ item.name }}
                            </div>
                            <div v-if="item.modifiers?.length" class="mt-1 flex flex-wrap gap-1">
                                <span
                                    v-for="m in item.modifiers"
                                    :key="m.id"
                                    class="rounded bg-muted px-1.5 py-px text-[11px] text-muted-foreground"
                                >
                                    {{ m.quantity > 1 ? m.quantity + '× ' : '' }}{{ m.name }}
                                    <template v-if="m.price_delta"> · {{ format(m.price_delta) }}</template>
                                </span>
                            </div>
                            <p v-if="item.notes" class="mt-1 text-xs italic text-muted-foreground">
                                “{{ item.notes }}”
                            </p>
                            <p v-if="item.is_voided && item.void_reason" class="mt-1 text-xs text-destructive">
                                Voided — {{ item.void_reason }}
                            </p>
                            <p v-if="item.fired_at" class="mt-1 flex items-center gap-1 text-[11px] text-muted-foreground">
                                <ChefHat class="size-3" />
                                Sent to kitchen<template v-if="item.fired_round"> · round {{ item.fired_round }}</template>
                            </p>
                        </template>
                        <template #cell-unit_price="{ row: item }">
                            <span class="text-muted-foreground">
                                {{ format(item.unit_price) }}
                                <span v-if="addonsOf(item)" class="block text-[11px]">+ {{ format(addonsOf(item)) }} add-ons</span>
                            </span>
                        </template>
                        <template #cell-line_total="{ row: item }"><span class="font-medium">{{ format(item.line_total) }}</span></template>
                    </DataTable>

                    <!-- Totals -->
                    <div class="mt-4 rounded-xl border bg-card p-4 shadow-sm">
                        <dl class="ml-auto max-w-sm space-y-1.5 text-sm">
                            <div class="flex justify-between text-muted-foreground">
                                <dt>Subtotal</dt><dd class="tabular-nums">{{ format(order.subtotal) }}</dd>
                            </div>
                            <div v-if="order.discount_total" class="flex justify-between text-muted-foreground">
                                <dt>Discount<template v-if="order.discount_type"> ({{ order.discount_type }})</template></dt>
                                <dd class="tabular-nums text-emerald-600">− {{ format(order.discount_total) }}</dd>
                            </div>
                            <div v-if="order.tax_exclusive" class="flex justify-between text-muted-foreground">
                                <dt>Tax</dt><dd class="tabular-nums">+ {{ format(order.tax_exclusive) }}</dd>
                            </div>
                            <div v-if="order.tax_inclusive" class="flex justify-between text-muted-foreground">
                                <dt>Tax (included)</dt><dd class="tabular-nums">{{ format(order.tax_inclusive) }}</dd>
                            </div>
                            <div v-if="order.rounding_adjustment" class="flex justify-between text-muted-foreground">
                                <dt>Rounding</dt><dd class="tabular-nums">{{ format(order.rounding_adjustment) }}</dd>
                            </div>
                            <div class="flex justify-between border-t pt-1.5 text-base font-bold">
                                <dt>Total</dt><dd class="tabular-nums text-primary">{{ format(order.total) }}</dd>
                            </div>
                        </dl>
                    </div>
                </div>

                <!-- Who and how -->
                <div class="space-y-4">
                    <div>
                        <h2 class="mb-3 text-lg font-semibold">How it was paid</h2>
                        <div class="rounded-xl border bg-card shadow-sm">
                            <p v-if="!order.payments.length" class="px-4 py-8 text-center text-sm text-muted-foreground">
                                Nothing has been taken against this bill yet.
                            </p>
                            <div
                                v-for="p in order.payments"
                                :key="p.id"
                                class="border-b px-4 py-2.5 last:border-0"
                            >
                                <div class="flex items-baseline justify-between gap-2">
                                    <span class="text-sm font-medium text-foreground">{{ p.method || 'Payment' }}</span>
                                    <span class="font-semibold tabular-nums">{{ format(p.amount) }}</span>
                                </div>
                                <p v-if="p.tendered" class="text-xs text-muted-foreground">
                                    Tendered {{ format(p.tendered) }}
                                    <template v-if="p.change"> · change {{ format(p.change) }}</template>
                                </p>
                                <p v-if="p.reference" class="truncate text-xs text-muted-foreground" :title="p.reference">
                                    Ref {{ p.reference }}
                                </p>
                            </div>
                        </div>
                    </div>

                    <div>
                        <h2 class="mb-3 text-lg font-semibold">Who took it</h2>
                        <dl class="space-y-2.5 rounded-xl border bg-card p-4 text-sm shadow-sm">
                            <div class="flex justify-between gap-3">
                                <dt class="text-muted-foreground">Cashier</dt>
                                <dd class="font-medium text-foreground">{{ order.cashier || '—' }}</dd>
                            </div>
                            <div v-if="order.waiter" class="flex justify-between gap-3">
                                <dt class="text-muted-foreground">Waiter</dt>
                                <dd class="font-medium text-foreground">{{ order.waiter }}</dd>
                            </div>
                            <div class="flex justify-between gap-3">
                                <dt class="text-muted-foreground">Opened</dt>
                                <dd class="tabular-nums text-foreground">{{ (order.created_at || '').slice(0, 16) || '—' }}</dd>
                            </div>
                            <div v-if="order.completed_at" class="flex justify-between gap-3">
                                <dt class="text-muted-foreground">Settled</dt>
                                <dd class="tabular-nums text-foreground">{{ order.completed_at.slice(0, 16) }}</dd>
                            </div>
                            <div v-if="order.invoice?.issued_at" class="flex justify-between gap-3">
                                <dt class="text-muted-foreground">Invoiced</dt>
                                <dd class="tabular-nums text-foreground">{{ order.invoice.issued_at.slice(0, 16) }}</dd>
                            </div>
                        </dl>
                    </div>

                    <div v-if="order.customer || order.customer_name">
                        <h2 class="mb-3 text-lg font-semibold">Customer</h2>
                        <div class="rounded-xl border bg-card p-4 shadow-sm">
                            <p class="flex items-center gap-2 font-medium text-foreground">
                                <User class="size-4 text-primary" />
                                {{ order.customer?.name || order.customer_name }}
                            </p>
                            <p v-if="order.customer?.phone || order.customer_phone" class="mt-0.5 text-sm text-muted-foreground">
                                {{ order.customer?.phone || order.customer_phone }}
                            </p>
                            <router-link
                                v-if="order.customer_id"
                                :to="{ name: 'customers.show', params: { id: order.customer_id } }"
                                class="btn-outline mt-3 !h-8 w-full"
                            >
                                Open customer
                            </router-link>
                        </div>
                    </div>

                    <div v-if="order.notes">
                        <h2 class="mb-3 text-lg font-semibold">Notes</h2>
                        <p class="rounded-xl border bg-card p-4 text-sm text-muted-foreground shadow-sm">
                            {{ order.notes }}
                        </p>
                    </div>
                </div>
            </div>
        </template>

        <ReasonDialog
            :open="voiding.open"
            :action="`void of order #${order?.order_number} (payment refunded)`"
            :busy="voiding.busy"
            :error="voiding.error"
            @confirm="voidSale"
            @cancel="voiding.open = false"
            @update:open="voiding.open = $event"
        />
        <ReasonDialog
            :open="approval.open"
            action="Reprint receipt"
            :busy="approval.busy"
            :error="approval.error"
            @confirm="reprint"
            @cancel="approval.open = false"
            @update:open="approval.open = $event"
        />
    </div>
</template>
