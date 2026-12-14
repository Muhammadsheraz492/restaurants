<script setup>
/**
 * A password field with a show/hide toggle. Attributes (id, name, required,
 * autocomplete, placeholder…) fall through to the <input>.
 */
import { Eye, EyeOff } from 'lucide-vue-next';
import { computed, onBeforeUnmount, ref, useAttrs, watch } from 'vue';
import PasswordStrength from '@/components/PasswordStrength.vue';
import { checkBreach, isStrongPassword } from '@/lib/passwordRules';

defineOptions({ inheritAttrs: false });

const props = defineProps({
    strength: { type: Boolean, default: false },
    strengthPanel: { type: Boolean, default: true },
});

const model = defineModel({ type: String, default: '' });
const attrs = useAttrs();
const visible = ref(false);

const weak = computed(() => props.strength && !!model.value && !isStrongPassword(model.value));
let timer = null;
watch(model, (value) => {
    clearTimeout(timer);
    if (!props.strength || !value) return;
    timer = setTimeout(() => checkBreach(value), 400);
}, { immediate: true });
onBeforeUnmount(() => clearTimeout(timer));
</script>

<template>
    <div>
    <div class="relative">
        <input
            v-bind="attrs"
            v-model="model"
            :type="visible ? 'text' : 'password'"
            class="input pr-10"
                :class="weak ? 'border-amber-500/60 focus-visible:ring-amber-500/30' : ''"
                :aria-invalid="weak ? 'true' : undefined"
        />
        <button
            type="button"
            class="absolute inset-y-0 right-0 flex w-10 items-center justify-center text-muted-foreground transition-colors hover:text-foreground disabled:pointer-events-none disabled:opacity-50"
            :aria-label="visible ? 'Hide password' : 'Show password'"
            :aria-pressed="visible"
            :disabled="attrs.disabled === true"
            data-test="password-toggle"
            @click="visible = !visible"
        >
            <EyeOff v-if="visible" :size="16" />
            <Eye v-else :size="16" />
        </button>
        </div>
        <PasswordStrength v-if="props.strength && props.strengthPanel" :password="model" class="mt-2" />
    </div>
</template>
