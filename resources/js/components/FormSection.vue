<script setup>
/**
 * A titled card section for form pages, mirroring shadcn's
 * Card + CardHeader(CardTitle/CardDescription) + CardContent.
 */
defineProps({
    title: { type: String, default: '' },
    description: { type: String, default: '' },
});
</script>

<template>
    <div class="rounded-xl border bg-card text-card-foreground shadow-sm">
        <div v-if="title || description || $slots.title" class="border-b px-5 py-4">
            <h3 class="text-base font-semibold text-foreground">
                <slot name="title">{{ title }}</slot>
            </h3>
            <p v-if="description || $slots.description" class="mt-0.5 text-sm text-muted-foreground">
                <slot name="description">{{ description }}</slot>
            </p>
        </div>
        <div class="space-y-3 p-4">
            <slot />
        </div>
    </div>
</template>
