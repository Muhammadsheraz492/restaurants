<script setup>
import { computed, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { HrApi, time12 } from '@/lib/admin';
import { useAuthStore } from '@/stores/auth';
import NumberInput from '@/components/NumberInput.vue';
import TimePicker from '@/components/TimePicker.vue';
import ToggleSwitch from '@/components/ToggleSwitch.vue';
import { ArrowLeft, Clock, Hourglass, Info, Loader2, Save, SlidersHorizontal } from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

/**
 * How attendance is measured. The business hours are the working day for
 * anyone with no shift rostered; someone on a shift is measured against the
 * shift's own start, end and length.
 */

const router = useRouter();
const auth = useAuthStore();
const canEdit = computed(() => auth.can('hr.attendance.settings'));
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

onMounted(async () => {
    try {
        form.value = await HrApi.attendanceSettings();
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load the settings.';
    } finally {
        loading.value = false;
    }
});

async function save() {
    busy.value = true;
    error.value = '';
    try {
        const res = await HrApi.saveAttendanceSettings({
            business_start_time: form.value.business_start_time,
            business_end_time: form.value.business_end_time,
            working_hours: Number(form.value.working_hours),
            grace_minutes: Number(form.value.grace_minutes || 0),
            overtime_after_minutes: Number(form.value.overtime_after_minutes || 0),
            allow_early_checkin: form.value.allow_early_checkin,
            allow_early_checkout: form.value.allow_early_checkout,
            calculate_overtime: form.value.calculate_overtime,
        });
        form.value = res.data;
    } catch (e) {
        error.value = Object.values(e.response?.data?.errors || {})[0]?.[0] || e.response?.data?.message || 'Could not save the settings.';
    } finally {
        busy.value = false;
    }
}

const rules = [
    { key: 'allow_early_checkin', label: 'Allow early check-in', on: 'Staff can check in before the start; that time counts as work, and as overtime.', off: 'A check-in before the start of the day is refused.' },
    { key: 'allow_early_checkout', label: 'Allow early check-out', on: 'Staff can check out before the end of their day.', off: 'A check-out before the end of the day is refused.' },
    { key: 'calculate_overtime', label: 'Calculate overtime', on: 'Time before the start (if allowed) and after the end is overtime.', off: 'No overtime is recorded.' },
];
</script>

<template>
    <div class="space-y-6">
        <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <div class="flex min-w-0 items-start gap-3">
                <button class="btn-outline !h-9 !w-9 shrink-0 !px-0" aria-label="Back to attendance" @click="router.push({ name: 'hr.attendance' })"><ArrowLeft class="size-4" /></button>
                <div class="min-w-0">
                    <h1 class="text-2xl font-semibold tracking-tight">Attendance settings</h1>
                    <p class="text-sm text-muted-foreground">Business hours and the rules for check-in, check-out and overtime</p>
                    <p class="text-xs text-muted-foreground">Editing {{ activeBranchLabel }}. Branch settings override tenant defaults.</p>
                </div>
            </div>
            <button v-if="canEdit && form" class="btn-primary !h-9 justify-center" :disabled="busy" @click="save">
                <Loader2 v-if="busy" class="size-4 animate-spin" /><Save v-else class="size-4" /> Save settings
            </button>
        </div>

        <div v-if="loading" class="flex items-center gap-2 text-sm text-muted-foreground"><Loader2 class="size-4 animate-spin" /> Loading…</div>
        <p v-if="error" class="rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive">{{ error }}</p>

        <template v-if="form">
            <div class="grid gap-4 lg:grid-cols-3">
                <div class="space-y-4 lg:col-span-2">
                    <!-- Business hours -->
                    <section class="card !p-0">
                        <header class="border-b px-4 py-3">
                            <h2 class="flex items-center gap-2 text-base font-semibold"><Clock class="size-4 text-muted-foreground" /> Business hours</h2>
                            <p class="text-xs text-muted-foreground">The working day for anyone with no shift rostered.</p>
                        </header>
                        <div class="grid gap-4 p-4 sm:grid-cols-3">
                            <div><label class="label">Start time</label><TimePicker v-model="form.business_start_time" :clearable="false" :disabled="!canEdit" /></div>
                            <div><label class="label">End time</label><TimePicker v-model="form.business_end_time" :clearable="false" :disabled="!canEdit" /></div>
                            <div>
                                <label class="label">Working hours / day</label>
                                <NumberInput v-model="form.working_hours" min="0.5" max="24" step="0.5" :disabled="!canEdit" />
                                <p class="field-hint">Under half of this is a half day.</p>
                            </div>
                        </div>
                    </section>

                    <!-- Late & overtime -->
                    <section class="card !p-0">
                        <header class="border-b px-4 py-3">
                            <h2 class="flex items-center gap-2 text-base font-semibold"><Hourglass class="size-4 text-muted-foreground" /> Late &amp; overtime</h2>
                            <p class="text-xs text-muted-foreground">Allowances on either side of the day. Neither is ever counted itself.</p>
                        </header>
                        <div class="grid gap-4 p-4 sm:grid-cols-2">
                            <div>
                                <label class="label">Grace minutes</label>
                                <NumberInput v-model="form.grace_minutes" min="0" max="180" step="1" :disabled="!canEdit" />
                                <p class="field-hint">
                                    In {{ form.grace_minutes || 0 }} min after the start is on time; late counts only the minutes after that.
                                    Also allowed before the end for early leave.
                                </p>
                            </div>
                            <div>
                                <label class="label">Overtime starts after (minutes)</label>
                                <NumberInput v-model="form.overtime_after_minutes" min="0" max="480" step="1" :disabled="!canEdit" />
                                <p class="field-hint">
                                    The first {{ form.overtime_after_minutes || 0 }} min after the end (or before the start) are not overtime;
                                    only the minutes after that are.
                                </p>
                            </div>
                        </div>
                    </section>

                    <!-- Rules -->
                    <section class="card !p-0">
                        <header class="border-b px-4 py-3">
                            <h2 class="flex items-center gap-2 text-base font-semibold"><SlidersHorizontal class="size-4 text-muted-foreground" /> Rules</h2>
                            <p class="text-xs text-muted-foreground">Apply to everyone, whether they are on a shift or on business hours.</p>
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
                        Saving changes how days are measured <span class="font-medium text-foreground">from now on</span>. Attendance already
                        marked keeps the hours, lateness and overtime it was saved with; correct a day on its own record if it needs changing.
                    </p>
                </div>

                <!-- How a day is measured -->
                <section class="card space-y-3 !p-4 lg:self-start">
                    <h2 class="flex items-center gap-2 text-base font-semibold"><Info class="size-4 text-muted-foreground" /> How a day is measured</h2>
                    <ul class="space-y-2 text-sm text-muted-foreground">
                        <li><span class="font-medium text-foreground">On a shift:</span> the shift's own start, end, break and hours. The business hours above are not used.</li>
                        <li><span class="font-medium text-foreground">No shift:</span> {{ time12(form.business_start_time) }} – {{ time12(form.business_end_time) }}, {{ form.working_hours }} hours.</li>
                        <li><span class="font-medium text-foreground">Rostered day off:</span> marked Day off automatically; time worked is all overtime.</li>
                        <li><span class="font-medium text-foreground">Late</span> = clock-in − (start + {{ form.grace_minutes }} min). In at 8:30 for an 8:00 start is {{ Math.max(0, 30 - form.grace_minutes) }} min late.</li>
                        <li><span class="font-medium text-foreground">Early leave</span> = (end − {{ form.grace_minutes }} min) − clock-out.</li>
                        <li><span class="font-medium text-foreground">Overtime</span> = clock-out − (end + {{ form.overtime_after_minutes }} min). Out at 6:00 for a 5:00 end is {{ Math.max(0, 60 - form.overtime_after_minutes) }} min. Staying late first makes up for arriving late.</li>
                        <li><span class="font-medium text-foreground">Half day</span> under half the day's hours.</li>
                    </ul>
                </section>
            </div>
        </template>
    </div>
</template>
