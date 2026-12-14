<script setup>
import { ref, computed, watch } from 'vue';
import { UploadApi } from '@/lib/uploads';
import { ImagePlus, Trash2, Loader2 } from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

const props = defineProps({
    // The stored path ("menu/ab12….jpg"), or null when there is no photo.
    modelValue: { type: String, default: null },
    // URL for the path the record was loaded with. Derived from the path when
    // the caller has none.
    url: { type: String, default: null },
    folder: { type: String, default: 'menu' },
    label: { type: String, default: 'Photo' },
    hint: { type: String, default: 'JPG, PNG or WebP up to 4 MB' },
});
const emit = defineEmits(['update:modelValue']);

const input = ref(null);
const busy = ref(false);
const error = autoHideRef('');
// Set once an upload lands, so the preview updates without waiting for a save.
const uploadedUrl = ref(null);

/*
 * What to show, driven by the PATH — no path, no picture.
 *
 * This used to fall back to `url` first. That is the address the record was
 * LOADED with, and the parent never clears it, so pressing Remove set the path
 * to null while the old photo — and the Remove button with it — stayed on
 * screen. It looked as if the button did nothing. The photo only went away
 * after a save and a reload, and nobody saves a form they think is unchanged.
 *
 * With a path: a freshly uploaded picture wins, then the loaded URL, then one
 * derived from the path itself.
 */
const preview = computed(() => {
    if (!props.modelValue) return null;
    if (uploadedUrl.value) return uploadedUrl.value;
    if (props.url) return props.url;
    return `/storage/${props.modelValue}`;
});

// The path the local preview belongs to. When the path changes to anything
// else — cleared, or put back by a form reset — the preview is dropped, so the
// picture on screen is always the one the path points at.
let uploadedPath = null;
watch(
    () => props.modelValue,
    (v) => {
        if (v !== uploadedPath) {
            uploadedUrl.value = null;
            uploadedPath = null;
        }
    }
);

function pick() {
    input.value?.click();
}

async function onFile(event) {
    const file = event.target.files?.[0];
    // Reset immediately so re-picking the same file still fires a change event.
    event.target.value = '';
    if (!file) return;

    busy.value = true;
    error.value = '';
    try {
        const { path, url } = await UploadApi.image(file, props.folder);
        uploadedPath = path;
        uploadedUrl.value = url;
        emit('update:modelValue', path);
    } catch (e) {
        error.value =
            Object.values(e.response?.data?.errors || {})[0]?.[0] ||
            e.response?.data?.message ||
            'Could not upload that image.';
    } finally {
        busy.value = false;
    }
}

function remove() {
    uploadedUrl.value = null;
    error.value = '';
    emit('update:modelValue', null);
}
</script>

<template>
    <div>
        <label class="label">{{ label }}</label>
        <div class="flex items-start gap-3">
            <button
                type="button"
                class="grid size-24 shrink-0 place-items-center overflow-hidden rounded-xl border border-dashed bg-muted/40 text-muted-foreground transition hover:border-primary hover:text-primary"
                :disabled="busy"
                @click="pick">
                <Loader2 v-if="busy" class="size-5 animate-spin" />
                <img v-else-if="preview" :src="preview" alt="" class="size-full object-cover" />
                <ImagePlus v-else class="size-6" />
            </button>

            <div class="min-w-0 flex-1">
                <div class="flex flex-wrap gap-2">
                    <button type="button" class="btn-outline !h-8 !text-xs" :disabled="busy" @click="pick">
                        {{ preview ? 'Replace' : 'Upload image' }}
                    </button>
                    <button
                        v-if="preview"
                        type="button"
                        class="btn-ghost !h-8 !text-xs text-destructive"
                        :disabled="busy"
                        @click="remove">
                        <Trash2 class="size-3.5" /> Remove
                    </button>
                </div>
                <p v-if="error" class="mt-1 text-xs text-destructive">{{ error }}</p>
                <p v-else class="mt-1 text-xs text-muted-foreground">{{ hint }}</p>
            </div>
        </div>

        <input ref="input" type="file" accept="image/jpeg,image/png,image/webp" class="hidden" @change="onFile" />
    </div>
</template>
