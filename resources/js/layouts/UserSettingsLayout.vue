<script setup>
import { useRoute } from 'vue-router';
import { LockKeyhole, UserRound } from 'lucide-vue-next';

const route = useRoute();

const items = [
    { name: 'settings.profile', label: 'Profile', description: 'Your name and email', icon: UserRound },
    { name: 'settings.password', label: 'Password', description: 'Update your sign-in password', icon: LockKeyhole },
];
</script>

<template>
    <div class="space-y-6">
        <div>
            <h1 class="text-2xl font-semibold tracking-tight">Settings</h1>
            <p class="text-sm text-muted-foreground">Manage your profile and account settings</p>
        </div>

        <div class="flex flex-col gap-6 lg:flex-row lg:gap-10">
            <aside class="w-full shrink-0 lg:w-52">
                <nav class="flex flex-col gap-1" aria-label="User settings">
                    <RouterLink
                        v-for="item in items"
                        :key="item.name"
                        :to="{ name: item.name }"
                        class="group flex items-start gap-3 rounded-lg px-3 py-2.5 text-left transition-colors hover:bg-accent hover:text-accent-foreground"
                        :class="route.name === item.name ? 'bg-primary/10 text-primary' : 'text-muted-foreground'"
                    >
                        <component :is="item.icon" class="mt-0.5 size-4 shrink-0" />
                        <span class="min-w-0">
                            <span class="block text-sm font-medium">{{ item.label }}</span>
                            <span class="mt-0.5 block text-xs text-muted-foreground group-hover:text-muted-foreground">
                                {{ item.description }}
                            </span>
                        </span>
                    </RouterLink>
                </nav>
            </aside>

            <div class="min-w-0 flex-1">
                <section class="max-w-xl">
                    <slot />
                </section>
            </div>
        </div>
    </div>
</template>
