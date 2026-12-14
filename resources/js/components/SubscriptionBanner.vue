<script setup>
import { computed } from 'vue';
import { useAuthStore } from '@/stores/auth';
import { Clock, AlertTriangle, X } from 'lucide-vue-next';
import { ref } from 'vue';

/**
 * One line at the top of every screen while the subscription is close to its
 * end — a trial with a few days left, a paid period about to lapse, or the
 * grace days after it lapsed. Gone the moment a renewal lands.
 */
const auth = useAuthStore();
const dismissed = ref(false);

const access = computed(() => auth.access);
const sub = computed(() => auth.tenant?.subscription);

const show = computed(() => access.value.allowed && (access.value.in_grace || access.value.ending_soon) && !dismissed.value);

const text = computed(() => {
    const a = access.value;
    const days = a.days_left;
    const dayWord = days === 1 ? 'day' : 'days';
    if (a.in_grace) return `Your subscription ended. You have ${days} ${dayWord} of grace before the account is locked — renew now.`;
    if (a.on_trial) return days === 0 ? 'Your free trial ends today.' : `Your free trial ends in ${days} ${dayWord}.`;
    return days === 0 ? 'Your subscription ends today.' : `Your subscription ends in ${days} ${dayWord}.`;
});

const tone = computed(() => (access.value.in_grace || access.value.days_left <= 1 ? 'danger' : 'warning'));
const isAdmin = computed(() => auth.isAdmin);
const canSeeSubscription = computed(() => auth.can('settings.subscription.view'));
</script>

<template>
    <div
        v-if="show"
        class="mb-4 rounded-lg border px-3 py-2.5 text-sm sm:px-4"
        :class="tone === 'danger' ? 'border-destructive/40 bg-destructive/5 text-destructive' : 'border-amber-300 bg-amber-50 text-amber-800'"
    >
        <!-- Icon, message, then the actions: inline on a desk, the link on its
             own full-width row on a phone so nothing wraps mid-sentence. -->
        <div class="flex items-start gap-3 sm:items-center">
            <AlertTriangle v-if="tone === 'danger'" class="mt-0.5 size-4 shrink-0 sm:mt-0" />
            <Clock v-else class="mt-0.5 size-4 shrink-0 sm:mt-0" />
            <span class="min-w-0 flex-1">
                <span class="font-medium">{{ text }}</span>
                <span v-if="sub?.plan" class="opacity-80"> Plan: {{ sub.plan.name }}.</span>
                <span v-if="isAdmin" class="break-words opacity-80"> Contact {{ access.support_email }} to renew.</span>
            </span>
            <div class="flex shrink-0 items-center gap-2">
                <router-link v-if="canSeeSubscription" :to="{ name: 'settings.subscription' }" class="btn-outline hidden !h-8 !text-xs sm:inline-flex">View subscription</router-link>
                <button class="btn-ghost !h-8 !w-8 !px-0" title="Hide for now" @click="dismissed = true"><X class="size-4" /></button>
            </div>
        </div>
        <router-link v-if="canSeeSubscription" :to="{ name: 'settings.subscription' }" class="btn-outline mt-2 !h-8 w-full !text-xs sm:hidden">View subscription</router-link>
    </div>
</template>
