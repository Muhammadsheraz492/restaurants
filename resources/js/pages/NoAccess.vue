<script setup>
import { computed } from 'vue';
import { useRoute } from 'vue-router';
import { useAuthStore } from '@/stores/auth';
import { homeRoute } from '@/router';
import { ShieldOff, Package } from 'lucide-vue-next';

/**
 * Shown when a signed-in user reaches a screen their role cannot open, or
 * one whose module is not on the restaurant's plan. Deliberately says who to
 * ask rather than just "403": for a role it is a change on the Roles &
 * permissions screen; for a module it is a change of plan.
 */
const auth = useAuthStore();
const route = useRoute();

const MODULE_NAMES = {
    tables: 'Tables & floor plan',
    kitchen: 'Kitchen display',
    delivery: 'Delivery',
    customers: 'Customers & loyalty',
    pricing: 'Pricing & deals',
    inventory: 'Inventory & recipes',
    purchasing: 'Purchasing',
    hr: 'Staff & payroll',
    accounting: 'Accounting',
    integrations: 'Integrations',
    multi_branch: 'Multiple branches',
};
const module = computed(() => route.query.module || '');
const moduleName = computed(() => MODULE_NAMES[module.value] || module.value);

const home = computed(() => homeRoute());
const canSeeSubscription = computed(() => auth.can('settings.subscription.view'));
</script>

<template>
    <div class="flex min-h-[60vh] items-center justify-center">
        <div class="card max-w-md text-center">
            <div class="mx-auto flex size-12 items-center justify-center rounded-xl bg-primary/10 text-primary">
                <Package v-if="module" class="size-6" />
                <ShieldOff v-else class="size-6" />
            </div>

            <template v-if="module">
                <h1 class="mt-4 text-lg font-semibold text-foreground">{{ moduleName }} is not on your plan</h1>
                <p class="mt-2 text-sm text-muted-foreground">
                    This part of the system is a module your current subscription does not include.
                </p>
                <p v-if="canSeeSubscription" class="mt-2 text-sm text-muted-foreground">
                    See what your plan includes under
                    <router-link :to="{ name: 'settings.subscription' }" class="font-medium text-foreground underline">Settings → Subscription</router-link>,
                    or contact support to add it.
                </p>
                <p v-else class="mt-2 text-sm text-muted-foreground">
                    Ask an admin to add it to the plan.
                </p>
            </template>
            <template v-else>
                <h1 class="mt-4 text-lg font-semibold text-foreground">You cannot open this screen</h1>
                <p class="mt-2 text-sm text-muted-foreground">
                    Your role
                    <span v-if="auth.roles.length" class="font-medium text-foreground">({{ (auth.user?.role_labels || auth.roles).join(', ') }})</span>
                    does not include this part of the system.
                </p>
                <p class="mt-2 text-sm text-muted-foreground">
                    Ask an admin to grant it on
                    <span class="font-medium text-foreground">Settings → Roles &amp; permissions</span>.
                </p>
            </template>

            <router-link v-if="home.name !== 'no-access'" :to="home" class="btn-outline mt-6">
                {{ home.name === 'dashboard' ? 'Back to the dashboard' : 'Go to my home screen' }}
            </router-link>
        </div>
    </div>
</template>
