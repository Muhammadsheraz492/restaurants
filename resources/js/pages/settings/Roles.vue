<script setup>
import { ref, computed, onMounted } from 'vue';
import { useRouter } from 'vue-router';
import { SettingsApi } from '@/lib/settings';
import { useAuthStore } from '@/stores/auth';
import DataTable from '@/components/DataTable.vue';
import FilterBar from '@/components/FilterBar.vue';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import {
    Plus, Pencil, Trash2, Lock, Copy, Eye, Shield, ShieldCheck, ShieldAlert, UserCog, Users,
} from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

/**
 * Roles list.
 *
 * Editing a role — and the whole permission matrix — happens on its own page
 * (RoleForm.vue) rather than inline, so the matrix has room to breathe; reading
 * one happens on RoleShow.vue, which says WHICH screens a role reaches rather
 * than only how many.
 */

const router = useRouter();
const auth = useAuthStore();

const roles = ref([]);
const meta = ref({});
const loading = ref(true);
const busy = ref(false);
const error = autoHideRef('');
// Failures inside a dialog are shown in that dialog, not on the page behind it.
const dialogError = autoHideRef('');
const notice = autoHideRef('');
const deleteTarget = ref(null);

const filters = ref({ q: '', type: '', access: '', usage: '' });

const fields = [
    { key: 'q', type: 'search', placeholder: 'Role name or description…' },
    {
        key: 'type',
        type: 'select',
        label: 'Type',
        any: 'Built-in and custom',
        options: [
            { value: 'system', label: 'Built-in' },
            { value: 'custom', label: 'Custom' },
        ],
    },
    {
        key: 'access',
        type: 'select',
        label: 'Access',
        any: 'Any access',
        options: [
            { value: 'full', label: 'Every screen' },
            { value: 'partial', label: 'Some screens' },
            { value: 'none', label: 'No screens yet' },
        ],
    },
    {
        key: 'usage',
        type: 'select',
        label: 'In use',
        any: 'Used and unused',
        options: [
            { value: 'assigned', label: 'Someone is on it' },
            { value: 'unused', label: 'Nobody is on it' },
        ],
    },
];

const kpis = computed(() => meta.value.kpis ?? null);

onMounted(load);

async function load() {
    loading.value = true;
    error.value = '';
    try {
        const payload = await SettingsApi.roles({
            q: filters.value.q || undefined,
            type: filters.value.type || undefined,
            access: filters.value.access || undefined,
            usage: filters.value.usage || undefined,
        });
        roles.value = payload.data;
        meta.value = payload.meta;
    } catch (e) {
        error.value = message(e, 'Could not load roles.');
    } finally {
        loading.value = false;
    }
}

function message(e, fallback) {
    return (
        Object.values(e.response?.data?.errors || {})[0]?.[0] ||
        e.response?.data?.message ||
        fallback
    );
}

// Laid out like the inventory-pos roles list: who the role is, what it is
// for, how many people hold it, how much it opens, and what you can do to it.
const columns = [
    { key: 'label', label: 'Role', sortable: true },
    { key: 'description', label: 'Description' },
    { key: 'users_count', label: 'Users', align: 'center', sortable: true },
    { key: 'permissions_count', label: 'Permissions', align: 'center', sortable: true },
    { key: 'row_actions', label: 'Actions', align: 'right' },
];

function view(role) {
    router.push({ name: 'settings.roles.show', params: { id: role.id } });
}

function edit(role) {
    router.push({ name: 'settings.roles.edit', params: { id: role.id } });
}

function duplicate(role) {
    router.push({ name: 'settings.roles.create', query: { from: role.id } });
}

async function confirmDelete() {
    busy.value = true;
    dialogError.value = '';
    try {
        await SettingsApi.deleteRole(deleteTarget.value.id);
        notice.value = `“${deleteTarget.value.label}” deleted.`;
        deleteTarget.value = null;
        await load();
    } catch (e) {
        dialogError.value = message(e, 'Could not delete the role.');
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <div>
        <div class="mb-6 flex flex-wrap items-end justify-between gap-3">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight">Roles &amp; permissions</h1>
                <p class="text-sm text-muted-foreground">
                    Every role, and what each one is allowed to reach
                </p>
            </div>
            <router-link
                v-if="auth.can('settings.roles.create')"
                :to="{ name: 'settings.roles.create' }"
                class="btn-primary"
            >
                <Plus class="size-4" /> New role
            </router-link>
        </div>

        <KpiGrid v-if="kpis" :cols="4">
            <KpiCard label="Roles" :value="kpis.total" tone="brand" :icon="UserCog" sub="on the books" />
            <KpiCard label="Built-in" :value="kpis.system" tone="info" :icon="ShieldCheck" sub="shipped with the system" />
            <KpiCard label="Custom" :value="kpis.custom" tone="success" :icon="Users" sub="made here" />
            <KpiCard label="Nobody on them" :value="kpis.unused" tone="warning" :icon="ShieldAlert" sub="new, or forgotten" />
        </KpiGrid>

        <FilterBar v-model="filters" :fields="fields" @change="load" />

        <p
            v-if="notice"
            class="mb-4 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-2.5 text-sm text-emerald-700"
        >
            {{ notice }}
        </p>
        <p
            v-if="error"
            class="mb-4 rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive"
        >
            {{ error }}
        </p>

        <DataTable
            :columns="columns"
            :rows="roles"
            :loading="loading"
            item-label="roles"
            empty="No roles match these filters."
            :on-row-click="view"
        >
            <template #cell-label="{ row: role }">
                <div class="flex items-center gap-3">
                    <div
                        class="flex size-10 shrink-0 items-center justify-center rounded-lg"
                        :class="role.is_locked ? 'bg-amber-100 text-amber-700' : 'bg-primary/10 text-primary'"
                    >
                        <Lock v-if="role.is_locked" class="size-5" />
                        <Shield v-else class="size-5" />
                    </div>
                    <div class="min-w-0">
                        <p class="font-medium text-foreground">{{ role.label }}</p>
                        <span v-if="role.is_locked" class="badge-warning mt-0.5">All access</span>
                        <span v-else-if="role.is_system" class="badge-outline mt-0.5">Built-in</span>
                        <span v-else class="badge mt-0.5">Custom</span>
                    </div>
                </div>
            </template>

            <template #cell-description="{ row: role }">
                <p class="max-w-md truncate text-muted-foreground" :title="role.description || ''">
                    {{ role.description || 'No description' }}
                </p>
            </template>

            <template #cell-users_count="{ row: role }">
                <span
                    class="inline-flex min-w-6 items-center justify-center gap-1 rounded-full px-1.5 py-px text-xs tabular-nums"
                    :class="role.users_count ? 'bg-muted font-medium text-foreground' : 'text-muted-foreground'"
                >
                    <Users v-if="role.users_count" class="size-3" />
                    {{ role.users_count || '—' }}
                </span>
            </template>

            <template #cell-permissions_count="{ row: role }">
                <span
                    class="inline-flex items-center rounded-full border px-2 py-px text-xs tabular-nums"
                    :class="role.permissions_count ? 'border-primary/20 bg-primary/5 font-medium text-primary' : 'text-muted-foreground'"
                    :title="`${role.screens_count} of ${meta.total_screens} screens`"
                >
                    {{ role.permissions_count }} / {{ meta.total_permissions }}
                </span>
            </template>

            <template #cell-row_actions="{ row: role }">
                <div class="flex items-center justify-end gap-1" @click.stop>
                    <button class="btn-ghost !h-8 !px-2.5 text-xs" title="What can it reach?" @click="view(role)">
                        <Eye class="size-4" /> View
                    </button>
                    <button
                        v-if="auth.can('settings.roles.edit') && !role.is_locked"
                        class="btn-ghost !h-8 !px-2.5 text-xs"
                        title="Edit"
                        @click="edit(role)"
                    >
                        <Pencil class="size-4" /> Edit
                    </button>
                    <button
                        v-if="auth.can('settings.roles.create')"
                        class="btn-ghost !h-8 !w-8 !px-0"
                        title="Duplicate"
                        aria-label="Duplicate"
                        @click="duplicate(role)"
                    >
                        <Copy class="size-4" />
                    </button>
                    <button
                        v-if="auth.can('settings.roles.delete') && !role.is_system"
                        class="btn-ghost !h-8 !w-8 !px-0 text-destructive hover:text-destructive"
                        title="Delete"
                        aria-label="Delete"
                        @click="deleteTarget = role; dialogError = ''"
                    >
                        <Trash2 class="size-4" />
                    </button>
                </div>
            </template>
        </DataTable>

        <!-- Delete confirmation -->
        <teleport to="body">
            <div v-if="deleteTarget" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="deleteTarget = null"></div>
                <div class="card relative z-10 sm:max-h-[calc(100svh-2rem)] w-full max-w-md sm:overflow-y-auto">
                    <h2 class="text-lg font-semibold text-foreground">Delete “{{ deleteTarget.label }}”?</h2>
                    <p class="mt-2 text-sm text-muted-foreground">
                        This cannot be undone. Anyone still on this role must be moved to another one first.
                    </p>
                    <p v-if="dialogError" class="mt-3 rounded-md border border-destructive/20 bg-destructive/10 px-3 py-2 text-sm text-destructive">{{ dialogError }}</p>
                    <div class="mt-6 flex flex-wrap justify-end gap-2">
                        <button class="btn-ghost" @click="deleteTarget = null">Cancel</button>
                        <button class="btn-destructive" :disabled="busy" @click="confirmDelete">
                            {{ busy ? 'Deleting…' : 'Delete role' }}
                        </button>
                    </div>
                </div>
            </div>
        </teleport>
    </div>
</template>
