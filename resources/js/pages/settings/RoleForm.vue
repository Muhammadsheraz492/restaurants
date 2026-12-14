<script setup>
import { ref, computed, onMounted } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { SettingsApi } from '@/lib/settings';
import ToggleSwitch from '@/components/ToggleSwitch.vue';
import { useAuthStore } from '@/stores/auth';
import {
    ArrowLeft, Lock, Loader2, Search, X, ShieldCheck, LayoutDashboard, ShoppingCart, LayoutGrid, Users,
    Tags, UtensilsCrossed, ChefHat, Warehouse, ClipboardList, UserCog, Calculator, FileBarChart, Plug,
    Settings, Folder,
} from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

/**
 * Create or edit one role, and everything it may reach.
 *
 * Full width: the header carries the save button on the right, the role's
 * own details sit in one compact card with the "Allow all access" switch, and
 * every nav section is a card of its own — packed into columns so the whole
 * catalogue is in view on a wide screen, with a search to jump to one screen.
 *
 * ONE SWITCH PER SCREEN, deliberately. Turning "POS Terminal" on grants
 * everything that screen does; the individual actions behind it are not shown.
 * Where two different people share a screen the catalogue splits it into two
 * rows instead — "Cash drawer" is the cashier's side, "Cash drawer supervision"
 * the manager's — so a single switch never quietly hands over both.
 *
 * A screen can still read as half-on: the built-in roles are seeded with
 * hand-picked abilities, so the switch shows its in-between state until someone
 * touches it, and one tap then makes it all or nothing.
 */

const route = useRoute();
const router = useRouter();

const isEdit = computed(() => !!route.params.id);

const catalogue = ref([]);
const meta = ref({});
const roles = ref([]);
const loading = ref(true);
const busy = ref(false);
const error = autoHideRef('');

const form = ref({ id: null, name: '', label: '', description: '', is_system: false, is_locked: false });
const granted = ref(new Set());

const total = computed(() => meta.value.total_permissions || 0);
const grantedCount = computed(() => granted.value.size);
const allAccess = computed(() => total.value > 0 && grantedCount.value === total.value);

/** Screens fully switched on, which is the unit this screen actually grants in. */
const screensOn = computed(() =>
    catalogue.value.reduce((sum, group) => sum + groupGranted(group), 0)
);
const readOnly = computed(() => form.value.is_locked);
const roleLabel = computed(() => form.value.label || form.value.name);
const roleName = computed({
    get: () => (form.value.is_system ? roleLabel.value : form.value.name),
    set: (value) => {
        if (!form.value.is_system) form.value.name = value;
    },
});

// A role can only be given what the person building it holds themselves — the
// server refuses the rest, so the screen does not offer it (RBAC-008).
const auth = useAuthStore();
const canGrant = (permission) => auth.can(permission);
const limited = computed(() => !auth.isAdmin);
const canSave = computed(() => !busy.value && !readOnly.value && (form.value.is_system || !!form.value.name.trim()));

// The sidebar's own icon for each section, so the two read as the same place.
const GROUP_ICONS = {
    dashboard: LayoutDashboard,
    pos: ShoppingCart,
    tables: LayoutGrid,
    customers: Users,
    pricing: Tags,
    catalogue: UtensilsCrossed,
    kitchen: ChefHat,
    inventory: Warehouse,
    purchasing: ClipboardList,
    hr: UserCog,
    accounting: Calculator,
    reports: FileBarChart,
    integrations: Plug,
    settings: Settings,
};

// Narrow the sections to the screens whose name (or section) matches.
const search = ref('');
const visibleGroups = computed(() => {
    const q = search.value.trim().toLowerCase();
    if (!q) return catalogue.value;

    return catalogue.value
        .map((group) => ({
            group,
            modules: group.label.toLowerCase().includes(q)
                ? group.modules
                : group.modules.filter((m) => m.label.toLowerCase().includes(q)),
        }))
        .filter((g) => g.modules.length)
        .map(({ group, modules }) => ({ ...group, modules, _full: group }));
});

onMounted(load);

async function load() {
    loading.value = true;
    error.value = '';
    try {
        const payload = await SettingsApi.roles();
        catalogue.value = payload.catalogue;
        meta.value = payload.meta;
        roles.value = payload.data;

        if (isEdit.value) {
            const role = roles.value.find((r) => String(r.id) === String(route.params.id));

            if (!role) {
                error.value = 'That role no longer exists.';
                return;
            }

            form.value = {
                id: role.id,
                name: role.name,
                label: role.label || role.name,
                description: role.description || '',
                is_system: role.is_system,
                is_locked: role.is_locked,
            };
            granted.value = new Set(role.permissions);
        } else {
            // "Duplicate" arrives as ?from=<roleId> and pre-ticks that role's grants.
            const source = roles.value.find((r) => String(r.id) === String(route.query.from));

            form.value = {
                id: null,
                name: source ? `${source.label || source.name} copy` : '',
                label: '',
                description: source?.description || '',
                is_system: false,
                is_locked: false,
            };
            granted.value = new Set(source?.permissions || []);
        }
    } catch (e) {
        error.value = message(e, 'Could not load the permission list.');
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

// --- Toggling ---------------------------------------------------------------

function modulePermissions(module) {
    return module.abilities.map((a) => a.permission);
}

function moduleGrantable(module) {
    return modulePermissions(module).every(canGrant);
}

/**
 * 'on' (everything this screen does), 'off', or 'partial' — which only comes
 * from a seeded built-in role, since the switch itself is all-or-nothing.
 */
function moduleState(module) {
    const all = modulePermissions(module);
    const count = all.filter((p) => granted.value.has(p)).length;

    if (count === 0) return 'off';

    return count === all.length ? 'on' : 'partial';
}

function toggleModule(module) {
    if (readOnly.value || !moduleGrantable(module)) return;

    const next = new Set(granted.value);
    const turnOn = moduleState(module) !== 'on';

    modulePermissions(module).forEach((p) => (turnOn ? next.add(p) : next.delete(p)));
    granted.value = next;
}

function groupPermissions(group) {
    if (group._full) group = group._full;
    return group.modules.flatMap((m) => m.abilities.map((a) => a.permission));
}

/** How many of a section's screens are fully switched on. */
function groupGranted(group) {
    if (group._full) group = group._full;
    return group.modules.filter((m) => moduleState(m) === 'on').length;
}

function groupState(group) {
    // Measured in permissions, not screens: a section with one half-on screen
    // is 'partial', which is what the switch should show.
    const all = groupPermissions(group);
    const count = all.filter((p) => granted.value.has(p)).length;

    if (count === 0) return 'off';

    return count === all.length ? 'on' : 'partial';
}

function toggleGroup(group) {
    if (readOnly.value) return;

    const next = new Set(granted.value);
    const turnOn = groupState(group) !== 'on';

    groupPermissions(group).filter(canGrant).forEach((p) => (turnOn ? next.add(p) : next.delete(p)));
    granted.value = next;
}

function toggleAllAccess() {
    if (readOnly.value || limited.value) return;

    if (allAccess.value) {
        granted.value = new Set();
        return;
    }

    const next = new Set();
    catalogue.value.forEach((g) => groupPermissions(g).forEach((p) => next.add(p)));
    granted.value = next;
}

// --- Saving -----------------------------------------------------------------

async function save() {
    busy.value = true;
    error.value = '';
    try {
        const payload = {
            description: form.value.description || null,
            permissions: [...granted.value],
        };

        // Built-in role names are referenced by code and seeded data, so the API
        // refuses a rename; don't send one.
        if (!form.value.is_system) payload.name = form.value.name;

        if (isEdit.value) await SettingsApi.updateRole(form.value.id, payload);
        else await SettingsApi.createRole(payload);

        router.push({ name: 'settings.roles' });
    } catch (e) {
        error.value = message(e, 'Could not save the role.');
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <div class="space-y-5">
        <!-- Header: title on the left, the buttons on the right. -->
        <div>
            <div class="flex flex-wrap items-center gap-3">
                <router-link
                    :to="{ name: 'settings.roles' }"
                    class="rounded-md border bg-muted/40 p-2 text-muted-foreground transition-colors hover:bg-muted hover:text-foreground"
                    aria-label="Back to roles"
                >
                    <ArrowLeft class="size-5" />
                </router-link>
                <div class="min-w-0 flex-1">
                    <h1 class="truncate text-lg font-semibold tracking-tight text-foreground">
                        {{ isEdit ? `Edit role${roleLabel ? ' · ' + roleLabel : ''}` : 'New role' }}
                    </h1>
                    <p class="truncate text-sm text-muted-foreground">
                        {{ isEdit ? 'Update the role and what it can reach.' : 'Name the role, then switch on the screens it should reach.' }}
                    </p>
                </div>
                <div class="flex shrink-0 items-center gap-2">
                    <span
                        v-if="!loading"
                        class="hidden rounded-full border px-2.5 py-1 text-xs tabular-nums text-muted-foreground sm:inline-flex"
                    >
                        <span class="font-semibold text-foreground">{{ screensOn }}</span>&nbsp;/ {{ meta.total_modules }} screens
                    </span>
                    <router-link :to="{ name: 'settings.roles' }" class="btn-ghost">Cancel</router-link>
                    <button class="btn-primary" :disabled="!canSave" @click="save">
                        <Loader2 v-if="busy" class="size-4 animate-spin" />
                        {{ busy ? 'Saving…' : isEdit ? 'Update role' : 'Create role' }}
                    </button>
                </div>
            </div>
        </div>

        <div v-if="loading" class="flex items-center gap-2 text-muted-foreground">
            <Loader2 class="size-4 animate-spin" /> Loading…
        </div>

        <template v-else>
            <p
                v-if="error"
                class="rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive"
            >
                {{ error }}
            </p>

            <div
                v-if="readOnly"
                class="flex items-start gap-2 rounded-lg border border-amber-200 bg-amber-50 px-4 py-2.5 text-sm text-amber-700"
            >
                <Lock class="mt-0.5 size-4 shrink-0" />
                <span>
                    The admin role always holds every permission and cannot be edited. It is how you get
                    back in if another role is set up wrongly — give someone the admin role to hand them
                    the whole system.
                </span>
            </div>

            <p
                v-else-if="limited"
                class="flex items-start gap-2 rounded-lg border bg-muted/40 px-4 py-2.5 text-sm text-muted-foreground"
            >
                <Lock class="mt-0.5 size-4 shrink-0" />
                <span>You can only give a role the screens your own role has. The rest are greyed out.</span>
            </p>

            <!-- Role details -->
            <!-- Three fields on one line, each a label over a control of the
                 same height, so they line up edge to edge. -->
            <div class="rounded-xl border bg-card p-5 shadow-sm">
                <div class="grid gap-4 md:grid-cols-2 lg:grid-cols-[minmax(0,1fr)_minmax(0,1.6fr)_minmax(0,1fr)]">
                    <div>
                        <label class="label">
                            Role name
                            <span v-if="!form.is_system" class="text-destructive">*</span>
                            <span v-else-if="!readOnly" class="font-normal text-muted-foreground">(built-in, fixed)</span>
                        </label>
                        <input
                            v-model="roleName"
                            type="text"
                            class="input !h-10"
                            placeholder="Head chef"
                            :disabled="readOnly || form.is_system"
                        />
                    </div>
                    <div>
                        <label class="label">Description</label>
                        <input
                            v-model="form.description"
                            type="text"
                            class="input !h-10"
                            placeholder="Runs the kitchen and orders stock"
                            :disabled="readOnly"
                        />
                    </div>
                    <div class="md:col-span-2 lg:col-span-1">
                        <label class="label">Access</label>
                        <div
                            class="flex h-10 items-center justify-between gap-3 rounded-md border px-3 shadow-sm"
                            :class="allAccess ? 'border-primary/40 bg-primary/5' : 'border-input'"
                        >
                            <span class="flex min-w-0 items-center gap-2 text-sm font-medium text-foreground">
                                <ShieldCheck class="size-4 shrink-0 text-primary" />
                                <span class="truncate">Allow all access</span>
                            </span>
                            <ToggleSwitch
                                :model-value="allAccess"
                                :disabled="readOnly || limited"
                                label="Allow all access"
                                @change="toggleAllAccess"
                            />
                        </div>
                    </div>
                </div>
            </div>

            <!-- Find a screen -->
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 class="text-base font-semibold text-foreground">Permissions</h2>
                    <p class="text-sm text-muted-foreground">Switch on a whole section, or the screens inside it one by one.</p>
                </div>
                <div class="relative w-full sm:w-72">
                    <Search class="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                    <input v-model="search" type="search" class="input pl-9 pr-9" placeholder="Find a screen…" />
                    <button
                        v-if="search"
                        class="absolute right-2 top-1/2 -translate-y-1/2 rounded p-1 text-muted-foreground hover:text-foreground"
                        aria-label="Clear search"
                        @click="search = ''"
                    >
                        <X class="size-3.5" />
                    </button>
                </div>
            </div>

            <p v-if="!visibleGroups.length" class="rounded-xl border border-dashed py-10 text-center text-sm text-muted-foreground">
                No screen matches “{{ search }}”.
            </p>

            <!-- Sections: packed into columns so the whole list fits on a wide screen. -->
            <div class="gap-6 md:columns-2 2xl:columns-3">
                <section
                    v-for="group in visibleGroups"
                    :key="group.key"
                    class="mb-6 break-inside-avoid overflow-hidden rounded-xl border-2 bg-card shadow-md transition-colors"
                    :class="groupState(group) === 'off' ? 'border-border' : 'border-primary/30'"
                >
                    <header
                        class="flex items-center gap-3 border-b-2 px-4 py-3.5"
                        :class="groupState(group) === 'off' ? 'border-border bg-muted/60' : 'border-primary/20 bg-primary/10'"
                    >
                        <div
                            class="flex size-8 shrink-0 items-center justify-center rounded-lg"
                            :class="groupState(group) === 'off' ? 'bg-muted text-muted-foreground' : 'bg-primary/10 text-primary'"
                        >
                            <component :is="GROUP_ICONS[group.key] || Folder" class="size-4" />
                        </div>
                        <div class="min-w-0 flex-1">
                            <h3 class="truncate text-sm font-semibold text-foreground">{{ group.label }}</h3>
                            <p class="text-xs tabular-nums text-muted-foreground">
                                {{ groupGranted(group) }} of {{ (group._full || group).modules.length }} screens
                            </p>
                        </div>
                        <ToggleSwitch
                            :model-value="groupState(group) === 'on'"
                            :indeterminate="groupState(group) === 'partial'"
                            :disabled="readOnly || !groupPermissions(group).some(canGrant)"
                            :label="`Toggle all of ${group.label}`"
                            @change="toggleGroup(group)"
                        />
                    </header>

                    <ul class="divide-y">
                        <li v-for="module in group.modules" :key="module.key">
                            <button
                                type="button"
                                class="flex w-full items-center justify-between gap-3 px-4 py-2.5 text-left transition-colors"
                                :class="readOnly || !moduleGrantable(module) ? 'cursor-not-allowed opacity-60' : 'hover:bg-muted/50'"
                                :disabled="readOnly || !moduleGrantable(module)"
                                :title="!readOnly && !moduleGrantable(module) ? 'Your own role does not include this screen, so you cannot give it' : undefined"
                                @click="toggleModule(module)"
                            >
                                <span
                                    class="text-sm"
                                    :class="moduleState(module) === 'off' ? 'text-muted-foreground' : 'font-medium text-foreground'"
                                >
                                    {{ module.label }}
                                </span>
                                <ToggleSwitch
                                    :model-value="moduleState(module) === 'on'"
                                    :indeterminate="moduleState(module) === 'partial'"
                                    :disabled="readOnly || !moduleGrantable(module)"
                                    :label="module.label"
                                    class="pointer-events-none"
                                />
                            </button>
                        </li>
                    </ul>
                </section>
            </div>
        </template>
    </div>
</template>
