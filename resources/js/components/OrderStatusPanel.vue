<script setup>
import { Ban, CheckCircle2, Clock3 } from 'lucide-vue-next';

const props = defineProps({
    sales: { type: Object, default: () => ({}) },
});
</script>

<template>
    <div class="dashboard-list-card card min-w-0">
        <div class="mb-4">
            <h2 class="text-lg font-semibold tracking-tight text-foreground">Order status</h2>
            <p class="text-sm text-muted-foreground">Today’s order flow</p>
        </div>

        <div class="grid gap-2">
            <div class="flex items-center justify-between gap-3 rounded-xl bg-emerald-500/10 px-3.5 py-3">
                <span class="flex items-center gap-2 text-sm text-muted-foreground">
                    <CheckCircle2 class="size-4 text-emerald-600" />
                    Completed
                </span>
                <strong class="text-lg tabular-nums text-emerald-700">{{ Number(props.sales.orders || 0).toLocaleString('en-PK') }}</strong>
            </div>
            <div class="flex items-center justify-between gap-3 rounded-xl bg-amber-500/10 px-3.5 py-3">
                <span class="flex items-center gap-2 text-sm text-muted-foreground">
                    <Clock3 class="size-4 text-amber-600" />
                    Open
                </span>
                <strong class="text-lg tabular-nums text-amber-700">{{ Number(props.sales.open || 0).toLocaleString('en-PK') }}</strong>
            </div>
            <div class="flex items-center justify-between gap-3 rounded-xl bg-rose-500/10 px-3.5 py-3">
                <span class="flex items-center gap-2 text-sm text-muted-foreground">
                    <Ban class="size-4 text-rose-600" />
                    Voided
                </span>
                <strong class="text-lg tabular-nums text-rose-700">{{ Number(props.sales.voided || 0).toLocaleString('en-PK') }}</strong>
            </div>
        </div>
    </div>
</template>
