<script setup>
import { ref, onMounted } from 'vue';
import { useRouter, useRoute } from 'vue-router';
import { PlatformApi } from '@/lib/platform';
import FormSection from '@/components/FormSection.vue';
import { ArrowLeft, Save } from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

const router = useRouter();
const route = useRoute();
const id = route.params.id;

const loading = ref(true);
const saving = ref(false);
const error = autoHideRef('');
const form = ref({ name: '', slug: '' });

onMounted(async () => {
    try {
        const tenant = await PlatformApi.getTenant(id);
        form.value = { name: tenant.name, slug: tenant.slug };
    } finally {
        loading.value = false;
    }
});

async function submit() {
    saving.value = true;
    error.value = '';
    try {
        await PlatformApi.updateTenant(id, form.value);
        router.push({ name: 'platform.tenant', params: { id } });
    } catch (e) {
        error.value =
            Object.values(e.response?.data?.errors || {})[0]?.[0] ||
            e.response?.data?.message ||
            'Failed to save tenant.';
    } finally {
        saving.value = false;
    }
}
</script>

<template>
    <div>
        <div class="mb-6 flex items-center gap-4">
            <button class="btn-ghost !h-9 !w-9 !px-0" @click="router.push({ name: 'platform.tenant', params: { id } })">
                <ArrowLeft class="size-4" />
            </button>
            <div>
                <h1 class="text-2xl font-semibold tracking-tight">Edit tenant</h1>
                <p class="text-sm text-muted-foreground">Update the business details</p>
            </div>
        </div>

        <p v-if="loading" class="text-muted-foreground">Loading…</p>

        <form v-else class="grid gap-6 lg:grid-cols-3" @submit.prevent="submit">
            <div class="space-y-6 lg:col-span-2">
                <FormSection title="Business">
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <label class="label">Business name</label>
                            <input v-model="form.name" class="input" />
                        </div>
                        <div>
                            <label class="label">Slug</label>
                            <input v-model="form.slug" class="input" />
                            <p class="mt-1 text-xs text-muted-foreground">Used internally to identify the tenant.</p>
                        </div>
                    </div>
                </FormSection>
            </div>

            <div class="space-y-6">
                <div class="rounded-xl border bg-card p-4 shadow-sm">
                    <p v-if="error" class="mb-3 text-sm text-destructive">{{ error }}</p>
                    <button type="submit" class="btn-primary w-full" :disabled="saving">
                        <Save class="size-4" />
                        {{ saving ? 'Saving…' : 'Save changes' }}
                    </button>
                </div>
            </div>
        </form>
    </div>
</template>
