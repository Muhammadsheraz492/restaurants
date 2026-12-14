<script setup>
import { ref } from 'vue';
import { KeyRound, Loader2 } from 'lucide-vue-next';
import { SettingsApi } from '@/lib/settings';
import PasswordInput from '@/components/PasswordInput.vue';
import { isStrongPassword } from '@/lib/passwordRules';
import UserSettingsLayout from '@/layouts/UserSettingsLayout.vue';

/* Change your own password. Open to every signed-in user, whatever their role —
 * nobody needs a permission to look after their own account. The current
 * password is asked for so a till left unlocked cannot be used to take the
 * account over. */

const blank = () => ({ current_password: '', password: '', password_confirmation: '' });

const form = ref(blank());
const errors = ref({});
const saving = ref(false);
const saved = ref(false);
let savedTimer = null;

async function save() {
    if (saving.value) return;

    saving.value = true;
    errors.value = {};
    saved.value = false;
    try {
        await SettingsApi.updatePassword(form.value);
        form.value = blank();
        saved.value = true;
        clearTimeout(savedTimer);
        savedTimer = setTimeout(() => (saved.value = false), 3000);
    } catch (e) {
        const fieldErrors = e.response?.data?.errors;
        errors.value = fieldErrors
            ? Object.fromEntries(Object.entries(fieldErrors).map(([k, v]) => [k, v[0]]))
            : { current_password: e.response?.data?.message || 'Could not update the password.' };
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
                    <KeyRound class="size-5 text-primary" /> Update password
</h2>
                <p class="text-sm text-muted-foreground">Ensure your account is using a long, random password to stay secure</p>
            </div>

            <form class="space-y-6" @submit.prevent="save">
                <div class="grid gap-2">
                    <label class="label" for="current_password">Current password</label>
                    <PasswordInput
                        id="current_password"
                        v-model="form.current_password"
                        name="current_password"
                        autocomplete="current-password"
                        placeholder="Current password"
                        required
                    />
                    <p v-if="errors.current_password" class="text-sm text-destructive" role="alert">{{ errors.current_password }}</p>
                </div>

                <div class="grid gap-2">
                    <label class="label" for="password">New password</label>
                    <PasswordInput
                        id="password"
                        v-model="form.password"
                        strength
                        name="password"
                        autocomplete="new-password"
                        placeholder="New password"
                        minlength="8"
                        required
                    />
                    <p v-if="errors.password" class="text-sm text-destructive" role="alert">{{ errors.password }}</p>
                </div>

                <div class="grid gap-2">
                    <label class="label" for="password_confirmation">Confirm password</label>
                    <PasswordInput
                        id="password_confirmation"
                        v-model="form.password_confirmation"
                        name="password_confirmation"
                        autocomplete="new-password"
                        placeholder="Confirm password"
                        minlength="8"
                        required
                    />
                    <p v-if="errors.password_confirmation" class="text-sm text-destructive" role="alert">
                        {{ errors.password_confirmation }}
                    </p>
                </div>

                <div class="flex items-center gap-4">
                    <button type="submit" class="btn-primary" :disabled="saving || !isStrongPassword(form.password)" data-test="update-password-button">
                        <Loader2 v-if="saving" :size="16" class="animate-spin" />
                        Save password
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
