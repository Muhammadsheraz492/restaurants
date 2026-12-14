<script setup>
import { ref, computed, onMounted, watch } from 'vue';
import { useRouter } from 'vue-router';
import { PlatformApi } from '@/lib/platform';
import FormSection from '@/components/FormSection.vue';
import ToggleSwitch from '@/components/ToggleSwitch.vue';
import SearchableSelect from '@/components/SearchableSelect.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import { isStrongPassword } from '@/lib/passwordRules';
import { ArrowLeft, Save, Loader2, Check, Lock } from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

const router = useRouter();
const saving = ref(false);
const error = autoHideRef('');
const plans = ref([]);
const modules = ref([]);
const form = ref({
    name: '',
    slug: '',
    admin_name: 'Administrator',
    admin_email: '',
    admin_password: '',
    plan_id: '',
    billing_cycle: 'monthly',
    with_trial: true,
    with_paid: false,
});

onMounted(async () => {
    try {
        [plans.value, modules.value] = await Promise.all([PlatformApi.listPlans(), PlatformApi.listModules()]);
        const first = plans.value.find((p) => p.is_active);
        if (first) form.value.plan_id = first.id;
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load plans and modules.';
    }
});

const selectedPlan = computed(() => plans.value.find((p) => String(p.id) === String(form.value.plan_id)) || null);
const planOptions = computed(() => plans.value.filter((p) => p.is_active).map((p) => ({
    value: p.id,
    label: p.name,
    hint: `${p.price_formatted}/mo · ${p.price_yearly_formatted}/yr`,
})));
const moduleName = computed(() => Object.fromEntries(modules.value.map((m) => [m.slug, m])));
const planModules = computed(() => (selectedPlan.value?.module_slugs || []).map((s) => moduleName.value[s]).filter(Boolean));

// A plan without a trial cannot start with one; a trial-less grant must be
// paid, otherwise the tenant would have nothing.
watch(selectedPlan, (p) => {
    if (!p) return;
    if (!p.has_trial) {
        form.value.with_trial = false;
        form.value.with_paid = true;
    } else {
        form.value.with_trial = true;
    }
});
watch(() => form.value.with_trial, (on) => {
    if (!on) form.value.with_paid = true;
});

const price = computed(() => {
    if (!selectedPlan.value) return '';
    return form.value.billing_cycle === 'yearly' ? selectedPlan.value.price_yearly_formatted : selectedPlan.value.price_formatted;
});

/** What the tenant gets, in one sentence. */
const grantSummary = computed(() => {
    const p = selectedPlan.value;
    if (!p) return 'Pick a plan — a restaurant is never created without one.';
    const trial = form.value.with_trial ? `${p.trial_days}-day free trial` : '';
    const paid = form.value.with_paid ? `${form.value.billing_cycle === 'yearly' ? 'one year' : 'one month'} paid (${price.value})` : '';
    if (trial && paid) return `${trial}, then ${paid} — the paid period starts when the trial ends.`;
    if (trial) return `${trial} only. It expires when the trial ends unless a subscription is granted.`;
    return `${paid.charAt(0).toUpperCase()}${paid.slice(1)} starting today.`;
});

async function submit() {
    saving.value = true;
    error.value = '';
    try {
        const payload = {
            name: form.value.name,
            admin_name: form.value.admin_name,
            admin_email: form.value.admin_email,
            admin_password: form.value.admin_password,
        };
        if (form.value.slug) payload.slug = form.value.slug;
        Object.assign(payload, {
            plan_id: form.value.plan_id,
            billing_cycle: form.value.billing_cycle,
            with_trial: form.value.with_trial,
            with_paid: form.value.with_paid,
        });
        const tenant = await PlatformApi.createTenant(payload);
        router.push({ name: 'platform.tenant', params: { id: tenant.id } });
    } catch (e) {
        error.value = Object.values(e.response?.data?.errors || {})[0]?.[0] || e.response?.data?.message || 'Failed to create tenant.';
    } finally {
        saving.value = false;
    }
}
</script>

<template>
    <div>
        <div class="mb-6 flex flex-wrap items-center justify-between gap-3">
            <div class="flex items-center gap-3">
                <button class="btn-ghost !h-9 !w-9 !px-0" @click="router.push({ name: 'platform.tenants' })">
                    <ArrowLeft class="size-4" />
                </button>
                <div>
                    <h1 class="text-2xl font-semibold tracking-tight">New tenant</h1>
                    <p class="text-sm text-muted-foreground">Provision a restaurant, its first admin and its subscription</p>
                </div>
            </div>
            <div class="flex items-center gap-2">
                <button type="button" class="btn-ghost" @click="router.push({ name: 'platform.tenants' })">Cancel</button>
                <button type="button" class="btn-primary" :disabled="saving || !form.name.trim() || !form.admin_email || !isStrongPassword(form.admin_password) || !form.plan_id || (!form.with_trial && !form.with_paid)" @click="submit">
                    <Loader2 v-if="saving" class="size-4 animate-spin" /><Save v-else class="size-4" />
                    {{ saving ? 'Creating…' : 'Create tenant' }}
                </button>
            </div>
        </div>

        <p v-if="error" class="mb-4 rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive">{{ error }}</p>

        <form class="grid gap-6 lg:grid-cols-3" @submit.prevent="submit">
            <div class="space-y-6 lg:col-span-2">
                <FormSection title="Restaurant" description="The business being set up">
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <label class="label">Business name</label>
                            <input v-model="form.name" class="input" placeholder="Demo Restaurant" />
                        </div>
                        <div>
                            <label class="label">Slug (optional)</label>
                            <input v-model="form.slug" class="input font-mono" placeholder="auto-generated" />
                        </div>
                    </div>
                </FormSection>

                <FormSection title="Subscription" description="The plan, the period, and whether it starts with a trial">
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <label class="label">Plan *</label>
                            <SearchableSelect v-model="form.plan_id" :options="planOptions" :clearable="false" placeholder="Choose a plan…" />
                        </div>
                        <div v-if="selectedPlan">
                            <label class="label">Period</label>
                            <div class="grid grid-cols-2 gap-2">
                                <button
                                    v-for="c in ['monthly', 'yearly']"
                                    :key="c"
                                    type="button"
                                    class="rounded-lg border px-3 py-2 text-sm font-medium transition-colors"
                                    :class="form.billing_cycle === c ? 'border-primary bg-primary/5 text-primary' : 'hover:bg-muted'"
                                    @click="form.billing_cycle = c"
                                >
                                    {{ c === 'monthly' ? 'Monthly' : 'Yearly' }}
                                    <span class="block text-xs font-normal text-muted-foreground">{{ c === 'monthly' ? selectedPlan.price_formatted : selectedPlan.price_yearly_formatted }}</span>
                                </button>
                            </div>
                        </div>

                    </div>

                    <div v-if="selectedPlan" class="divide-y rounded-lg border">
                        <div class="flex items-center justify-between gap-4 px-4 py-3">
                            <div class="text-sm">
                                <p class="font-medium text-foreground">Start with the free trial</p>
                                <p class="text-xs text-muted-foreground">
                                    {{ selectedPlan.has_trial ? `${selectedPlan.trial_days} days on the plan, nothing charged.` : 'This plan does not offer a trial.' }}
                                </p>
                            </div>
                            <ToggleSwitch v-model="form.with_trial" :disabled="!selectedPlan.has_trial" label="Start with trial" />
                        </div>
                        <div class="flex items-center justify-between gap-4 px-4 py-3">
                            <div class="text-sm">
                                <p class="font-medium text-foreground">Grant a paid period</p>
                                <p class="text-xs text-muted-foreground">
                                    {{ form.with_trial ? 'Follows straight on from the trial. Off means the trial simply runs out.' : 'Required when there is no trial.' }}
                                </p>
                            </div>
                            <ToggleSwitch v-model="form.with_paid" :disabled="!form.with_trial" label="Paid period" />
                        </div>
                    </div>

                    <p class="rounded-lg bg-muted/50 px-3 py-2 text-sm text-muted-foreground">{{ grantSummary }}</p>
                </FormSection>

                <FormSection title="Administrator" description="The first user who can sign in">
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <label class="label">Name</label>
                            <input v-model="form.admin_name" class="input" />
                        </div>
                        <div>
                            <label class="label">Email</label>
                            <input v-model="form.admin_email" type="email" class="input" placeholder="admin@business.com" />
                        </div>
                        <div class="sm:col-span-2">
                            <label class="label">Password</label>
                            <PasswordInput v-model="form.admin_password" id="admin_password" autocomplete="new-password" strength />
                        </div>
                    </div>
                </FormSection>
            </div>

            <div class="space-y-6">
                <FormSection title="Modules" :description="selectedPlan ? `What ${selectedPlan.name} includes` : 'Pick a plan to see its modules'">
                    <div v-if="selectedPlan" class="space-y-1.5">
                        <div v-for="m in planModules" :key="m.slug" class="flex items-center gap-2 text-sm">
                            <Lock v-if="m.is_core" class="size-3.5 text-muted-foreground" />
                            <Check v-else class="size-3.5 text-emerald-600" />
                            <span>{{ m.name }}</span>
                        </div>
                    </div>
                    <p v-else class="text-sm text-muted-foreground">Pick a plan to see what the tenant will be able to open.</p>
                </FormSection>
            </div>
        </form>
    </div>
</template>
