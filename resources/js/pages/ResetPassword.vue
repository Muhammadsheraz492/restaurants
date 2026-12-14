<script setup>
import { ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { Loader2 } from 'lucide-vue-next';
import { api } from '@/lib/http';
import AuthLayout from '@/layouts/AuthLayout.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import { isStrongPassword } from '@/lib/passwordRules';

const route = useRoute();
const router = useRouter();

// The emailed link carries both; they are sent back with the new password.
const form = ref({
    email: String(route.query.email || ''),
    token: String(route.query.token || ''),
    password: '',
    password_confirmation: '',
});
const errors = ref({});
const loading = ref(false);

async function submit() {
    if (loading.value) return;

    errors.value = {};
    loading.value = true;
    try {
        await api.post('/reset-password', form.value);
        router.replace({ name: 'login', query: { reset: '1' } });
    } catch (e) {
        const fieldErrors = e.response?.data?.errors;
        errors.value = fieldErrors
            ? Object.fromEntries(Object.entries(fieldErrors).map(([k, v]) => [k, v[0]]))
            : { token: e.response?.data?.message || 'Unable to reset your password.' };
    } finally {
        loading.value = false;
    }
}
</script>

<template>
    <AuthLayout title="Reset password" description="Please enter your new password below">
        <form @submit.prevent="submit">
            <div class="grid gap-6">
                <div class="grid gap-2">
                    <label class="label" for="email">Email</label>
                    <input
                        id="email"
                        v-model="form.email"
                        type="email"
                        name="email"
                        class="input mt-1 block w-full"
                        autocomplete="email"
                        readonly
                    />
                    <p v-if="errors.email" class="mt-2 text-sm text-destructive" role="alert">{{ errors.email }}</p>
                </div>

                <div class="grid gap-2">
                    <label class="label" for="password">Password</label>
                    <PasswordInput
                        id="password"
                        v-model="form.password"
                        strength
                        name="password"
                        autocomplete="new-password"
                        class="mt-1 block w-full"
                        autofocus
                        required
                        minlength="8"
                        placeholder="Password"
                    />
                    <p v-if="errors.password" class="text-sm text-destructive" role="alert">{{ errors.password }}</p>
                </div>

                <div class="grid gap-2">
                    <label class="label" for="password_confirmation">Confirm Password</label>
                    <PasswordInput
                        id="password_confirmation"
                        v-model="form.password_confirmation"
                        name="password_confirmation"
                        autocomplete="new-password"
                        class="mt-1 block w-full"
                        required
                        minlength="8"
                        placeholder="Confirm password"
                    />
                    <p v-if="errors.password_confirmation" class="text-sm text-destructive" role="alert">
                        {{ errors.password_confirmation }}
                    </p>
                </div>

                <p v-if="errors.token" class="text-sm text-destructive" role="alert">
                    {{ errors.token }}
                    <router-link
                        :to="{ name: 'password.forgot' }"
                        class="ml-1 text-foreground underline decoration-muted-foreground underline-offset-4 hover:decoration-current"
                    >
                        Request a new link
                    </router-link>
                </p>

                <button type="submit" class="btn-primary mt-4 w-full" :disabled="loading || !isStrongPassword(form.password)" data-test="reset-password-button">
                    <Loader2 v-if="loading" :size="16" class="animate-spin" />
                    Reset password
                </button>
            </div>
        </form>
    </AuthLayout>
</template>
