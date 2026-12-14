<script setup>
import { computed } from 'vue';
import { useRouter } from 'vue-router';
import { useAuthStore } from '@/stores/auth';
import { homeRoute } from '@/router';
import { Lock, Clock, Ban, Mail, Phone, LogOut, RefreshCw } from 'lucide-vue-next';

/**
 * Where a locked-out tenant lands: the subscription ran out, or the account
 * was suspended or cancelled. Says which, when, and who to contact — a super
 * admin renews it from the platform side, and the next sign-in is normal.
 */
const auth = useAuthStore();
const router = useRouter();

const access = computed(() => auth.access);
const sub = computed(() => auth.tenant?.subscription);

const heading = computed(() => ({
    expired: sub.value?.is_trial_only ? 'Your free trial has ended' : 'Your subscription has expired',
    suspended: 'This account is suspended',
    cancelled: 'This account has been cancelled',
}[access.value.reason] || 'This account is unavailable'));

const icon = computed(() => ({ expired: Clock, suspended: Ban, cancelled: Ban }[access.value.reason] || Lock));

const fmt = (iso) => (iso ? new Date(iso).toLocaleDateString(undefined, { day: 'numeric', month: 'long', year: 'numeric' }) : '');

async function recheck() {
    try {
        await auth.fetchMe();
        if (!auth.isBlocked) router.replace(homeRoute());
    } catch (_) {
        // Still blocked, or offline: the page stays.
    }
}

async function logout() {
    await auth.logout();
    router.replace({ name: 'login' });
}
</script>

<template>
    <div class="flex min-h-[70vh] items-center justify-center">
        <div class="card w-full max-w-lg">
            <div class="mx-auto flex size-14 items-center justify-center rounded-2xl" :class="access.reason === 'expired' ? 'bg-amber-100 text-amber-700' : 'bg-destructive/10 text-destructive'">
                <component :is="icon" class="size-7" />
            </div>
            <h1 class="mt-4 text-center text-xl font-semibold text-foreground">{{ heading }}</h1>
            <p class="mt-2 text-center text-sm text-muted-foreground">{{ access.message }}</p>

            <dl v-if="sub" class="mt-6 grid gap-3 rounded-lg border bg-muted/30 p-4 text-sm sm:grid-cols-2">
                <div><dt class="text-xs text-muted-foreground">Plan</dt><dd class="font-medium">{{ sub.plan?.name || '—' }}</dd></div>
                <div><dt class="text-xs text-muted-foreground">Status</dt><dd class="font-medium capitalize">{{ sub.status }}</dd></div>
                <div v-if="sub.trial_ends_at"><dt class="text-xs text-muted-foreground">Trial ended</dt><dd class="font-medium">{{ fmt(sub.trial_ends_at) }}</dd></div>
                <div v-if="sub.ends_at"><dt class="text-xs text-muted-foreground">{{ sub.is_trial_only ? 'Ended' : 'Period ended' }}</dt><dd class="font-medium">{{ fmt(sub.ends_at) }}</dd></div>
            </dl>

            <div class="mt-6 rounded-lg border p-4 text-sm">
                <p class="font-medium text-foreground">To {{ access.reason === 'expired' ? 'renew' : 'restore access' }}, contact us</p>
                <p class="mt-1 flex items-center gap-2 text-muted-foreground"><Mail class="size-4" /> <a :href="`mailto:${access.support_email}`" class="underline">{{ access.support_email }}</a></p>
                <p v-if="access.support_phone" class="mt-1 flex items-center gap-2 text-muted-foreground"><Phone class="size-4" /> {{ access.support_phone }}</p>
                <p class="mt-2 text-xs text-muted-foreground">Your data is kept. Once the subscription is renewed, sign in again and everything is where you left it.</p>
            </div>

            <div class="mt-6 flex flex-wrap justify-center gap-2">
                <button class="btn-outline" @click="recheck"><RefreshCw class="size-4" /> Check again</button>
                <button class="btn-ghost" @click="logout"><LogOut class="size-4" /> Sign out</button>
            </div>
        </div>
    </div>
</template>
