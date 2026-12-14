<script setup>
import { computed, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { HrApi } from '@/lib/admin';
import { useAuthStore } from '@/stores/auth';
import NumberInput from '@/components/NumberInput.vue';
import ToggleSwitch from '@/components/ToggleSwitch.vue';
import { ArrowLeft, CalendarDays, Info, Loader2, Save, SlidersHorizontal } from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

/**
 * How payroll turns attendance, commission and advances into a payslip. A
 * salary structure says what someone is paid; this says how the period is
 * divided up and which days are paid for.
 */

const router = useRouter();
const auth = useAuthStore();
const canEdit = computed(() => auth.can('hr.payroll.settings'));
const activeBranchLabel = computed(() => {
    const id = auth.user?.current_branch_id;
    if (id !== null && id !== undefined) {
        return auth.user?.branches?.find((branch) => String(branch.id) === String(id))?.name || 'Current branch';
    }
    return 'All branches';
});

const form = ref(null);
const loading = ref(true);
const busy = ref(false);
const error = autoHideRef('');
const notice = autoHideRef('');

onMounted(async () => {
    try {
        form.value = await HrApi.payrollSettings();
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load the settings.';
    } finally {
        loading.value = false;
    }
});

async function save() {
    busy.value = true;
    error.value = '';
    notice.value = '';
    try {
        const res = await HrApi.savePayrollSettings({
            working_days_per_month: Number(form.value.working_days_per_month),
            working_hours_per_day: Number(form.value.working_hours_per_day),
            overtime_multiplier: Number(form.value.overtime_multiplier),
            pay_overtime: form.value.pay_overtime,
            pay_leave_days: form.value.pay_leave_days,
            pay_day_off_days: form.value.pay_day_off_days,
            recover_advances: form.value.recover_advances,
            auto_advance: form.value.auto_advance,
            post_on_approval: form.value.post_on_approval,
        });
        form.value = res.data;
        notice.value = res.message;
    } catch (e) {
        error.value =
            Object.values(e.response?.data?.errors || {})[0]?.[0] ||
            e.response?.data?.message ||
            'Could not save the settings.';
    } finally {
        busy.value = false;
    }
}

const rules = [
    {
        key: 'pay_overtime',
        label: 'Pay overtime',
        on: 'Overtime hours are paid at the hour rate times the multiplier.',
        off: 'Overtime hours are recorded but not paid.',
    },
    {
        key: 'pay_leave_days',
        label: 'Pay leave days',
        on: 'A day marked Leave counts as a full paid day.',
        off: 'Leave is unpaid — it costs a day of the salary.',
    },
    {
        key: 'pay_day_off_days',
        label: 'Pay rostered days off',
        on: 'A rostered day off counts as a full paid day.',
        off: 'A day off is unpaid — right for staff paid only for days worked.',
    },
    {
        key: 'recover_advances',
        label: 'Recover advances',
        on: 'Outstanding advances are taken back from the payslip, oldest first, never below zero.',
        off: 'Advances are left alone and recovered by hand.',
    },
    {
        key: 'auto_advance',
        label: 'Carry a shortfall forward',
        on: 'A payslip whose deductions exceed the pay becomes an advance and comes out of the next run.',
        off: 'The shortfall is dropped: the payslip is simply zero.',
    },
    {
        key: 'post_on_approval',
        label: 'Book the cost at approval',
        on: 'Approving writes the expense against Wages Payable; paying then settles that debt.',
        off: 'Nothing reaches the books until the run is marked paid, and then one entry does the lot.',
    },
];
</script>

<template>
    <div class="space-y-6">
        <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <div class="flex min-w-0 items-start gap-3">
                <button class="btn-outline !h-9 !w-9 shrink-0 !px-0" aria-label="Back to payroll" @click="router.push({ name: 'hr.payroll' })">
                    <ArrowLeft class="size-4" />
                </button>
                <div class="min-w-0">
                    <h1 class="text-2xl font-semibold tracking-tight">Payroll settings</h1>
                    <p class="text-sm text-muted-foreground">How a period is divided up, and which days and extras are paid</p>
                    <p class="text-xs text-muted-foreground">Editing {{ activeBranchLabel }}. Branch settings override tenant defaults.</p>
                </div>
            </div>
            <button v-if="canEdit && form" class="btn-primary !h-9 justify-center" :disabled="busy" @click="save">
                <Loader2 v-if="busy" class="size-4 animate-spin" /><Save v-else class="size-4" /> Save settings
            </button>
        </div>

        <div v-if="loading" class="flex items-center gap-2 text-sm text-muted-foreground"><Loader2 class="size-4 animate-spin" /> Loading…</div>
        <p v-if="notice" class="rounded-lg border border-primary/30 bg-primary/5 px-4 py-2.5 text-sm text-primary">{{ notice }}</p>
        <p v-if="error" class="rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive">{{ error }}</p>

        <div v-if="form" class="grid gap-4 lg:grid-cols-3">
            <div class="space-y-4 lg:col-span-2">
                <section class="card !p-0">
                    <header class="border-b px-4 py-3">
                        <h2 class="flex items-center gap-2 text-base font-semibold">
                            <CalendarDays class="size-4 text-muted-foreground" /> The working month
                        </h2>
                        <p class="text-xs text-muted-foreground">What a monthly salary is divided by to reach a day rate and an hour rate.</p>
                    </header>
                    <div class="grid gap-4 p-4 sm:grid-cols-3">
                        <div>
                            <label class="label">Working days / month</label>
                            <NumberInput v-model="form.working_days_per_month" min="1" max="31" step="1" :disabled="!canEdit" />
                            <p class="field-hint">A day of unpaid absence costs a {{ form.working_days_per_month }}th of the salary.</p>
                        </div>
                        <div>
                            <label class="label">Working hours / day</label>
                            <NumberInput v-model="form.working_hours_per_day" min="1" max="24" step="0.5" :disabled="!canEdit" />
                            <p class="field-hint">Divides the day rate to reach the hour rate used for overtime.</p>
                        </div>
                        <div>
                            <label class="label">Overtime multiplier</label>
                            <NumberInput v-model="form.overtime_multiplier" min="1" max="5" step="0.25" :disabled="!canEdit" />
                            <p class="field-hint">An overtime hour is paid at {{ form.overtime_multiplier }}× the normal hour.</p>
                        </div>
                    </div>
                </section>

                <section class="card !p-0">
                    <header class="border-b px-4 py-3">
                        <h2 class="flex items-center gap-2 text-base font-semibold">
                            <SlidersHorizontal class="size-4 text-muted-foreground" /> What gets paid
                        </h2>
                        <p class="text-xs text-muted-foreground">Applies to every pay type and every salary type.</p>
                    </header>
                    <div class="divide-y">
                        <div v-for="r in rules" :key="r.key" class="flex items-center justify-between gap-4 px-4 py-3">
                            <div class="min-w-0">
                                <p class="text-sm font-medium text-foreground">{{ r.label }}</p>
                                <p class="text-xs text-muted-foreground">{{ form[r.key] ? r.on : r.off }}</p>
                            </div>
                            <ToggleSwitch v-model="form[r.key]" :label="r.label" :disabled="!canEdit" />
                        </div>
                    </div>
                </section>

                <p v-if="canEdit" class="rounded-lg border bg-muted/30 px-3 py-2.5 text-xs text-muted-foreground">
                    Saving changes how runs are calculated <span class="font-medium text-foreground">from now on</span>. A run that has
                    already been approved keeps exactly the figures it was approved with; a draft picks the new settings up the next time
                    it is recalculated.
                </p>
            </div>

            <section class="card space-y-3 !p-4 lg:self-start">
                <h2 class="flex items-center gap-2 text-base font-semibold"><Info class="size-4 text-muted-foreground" /> How a payslip adds up</h2>
                <ul class="space-y-2 text-sm text-muted-foreground">
                    <li><span class="font-medium text-foreground">Monthly:</span> the salary, pro-rated by the days paid out of {{ form.working_days_per_month }}.</li>
                    <li><span class="font-medium text-foreground">Daily:</span> the day rate × days paid. <span class="font-medium text-foreground">Hourly:</span> the hour rate × hours worked.</li>
                    <li><span class="font-medium text-foreground">Commission only:</span> no base pay — the ledger for the period, topped up to the guaranteed minimum if one is set.</li>
                    <li><span class="font-medium text-foreground">Base + commission:</span> both, added together.</li>
                    <li><span class="font-medium text-foreground">Overtime</span> = overtime hours × hour rate × {{ form.overtime_multiplier }}.</li>
                    <li><span class="font-medium text-foreground">Then</span> deductions come off, advances are recovered, and the net is never below zero.</li>
                    <li>
                        <span class="font-medium text-foreground">The books:</span>
                        {{ form.post_on_approval ? 'the cost is booked when a run is approved.' : 'nothing is booked until the run is marked paid.' }}
                    </li>
                </ul>
            </section>
        </div>
    </div>
</template>
