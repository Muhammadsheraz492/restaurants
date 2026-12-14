<script setup>
/**
 * Live password check for a NEW password (SEC-005): a strength meter and the
 * rules, each ticked as the password meets it, so the person sees which kinds
 * of character they have used and what is still missing. Compact enough for a
 * half-width column; a form with side-by-side fields places it full width
 * under the row instead (see settings/Branches.vue). Forms keep Save disabled
 * until isStrongPassword() is true; the server enforces the same rule.
 */
import { Check, Loader2, ShieldAlert, ShieldCheck, X } from 'lucide-vue-next';
import { computed } from 'vue';
import { checkPassword } from '@/lib/passwordRules';

const props = defineProps({
    password: { type: String, default: '' },
});

const check = computed(() => checkPassword(props.password));
const metCount = computed(() => check.value.rules.filter((rule) => rule.met).length);

// One colour per strength step: bar segments and the label share it.
const TONES = [
    { bar: 'bg-border', pill: 'bg-muted text-muted-foreground' },
    { bar: 'bg-destructive', pill: 'bg-destructive/10 text-destructive' },
    { bar: 'bg-amber-500', pill: 'bg-amber-500/15 text-amber-700 dark:text-amber-400' },
    { bar: 'bg-emerald-500', pill: 'bg-emerald-500/15 text-emerald-700 dark:text-emerald-400' },
    { bar: 'bg-emerald-600', pill: 'bg-emerald-600/15 text-emerald-700 dark:text-emerald-400' },
];
const tone = computed(() => TONES[check.value.score]);
</script>

<template>
    <div class="rounded-lg border border-border bg-muted/30 px-3 py-2.5" aria-live="polite">
        <!-- Meter and verdict on one line. -->
        <div class="flex items-center gap-3">
            <div class="grid flex-1 grid-cols-4 gap-1" aria-hidden="true">
                <span
                    v-for="n in 4"
                    :key="n"
                    class="h-1.5 rounded-full transition-colors duration-300"
                    :class="n <= check.score ? tone.bar : 'bg-border'"
                ></span>
            </div>
            <span class="shrink-0 whitespace-nowrap rounded-full px-2 py-0.5 text-[11px] font-semibold" :class="tone.pill">
                {{ check.label || 'Strength' }} · {{ metCount }}/{{ check.rules.length }}
            </span>
        </div>

        <!-- The rules: green with a tick once met. Wraps to fit the width. -->
        <ul class="mt-2 flex flex-wrap gap-x-3 gap-y-1">
            <li
                v-for="rule in check.rules"
                :key="rule.key"
                class="inline-flex items-center gap-1 whitespace-nowrap text-[11px] font-medium transition-colors"
                :class="rule.met ? 'text-emerald-600 dark:text-emerald-400' : 'text-muted-foreground'"
                :title="rule.label"
            >
                <Check v-if="rule.met" class="size-3" />
                <X v-else class="size-3 opacity-60" />
                {{ rule.short }}
                <span class="sr-only">{{ rule.met ? '(done)' : '(missing)' }}</span>
            </li>
        </ul>

        <p v-if="check.breached" class="mt-2 flex items-start gap-1.5 text-[11px] font-medium text-destructive">
            <ShieldAlert class="mt-px size-3.5 shrink-0" />
            This password has appeared in a data leak, so it cannot be used. Choose a different one.
        </p>
        <p v-else-if="check.checking" class="mt-2 flex items-start gap-1.5 text-[11px] text-muted-foreground">
            <Loader2 class="mt-px size-3.5 shrink-0 animate-spin" />
            Checking it against known data leaks…
        </p>
        <p v-else-if="check.valid" class="mt-2 flex items-start gap-1.5 text-[11px] text-muted-foreground">
            <ShieldCheck class="mt-px size-3.5 shrink-0 text-emerald-600 dark:text-emerald-400" />
            All set. Avoid a password used elsewhere — one found in a data breach is refused.
        </p>
    </div>
</template>
