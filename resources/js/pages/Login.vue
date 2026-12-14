<script setup>
import { ref } from 'vue';
import { useRouter, useRoute } from 'vue-router';
import { Loader2 } from 'lucide-vue-next';
import { api } from '@/lib/http';
import { applySignIn, markRemembered, resetRememberedSession } from '@/lib/session';
import { homeRoute } from '@/router';
import AuthLayout from '@/layouts/AuthLayout.vue';
import PasswordInput from '@/components/PasswordInput.vue';

const router = useRouter();
const route = useRoute();
const form = ref({ email: '', password: '', remember: false });
const errors = ref({});
const loading = ref(false);

// Shown after a password reset sends the person back here.
const status = ref(route.query.reset === '1' ? 'Your password has been reset. Log in with your new password.' : '');

async function submit() {
    // Guard against a double click / double Enter before Vue has re-rendered
    // the disabled button — one request per attempt, never two.
    if (loading.value) return;

    errors.value = {};
    status.value = '';
    loading.value = true;
    try {
        // One endpoint for everyone; `type` decides where we land.
        const { data } = await api.post('/login', {
            email: form.value.email.trim(),
            password: form.value.password,
            remember: form.value.remember,
        });

        // "Remember me" is handled server-side: the response carries an
        // httpOnly cookie backed by the account's remember token. Nothing
        // long-lived is stored in the browser by us.
        markRemembered(form.value.remember);
        if (applySignIn(data) === 'super_admin') {
            router.replace({ name: 'platform.dashboard' });
        } else {
            router.replace(route.query.redirect || homeRoute());
        }
        resetRememberedSession();
    } catch (e) {
        const fieldErrors = e.response?.data?.errors;
        errors.value = fieldErrors
            ? Object.fromEntries(Object.entries(fieldErrors).map(([k, v]) => [k, v[0]]))
            : { email: e.response?.data?.message || 'Unable to log in.' };
        form.value.password = '';
    } finally {
        loading.value = false;
    }
}
</script>

<template>
    <AuthLayout title="Log in to your account" description="Enter your email and password below to log in">
        <div v-if="status" class="mb-4 text-center text-sm font-medium text-emerald-700">
            {{ status }}
        </div>

        <form class="flex flex-col gap-6" @submit.prevent="submit">
            <div class="grid gap-6">
                <div class="grid gap-2">
                    <label class="label" for="email">Email address</label>
                    <input
                        id="email"
                        v-model="form.email"
                        type="email"
                        name="email"
                        class="input"
                        required
                        autofocus
                        tabindex="1"
                        autocomplete="email"
                        placeholder="email@example.com"
                    />
                    <p v-if="errors.email" class="text-sm text-destructive" role="alert">{{ errors.email }}</p>
                </div>

                <div class="grid gap-2">
                    <div class="flex items-center justify-between">
                        <label class="label mb-0" for="password">Password</label>
                        <router-link
                            :to="{ name: 'password.forgot' }"
                            class="text-sm text-foreground underline decoration-muted-foreground underline-offset-4 transition-colors hover:decoration-current"
                            tabindex="5"
                        >
                            Forgot password?
                        </router-link>
                    </div>
                    <PasswordInput
                        id="password"
                        v-model="form.password"
                        name="password"
                        required
                        tabindex="2"
                        autocomplete="current-password"
                        placeholder="Password"
                    />
                    <p v-if="errors.password" class="text-sm text-destructive" role="alert">{{ errors.password }}</p>
                </div>

                <div class="flex items-center justify-between">
                    <label class="flex cursor-pointer items-center space-x-3 text-sm font-medium" for="remember">
                        <input
                            id="remember"
                            v-model="form.remember"
                            type="checkbox"
                            name="remember"
                            tabindex="3"
                            class="h-4 w-4 rounded border-input text-primary focus:ring-1 focus:ring-ring"
                        />
                        <span>Remember me</span>
                    </label>
                </div>

                <button
                    type="submit"
                    class="btn-primary mt-4 w-full"
                    tabindex="4"
                    :disabled="loading"
                    data-test="login-button"
                >
                    <Loader2 v-if="loading" :size="16" class="animate-spin" />
                    Log in
                </button>
            </div>
        </form>
    </AuthLayout>
</template>
