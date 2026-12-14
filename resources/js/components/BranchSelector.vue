<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { Building2, Check, ChevronDown, GitBranch, LayoutGrid } from 'lucide-vue-next';
import { toast } from 'vue-sonner';
import { useAuthStore } from '@/stores/auth';
import { api } from '@/lib/http';

const props = defineProps({
    // The terminal has several actions competing for the first mobile row.
    // Keep the branch control icon-sized below `sm`, while retaining the
    // branch name at wider sizes and everywhere else this component is used.
    compact: { type: Boolean, default: false },
});

const auth = useAuthStore();
const route = useRoute();
const router = useRouter();
const open = ref(false);
const loading = ref(false);
const selector = ref(null);

const branches = computed(() => auth.user?.branches || []);
const currentId = computed(() => {
    if (!auth.user) return null;
    return Object.prototype.hasOwnProperty.call(auth.user, 'current_branch_id')
        ? auth.user.current_branch_id
        : auth.user.branch_id ?? null;
});
const current = computed(() => branches.value.find((branch) => branch.id === currentId.value) || null);
const canSwitch = computed(() => branches.value.length > 1);
const canViewAll = computed(() => branches.value.length > 1 || !!auth.user?.is_admin);

// A detail/form URL contains an id that may not exist in the newly selected
// branch. Leave that URL before refreshing the branch context; otherwise the
// remounted page immediately asks the API for the old record and shows a 404.
// Index/list pages stay where they are and simply reload for the new branch.
const BRANCH_SWITCH_FALLBACKS = {
    'pos.sales.show': 'pos.history',
    'customers.show': 'customers.index',
    'delivery.rider': 'delivery.setup',
    'pricing.rules.show': 'pricing.rules',
    'pricing.combos.show': 'pricing.combos',
    'kds.stations.show': 'kds.stations',
    'catalogue.menu-items.show': 'catalogue.menu-items',
    'catalogue.menu-items.edit': 'catalogue.menu-items',
    'catalogue.modifier-groups.edit': 'catalogue.modifier-groups',
    'catalogue.inventory.show': 'catalogue.inventory',
    'inventory.stock.show': 'inventory.stock',
    'inventory.counts.sheet': 'inventory.counts',
    'hr.employees.create': 'hr.employees',
    'hr.employees.show': 'hr.employees',
    'hr.employees.edit': 'hr.employees',
    'hr.attendance.employee': 'hr.attendance.report',
    'hr.attendance.show': 'hr.attendance',
    'hr.payroll.new': 'hr.payroll',
    'hr.payroll.run': 'hr.payroll',
    'hr.payroll.edit': 'hr.payroll',
    'hr.commissions.employee': 'hr.commissions',
    'purchasing.orders.create': 'purchasing.orders',
    'purchasing.orders.show': 'purchasing.orders',
    'purchasing.orders.edit': 'purchasing.orders',
    'purchasing.receipts.create': 'purchasing.receipts',
    'purchasing.returns.create': 'purchasing.returns',
};

function closeOnOutside(event) {
    if (!selector.value?.contains(event.target)) open.value = false;
}

function closeOnEscape(event) {
    if (event.key === 'Escape') open.value = false;
}

onMounted(() => {
    document.addEventListener('pointerdown', closeOnOutside);
    document.addEventListener('keydown', closeOnEscape);
});

onBeforeUnmount(() => {
    document.removeEventListener('pointerdown', closeOnOutside);
    document.removeEventListener('keydown', closeOnEscape);
});

async function switchBranch(branchId) {
    if (loading.value || branchId === currentId.value) {
        open.value = false;
        return;
    }

    loading.value = true;
    try {
        const response = await api.post('/v1/me/branch', { branch_id: branchId });
        if (response.data?.data?.pos && auth.tenant) {
            auth.tenant.pos = response.data.data.pos;
        }
        open.value = false;

        const fallback = BRANCH_SWITCH_FALLBACKS[route.name];
        if (fallback) {
            // Navigate away before fetchMe updates the layout key. This avoids
            // a detail component making one last request for the old branch.
            await router.replace({ name: fallback });
        }

        // TenantLayout keys the active page by this context, so list screens
        // remount and reload their branch data without a browser reload.
        await auth.fetchMe();
    } catch (error) {
        // The shared API client already displays the server message in a toast.
        // Keep this guard for unexpected client-side failures.
        if (!error?.response) toast.error(error?.message || 'Could not switch branch.');
    } finally {
        loading.value = false;
    }
}
</script>

<template>
    <div v-if="branches.length" ref="selector" class="relative min-w-0">
        <div
            v-if="!canSwitch"
            class="flex min-w-0 items-center gap-2 rounded-md border text-sm"
            :class="props.compact
                ? 'h-10 w-10 shrink-0 justify-center px-0 sm:h-8 sm:w-auto sm:justify-start sm:px-2.5'
                : 'h-8 px-3'"
            :title="current?.name || (canViewAll ? 'All Branches' : 'Branch')"
        >
            <GitBranch class="size-4 shrink-0 text-muted-foreground" />
            <span :class="props.compact ? 'hidden max-w-[150px] truncate sm:inline' : 'max-w-[150px] truncate'">{{ current?.name || 'Branch' }}</span>
        </div>

        <button
            v-else
            type="button"
            class="flex min-w-0 items-center gap-2 rounded-md border bg-background text-sm transition-colors hover:bg-muted disabled:cursor-wait disabled:opacity-60"
            :class="props.compact
                ? 'h-10 w-10 shrink-0 justify-center px-0 sm:h-8 sm:w-auto sm:justify-start sm:px-2.5'
                : 'h-8 px-2.5'"
            :disabled="loading"
            aria-label="Switch branch"
            :aria-expanded="open"
            aria-haspopup="menu"
            :title="current?.name || (canViewAll ? 'All Branches' : 'Switch branch')"
            @click.stop="open = !open"
        >
            <GitBranch class="size-4 text-muted-foreground" />
            <span :class="props.compact ? 'hidden max-w-[150px] min-w-0 truncate sm:inline' : 'max-w-[150px] truncate'">{{ current?.name || (canViewAll ? 'All Branches' : 'Branch') }}</span>
            <ChevronDown class="size-4 shrink-0 text-muted-foreground" :class="props.compact ? 'hidden sm:block' : ''" />
        </button>

        <div
            v-if="open"
            class="absolute right-0 z-[300] mt-1 w-56 max-w-[calc(100vw-1rem)] rounded-lg border bg-popover p-1 text-popover-foreground shadow-lg"
            role="menu"
        >
            <p class="px-2 py-1.5 text-xs font-semibold text-muted-foreground">Switch branch</p>
            <button
                v-if="canViewAll"
                type="button"
                class="flex w-full items-center gap-2 rounded-md px-2 py-2 text-left text-sm transition-colors hover:bg-accent hover:text-accent-foreground disabled:opacity-60"
                :disabled="loading"
                @click="switchBranch(null)"
            >
                <LayoutGrid class="size-4 shrink-0" />
                <span class="min-w-0 flex-1 truncate">All Branches</span>
                <Check v-if="currentId === null" class="size-4 text-primary" />
            </button>
            <div v-if="canViewAll" class="my-1 border-t" />
            <button
                v-for="branch in branches"
                :key="branch.id"
                type="button"
                class="flex w-full items-center gap-2 rounded-md px-2 py-2 text-left text-sm transition-colors hover:bg-accent hover:text-accent-foreground disabled:opacity-60"
                :disabled="loading"
                @click="switchBranch(branch.id)"
            >
                <Building2 class="size-4 shrink-0" />
                <span class="min-w-0 flex-1 truncate">{{ branch.name }}</span>
                <span v-if="branch.is_main" class="text-xs text-muted-foreground">Main</span>
                <Check v-if="branch.id === currentId" class="size-4 text-primary" />
            </button>
        </div>
    </div>
</template>
