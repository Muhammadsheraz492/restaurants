<script setup>
import { ref, onMounted, onBeforeUnmount, nextTick } from 'vue';
import { MoreHorizontal } from 'lucide-vue-next';

/**
 * A "⋯" row-actions dropdown (shadcn DropdownMenu style). The menu is
 * teleported to <body> and fixed-positioned under the trigger so it escapes
 * the table's overflow container (which would otherwise clip it / show a
 * scrollbar). Put entries in the default slot with the `.menu-item` class; the
 * slot receives a `close` fn.
 */
const open = ref(false);
const btn = ref(null);
const menu = ref(null);
const pos = ref({ top: 0, left: 0 });
const GAP = 4;
const MARGIN = 8; // keep the menu off the viewport edge

async function openMenu() {
    open.value = true;
    await nextTick();
    const r = btn.value.getBoundingClientRect();
    // Measure the real menu, then keep it on screen: right-aligned to the
    // trigger, pulled in from the edge on a phone, and flipped above the
    // row when there is no room below it.
    const { offsetWidth: w, offsetHeight: h } = menu.value || { offsetWidth: 176, offsetHeight: 0 };
    const left = Math.max(MARGIN, Math.min(r.right - w, window.innerWidth - w - MARGIN));
    const fitsBelow = r.bottom + GAP + h <= window.innerHeight - MARGIN;
    const top = fitsBelow ? r.bottom + GAP : Math.max(MARGIN, r.top - GAP - h);
    pos.value = { top, left };
}

function close() {
    open.value = false;
}

function toggle() {
    open.value ? close() : openMenu();
}

function onDocClick(e) {
    if (btn.value?.contains(e.target) || menu.value?.contains(e.target)) return;
    close();
}

// Esc closes the menu and hands focus back to "⋯", as dialogs do.
function onKeydown(e) {
    if (!open.value || e.key !== 'Escape') return;
    e.stopPropagation();
    close();
    btn.value?.focus();
}

onMounted(() => {
    document.addEventListener('keydown', onKeydown, true);
    document.addEventListener('click', onDocClick, true);
    window.addEventListener('scroll', close, true);
    window.addEventListener('resize', close);
});
onBeforeUnmount(() => {
    document.removeEventListener('keydown', onKeydown, true);
    document.removeEventListener('click', onDocClick, true);
    window.removeEventListener('scroll', close, true);
    window.removeEventListener('resize', close);
});
</script>

<template>
    <button
        ref="btn"
        class="btn-ghost !h-8 !w-8 !px-0"
        aria-label="Row actions"
        aria-haspopup="menu"
        :aria-expanded="open"
        @click.stop="toggle"
    >
        <MoreHorizontal class="size-4" />
    </button>
    <teleport to="body">
        <div
            v-if="open"
            ref="menu"
            role="menu"
            class="fixed z-50 min-w-44 rounded-md border bg-popover p-1 text-popover-foreground shadow-md"
            :style="{ top: pos.top + 'px', left: pos.left + 'px' }"
            @click.stop
        >
            <slot :close="close" />
        </div>
    </teleport>
</template>
