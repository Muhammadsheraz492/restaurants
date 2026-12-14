<script setup>
import { localToday } from '@/lib/dates';
import DataTable from '@/components/DataTable.vue';
import { ref, computed, onMounted } from "vue";
import { useRouter } from "vue-router";
import {
    PlatformApi,
    SUBSCRIPTION_STATUS,
    TENANT_STATUS,
    CYCLE_LABEL,
    fmtDate,
} from "@/lib/platform";
import { setPageTitle } from "@/lib/pageMeta";
import ToggleSwitch from "@/components/ToggleSwitch.vue";
import NumberInput from "@/components/NumberInput.vue";
import SearchableSelect from "@/components/SearchableSelect.vue";
import DatePicker from "@/components/DatePicker.vue";
import KpiCard from "@/components/KpiCard.vue";
import KpiGrid from "@/components/KpiGrid.vue";
import {
    ArrowLeft,
    Pencil,
    Ban,
    RotateCcw,
    Trash2,
    Play,
    Pause,
    Plus,
    RefreshCw,
    CalendarPlus,
    XCircle,
    Lock,
    Check,
    X,
    Users,
    Building2,
    CreditCard,
    Package,
    AlertTriangle,
    Loader2,
    ReceiptText,
} from "lucide-vue-next";

const props = defineProps({ id: { type: [String, Number], required: true } });
const router = useRouter();

const tenant = ref(null);
const plans = ref([]);
const invoices = ref([]);
const loading = ref(true);
const busy = ref(false);
const message = ref("");
const messageTone = ref("ok");
const tab = ref("overview");

// Both lists arrive whole; page them here so a long-lived tenant's history
// does not become a wall.

/* ---- Load ---------------------------------------------------------------- */
onMounted(load);

async function load() {
    loading.value = true;
    try {
        const [detail, planList, invoiceList] = await Promise.all([
            PlatformApi.getTenant(props.id),
            PlatformApi.listPlans(),
            PlatformApi.listInvoices(props.id),
        ]);
        plans.value = planList;
        tenant.value = detail;
        invoices.value = invoiceList;
        setPageTitle(tenant.value.name);
    } finally {
        loading.value = false;
    }
}

function flash(msg, tone = "ok") {
    message.value = msg;
    messageTone.value = tone;
    setTimeout(() => (message.value = ""), 4000);
}

async function run(fn, successMsg) {
    busy.value = true;
    try {
        await fn();
        try {
        await load();
        if (successMsg) flash(successMsg);
        } catch (_) {
            flash(`${successMsg || 'Changes saved.'} Refresh the page to see the latest details.`, 'ok');
        }
        return true;
    } catch (e) {
        flash(
            Object.values(e.response?.data?.errors || {})[0]?.[0] ||
                e.response?.data?.message ||
                "Action failed.",
            "error",
        );
        return false;
    } finally {
        busy.value = false;
    }
}

/* ---- Derived ------------------------------------------------------------- */
const sub = computed(() => tenant.value?.subscription || null);
const access = computed(() => tenant.value?.access || {});
const tenantStatus = computed(
    () =>
        TENANT_STATUS[tenant.value?.status] || {
            label: tenant.value?.status,
            chip: "badge-outline",
        },
);
const subStatus = (s) =>
    SUBSCRIPTION_STATUS[s?.status] || {
        label: s?.status,
        chip: "badge-outline",
    };
const activePlans = computed(() => plans.value.filter((p) => p.is_active));

const planOptions = computed(() => activePlans.value.map((p) => ({ value: p.id, label: p.name, hint: p.price_formatted + '/mo · ' + p.price_yearly_formatted + '/yr' })));
const tenantUsers = computed(() => Array.isArray(tenant.value?.users) ? tenant.value.users : []);
const tenantBranches = computed(() => Array.isArray(tenant.value?.branches) ? tenant.value.branches : []);
const tenantModules = computed(() => Array.isArray(tenant.value?.modules) ? tenant.value.modules : []);
const tenantSubscriptions = computed(() => Array.isArray(tenant.value?.subscriptions) ? tenant.value.subscriptions : []);
const coreModules = computed(() => tenantModules.value.filter((m) => m.is_core));
const optionalModules = computed(() => tenantModules.value.filter((m) => !m.is_core));
const enabledCount = computed(() => tenantModules.value.filter((m) => m.enabled).length);

/** How the subscription stands, as one sentence for the top of the card. */
const standing = computed(() => {
    const s = sub.value;
    if (!s)
        return {
            text: "No subscription — the tenant cannot sign in until one is granted.",
            tone: "danger",
        };
    const d = s.days_remaining;
    switch (s.status) {

        case 'trialing':
            return { text: `Free trial — ${s.trial_days_remaining} day${s.trial_days_remaining === 1 ? '' : 's'} left${s.has_paid_period ? ', then the paid period begins' : '. It expires when the trial ends'}.`, tone: d <= 3 ? 'warning' : 'info' };
        case 'active':
            return d === null || d === undefined
                ? { text: 'Active — no end date recorded.', tone: 'ok' }
                : { text: `Active — ${d} day${d === 1 ? '' : 's'} left, ends ${fmtDate(s.ends_at)}.`, tone: d <= 7 ? 'warning' : 'ok' };
        case 'grace':
            return { text: `The paid period ended ${fmtDate(s.ends_at)}. In grace until ${fmtDate(s.grace_ends_at)} — renew before then or the tenant is locked out.`, tone: 'warning' };
        case 'expired':
            return { text: `Expired ${fmtDate(s.expired_at || s.ends_at)}. The tenant is locked out until it is renewed or a new subscription is granted.`, tone: 'danger' };
        case 'suspended':
            return { text: 'Suspended by a super admin. Reactivate the tenant to lift it.', tone: 'warning' };
        default:
            return { text: s.status, tone: "muted" };
    }
});
const TONE = {
    ok: "border-emerald-200 bg-emerald-50 text-emerald-800",
    info: "border-sky-200 bg-sky-50 text-sky-800",
    warning: "border-amber-300 bg-amber-50 text-amber-800",
    danger: "border-destructive/40 bg-destructive/5 text-destructive",
    muted: "border bg-muted/40 text-muted-foreground",
};

/* ---- Lifecycle ----------------------------------------------------------- */
const modal = ref({ open: false, type: "", reason: "" });
function openModal(type) {
    modal.value = { open: true, type, reason: "" };
}
async function confirmModal() {
    const { type, reason } = modal.value;
    modal.value.open = false;
    if (type === "suspend")
        await run(
            () => PlatformApi.suspendTenant(props.id, reason),
            "Tenant suspended.",
        );
    if (type === "cancel")
        await run(
            () => PlatformApi.cancelTenant(props.id, reason),
            "Tenant cancelled.",
        );
    if (type === "end")
        await run(
            () => PlatformApi.endSubscription(props.id, reason),
            "Subscription ended — the tenant is locked out.",
        );
    if (type === "delete")
        await run(async () => {
            await PlatformApi.deleteTenant(props.id);
            router.push({ name: "platform.tenants" });
        });
}
const reactivate = () =>
    run(() => PlatformApi.reactivateTenant(props.id), "Tenant reactivated.");

/* ---- New subscription ---------------------------------------------------- */
const planDialog = ref({ open: false });
const planForm = ref({
    plan_id: "",
    billing_cycle: "monthly",
    with_trial: false,
    with_paid: true,
    starts_at: "",
    ends_at: "",
    price_rs: "",
});

function openPlanDialog() {
    planForm.value = {
        plan_id: sub.value?.plan_id || activePlans.value[0]?.id || "",
        billing_cycle:
            sub.value?.billing_cycle === "yearly" ? "yearly" : "monthly",
        with_trial: false,
        with_paid: true,
        starts_at: localToday(),
        ends_at: "",
        price_rs: "",
    };
    planDialog.value.open = true;
}
const dialogPlan = computed(
    () =>
        plans.value.find(
            (p) => String(p.id) === String(planForm.value.plan_id),
        ) || null,
);
const dialogPrice = computed(() => {
    const p = dialogPlan.value;
    if (!p) return "";
    if (planForm.value.billing_cycle === "custom")
        return planForm.value.price_rs
            ? `Rs ${Number(planForm.value.price_rs).toLocaleString()}`
            : p.price_formatted;
    return planForm.value.billing_cycle === "yearly"
        ? p.price_yearly_formatted
        : p.price_formatted;
});
const planDialogValid = computed(() => {
    const f = planForm.value;
    if (!f.plan_id) return false;
    if (!f.with_trial && !f.with_paid) return false;
    if (
        f.billing_cycle === "custom" &&
        f.with_paid &&
        (!f.starts_at || !f.ends_at || f.ends_at <= f.starts_at)
    )
        return false;
    return true;
});
async function createSubscription() {
    const f = planForm.value;
    const payload = {
        plan_id: f.plan_id,
        billing_cycle: f.billing_cycle,
        with_trial: f.with_trial,
        with_paid: f.with_paid,
        reason: "New subscription from the tenant page",
    };
    if (f.billing_cycle === "custom") {
        payload.starts_at = f.starts_at;
        payload.ends_at = f.ends_at;
        if (f.price_rs !== "")
            payload.price = Math.round(Number(f.price_rs) * 100);
    }
    if (
        await run(
            () => PlatformApi.assignPlan(props.id, payload),
            "New subscription started.",
        )
    )
        planDialog.value.open = false;
}

/* ---- Renew / extend ------------------------------------------------------ */
const renewDialog = ref({ open: false, billing_cycle: "monthly" });
function openRenew() {
    renewDialog.value = {
        open: true,
        billing_cycle:
            sub.value?.billing_cycle === "yearly" ? "yearly" : "monthly",
    };
}
const renewPrice = computed(() => {
    const p = plans.value.find((x) => x.id === sub.value?.plan_id);
    if (!p) return "";
    return renewDialog.value.billing_cycle === "yearly"
        ? p.price_yearly_formatted
        : p.price_formatted;
});
const renewFrom = computed(() =>
    sub.value?.grants_access &&
    sub.value?.ends_at &&
    new Date(sub.value.ends_at) > new Date()
        ? fmtDate(sub.value.ends_at)
        : "today",
);
async function renew() {
    if (
        await run(
            () =>
                PlatformApi.renewSubscription(props.id, {
                    billing_cycle: renewDialog.value.billing_cycle,
                }),
            "Subscription renewed.",
        )
    )
        renewDialog.value.open = false;
}

const extendDialog = ref({ open: false, days: 7 });
async function extend() {
    if (
        await run(
            () =>
                PlatformApi.extendTrial(
                    props.id,
                    Number(extendDialog.value.days),
                ),
            `Trial extended by ${extendDialog.value.days} days.`,
        )
    )
        extendDialog.value.open = false;
}
// Subscriptions and invoices (shared DataTable, which pages itself).
const subscriptionColumns = [
    { key: 'code', label: 'Code' },
    { key: 'plan', label: 'Plan' },
    { key: 'status', label: 'Status' },
    { key: 'billing_cycle', label: 'Period' },
    { key: 'starts_at', label: 'Starts' },
    { key: 'ends_at', label: 'Ends' },
    { key: 'trial_ends_at', label: 'Trial ends' },
    { key: 'price', label: 'Price' },
    { key: 'note', label: 'Note' },
];
const invoiceColumns = [
    { key: 'number', label: 'Number' },
    { key: 'plan', label: 'Plan' },
    { key: 'period', label: 'Period' },
    { key: 'amount', label: 'Amount' },
    { key: 'status', label: 'Status' },
    { key: 'issued_at', label: 'Issued' },
    { key: 'paid_at', label: 'Paid' },
];

</script>

<template>
    <div v-if="loading" class="text-muted-foreground">Loading…</div>
    <div v-else-if="!tenant" class="text-muted-foreground">
        Tenant not found.
    </div>
    <div v-else class="space-y-6">
        <!-- Header -->
        <div class="flex flex-wrap items-start justify-between gap-4">
            <div class="flex items-start gap-3">
                <button
                    class="btn-ghost !h-9 !w-9 !px-0"
                    @click="router.push({ name: 'platform.tenants' })"
                >
                    <ArrowLeft class="size-4" />
                </button>
                <div>
                    <div class="flex flex-wrap items-center gap-2">
                        <h1 class="text-2xl font-semibold tracking-tight">
                            {{ tenant.name }}
                        </h1>
                        <span :class="tenantStatus.chip">{{
                            tenantStatus.label
                        }}</span>
                        <span v-if="tenant.is_deleted" class="badge-outline"
                            >Deleted</span
                        >
                    </div>
                    <p class="text-sm text-muted-foreground">
                        <span class="font-mono">{{ tenant.slug }}</span>
                        · {{ tenant.plan?.name || "No plan" }}
                        <template v-if="sub">
                            · {{ CYCLE_LABEL[sub.billing_cycle] }}</template
                        >
                        · created {{ fmtDate(tenant.created_at) }}
                    </p>
                </div>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <button
                    class="btn-outline !h-9"
                    @click="
                        router.push({
                            name: 'platform.tenant.edit',
                            params: { id: tenant.id },
                        })
                    "
                >
                    <Pencil class="size-4" /> Edit
                </button>
                <button
                    v-if="tenant.status === 'suspended' || tenant.is_deleted"
                    class="btn-primary !h-9"
                    :disabled="busy"
                    @click="reactivate"
                >
                    <Play class="size-4" /> Reactivate
                </button>
                <button
                    v-else
                    class="btn-outline !h-9"
                    :disabled="busy"
                    @click="openModal('suspend')"
                >
                    <Pause class="size-4" /> Suspend…
                </button>
                <button
                    v-if="!tenant.is_deleted"
                    class="btn-ghost !h-9 text-destructive"
                    :disabled="busy"
                    @click="openModal('cancel')"
                >
                    <Ban class="size-4" /> Cancel…
                </button>
                <button
                    v-else
                    class="btn-ghost !h-9 text-destructive"
                    :disabled="busy"
                    @click="openModal('delete')"
                >
                    <Trash2 class="size-4" /> Delete permanently…
                </button>
            </div>
        </div>

        <p
            v-if="message"
            class="rounded-lg border px-4 py-2.5 text-sm"
            :class="
                messageTone === 'error'
                    ? 'border-destructive/30 bg-destructive/5 text-destructive'
                    : 'border-primary/30 bg-primary/5 text-primary'
            "
        >
            {{ message }}
        </p>

        <!-- Locked out? Say so at the top, whatever tab is open. -->
        <div
            v-if="!access.allowed"
            class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-destructive/40 bg-destructive/5 p-4"
        >
            <div class="flex items-start gap-3">
                <AlertTriangle
                    class="mt-0.5 size-5 shrink-0 text-destructive"
                />
                <div class="text-sm">
                    <p class="font-semibold text-destructive">
                        Locked out — {{ access.reason }}
                    </p>
                    <p class="text-muted-foreground">{{ access.message }}</p>
                </div>
            </div>
            <div class="flex gap-2">
                <button
                    v-if="access.reason === 'expired' && sub"
                    class="btn-primary !h-9"
                    :disabled="busy"
                    @click="openRenew"
                >
                    <RefreshCw class="size-4" /> Renew
                </button>
                <button
                    v-if="access.reason === 'expired'"
                    class="btn-outline !h-9"
                    :disabled="busy"
                    @click="openPlanDialog"
                >
                    <Plus class="size-4" /> New subscription
                </button>
                <button
                    v-if="
                        access.reason === 'suspended' ||
                        access.reason === 'cancelled'
                    "
                    class="btn-primary !h-9"
                    :disabled="busy"
                    @click="reactivate"
                >
                    <Play class="size-4" /> Reactivate
                </button>
            </div>
        </div>

        <!-- Tabs -->
        <!-- On a phone the tabs share the row, smaller; from sm they sit at their natural size. -->
        <div class="flex gap-1 border-b">
            <button
                v-for="t in [
                    ['overview', 'Overview'],
                    ['subscription', 'Subscription'],
                    ['invoices', 'Invoices'],
                ]"
                :key="t[0]"
                class="tab flex-1 justify-center rounded-b-none border-b-2 border-transparent !px-2 !text-xs sm:flex-none sm:!px-3 sm:!text-sm"
                :class="tab === t[0] ? 'border-primary text-primary' : ''"
                @click="tab = t[0]"
            >
                {{ t[1] }}
                <span
                    v-if="t[0] === 'invoices' && invoices.length"
                    class="tab-count"
                    >{{ invoices.length }}</span
                >
            </button>
        </div>

        <!-- ===== Overview ===== -->
        <div v-if="tab === 'overview'" class="grid gap-6 lg:grid-cols-3">
            <div class="space-y-6 lg:col-span-2">
                <KpiGrid :cols="3" class="!mb-0">

                    <KpiCard label="Users" :value="tenant.users_count" sub="Staff accounts" :icon="Users" />
                    <KpiCard label="Branches" :value="tenant.branches_count" :sub="`${tenantBranches.filter((b) => b.is_active).length} active`" :icon="Building2" tone="info" />
                    <KpiCard label="Modules on" :value="enabledCount" :sub="`of ${tenantModules.length} on the platform`" :icon="Package" tone="brand" />
                </KpiGrid>

                <div class="card">
                    <div class="mb-3 flex items-center justify-between">
                        <h2
                            class="flex items-center gap-2 text-base font-semibold"
                        >
                            <CreditCard class="size-4 text-muted-foreground" />
                            Subscription
                        </h2>
                        <button
                            class="btn-ghost !h-8 !text-xs"
                            @click="tab = 'subscription'"
                        >
                            Manage
                        </button>
                    </div>
                    <p
                        class="rounded-lg border px-3 py-2 text-sm"
                        :class="TONE[standing.tone]"
                    >
                        {{ standing.text }}
                    </p>
                    <dl
                        v-if="sub"
                        class="mt-3 grid gap-3 text-sm sm:grid-cols-4"
                    >
                        <div>
                            <dt class="text-xs text-muted-foreground">Plan</dt>
                            <dd class="font-medium">
                                {{ sub.plan?.name || "—" }}
                                <span :class="subStatus(sub).chip">{{
                                    subStatus(sub).label
                                }}</span>
                            </dd>
                        </div>
                        <div>
                            <dt class="text-xs text-muted-foreground">Price</dt>
                            <dd class="font-medium">
                                {{ sub.price_formatted }}
                                <span class="text-xs text-muted-foreground"
                                    >/
                                    {{
                                        CYCLE_LABEL[
                                            sub.billing_cycle
                                        ]?.toLowerCase()
                                    }}</span
                                >
                            </dd>
                        </div>
                        <div>
                            <dt class="text-xs text-muted-foreground">
                                Starts
                            </dt>
                            <dd class="font-medium">
                                {{ fmtDate(sub.starts_at) }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-xs text-muted-foreground">Ends</dt>
                            <dd class="font-medium">
                                {{ fmtDate(sub.ends_at) }}
                            </dd>
                            <dd
                                v-if="sub.trial_ends_at"
                                class="text-xs text-muted-foreground"
                            >
                                Trial to {{ fmtDate(sub.trial_ends_at) }}
                            </dd>
                        </div>
                    </dl>
                </div>

                <div class="card">
                    <h2
                        class="mb-3 flex items-center gap-2 text-base font-semibold"
                    >
                        <Users class="size-4 text-muted-foreground" /> Users
                        <span class="tab-count">{{ tenant.users_count }}</span>
                    </h2>
                    <div class="divide-y text-sm">

                        <div v-for="u in tenantUsers" :key="u.id" class="flex items-center justify-between py-2">
                            <div><p class="font-medium">{{ u.name }}</p><p class="text-xs text-muted-foreground">{{ u.email }}</p></div>
                            <span :class="u.is_active ? 'badge-success' : 'badge-outline'">{{ u.is_active ? 'Active' : 'Disabled' }}</span>
                        </div>
                        <p v-if="!tenantUsers.length" class="py-4 text-center text-muted-foreground">No users.</p>
                    </div>
                </div>

                <div class="card">
                    <h2
                        class="mb-3 flex items-center gap-2 text-base font-semibold"
                    >
                        <Building2 class="size-4 text-muted-foreground" />
                        Branches
                        <span class="tab-count">{{
                            tenant.branches_count
                        }}</span>
                    </h2>
                    <div class="flex flex-wrap gap-2">

                        <span v-for="b in tenantBranches" :key="b.id" class="rounded-lg border px-3 py-1.5 text-sm" :class="b.is_active ? '' : 'opacity-60'">{{ b.name }} <span class="font-mono text-xs text-muted-foreground">{{ b.code }}</span></span>
                        <p v-if="!tenantBranches.length" class="text-sm text-muted-foreground">No branches.</p>
                    </div>
                </div>
            </div>

            <!-- Modules -->
            <div class="space-y-6">
                <div class="card">
                    <h2 class="flex items-center gap-2 text-base font-semibold">
                        <Package class="size-4 text-muted-foreground" /> Modules
                    </h2>
                    <p class="mb-3 text-xs text-muted-foreground">
                        What
                        {{ sub?.plan?.name || "the current plan" }} includes.
                        Change the plan to change these.
                    </p>

                    <div class="space-y-1.5">
                        <div
                            v-for="m in coreModules"
                            :key="m.slug"
                            class="flex items-center gap-2 rounded-lg border bg-muted/30 px-3 py-2 text-sm"
                        >
                            <Lock class="size-3.5 text-muted-foreground" />
                            <span class="flex-1">{{ m.name }}</span>
                            <span class="text-[11px] text-muted-foreground"
                                >Core</span
                            >
                        </div>
                        <div
                            v-for="m in optionalModules.filter(
                                (m) => m.enabled,
                            )"
                            :key="m.slug"
                            class="flex items-center gap-2 rounded-lg border border-emerald-200 bg-emerald-50/50 px-3 py-2 text-sm"
                        >
                            <Check class="size-3.5 text-emerald-600" />
                            <span class="flex-1">{{ m.name }}</span>
                        </div>
                    </div>
                    <template v-if="optionalModules.some((m) => !m.enabled)">
                        <p
                            class="mb-1.5 mt-4 text-[11px] font-semibold uppercase tracking-wide text-muted-foreground"
                        >
                            Not on this plan
                        </p>
                        <div class="space-y-1.5">
                            <div
                                v-for="m in optionalModules.filter(
                                    (m) => !m.enabled,
                                )"
                                :key="m.slug"
                                class="flex items-center gap-2 rounded-lg border px-3 py-2 text-sm text-muted-foreground"
                            >
                                <X class="size-3.5" />
                                <span class="flex-1">{{ m.name }}</span>
                            </div>
                        </div>
                    </template>
                </div>
            </div>
        </div>

        <!-- ===== Subscription ===== -->
        <div v-else-if="tab === 'subscription'" class="space-y-6">
            <div class="card">
                <div
                    class="mb-4 flex flex-wrap items-start justify-between gap-3"
                >
                    <div>
                        <h2 class="text-base font-semibold">
                            Current subscription
                        </h2>
                        <p class="text-sm text-muted-foreground">
                            Renew keeps the plan and adds a period; a new
                            subscription can change the plan. The old one
                            becomes history.
                        </p>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <button
                            v-if="sub?.plan"
                            class="btn-primary !h-9"
                            :disabled="busy"
                            @click="openRenew"
                        >
                            <RefreshCw class="size-4" /> Renew
                        </button>
                        <button
                            v-if="
                                sub &&
                                (sub.status === 'trialing' ||
                                    sub.is_trial_only ||
                                    sub.status === 'expired')
                            "
                            class="btn-outline !h-9"
                            :disabled="busy"
                            @click="extendDialog = { open: true, days: 7 }"
                        >
                            <CalendarPlus class="size-4" /> Extend trial
                        </button>
                        <button
                            class="btn-outline !h-9"
                            :disabled="busy"
                            @click="openPlanDialog"
                        >
                            <Plus class="size-4" /> New subscription
                        </button>
                        <button
                            v-if="sub?.grants_access"
                            class="btn-ghost !h-9 text-destructive"
                            :disabled="busy"
                            @click="openModal('end')"
                        >
                            <XCircle class="size-4" /> End…
                        </button>
                    </div>
                </div>

                <p
                    class="rounded-lg border px-3 py-2 text-sm"
                    :class="TONE[standing.tone]"
                >
                    {{ standing.text }}
                </p>

                <div
                    v-if="sub"
                    class="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-6"
                >
                    <div>
                        <p class="text-xs text-muted-foreground">Code</p>
                        <p class="font-mono text-sm">{{ sub.code }}</p>
                    </div>
                    <div>
                        <p class="text-xs text-muted-foreground">Plan</p>
                        <p class="font-medium">{{ sub.plan?.name || "—" }}</p>
                    </div>
                    <div>
                        <p class="text-xs text-muted-foreground">Status</p>
                        <span :class="subStatus(sub).chip">{{
                            subStatus(sub).label
                        }}</span>
                    </div>
                    <div>
                        <p class="text-xs text-muted-foreground">Price</p>
                        <p class="font-medium">
                            {{ sub.price_formatted }}
                            <span class="text-xs text-muted-foreground"
                                >/
                                {{
                                    CYCLE_LABEL[
                                        sub.billing_cycle
                                    ]?.toLowerCase()
                                }}</span
                            >
                        </p>
                    </div>
                    <div>
                        <p class="text-xs text-muted-foreground">Starts</p>
                        <p class="font-medium">{{ fmtDate(sub.starts_at) }}</p>
                    </div>
                    <div>
                        <p class="text-xs text-muted-foreground">Ends</p>
                        <p class="font-medium">{{ fmtDate(sub.ends_at) }}</p>
                        <p
                            v-if="sub.trial_ends_at"
                            class="text-xs text-muted-foreground"
                        >
                            Trial to {{ fmtDate(sub.trial_ends_at) }}
                        </p>
                        <p
                            v-if="sub.grace_ends_at && sub.status === 'grace'"
                            class="text-xs text-amber-600"
                        >
                            Grace to {{ fmtDate(sub.grace_ends_at) }}
                        </p>
                    </div>
                </div>
            </div>

            <div>

                <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
                    <div><h2 class="font-semibold">All subscriptions <span class="tab-count">{{ tenantSubscriptions.length }}</span></h2><p class="text-xs text-muted-foreground">Newest first. Only the top row is in force.</p></div>

                </div>
                <DataTable
                    :columns="subscriptionColumns"
                    :rows="tenantSubscriptions"
                    :page-size="10"
                    :page-sizes="[10, 25, 50]"
                    max-height=""
                    :row-class="(s) => (s === tenantSubscriptions[0] ? 'tbl-row-current' : '')"
                    item-label="subscriptions"
                    empty="No subscriptions yet."
                >
                    <template #cell-code="{ row: s }">
                        <span class="font-mono text-xs">{{ s.code }}</span>
                        <span v-if="s === tenantSubscriptions[0]" class="badge-outline ml-1">Current</span>
                    </template>
                    <template #cell-plan="{ row: s }"><span class="font-medium">{{ s.plan?.name || '—' }}</span></template>
                    <template #cell-status="{ row: s }"><span :class="subStatus(s).chip">{{ subStatus(s).label }}</span></template>
                    <template #cell-billing_cycle="{ row: s }">{{ CYCLE_LABEL[s.billing_cycle] || s.billing_cycle }}</template>
                    <template #cell-starts_at="{ row: s }"><span class="whitespace-nowrap">{{ fmtDate(s.starts_at) }}</span></template>
                    <template #cell-ends_at="{ row: s }"><span class="whitespace-nowrap">{{ fmtDate(s.ends_at) }}</span></template>
                    <template #cell-trial_ends_at="{ row: s }"><span class="whitespace-nowrap">{{ fmtDate(s.trial_ends_at) }}</span></template>
                    <template #cell-price="{ row: s }">{{ s.price_formatted }}</template>
                    <template #cell-note="{ row: s }">
                        <span class="block max-w-48 truncate text-xs text-muted-foreground" :title="s.cancellation_reason">{{ s.cancellation_reason || '' }}</span>
                    </template>
                </DataTable>
            </div>
        </div>

        <!-- ===== Invoices ===== -->
        <div v-else>
            <div
                class="mb-2 flex flex-wrap items-center justify-between gap-2"
            >
                <div>
                    <h2 class="flex items-center gap-2 font-semibold">
                        <ReceiptText class="size-4 text-muted-foreground" />
                        Invoices
                    </h2>
                    <p class="text-xs text-muted-foreground">
                        One per paid period, issued paid when the subscription
                        is granted.
                    </p>
                </div>
            </div>
            <DataTable
                :columns="invoiceColumns"
                :rows="invoices"
                :page-size="10"
                :page-sizes="[10, 25, 50]"
                max-height=""
                item-label="invoices"
                empty="No invoices."
            >
                <template #cell-number="{ row: inv }"><span class="font-mono text-xs">{{ inv.number }}</span></template>
                <template #cell-plan="{ row: inv }">{{ inv.plan || '—' }}</template>
                <template #cell-period="{ row: inv }">
                    <span class="whitespace-nowrap text-xs text-muted-foreground">{{ fmtDate(inv.period_start) }} → {{ fmtDate(inv.period_end) }}</span>
                </template>
                <template #cell-amount="{ row: inv }">{{ inv.amount_formatted }}</template>
                <template #cell-status="{ row: inv }">
                    <span :class="{ paid: 'badge-success', pending: 'badge-warning', overdue: 'badge-danger', void: 'badge-outline' }[inv.status] || 'badge'">{{ inv.status }}</span>
                </template>
                <template #cell-issued_at="{ row: inv }"><span class="whitespace-nowrap text-muted-foreground">{{ fmtDate(inv.issued_at) }}</span></template>
                <template #cell-paid_at="{ row: inv }"><span class="whitespace-nowrap text-muted-foreground">{{ fmtDate(inv.paid_at) }}</span></template>
            </DataTable>
        </div>

        <!-- ===== Dialogs ===== -->
        <teleport to="body">
            <!-- Reason / confirm -->
            <div
                v-if="modal.open"
                class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center"
            >
                <div
                    class="fixed inset-0 bg-black/50"
                    @click="modal.open = false"
                ></div>
                <div
                    class="card relative z-10 sm:max-h-[calc(100svh-2rem)] w-full max-w-md sm:overflow-y-auto"
                >
                    <h2 class="text-lg font-semibold text-foreground">
                        {{
                            {
                                suspend: "Suspend tenant",
                                cancel: "Cancel tenant",
                                end: "End subscription",
                                delete: "Delete permanently",
                            }[modal.type]
                        }}
                    </h2>
                    <p class="mt-1 text-sm text-muted-foreground">
                        <template v-if="modal.type === 'suspend'"
                            >The tenant is locked out immediately, with this
                            reason shown on sign-in. Reactivate lifts
                            it.</template
                        >
                        <template v-else-if="modal.type === 'cancel'"
                            >Cancels the subscription and soft-deletes the
                            tenant. It is purged after the retention window
                            unless reactivated.</template
                        >
                        <template v-else-if="modal.type === 'end'"
                            >The subscription expires now and the tenant is
                            locked out until it is renewed or a new one is
                            granted. The history is kept.</template
                        >
                        <template v-else
                            >This permanently deletes the tenant and all its
                            data. This cannot be undone.</template
                        >
                    </p>
                    <div v-if="modal.type !== 'delete'" class="mt-4">
                        <label class="label"
                            >Reason
                            {{
                                modal.type === "suspend"
                                    ? "(required)"
                                    : "(optional)"
                            }}</label
                        >
                        <textarea
                            v-model="modal.reason"
                            rows="2"
                            class="input !h-auto"
                        ></textarea>
                    </div>
                    <div class="mt-6 flex flex-wrap justify-end gap-2">
                        <button class="btn-ghost" @click="modal.open = false">
                            Cancel
                        </button>
                        <button
                            class="btn-destructive"
                            :disabled="
                                modal.type === 'suspend' && !modal.reason.trim()
                            "
                            @click="confirmModal"
                        >
                            Confirm
                        </button>
                    </div>
                </div>
            </div>

            <!-- New subscription -->
            <div
                v-if="planDialog.open"
                class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center"
            >
                <div
                    class="fixed inset-0 bg-black/50"
                    @click="planDialog.open = false"
                ></div>
                <div
                    class="card relative z-10 sm:max-h-[calc(100svh-2rem)] w-full max-w-md sm:overflow-y-auto space-y-4"
                >
                    <div>
                        <h2 class="text-lg font-semibold text-foreground">
                            New subscription
                        </h2>
                        <p class="text-sm text-muted-foreground">
                            Pick a plan and a period. The current subscription
                            is retired and kept as history.
                        </p>
                    </div>
                    <div>
                        <label class="label">Plan</label>
                        <SearchableSelect
                            v-model="planForm.plan_id"
                            :options="planOptions"
                            :clearable="false"
                            placeholder="Choose a plan…"
                        />
                    </div>
                    <div>
                        <label class="label">Period</label>
                        <div class="grid grid-cols-3 gap-2">
                            <button
                                v-for="c in ['monthly', 'yearly', 'custom']"
                                :key="c"
                                type="button"
                                class="rounded-lg border px-3 py-2 text-sm font-medium"
                                :class="
                                    planForm.billing_cycle === c
                                        ? 'border-primary bg-primary/5 text-primary'
                                        : 'hover:bg-muted'
                                "
                                @click="planForm.billing_cycle = c"
                            >
                                {{ CYCLE_LABEL[c].replace(" period", "") }}
                            </button>
                        </div>
                    </div>
                    <div
                        v-if="planForm.billing_cycle === 'custom'"
                        class="grid gap-3 sm:grid-cols-3"
                    >
                        <div>
                            <label class="label">Starts</label
                            ><DatePicker
                                v-model="planForm.starts_at"
                                :clearable="false"
                            />
                        </div>
                        <div>
                            <label class="label">Ends</label
                            ><DatePicker
                                v-model="planForm.ends_at"
                                :min="planForm.starts_at"
                                :clearable="false"
                            />
                        </div>
                        <div>
                            <label class="label">Price (Rs)</label
                            ><NumberInput
                                v-model="planForm.price_rs"
                                min="0"
                                :placeholder="
                                    dialogPlan
                                        ? String(dialogPlan.price / 100)
                                        : ''
                                "
                            />
                        </div>
                    </div>
                    <div class="divide-y rounded-lg border">
                        <div
                            class="flex items-center justify-between gap-4 px-4 py-2.5"
                        >
                            <div class="text-sm">
                                <p class="font-medium">
                                    Start with the free trial
                                </p>
                                <p class="text-xs text-muted-foreground">
                                    {{
                                        dialogPlan?.has_trial
                                            ? `${dialogPlan.trial_days} days first`
                                            : "This plan has no trial"
                                    }}
                                </p>
                            </div>
                            <ToggleSwitch
                                v-model="planForm.with_trial"
                                :disabled="!dialogPlan?.has_trial"
                                label="Trial"
                            />
                        </div>
                        <div
                            class="flex items-center justify-between gap-4 px-4 py-2.5"
                        >
                            <div class="text-sm">
                                <p class="font-medium">Paid period</p>
                                <p class="text-xs text-muted-foreground">
                                    {{
                                        planForm.with_trial
                                            ? "Follows the trial"
                                            : "Starts now"
                                    }}
                                </p>
                            </div>
                            <ToggleSwitch
                                v-model="planForm.with_paid"
                                label="Paid period"
                            />
                        </div>
                    </div>
                    <div
                        v-if="dialogPlan"
                        class="rounded-lg bg-muted/50 px-3 py-2 text-sm"
                    >
                        <span class="font-medium">{{ dialogPlan.name }}</span>
                        <span class="text-muted-foreground">
                            ·
                            {{
                                planForm.with_paid
                                    ? `${dialogPrice} / ${CYCLE_LABEL[planForm.billing_cycle]?.toLowerCase()}`
                                    : "trial only, nothing charged"
                            }}</span
                        >
                    </div>
                    <div class="flex flex-wrap justify-end gap-2">
                        <button
                            class="btn-ghost"
                            @click="planDialog.open = false"
                        >
                            Cancel
                        </button>
                        <button
                            class="btn-primary"
                            :disabled="busy || !planDialogValid"
                            @click="createSubscription"
                        >
                            <Loader2 v-if="busy" class="size-4 animate-spin" />
                            Create subscription
                        </button>
                    </div>
                </div>
            </div>

            <!-- Renew -->
            <div
                v-if="renewDialog.open"
                class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center"
            >
                <div
                    class="fixed inset-0 bg-black/50"
                    @click="renewDialog.open = false"
                ></div>
                <div
                    class="card relative z-10 sm:max-h-[calc(100svh-2rem)] w-full max-w-sm sm:overflow-y-auto space-y-4"
                >
                    <div>
                        <h2 class="text-lg font-semibold text-foreground">
                            Renew {{ sub?.plan?.name }}
                        </h2>
                        <p class="text-sm text-muted-foreground">
                            A fresh paid period on the same plan, starting
                            {{ renewFrom }}. Renewing early does not lose any
                            days.
                        </p>
                    </div>
                    <div class="grid grid-cols-2 gap-2">
                        <button
                            v-for="c in ['monthly', 'yearly']"
                            :key="c"
                            type="button"
                            class="rounded-lg border px-3 py-2 text-sm font-medium"
                            :class="
                                renewDialog.billing_cycle === c
                                    ? 'border-primary bg-primary/5 text-primary'
                                    : 'hover:bg-muted'
                            "
                            @click="renewDialog.billing_cycle = c"
                        >
                            {{ CYCLE_LABEL[c] }}
                        </button>
                    </div>
                    <p class="rounded-lg bg-muted/50 px-3 py-2 text-sm">
                        <span class="font-medium">{{ renewPrice }}</span>
                        <span class="text-muted-foreground"
                            >— an invoice is issued for it.</span
                        >
                    </p>
                    <div class="flex flex-wrap justify-end gap-2">
                        <button
                            class="btn-ghost"
                            @click="renewDialog.open = false"
                        >
                            Cancel
                        </button>
                        <button
                            class="btn-primary"
                            :disabled="busy"
                            @click="renew"
                        >
                            <Loader2
                                v-if="busy"
                                class="size-4 animate-spin"
                            /><RefreshCw v-else class="size-4" /> Renew
                        </button>
                    </div>
                </div>
            </div>

            <!-- Extend trial -->
            <div
                v-if="extendDialog.open"
                class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center"
            >
                <div
                    class="fixed inset-0 bg-black/50"
                    @click="extendDialog.open = false"
                ></div>
                <div
                    class="card relative z-10 sm:max-h-[calc(100svh-2rem)] w-full max-w-sm sm:overflow-y-auto space-y-4"
                >
                    <div>
                        <h2 class="text-lg font-semibold text-foreground">
                            Extend the trial
                        </h2>
                        <p class="text-sm text-muted-foreground">
                            Added to the current trial end, or to today if it
                            has already ended.
                        </p>
                    </div>
                    <div class="flex flex-wrap items-center gap-2">
                        <NumberInput
                            v-model="extendDialog.days"
                            min="1"
                            max="365"
                            class="w-28"
                        />
                        <span class="text-sm text-muted-foreground">days</span>
                        <div class="flex gap-1 sm:ml-auto">
                            <button
                                v-for="d in [7, 14, 30]"
                                :key="d"
                                type="button"
                                class="btn-outline !h-8 !px-2 !text-xs"
                                @click="extendDialog.days = d"
                            >
                                +{{ d }}
                            </button>
                        </div>
                    </div>
                    <div class="flex flex-wrap justify-end gap-2">
                        <button
                            class="btn-ghost"
                            @click="extendDialog.open = false"
                        >
                            Cancel
                        </button>
                        <button
                            class="btn-primary"
                            :disabled="busy || !(extendDialog.days > 0)"
                            @click="extend"
                        >
                            <Loader2
                                v-if="busy"
                                class="size-4 animate-spin"
                            /><CalendarPlus v-else class="size-4" /> Extend
                        </button>
                    </div>
                </div>
            </div>
        </teleport>
    </div>
</template>
