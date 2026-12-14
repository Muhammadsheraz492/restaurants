<script setup>
/**
 * A pill toggle, used wherever a permission is granted or revoked.
 *
 * Three visual states: off, on, and `indeterminate` — the knob sits halfway to
 * say "some of the things under this switch are on". Sections and screens use
 * that third state so a half-granted group reads differently from an empty one.
 */
defineProps({
    modelValue: { type: Boolean, default: false },
    indeterminate: { type: Boolean, default: false },
    disabled: { type: Boolean, default: false },
    label: { type: String, default: 'Toggle' },
});

const emit = defineEmits(['update:modelValue', 'change']);

function toggle(current) {
    emit('update:modelValue', !current);
    emit('change', !current);
}
</script>

<template>
    <button
        type="button"
        role="switch"
        :aria-checked="modelValue"
        :disabled="disabled"
        class="relative inline-flex h-6 w-11 flex-shrink-0 cursor-pointer rounded-full border-2 border-transparent transition-colors duration-200 ease-in-out focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50"
        :class="modelValue || indeterminate ? 'bg-primary' : 'bg-muted-foreground/30'"
        @click="toggle(modelValue)"
    >
        <span class="sr-only">{{ label }}</span>
        <span
            aria-hidden="true"
            class="inline-block h-5 w-5 transform rounded-full bg-white shadow ring-0 transition duration-200 ease-in-out"
            :class="modelValue ? 'translate-x-5' : indeterminate ? 'translate-x-2.5' : 'translate-x-0'"
        ></span>
    </button>
</template>
