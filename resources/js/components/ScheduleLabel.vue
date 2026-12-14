<script setup>
import { CalendarOff, Clock } from 'lucide-vue-next';
import { time12 } from '@/lib/admin';

/**
 * What an attendance day was measured against: the rostered shift, a rostered
 * day off, or the business hours from the attendance settings.
 */
defineProps({
    shift: { type: Object, default: null },
    schedule: { type: Object, default: null },
    detailed: { type: Boolean, default: false },
});
</script>

<template>
    <span v-if="shift" class="inline-flex min-w-0 items-center gap-1.5">
        <span class="size-2.5 shrink-0 rounded-full" :style="{ backgroundColor: shift.color }"></span>
        <span class="truncate">{{ shift.name }}</span>
        <span v-if="detailed" class="text-xs text-muted-foreground">{{ time12(shift.starts_at) }} – {{ time12(shift.ends_at) }}</span>
    </span>
    <span v-else-if="schedule?.source === 'off'" class="inline-flex items-center gap-1 rounded-full bg-muted px-2 py-0.5 text-xs font-medium text-muted-foreground">
        <CalendarOff class="size-3" /> Day off
    </span>
    <span v-else-if="schedule?.source === 'business'" class="inline-flex items-center gap-1 text-muted-foreground" :title="`Business hours ${time12(schedule.starts_at)} – ${time12(schedule.ends_at)}`">
        <Clock class="size-3" /> Business hours
        <span v-if="detailed" class="text-xs">{{ time12(schedule.starts_at) }} – {{ time12(schedule.ends_at) }}</span>
    </span>
    <span v-else class="text-muted-foreground">—</span>
</template>
