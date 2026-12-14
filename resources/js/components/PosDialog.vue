<script>
/*
 * Which dialogs are open, in the order they opened. Shared across every
 * instance: the terminal stacks them (the Orders list, then "Take cash" or a
 * reason prompt on top of it), and only the one on top may answer Esc — or a
 * single keypress would close the whole pile.
 */
const stack = [];
let nextId = 0;
</script>

<script setup>
import { computed, onBeforeUnmount, watch } from 'vue';
import { X } from 'lucide-vue-next';

/**
 * The shell every terminal dialog sits in.
 *
 * Each dialog used to hand-roll its own overlay, header, close button and
 * footer — five header sizes, three paddings, close buttons that were ghost in
 * one place and round in the next. This is the one frame they share: a sheet
 * that rises from the bottom on a phone and floats centred on a desk, an icon
 * and title on top, the content scrolling in the middle, and the actions
 * pinned to the foot where a thumb reaches them.
 *
 *   <PosDialog :open="open" title="Split the bill" :icon="Scissors" @close="…">
 *       …body…
 *       <template #footer>…buttons…</template>
 *   </PosDialog>
 */
const props = defineProps({
    open: { type: Boolean, default: false },
    title: { type: String, default: '' },
    subtitle: { type: String, default: '' },
    // A lucide component, drawn in a tinted tile beside the title.
    icon: { type: [Object, Function], default: null },
    // Tints the icon tile: primary | danger | warning | success | accent.
    tone: { type: String, default: 'primary' },
    size: { type: String, default: 'md' },
    // While something is saving, the dialog must not be dismissed under it.
    busy: { type: Boolean, default: false },
    closeOnBackdrop: { type: Boolean, default: true },
    // Padding for the body; pass '' for a body that draws its own edges.
    bodyClass: { type: String, default: 'px-5 py-4' },
    // false: the body does not scroll as one — it is a flex column and the
    // dialog lays out its own scrolling region (a pinned filter bar over a
    // scrolling list, say).
    scroll: { type: Boolean, default: true },
    // A fixed height rather than growing with the content, so a dialog with
    // tabs does not jump in size every time the tab changes.
    fill: { type: Boolean, default: false },
    // The stacking level it starts from. Screens draw their own modals at
    // 50-100, so a dialog that must open over them (the app-wide confirm)
    // starts higher.
    layer: { type: Number, default: 50 },
});

const emit = defineEmits(['close']);

const SIZES = {
    sm: 'sm:max-w-sm',
    md: 'sm:max-w-md',
    lg: 'sm:max-w-lg',
    xl: 'sm:max-w-2xl',
    '2xl': 'sm:max-w-3xl',
    full: 'sm:max-w-5xl',
};

const TONES = {
    primary: 'bg-primary/10 text-primary',
    danger: 'bg-destructive/10 text-destructive',
    warning: 'bg-amber-500/10 text-amber-600',
    success: 'bg-emerald-500/10 text-emerald-600',
    accent: 'bg-accent/15 text-accent-foreground',
};

const id = ++nextId;
const depth = computed(() => Math.max(0, stack.indexOf(id)));

function close() {
    if (props.busy) return;
    emit('close');
}

function onKey(e) {
    if (e.key !== 'Escape') return;
    if (stack[stack.length - 1] !== id) return;
    e.stopPropagation();
    close();
}

function enter() {
    if (!stack.includes(id)) stack.push(id);
    window.addEventListener('keydown', onKey);
}

function leave() {
    const at = stack.indexOf(id);
    if (at !== -1) stack.splice(at, 1);
    window.removeEventListener('keydown', onKey);
}

watch(() => props.open, (isOpen) => (isOpen ? enter() : leave()), { immediate: true });
onBeforeUnmount(leave);
</script>

<template>
    <teleport to="body">
        <Transition name="pos-dialog">
            <div
                v-if="open"
                class="fixed inset-0 flex items-end justify-center sm:items-center sm:p-4"
                :style="{ zIndex: layer + depth }"
            >
                <div
                    class="pos-dialog-backdrop absolute inset-0 bg-slate-950/50 backdrop-blur-[2px]"
                    @click="closeOnBackdrop && close()"
                ></div>

                <div
                    role="dialog"
                    aria-modal="true"
                    :aria-label="title || undefined"
                    class="pos-dialog-panel relative flex max-h-[94svh] w-full flex-col overflow-hidden rounded-t-3xl border bg-card shadow-2xl sm:max-h-[90vh] sm:rounded-2xl"
                    :class="[SIZES[size] || SIZES.md, fill ? 'h-[94svh] sm:h-[88vh]' : '']"
                >
                    <!-- The grab handle a phone user expects on a sheet. -->
                    <div class="mx-auto mt-2 h-1.5 w-10 shrink-0 rounded-full bg-muted-foreground/20 sm:hidden"></div>

                    <slot name="header">
                        <div class="flex shrink-0 items-center gap-3 border-b px-5 py-3.5">
                            <slot name="leading" />
                            <div
                                v-if="icon"
                                class="grid size-10 shrink-0 place-items-center rounded-xl"
                                :class="TONES[tone] || TONES.primary"
                            >
                                <component :is="icon" class="size-5" />
                            </div>
                            <div class="min-w-0 flex-1">
                                <h2 class="truncate text-base font-semibold leading-tight text-foreground sm:text-lg">
                                    <slot name="title">{{ title }}</slot>
                                </h2>
                                <p
                                    v-if="subtitle || $slots.subtitle"
                                    class="mt-0.5 truncate text-sm text-muted-foreground"
                                >
                                    <slot name="subtitle">{{ subtitle }}</slot>
                                </p>
                            </div>
                            <slot name="actions" />
                            <button
                                type="button"
                                class="grid size-9 shrink-0 place-items-center rounded-full text-muted-foreground transition-colors hover:bg-muted hover:text-foreground disabled:opacity-40"
                                aria-label="Close"
                                :disabled="busy"
                                @click="close"
                            >
                                <X class="size-5" />
                            </button>
                        </div>
                    </slot>

                    <div
                        class="min-h-0 flex-1"
                        :class="[scroll ? 'overflow-y-auto' : 'flex flex-col overflow-hidden', bodyClass]"
                    >
                        <slot />
                    </div>

                    <div v-if="$slots.footer" class="shrink-0 border-t bg-muted/30 px-5 py-3.5">
                        <slot name="footer" />
                    </div>
                </div>
            </div>
        </Transition>
    </teleport>
</template>

<style>
/* Fade the backdrop; lift the panel up into place. On a phone it rises from
   the bottom edge like a sheet, on a desk it settles in from slightly below. */
.pos-dialog-enter-active,
.pos-dialog-leave-active {
    transition: opacity 180ms ease;
}
.pos-dialog-enter-active .pos-dialog-panel,
.pos-dialog-leave-active .pos-dialog-panel {
    transition: transform 220ms cubic-bezier(0.22, 1, 0.36, 1), opacity 180ms ease;
}
.pos-dialog-enter-from,
.pos-dialog-leave-to {
    opacity: 0;
}
.pos-dialog-enter-from .pos-dialog-panel,
.pos-dialog-leave-to .pos-dialog-panel {
    transform: translateY(24px);
    opacity: 0;
}
@media (min-width: 640px) {
    .pos-dialog-enter-from .pos-dialog-panel,
    .pos-dialog-leave-to .pos-dialog-panel {
        transform: translateY(8px) scale(0.98);
    }
}
@media (prefers-reduced-motion: reduce) {
    .pos-dialog-enter-active,
    .pos-dialog-leave-active,
    .pos-dialog-enter-active .pos-dialog-panel,
    .pos-dialog-leave-active .pos-dialog-panel {
        transition: none;
    }
}
</style>
