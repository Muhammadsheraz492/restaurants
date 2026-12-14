<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Check, ChevronDown, Monitor, Moon, Sun } from 'lucide-vue-next';
import { useColorMode } from '@/lib/colorMode';

const { mode, setColorMode } = useColorMode();
const open = ref(false);
const menu = ref(null);

const modes = [
    { value: 'light', label: 'Light', icon: Sun },
    { value: 'dark', label: 'Dark', icon: Moon },
    { value: 'system', label: 'System', icon: Monitor },
];

const currentIcon = computed(() => modes.find((item) => item.value === mode.value)?.icon || Monitor);

function choose(value) {
    setColorMode(value);
    open.value = false;
}

function closeOnOutside(event) {
    if (!menu.value?.contains(event.target)) open.value = false;
}

function closeOnEscape(event) {
    if (event.key === 'Escape') open.value = false;
}

onMounted(() => {
    document.addEventListener('pointerdown', closeOnOutside);
    document.addEventListener('keydown', closeOnEscape);
});

onBeforeUnmount(() => {
    document.removeEventListener('pointerdown', closeOnOutside);
    document.removeEventListener('keydown', closeOnEscape);
});
</script>

<template>
    <div ref="menu">
        <div class="relative">
            <button
                type="button"
                class="btn-ghost !h-9 !w-9 !px-0"
                title="Appearance"
                aria-label="Appearance"
                :aria-expanded="open"
                aria-haspopup="menu"
                @click.stop="open = !open"
            >
                <component :is="currentIcon" class="size-4" />
            </button>

            <div
                v-if="open"
                class="absolute right-0 top-full z-[300] mt-2 w-44 rounded-lg border border-border bg-popover p-1.5 text-popover-foreground shadow-xl"
                role="menu"
            >
                <div class="px-2 py-1.5 text-xs font-semibold text-muted-foreground">Mode</div>
                <button
                    v-for="item in modes"
                    :key="item.value"
                    type="button"
                    role="menuitemradio"
                    :aria-checked="mode === item.value"
                    class="flex w-full items-center gap-2 rounded-md px-2 py-1.5 text-left text-sm transition-colors hover:bg-primary/10 hover:text-primary"
                    :class="mode === item.value ? 'bg-primary/10 font-medium text-primary' : ''"
                    @click="choose(item.value)"
                >
                    <component :is="item.icon" class="size-4 shrink-0" />
                    <span class="flex-1">{{ item.label }}</span>
                    <Check v-if="mode === item.value" class="size-4 shrink-0" />
                </button>
            </div>
        </div>
    </div>
</template>
