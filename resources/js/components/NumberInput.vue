<script setup>
import { computed, ref } from 'vue';

/**
 * The one number field. Right-aligned tabular figures, a decimal keypad on a
 * phone, and a clean model: a Number while there is one, '' once the box is
 * emptied — the same values `v-model.number` on a bare input produced, so
 * every `=== ''` guard in the forms keeps working.
 *
 * Extra attributes (class, placeholder, disabled, @change…) fall through to
 * the input, so `class="!h-8 w-24"` sizes it the way it always did.
 */
defineOptions({ inheritAttrs: false });

const props = defineProps({
    modelValue: { type: [Number, String, null], default: '' },
    step: { type: [Number, String], default: 0.01 },
    // Keep the browser's normal number-input behaviour unless a field opts
    // into a lower bound. This matters for legitimate values such as credit
    // adjustments and opening balances.
    min: { type: [Number, String], default: undefined },
    max: { type: [Number, String], default: undefined },
    // Financial and quantity figures sit right by default; a small quantity
    // stepper may opt into centred text explicitly.
    align: { type: String, default: 'left' },
    // Text shown inside the box on the left — "Rs", "%".
    prefix: { type: String, default: '' },
    // Skip the base .input styling — for a box that brings its own, like the
    // till's big amount fields.
    plain: { type: Boolean, default: false },
});

const emit = defineEmits(['update:modelValue']);

const alignClass = computed(() => ({ left: 'text-left', center: 'text-center' }[props.align] || 'text-right'));
const baseClass = computed(() => (props.plain ? 'tabular-nums' : 'input tabular-nums'));
const inputMode = computed(() => String(props.step) === '1' ? 'numeric' : 'decimal');

// A ref to this component focuses the box, as a ref to a bare input did.
const el = ref(null);
defineExpose({ focus: () => el.value?.focus(), select: () => el.value?.select(), el });

function onInput(e) {
    const raw = e.target.value;
    if (raw === '') {
        emit('update:modelValue', '');
        return;
    }
    const n = Number(raw);
    emit('update:modelValue', Number.isNaN(n) ? raw : n);
}
</script>

<template>
    <div v-if="prefix" class="relative">
        <span class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-sm text-muted-foreground">{{ prefix }}</span>
        <input
            v-bind="$attrs"
            :value="modelValue"
            type="number"
            class="[appearance:textfield] [&::-webkit-inner-spin-button]:appearance-none [&::-webkit-outer-spin-button]:appearance-none"
            :inputmode="inputMode"
            :step="step"
            :min="min"
            :max="max"
            ref="el"
            :class="['!pl-9', baseClass, alignClass]"
            @input="onInput"
        />
    </div>
    <input
        v-else
        v-bind="$attrs"
        :value="modelValue"
        type="number"
        class="[appearance:textfield] [&::-webkit-inner-spin-button]:appearance-none [&::-webkit-outer-spin-button]:appearance-none"
        :inputmode="inputMode"
        :step="step"
        :min="min"
        :max="max"
        ref="el"
        :class="[baseClass, alignClass]"
        @input="onInput"
    />
</template>
