<script setup>
import { ref } from 'vue';
import { Loader2 } from 'lucide-vue-next';
import { api } from '@/lib/http';
import AuthLayout from '@/layouts/AuthLayout.vue';
import { autoHideRef } from '@/lib/autoHide';

const email = ref('');
const error = autoHideRef('');
const status = ref('');
const loading = ref(false);

async function submit() {
    if (loading.value) return;

    error.value = '';
    status.value = '';
    loading.value = true;
    try {
        // The server answers the same way whether or not the address exists,
        // so this screen never confirms which emails are on file.
        const { data } = await api.post('/forgot-password', { email: email.value.trim() });
        status.value = data.message;
    } catch (e) {
        error.value =
            Object.values(e.response?.data?.errors || {})[0]?.[0] ||
            e.response?.data?.message ||
            'Unable to send a reset link right now.';
    } finally {
        loading.value = false;
    }
}
</script>

<template>
    <AuthLayout title="Forgot password" description="Enter your email to receive a password reset link">
        <div v-if="status" class="mb-4 text-center text-sm font-medium text-emerald-700" role="status">
            {{ status }}
        </div>

        <div class="space-y-6">
            <form @submit.prevent="submit">
                <div class="grid gap-2">
                    <label class="label" for="email">Email address</label>
                    <input
                        id="email"
                        v-model="email"
                        type="email"
                        name="email"
                        class="input"
                        autocomplete="off"
                        autofocus
                        required
                        placeholder="email@example.com"
                    />
                    <p v-if="error" class="text-sm text-destructive" role="alert">{{ error }}</p>
                </div>

                <div class="my-6 flex items-center justify-start">
                    <button
                        type="submit"
                        class="btn-primary w-full"
                        :disabled="loading"
                        data-test="email-password-reset-link-button"
                    >
                        <Loader2 v-if="loading" :size="16" class="animate-spin" />
                        Email password reset link
                    </button>
                </div>
            </form>

            <div class="space-x-1 text-center text-sm text-muted-foreground">
                <span>Or, return to</span>
                <router-link
                    :to="{ name: 'login' }"
                    class="text-foreground underline decoration-muted-foreground underline-offset-4 transition-colors hover:decoration-current"
                >
                    log in
                </router-link>
            </div>
        </div>
    </AuthLayout>
</template>
