<script setup>
import { ref, onMounted } from 'vue';
import { Search } from 'lucide-vue-next';
import { useMoney } from '@/composables/useMoney';

/**
 * The searchable list of today's unpaid bills. Register.vue shows it in two
 * places — a dropdown under the Unpaid button on a desk, a bottom sheet on a
 * phone — so the list itself lives here and the container decides the shape.
 */
const props = defineProps({
    bills: { type: Array, default: () => [] },
    loading: { type: Boolean, default: false },
    search: { type: String, default: '' },
    // Formatters owned by the register: label, age and kitchen status of a bill.
    label: { type: Function, required: true },
    age: { type: Function, required: true },
    kitchenStatus: { type: Function, required: true },
});

const emit = defineEmits(['update:search', 'pick', 'close']);

const { format } = useMoney();
const input = ref(null);

onMounted(() => input.value?.focus());
</script>

<template>
    <div class="flex min-h-0 flex-col">
        <div class="border-b p-2">
            <div class="relative">
                <Search class="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                <input
                    ref="input"
                    :value="search"
                    class="input !h-9 pl-9"
                    placeholder="Table or order number…"
                    @input="emit('update:search', $event.target.value)"
                    @keyup.escape="emit('close')"
                    @keyup.enter="bills.length === 1 && emit('pick', bills[0])"
                />
            </div>
        </div>
        <div class="min-h-0 flex-1 overflow-y-auto p-1">
            <p v-if="loading" class="px-3 py-6 text-center text-sm text-muted-foreground">Loading…</p>
            <p v-else-if="!bills.length" class="px-3 py-6 text-center text-sm text-muted-foreground">
                {{ search.trim() ? 'No matching bills.' : 'No unpaid bills from today.' }}
            </p>
            <button
                v-for="b in bills"
                :key="b.id"
                class="mb-1 w-full rounded-lg px-3 py-2.5 text-left transition hover:bg-muted"
                @click="emit('pick', b)"
            >
                <div class="flex items-baseline justify-between gap-2">
                    <span class="font-semibold text-foreground">{{ label(b) }}</span>
                    <span class="font-bold tabular-nums text-primary">{{ format(b.total) }}</span>
                </div>
                <div class="mt-0.5 flex items-baseline justify-between gap-2 text-xs text-muted-foreground">
                    <span class="flex flex-wrap items-center gap-1">
                        #{{ b.order_number }} · {{ b.items_count }} item(s)
                        <span
                            v-if="kitchenStatus(b)"
                            class="rounded-full px-1.5 py-0.5 text-[9px] font-bold uppercase tracking-wide"
                            :class="kitchenStatus(b).cls"
                            :title="`Kitchen board: ${b.kitchen_status.done}/${b.kitchen_status.tickets} ticket(s) done`"
                        >
                            {{ kitchenStatus(b).label }}<template v-if="b.kitchen_status.tickets > 1"> · {{ b.kitchen_status.done }}/{{ b.kitchen_status.tickets }}</template>
                        </span>
                    </span>
                    <span>open {{ age(b) }}</span>
                </div>
            </button>
        </div>
    </div>
</template>
