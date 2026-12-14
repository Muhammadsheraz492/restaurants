<script setup>
import { ref, computed, onMounted } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { SettingsApi } from '@/lib/settings';
import { useAuthStore } from '@/stores/auth';
import KpiCard from '@/components/KpiCard.vue';
import KpiGrid from '@/components/KpiGrid.vue';
import {
    ArrowLeft, Pencil, Copy, Lock, Check, Minus, LayoutGrid, KeyRound, Users, ShieldCheck,
} from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

/**
 * One role, read rather than edited.
 *
 * The list can only say "9 of 34 screens". This says which nine, grouped the
 * way the sidebar is, so "why can the waiter not open that?" is answered by
 * reading — without opening the edit matrix and risking a stray toggle.
 */
const route = useRoute();
const router = useRouter();
const auth = useAuthStore();

const role = ref(null);
const meta = ref({});
const loading = ref(true);
const error = autoHideRef('');

// Screens nobody granted are noise on a read-only page, but they are also the
// answer to "why can't they?", so they fold away rather than disappear.
const showAll = ref(false);

onMounted(load);

async function load() {
    loading.value = true;
    error.value = '';
    try {
        const res = await SettingsApi.roleDetail(route.params.id);
        role.value = res.data;
        meta.value = res.meta ?? {};
    } catch (e) {
        error.value =
            e.response?.data?.message || 'Could not load that role.';
    } finally {
        loading.value = false;
    }
}

const groups = computed(() => {
    const all = role.value?.groups ?? [];

    return showAll.value ? all : all.filter((g) => g.granted_count > 0);
});

const hiddenGroups = computed(
    () => (role.value?.groups ?? []).filter((g) => g.granted_count === 0).length,
);

function modulesOf(group) {
    return showAll.value ? group.modules : group.modules.filter((m) => m.granted_count > 0);
}
</script>

<template>
    <div>
        <button class="btn-ghost mb-4 !px-2 text-muted-foreground" @click="router.back()">
            <ArrowLeft class="size-4" /> Back to roles
        </button>

        <p v-if="error" class="rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive">
            {{ error }}
        </p>
        <p v-else-if="loading" class="text-muted-foreground">Loading…</p>

        <template v-else-if="role">
            <div class="mb-6 flex flex-wrap items-end justify-between gap-3">
                <div>
                    <div class="flex items-center gap-2">
                        <h1 class="text-2xl font-semibold tracking-tight">{{ role.label }}</h1>
                        <span v-if="role.is_locked" class="badge-warning">
                            <Lock class="mr-1 size-3" /> All access
                        </span>
                        <span v-else-if="role.is_system" class="badge-outline">Built-in</span>
                        <span v-else class="badge">Custom</span>
                    </div>
                    <p class="text-sm text-muted-foreground">
                        {{ role.description || 'No description.' }}
                    </p>
                </div>
                <div class="flex items-center gap-2">
                    <router-link
                        v-if="auth.can('settings.roles.create')"
                        :to="{ name: 'settings.roles.create', query: { from: role.id } }"
                        class="btn-outline"
                    >
                        <Copy class="size-4" /> Duplicate
                    </router-link>
                    <router-link
                        v-if="auth.can('settings.roles.edit')"
                        :to="{ name: 'settings.roles.edit', params: { id: role.id } }"
                        class="btn-primary"
                    >
                        <Pencil class="size-4" /> Edit
                    </router-link>
                </div>
            </div>

            <KpiGrid :cols="4">
                <KpiCard
                    label="Screens"
                    :value="`${role.screens_count} / ${meta.total_screens ?? 0}`"
                    tone="brand"
                    :icon="LayoutGrid"
                    sub="reachable in full"
                />
                <KpiCard
                    label="Abilities"
                    :value="`${role.permissions_count} / ${meta.total_permissions ?? 0}`"
                    tone="info"
                    :icon="KeyRound"
                    sub="individual permissions"
                />
                <KpiCard label="Users" :value="role.users_count" tone="success" :icon="Users" sub="on this role" />
                <KpiCard
                    label="Kind"
                    :value="role.is_locked ? 'Unrestricted' : role.is_system ? 'Built-in' : 'Custom'"
                    tone="muted"
                    :icon="ShieldCheck"
                    :sub="role.is_locked ? 'always complete' : role.is_system ? 'shipped as standard' : 'made here'"
                />
            </KpiGrid>

            <div class="grid gap-4 lg:grid-cols-3">
                <!-- What it reaches -->
                <div class="lg:col-span-2">
                    <div class="mb-3 flex items-center justify-between gap-3">
                        <h2 class="text-lg font-semibold">What this role reaches</h2>
                        <button
                            v-if="hiddenGroups || !showAll"
                            class="btn-ghost !h-8 text-sm text-muted-foreground"
                            @click="showAll = !showAll"
                        >
                            {{ showAll ? 'Only what is granted' : 'Show everything it cannot reach too' }}
                        </button>
                    </div>

                    <p v-if="!groups.length" class="rounded-xl border bg-card px-4 py-8 text-center text-sm text-muted-foreground">
                        This role grants nothing yet. Edit it to give it a screen to work on.
                    </p>

                    <div v-for="group in groups" :key="group.key" class="mb-4 rounded-xl border bg-card shadow-sm">
                        <div class="flex items-center justify-between gap-3 border-b px-4 py-2.5">
                            <h3 class="font-semibold text-foreground">{{ group.label }}</h3>
                            <span class="text-xs tabular-nums text-muted-foreground">
                                {{ group.granted_count }} / {{ group.total_count }} abilities
                            </span>
                        </div>
                        <div class="divide-y">
                            <div
                                v-for="module in modulesOf(group)"
                                :key="module.key"
                                class="px-4 py-3"
                            >
                                <div class="flex items-center justify-between gap-3">
                                    <span class="text-sm font-medium text-foreground">{{ module.label }}</span>
                                    <span
                                        class="badge shrink-0 !text-[10px]"
                                        :class="
                                            module.granted_count === module.total_count
                                                ? 'badge-success'
                                                : module.granted_count
                                                  ? 'badge-warning'
                                                  : 'badge-outline'
                                        "
                                    >
                                        {{ module.granted_count }} / {{ module.total_count }}
                                    </span>
                                </div>
                                <div class="mt-1.5 flex flex-wrap gap-1.5">
                                    <span
                                        v-for="ability in module.abilities"
                                        :key="ability.permission"
                                        class="inline-flex items-center gap-1 rounded-md px-1.5 py-0.5 text-[11px]"
                                        :class="
                                            ability.granted
                                                ? 'bg-emerald-500/10 text-emerald-700 dark:text-emerald-400'
                                                : 'bg-muted text-muted-foreground/70'
                                        "
                                        :title="ability.permission"
                                    >
                                        <Check v-if="ability.granted" class="size-3" />
                                        <Minus v-else class="size-3" />
                                        {{ ability.label }}
                                    </span>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Who is on it -->
                <div>
                    <h2 class="mb-3 text-lg font-semibold">Who is on it</h2>
                    <div class="rounded-xl border bg-card shadow-sm">
                        <p v-if="!role.users.length" class="px-4 py-8 text-center text-sm text-muted-foreground">
                            Nobody holds this role yet.
                        </p>
                        <router-link
                            v-for="user in role.users"
                            :key="user.id"
                            :to="{ name: 'settings.users' }"
                            class="flex items-center justify-between gap-3 border-b px-4 py-2.5 last:border-0 hover:bg-muted/50"
                        >
                            <span class="min-w-0">
                                <span class="block truncate text-sm font-medium text-foreground">{{ user.name }}</span>
                                <span class="block truncate text-xs text-muted-foreground">{{ user.email }}</span>
                            </span>
                            <span class="shrink-0 text-right">
                                <span class="badge" :class="user.is_active ? 'badge-success' : 'badge-outline'">
                                    {{ user.is_active ? 'Active' : 'Disabled' }}
                                </span>
                                <span class="mt-0.5 block text-[11px] text-muted-foreground">
                                    {{ user.branch || 'All branches' }}
                                </span>
                            </span>
                        </router-link>
                    </div>
                </div>
            </div>
        </template>
    </div>
</template>
