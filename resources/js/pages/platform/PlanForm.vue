<script setup>
import { ref, computed, onMounted, watch } from 'vue';
import { useRouter, useRoute } from 'vue-router';
import { PlatformApi } from '@/lib/platform';
import { useMoney } from '@/composables/useMoney';
import FormSection from '@/components/FormSection.vue';
import NumberInput from '@/components/NumberInput.vue';
import ToggleSwitch from '@/components/ToggleSwitch.vue';
import { ArrowLeft, Save, Lock, Check, Loader2 } from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

const router = useRouter();
const route = useRoute();
const { toPaisa, toRupees, format } = useMoney();

// Every plan states its own ceilings; each starts at a sensible figure and
// the switch beside it makes that one unlimited.
const LIMITS = [
    { key: 'max_branches', label: 'Branches', hint: 'Outlets the restaurant may run', start: 1 },
    { key: 'max_users', label: 'Users', hint: 'Staff logins', start: 5 },
    { key: 'max_terminals', label: 'Terminals', hint: 'Drawers open at the same time', start: 2 },
];

const planId = computed(() => route.params.id || null);
const isEdit = computed(() => !!planId.value);

const loading = ref(false);
const saving = ref(false);
const error = autoHideRef('');
const modules = ref([]);

const form = ref({
    name: '',
    slug: '',
    description: '',
    price_rupees: 0,
    price_yearly_rupees: 0,
    has_trial: true,
    trial_days: 14,
    is_active: true,
    is_public: true,
    is_popular: false,
    sort_order: 0,
    limits: Object.fromEntries(LIMITS.map((l) => [l.key, l.start])),
    unlimited: Object.fromEntries(LIMITS.map((l) => [l.key, false])),
    modules: [],
});

// Auto-generate the slug from the name until the user edits it manually.
let slugTouched = false;
const slugify = (t) =>
    t.toLowerCase().trim().replace(/[^\w\s-]/g, '').replace(/[\s_-]+/g, '-').replace(/^-+|-+$/g, '');
watch(
    () => form.value.name,
    (name) => {
        if (!slugTouched && !isEdit.value) form.value.slug = slugify(name);
    },
);
function onSlugInput() {
    slugTouched = true;
}

// The yearly price follows twelve months of the monthly one until it is
// typed over — a discount for paying up front is simply a smaller number.
let yearlyTouched = false;
watch(
    () => form.value.price_rupees,
    (monthly) => {
        if (!yearlyTouched) form.value.price_yearly_rupees = Math.round((Number(monthly) || 0) * 12 * 100) / 100;
    },
);

const coreModules = computed(() => modules.value.filter((m) => m.is_core));
const optionalModules = computed(() => modules.value.filter((m) => !m.is_core));
const yearlySaving = computed(() => {
    const full = (Number(form.value.price_rupees) || 0) * 12;
    const yearly = Number(form.value.price_yearly_rupees) || 0;
    return full > 0 && yearly < full ? Math.round(((full - yearly) / full) * 100) : 0;
});

function toggleModule(slug) {
    const i = form.value.modules.indexOf(slug);
    if (i >= 0) form.value.modules.splice(i, 1);
    else form.value.modules.push(slug);
}

onMounted(async () => {
    loading.value = true;
    error.value = '';
    try {
        const [mods, plan] = await Promise.all([
            PlatformApi.listModules(),
            isEdit.value ? PlatformApi.getPlan(planId.value) : Promise.resolve(null),
        ]);
        modules.value = mods;
        if (plan) {
            yearlyTouched = true;
            form.value = {
                name: plan.name,
                slug: plan.slug,
                description: plan.description || '',
                price_rupees: toRupees(plan.price),
                price_yearly_rupees: toRupees(plan.price_yearly),
                has_trial: plan.has_trial,
                trial_days: plan.trial_days,
                is_active: plan.is_active,
                is_public: plan.is_public,
                is_popular: plan.is_popular,
                sort_order: plan.sort_order,
                limits: Object.fromEntries(LIMITS.map((l) => [l.key, plan.limits?.[l.key] ?? l.start])),
                unlimited: Object.fromEntries(LIMITS.map((l) => [l.key, plan.limits?.[l.key] === null])),
                modules: [...(plan.modules || [])],
            };
        }
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load the plan and its modules.';
    } finally {
        loading.value = false;
    }
});

async function submit() {
    error.value = '';
    const blank = LIMITS.find((l) => !form.value.unlimited[l.key] && (form.value.limits[l.key] === '' || form.value.limits[l.key] === null || form.value.limits[l.key] === undefined));
    if (blank) {
        error.value = `Enter a ${blank.label.toLowerCase()} limit of 1 or more, or switch on Unlimited.`;
        return;
    }

    saving.value = true;
    const payload = {
        name: form.value.name,
        slug: form.value.slug || null,
        description: form.value.description || null,
        price: toPaisa(form.value.price_rupees),
        price_yearly: toPaisa(form.value.price_yearly_rupees),
        has_trial: form.value.has_trial,
        trial_days: form.value.has_trial ? Number(form.value.trial_days) || 0 : 0,
        is_active: form.value.is_active,
        is_public: form.value.is_public,
        is_popular: form.value.is_popular,
        sort_order: Number(form.value.sort_order) || 0,
        limits: Object.fromEntries(
            LIMITS.map((l) => [l.key, form.value.unlimited[l.key] ? null : Number(form.value.limits[l.key])]),
        ),
        modules: form.value.modules,
    };
    try {
        if (isEdit.value) await PlatformApi.updatePlan(planId.value, payload);
        else await PlatformApi.createPlan(payload);
        router.push({ name: 'platform.plans' });
    } catch (e) {
        error.value = Object.values(e.response?.data?.errors || {})[0]?.[0] || e.response?.data?.message || 'Failed to save plan.';
    } finally {
        saving.value = false;
    }
}
</script>

<template>
    <div>
        <div class="mb-6 flex flex-wrap items-center justify-between gap-3">
            <div class="flex items-center gap-3">
                <button class="btn-ghost !h-9 !w-9 !px-0" @click="router.push({ name: 'platform.plans' })">
                    <ArrowLeft class="size-4" />
                </button>
                <div>
                    <h1 class="text-2xl font-semibold tracking-tight">{{ isEdit ? form.name || 'Edit plan' : 'New plan' }}</h1>
                    <p class="text-sm text-muted-foreground">Price, trial, and the modules a restaurant on this plan gets</p>
                </div>
            </div>
            <div class="flex items-center gap-2">
                <button type="button" class="btn-ghost" @click="router.push({ name: 'platform.plans' })">Cancel</button>
                <button type="button" class="btn-primary" :disabled="saving || !form.name.trim()" @click="submit">
                    <Loader2 v-if="saving" class="size-4 animate-spin" /><Save v-else class="size-4" />
                    {{ saving ? 'Saving…' : isEdit ? 'Save changes' : 'Create plan' }}
                </button>
            </div>
        </div>

        <p v-if="error" class="mb-4 rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive">{{ error }}</p>
        <p v-if="loading" class="text-muted-foreground">Loading…</p>

        <form v-else class="grid gap-6 lg:grid-cols-3" @submit.prevent="submit">
            <div class="space-y-6 lg:col-span-2">
                <FormSection title="Plan" description="What it is called and what it costs">
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <label class="label">Name</label>
                            <input v-model="form.name" class="input" placeholder="Professional" />
                        </div>
                        <div>
                            <label class="label">Slug</label>
                            <input v-model="form.slug" class="input font-mono" placeholder="auto-generated" @input="onSlugInput" />
                        </div>
                    </div>
                    <div>
                        <label class="label">Description</label>
                        <textarea v-model="form.description" rows="2" class="input !h-auto" placeholder="Best for growing restaurants…"></textarea>
                    </div>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <label class="label">Monthly price</label>
                            <div class="relative">
                                <span class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-sm text-muted-foreground">Rs</span>
                                <NumberInput v-model="form.price_rupees" min="0" step="0.01" class="!pl-9" />
                            </div>
                        </div>
                        <div>
                            <label class="label">
                                Yearly price
                                <span v-if="yearlySaving" class="ml-1 text-xs font-normal text-emerald-600">{{ yearlySaving }}% off paying up front</span>
                            </label>
                            <div class="relative">
                                <span class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-sm text-muted-foreground">Rs</span>
                                <NumberInput v-model="form.price_yearly_rupees" min="0" step="0.01" class="!pl-9" @input="yearlyTouched = true" />
                            </div>
                        </div>
                    </div>

                    <div class="flex flex-wrap items-center justify-between gap-3 rounded-lg border px-4 py-3">
                        <div class="min-w-0 flex-1 basis-56 text-sm">
                            <p class="font-medium text-foreground">Free trial</p>
                            <p class="text-xs text-muted-foreground">Offered when a tenant is created on this plan. The admin decides per tenant whether to grant it.</p>
                        </div>
                        <div class="flex items-center gap-3">
                            <div v-if="form.has_trial" class="flex items-center gap-1.5">
                                <NumberInput v-model="form.trial_days" min="1" max="365" step="1" class="!h-8 w-20" />
                                <span class="text-sm text-muted-foreground">days</span>
                            </div>
                            <ToggleSwitch v-model="form.has_trial" label="Free trial" />
                        </div>
                    </div>
                </FormSection>

                <FormSection title="Modules" description="What a restaurant on this plan can open. Core modules come with every plan.">
                    <div class="flex flex-wrap gap-2">
                        <span v-for="m in coreModules" :key="m.slug" class="inline-flex items-center gap-1.5 rounded-full border bg-muted px-3 py-1 text-xs font-medium text-muted-foreground">
                            <Lock class="size-3" /> {{ m.name }}
                        </span>
                    </div>
                    <div class="grid gap-2 sm:grid-cols-2">
                        <button
                            v-for="m in optionalModules"
                            :key="m.slug"
                            type="button"
                            class="flex items-start gap-3 rounded-lg border p-3 text-left transition-colors"
                            :class="form.modules.includes(m.slug) ? 'border-primary/50 bg-primary/5' : 'hover:bg-muted/50'"
                            @click="toggleModule(m.slug)"
                        >
                            <span
                                class="mt-0.5 flex size-5 shrink-0 items-center justify-center rounded border"
                                :class="form.modules.includes(m.slug) ? 'border-primary bg-primary text-primary-foreground' : 'border-input'"
                            >
                                <Check v-if="form.modules.includes(m.slug)" class="size-3.5" />
                            </span>
                            <span class="min-w-0">
                                <span class="block text-sm font-medium text-foreground">{{ m.name }}</span>
                                <span class="block text-xs text-muted-foreground">{{ m.description }}</span>
                            </span>
                        </button>
                    </div>
                    <p class="text-xs text-muted-foreground">
                        {{ form.modules.length }} optional module{{ form.modules.length === 1 ? '' : 's' }} + {{ coreModules.length }} core.
                    </p>
                </FormSection>

                <FormSection title="Limits" description="The ceilings on this plan. Each is enforced when a tenant tries to add one more.">
                    <div class="grid gap-4 sm:grid-cols-3">
                        <div v-for="l in LIMITS" :key="l.key" class="rounded-lg border p-3">
                            <div class="flex items-center justify-between gap-2">
                                <label class="label !mb-0">{{ l.label }}</label>
                                <label class="flex items-center gap-1.5 text-xs text-muted-foreground">
                                    Unlimited <ToggleSwitch v-model="form.unlimited[l.key]" :label="`Unlimited ${l.label}`" />
                                </label>
                            </div>
                            <NumberInput v-model="form.limits[l.key]" min="1" step="1" class="mt-2" :disabled="form.unlimited[l.key]" :placeholder="form.unlimited[l.key] ? '∞' : ''" />
                            <p class="mt-1 text-xs text-muted-foreground">{{ l.hint }}</p>
                        </div>
                    </div>
                </FormSection>
            </div>

            <div class="space-y-6">
                <FormSection title="Visibility">
                    <div class="divide-y rounded-lg border">
                        <div class="flex items-center justify-between gap-4 px-4 py-3">
                            <div class="text-sm"><p class="font-medium text-foreground">Active</p><p class="text-xs text-muted-foreground">Can be assigned to tenants.</p></div>
                            <ToggleSwitch v-model="form.is_active" label="Active" />
                        </div>
                        <div class="flex items-center justify-between gap-4 px-4 py-3">
                            <div class="text-sm"><p class="font-medium text-foreground">Public</p><p class="text-xs text-muted-foreground">Shown on pricing pages.</p></div>
                            <ToggleSwitch v-model="form.is_public" label="Public" />
                        </div>
                        <div class="flex items-center justify-between gap-4 px-4 py-3">
                            <div class="text-sm"><p class="font-medium text-foreground">Most popular</p><p class="text-xs text-muted-foreground">Highlighted among the plans.</p></div>
                            <ToggleSwitch v-model="form.is_popular" label="Most popular" />
                        </div>
                    </div>
                    <div>
                        <label class="label">Sort order</label>
                        <NumberInput v-model="form.sort_order" min="0" step="1" />
                    </div>
                </FormSection>

                <FormSection title="Summary">
                    <dl class="space-y-2 text-sm">
                        <div class="flex justify-between"><dt class="text-muted-foreground">Monthly</dt><dd class="font-medium">{{ format(toPaisa(form.price_rupees || 0)) }}</dd></div>
                        <div class="flex justify-between"><dt class="text-muted-foreground">Yearly</dt><dd class="font-medium">{{ format(toPaisa(form.price_yearly_rupees || 0)) }}</dd></div>
                        <div class="flex justify-between"><dt class="text-muted-foreground">Trial</dt><dd class="font-medium">{{ form.has_trial ? `${form.trial_days} days` : 'None' }}</dd></div>
                        <div class="flex justify-between"><dt class="text-muted-foreground">Modules</dt><dd class="font-medium">{{ form.modules.length + coreModules.length }}</dd></div>
                        <div v-for="l in LIMITS" :key="l.key" class="flex justify-between"><dt class="text-muted-foreground">{{ l.label }}</dt><dd class="font-medium">{{ form.unlimited[l.key] ? 'Unlimited' : form.limits[l.key] }}</dd></div>
                    </dl>
                </FormSection>
            </div>
        </form>
    </div>
</template>
