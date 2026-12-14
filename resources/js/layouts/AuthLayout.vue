<script setup>
/**
 * Shell shared by every signed-out screen (sign in, forgot password, reset
 * password). Same simple centred layout as inventory-pos's AuthSimpleLayout:
 * logo, title, description, then the form.
 */
import ThemeToggle from '@/components/ThemeToggle.vue';

defineProps({
    title: { type: String, default: '' },
    description: { type: String, default: '' },
});
</script>

<template>
    <div class="relative flex min-h-full flex-col items-center justify-center gap-6 bg-background p-6 md:p-10">
        <ThemeToggle class="absolute right-4 top-4 md:right-6 md:top-6" />
        <div class="w-full max-w-sm">
            <div class="flex flex-col gap-8">
                <div class="flex flex-col items-center gap-4">
                    <router-link :to="{ name: 'login' }" class="flex w-full justify-center font-medium">
                        <img
                            src="/resto-logo-dark.png"
                            alt="Resto"
                            class="h-auto w-32 object-contain dark:hidden"
                        />
                        <img
                            src="/resto-logo-light.png"
                            alt="Resto"
                            class="hidden h-auto w-32 object-contain dark:block"
                        />
                        <span class="sr-only">{{ title }}</span>
                    </router-link>
                    <div class="space-y-2 text-center">
                        <h1 class="text-xl font-medium">{{ title }}</h1>
                        <p class="text-center text-sm text-muted-foreground">{{ description }}</p>
                    </div>
                </div>
                <slot />
            </div>
        </div>
    </div>
</template>
