<script setup>
import { ref } from 'vue';
import { Loader2, UserRound } from 'lucide-vue-next';
import UserSettingsLayout from '@/layouts/UserSettingsLayout.vue';
import { SettingsApi } from '@/lib/settings';
import { useAuthStore } from '@/stores/auth';

const auth = useAuthStore();

const form = ref({
    name: auth.user?.name || '',
    email: auth.user?.email || '',
});
const errors = ref({});
const saving = ref(false);
const saved = ref(false);
let savedTimer = null;

function validationErrors(error) {
    const fieldErrors = error.response?.data?.errors;
    if (!fieldErrors) return { form: error.response?.data?.message || 'Could not update your profile.' };

    return Object.fromEntries(
        Object.entries(fieldErrors).map(([key, value]) => [key, Array.isArray(value) ? value[0] : value]),
    );
}

async function save() {
    if (saving.value) return;

    saving.value = true;
    errors.value = {};
    saved.value = false;

    try {
        await SettingsApi.updateProfile(form.value);
        await auth.fetchMe();
        form.value = {
            name: auth.user?.name || form.value.name,
            email: auth.user?.email || form.value.email,
        };
        saved.value = true;
        clearTimeout(savedTimer);
        savedTimer = setTimeout(() => (saved.value = false), 3000);
    } catch (error) {
        errors.value = validationErrors(error);
    } finally {
        saving.value = false;
    }
}
</script>

<template>
    <UserSettingsLayout>
        <div class="space-y-6">
            <div>
                <h2 class="flex items-center gap-2 text-lg font-semibold tracking-tight">
                    <UserRound class="size-5 text-primary" /> Profile information
                </h2>
                <p class="text-sm text-muted-foreground">Update your name and email address</p>
            </div>

            <form class="space-y-6" @submit.prevent="save">
                <div class="grid gap-2">
                    <label class="label" for="profile-name">Name</label>
                    <input
                        id="profile-name"
                        v-model="form.name"
                        class="input"
                        name="name"
                        autocomplete="name"
                        placeholder="Full name"
                        maxlength="255"
                        required
                    />
                    <p v-if="errors.name" class="text-sm text-destructive" role="alert">{{ errors.name }}</p>
                </div>

                <div class="grid gap-2">
                    <label class="label" for="profile-email">Email address</label>
                    <input
                        id="profile-email"
                        v-model="form.email"
                        class="input"
                        name="email"
                        type="email"
                        autocomplete="username"
                        placeholder="Email address"
                        maxlength="255"
                        required
                    />
                    <p v-if="errors.email" class="text-sm text-destructive" role="alert">{{ errors.email }}</p>
                </div>

                <p v-if="errors.form" class="text-sm text-destructive" role="alert">{{ errors.form }}</p>

                <div class="flex items-center gap-4">
                    <button type="submit" class="btn-primary" :disabled="saving" data-test="update-profile-button">
                        <Loader2 v-if="saving" :size="16" class="animate-spin" />
                        Save
                    </button>
                    <transition
                        enter-active-class="transition ease-in-out"
                        enter-from-class="opacity-0"
                        leave-active-class="transition ease-in-out"
                        leave-to-class="opacity-0"
                    >
                        <p v-show="saved" class="text-sm text-muted-foreground">Saved.</p>
                    </transition>
                </div>
            </form>
        </div>
    </UserSettingsLayout>
</template>
