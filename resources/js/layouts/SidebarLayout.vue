<script setup>
import { computed, ref, watch, onMounted, onBeforeUnmount, nextTick,
} from "vue";
import { RouterLink, useRoute, useRouter } from "vue-router";
import { LogOut, ChevronRight, Menu, X, PanelLeftClose, PanelLeftOpen,
    Settings,
    KeyRound,
    ChevronUp,
} from "lucide-vue-next";
import ThemeToggle from "@/components/ThemeToggle.vue";
import BranchSelector from "@/components/BranchSelector.vue";
import { pageTitleFor } from "@/lib/pageMeta";

const route = useRoute();
const router = useRouter();

const itemPath = (item) => router.resolve({ name: item.name }).path;

/**
 * A nav item is active when the current path matches its target, but only the
 * MOST SPECIFIC match wins. Register lives at /app/pos and Register session at
 * /app/pos/session, so a plain prefix test would light both up at once; here the
 * shorter target loses because a longer sibling target also matches the route.
 * Items marked `exact` (index pages such as Overview at /platform) match only
 * their own path, while a section like Tenants still covers /tenants/:id.
 */
function isActive(item) {
    const target = itemPath(item);
    const matches = (path) => route.path === path || route.path.startsWith(path + "/");

    if (item.exact) {
        return route.path === target;
    }
    if (!matches(target)) {
        return false;
    }

    // Another nav entry sits deeper on this same path — let that one own it.
    return !allTargets.value.some((other) => other.length > target.length && matches(other),);
}

/**
 * App shell modelled on the inventory-pos shadcn "inset" sidebar: a light
 * sidebar with grouped nav (lucide icons, rounded menu buttons, accent active
 * state), a user block in the footer, and the page rendered inside a framed
 * card. Nav groups: [{ label, items: [{ name, label, icon }] }] where icon is
 * a lucide component.
 */
const props = defineProps({
    brand: { type: String, default: "Restaurant POS" },
    subtitle: { type: String, default: "" },
    groups: { type: Array, default: () => [] },
    userName: { type: String, default: "" },
    userEmail: { type: String, default: "" },
});

const emit = defineEmits(["logout"]);

/** Every nav target across all groups — used to find the most specific match. */
const allTargets = computed(() =>
    props.groups.flatMap((g) => g.items || []).map((i) => itemPath(i)),
);

const initials = computed(() => {
    const parts = (props.userName || "?").trim().split(/\s+/);
    return ((parts[0]?.[0] || "") + (parts[1]?.[0] || "")).toUpperCase() || "?";
});

const menuBtn =
    'sidebar-menu-item';

/* ---- Accordion nav (mirrors inventory-pos NavGroup) ---------------------- */
// Groups collapse into a single clickable header; clicking one reveals its
// items indented under a rule. A group holding the current route opens itself,
// so deep-linking or a page refresh never lands you in a collapsed section.
const openGroups = ref(new Set());

/* ---- Mobile drawer -------------------------------------------------------- */
// Below lg the sidebar is an off-canvas drawer behind a hamburger; picking a
// page closes it, so does the backdrop or Escape.
const drawerOpen = ref(false);
const sidebarCollapsed = ref(false);
const userMenuOpen = ref(false);
const collapsedGroupKey = ref(null);
const collapsedFlyoutStyle = ref({});
const hoverTooltip = ref({ visible: false, label: "", top: 0, left: 0 });
const groupButtonRefs = new Map();
const isIconRail = computed(() => sidebarCollapsed.value && !drawerOpen.value);

watch(() => route.fullPath, () => {    drawerOpen.value = false;    collapsedGroupKey.value = null;
        userMenuOpen.value = false;    hideRailTooltip();
    },
);
function onKeydown(e) {
    if (e.key === "Escape") {
        drawerOpen.value = false;
        collapsedGroupKey.value = null;
        userMenuOpen.value = false;
        hideRailTooltip();
    }
}
function onPointerdown(e) {
    const target = e.target;

    if (
        userMenuOpen.value &&
        !(
            target instanceof Element &&
            target.closest("[data-sidebar-user-menu]")
        )
    ) {
        userMenuOpen.value = false;
    }

    if (!collapsedGroupKey.value) return;

    const button = groupButtonRefs.get(collapsedGroupKey.value);
    if (button?.contains(target)) return;
    if (target instanceof Element && target.closest('[data-sidebar-flyout]')) return;

    collapsedGroupKey.value = null;
    hideRailTooltip();
}
function showRailTooltip(label, e) {
    if (!isIconRail.value || collapsedGroupKey.value) return;

    const target = e.currentTarget;
    if (!(target instanceof HTMLElement)) return;

    const rect = target.getBoundingClientRect();
    hoverTooltip.value = {
        visible: true,
        label,
        top: rect.top + rect.height / 2,
        left: rect.right + 8,
    };
}
function hideRailTooltip() {
    hoverTooltip.value.visible = false;
}
onMounted(() => {
    window.addEventListener("keydown", onKeydown);
    document.addEventListener("pointerdown", onPointerdown);
});
onBeforeUnmount(() => {
    window.removeEventListener("keydown", onKeydown);
    document.removeEventListener("pointerdown", onPointerdown);
});

const groupKey = (group, index) => group.label || `group-${index}`;
const isSingle = (group) => (group.items?.length ?? 0) === 1;
const hasActiveItem = (group) => (group.items || []).some((item) => isActive(item));
const breadcrumbs = computed(() => {
    const trail = [];

    const group = props.groups.find((g) => (g.items || []).some((entry) => isActive(entry)));
    if (group) {
        const item = group.items.find((entry) => isActive(entry));
        if (!isSingle(group) && group.label && group.label !== item.label) {
            trail.push({ label: group.label, to: { name: group.items[0].name } });
        }
        trail.push({ label: item.label, to: { name: item.name } });

        // A screen under the item (an order, a stock item, an edit form).
        const title = pageTitleFor(route);
        if (route.name !== item.name && title && title !== item.label) {
            trail.push({ label: title, to: null });
        }
    } else if (route.name === "no-access") {
        // GEN-008: name the screen that was asked for, under its own section
        // when the sidebar has it, rather than a generic fallback.
        const from = route.query.from ? router.resolve({ name: String(route.query.from) }) : null;
        const fromGroup = from && props.groups.find((g) => (g.items || []).some((entry) => entry.name === from.name));
        const fromItem = fromGroup?.items.find((entry) => entry.name === from.name);

        if (fromItem) {
            if (!isSingle(fromGroup)) trail.push({ label: fromGroup.label, to: { name: fromGroup.items[0].name } });
            trail.push({ label: fromItem.label, to: null });
        } else {
            trail.push({ label: "No access", to: null });
            if (from && pageTitleFor(from)) trail.push({ label: pageTitleFor(from), to: null });
        }
    } else {
        // Screens outside the sidebar say where they belong in their route meta.
        if (route.meta?.navigationGroup) {
            trail.push({
                label: route.meta.navigationGroup,
                to: route.meta.navigationGroupRoute ? { name: route.meta.navigationGroupRoute } : null,
            });
        }
        trail.push({ label: route.meta?.navigationLabel || pageTitleFor(route) || "Overview", to: null });
    }

    // The current page is never a link.
    trail[trail.length - 1] = { ...trail[trail.length - 1], to: null };

    return trail;
});

function isGroupOpen(group, index) {
    return openGroups.value.has(groupKey(group, index));
}

function toggleGroup(group, index) {
    const key = groupKey(group, index);
    const next = new Set(openGroups.value);
    next.has(key) ? next.delete(key) : next.add(key);
    openGroups.value = next;
}

function setGroupButtonRef(group, index, element) {
    const key = groupKey(group, index);
    if (element) {
        groupButtonRefs.set(key, element);
    } else {
        groupButtonRefs.delete(key);
    }
}

async function openCollapsedGroup(group, index) {
    const key = groupKey(group, index);
    if (collapsedGroupKey.value === key) {
        collapsedGroupKey.value = null;
        hideRailTooltip();
        return;
    }

    collapsedGroupKey.value = key;
    await nextTick();

    const button = groupButtonRefs.get(key);
    if (!button) return;

    const rect = button.getBoundingClientRect();
    const panelHeight = Math.min(360, 56 + (group.items?.length ?? 0) * 36);
    const top = Math.max(8, Math.min(rect.top, window.innerHeight - panelHeight - 8));
    const left = Math.min(rect.right + 8, window.innerWidth - 224 - 8);
    collapsedFlyoutStyle.value = { top: `${top}px`, left: `${Math.max(8, left)}px` };
}

function handleGroupClick(group, index) {
    if (isIconRail.value) {
        openCollapsedGroup(group, index);
        return;
    }

    collapsedGroupKey.value = null;
    hideRailTooltip();
    toggleGroup(group, index);
}

// Keep the active section open as the route changes, without collapsing any
// section the user opened by hand.
watch(
    () => [route.path, props.groups],
    () => {
        const next = new Set(openGroups.value);
        props.groups.forEach((group, index) => {
            if (!isSingle(group) && hasActiveItem(group))
                next.add(groupKey(group, index));
        });
        openGroups.value = next;
    },
    { immediate: true, deep: true },
);
</script>

<template>
    <div
        class="app-shell-canvas flex h-svh min-h-0 w-full max-w-full overflow-hidden text-sidebar-foreground"
    >
        <!-- Backdrop behind the mobile drawer -->
        <div
            v-if="drawerOpen"
            class="fixed inset-0 z-40 bg-black/40 lg:hidden"
            @click="drawerOpen = false"
        ></div>

        <!-- Sidebar: a drawer on phones and tablets, a fixed column from lg up -->
        <aside
            class="app-sidebar fixed inset-y-0 left-0 z-50 flex h-svh w-64 shrink-0 flex-col gap-2 p-3 shadow-sm transition-[width,transform] duration-200 lg:ml-2 lg:sticky lg:top-4 lg:h-[calc(100svh-2rem)] lg:translate-x-0 lg:rounded-2xl lg:shadow-sm"
            :class="[drawerOpen ? 'translate-x-0' : '-translate-x-full',
                isIconRail ? 'lg:w-16' : 'lg:w-64',
            ]"
        >
            <!-- Brand -->
            <div
                :class="
                    isIconRail
                        ? 'flex flex-col items-center rounded-lg p-1'
                        : 'flex items-center gap-2 rounded-lg p-1'
                "
            >
                <div
                    class="sidebar-brand-mark flex aspect-square size-8 items-center justify-center rounded-lg text-sm font-bold text-primary-foreground"
                >
                    R
                </div>
                <div
                    v-if="!isIconRail"
                    class="grid min-w-0 flex-1 text-left leading-tight"
                >
                    <span
                        class="truncate text-sm font-semibold text-sidebar-foreground"
                        >{{ brand }}</span
                    >
                    <span
                        v-if="subtitle"
                        class="truncate text-xs text-muted-foreground"
                        >{{ subtitle }}</span
                    >
                </div>
                <button
                    class="flex size-8 shrink-0 items-center justify-center rounded-lg text-muted-foreground hover:bg-primary/10 hover:text-primary lg:hidden"
                    aria-label="Close menu"
                    @click="drawerOpen = false"
                >
                    <X class="size-4" />
                </button>
            </div>

            <!-- Nav — collapsible sections, one open section at a glance -->
            <nav
                class="app-scrollbar flex-1 space-y-0.5 overflow-x-hidden overflow-y-auto px-1.5 py-0.5"
            >
                <template v-for="(group, gi) in groups" :key="gi">
                    <!-- A one-item section (Dashboard) is just a link: nothing to expand. -->
                    <RouterLink
                        v-if="isSingle(group)"
                        :to="{ name: group.items[0].name }"
                        :class="[
                            menuBtn,
                            isIconRail
                                ? 'justify-center overflow-visible px-0'
                                : '',
                            isActive(group.items[0])
                                ? 'sidebar-menu-item-active'
                                : '',
                        ]"
                        :title="isIconRail ? group.items[0].label : undefined"
                        @mouseenter="
                            showRailTooltip(group.items[0].label, $event)
                        "
                        @mouseleave="hideRailTooltip"
                        @focus="showRailTooltip(group.items[0].label, $event)"
                        @blur="hideRailTooltip"
                    >
                        <component
                            :is="group.items[0].icon || group.icon"
                            class="size-4 shrink-0"
                        />
                        <span v-if="!isIconRail" class="truncate">{{
                            group.items[0].label
                        }}</span>
                    </RouterLink>

                    <!-- Multi-item section: header toggles, items slide in below. -->
                    <div v-else class="relative">
                        <button
                            type="button"
                            :ref="
                                (element) =>
                                    setGroupButtonRef(group, gi, element)
                            "
                            :class="[
                                menuBtn,
                                isIconRail
                                    ? 'justify-center overflow-visible px-0'
                                    : '',
                                hasActiveItem(group) &&
                                (isIconRail || !isGroupOpen(group, gi))
                                    ? 'sidebar-menu-item-active'
                                    : '',
                            ]"
                            :title="isIconRail ? group.label : undefined"
                            :aria-expanded="
                                isIconRail
                                    ? collapsedGroupKey === groupKey(group, gi)
                                    : isGroupOpen(group, gi)
                            "
                            @mouseenter="showRailTooltip(group.label, $event)"
                            @mouseleave="hideRailTooltip"
                            @focus="showRailTooltip(group.label, $event)"
                            @blur="hideRailTooltip"
                            @click="handleGroupClick(group, gi)"
                        >
                            <component
                                :is="group.icon"
                                v-if="group.icon"
                                class="size-4 shrink-0"
                            />
                            <span v-if="!isIconRail" class="truncate">{{
                                group.label
                            }}</span>
                            <ChevronRight
                                v-if="!isIconRail"
                                class="ml-auto size-4 shrink-0 transition-transform duration-200"
                                :class="
                                    isGroupOpen(group, gi) ? 'rotate-90' : ''
                                "
                            />
                        </button>

                        <Teleport to="body">
                            <div
                                v-if="
                                    isIconRail &&
                                    collapsedGroupKey === groupKey(group, gi)
                                "
                                class="fixed z-[100] max-h-[calc(100vh-1rem)] w-52 overflow-y-auto rounded-lg border border-border bg-popover p-1.5 text-popover-foreground shadow-xl"
                                :style="collapsedFlyoutStyle"
                                data-sidebar-flyout
                                @click.stop
                            >
                                <div
                                    class="px-2 py-1.5 text-xs font-semibold text-muted-foreground"
                                >
                                    {{ group.label }}
                                </div>
                                <RouterLink
                                    v-for="item in group.items"
                                    :key="item.name"
                                    :to="{ name: item.name }"
                                    class="flex min-h-8 items-center gap-2 rounded-md px-2 py-1.5 text-sm hover:bg-primary/10 hover:text-primary"
                                    :class="
                                        isActive(item)
                                            ? 'bg-primary/10 font-medium text-primary'
                                            : ''
                                    "
                                >
                                    <component
                                        :is="item.icon"
                                        class="size-4 shrink-0"
                                    />
                                    <span class="truncate">{{
                                        item.label
                                    }}</span>
                                </RouterLink>
                            </div>
                        </Teleport>

                        <div
                            v-show="!isIconRail && isGroupOpen(group, gi)"
                            class="mx-3 mt-0.5 space-y-0.5 border-l border-sidebar-border pl-2"
                        >
                            <RouterLink
                                v-for="item in group.items"
                                :key="item.name"
                                :to="{ name: item.name }"
                                :class="[
                                    menuBtn,
                                    isIconRail
                                        ? 'justify-center overflow-visible px-0'
                                        : '',
                                    isActive(item)
                                        ? 'sidebar-menu-item-active'
                                        : '',
                                ]"
                                :title="isIconRail ? item.label : undefined"
                            >
                                <component
                                    :is="item.icon"
                                    class="size-4 shrink-0"
                                />
                                <span class="truncate">{{ item.label }}</span>
                            </RouterLink>
                        </div>
                    </div>
                </template>
            </nav>

            <!-- Inventory POS-style rail: the boundary is also a collapse target. -->
            <button
                type="button"
                class="group absolute inset-y-0 -right-4 z-[60] hidden w-4 -translate-x-1/2 cursor-w-resize items-center justify-center lg:flex"
                :class="isIconRail ? 'cursor-e-resize' : 'cursor-w-resize'"
                :title="isIconRail ? 'Expand sidebar' : 'Collapse sidebar'"
                :aria-label="isIconRail ? 'Expand sidebar' : 'Collapse sidebar'"
                @click="sidebarCollapsed = !sidebarCollapsed"
            >
                <span
                    class="h-full w-px bg-transparent transition-colors group-hover:bg-sidebar-border"
                ></span>
            </button>

            <!-- User footer -->
            <div
                data-sidebar-user-menu
                :class="[
                    isIconRail ? 'relative rounded-md p-1' : 'relative rounded-md sidebar-profile',
                    userMenuOpen ? 'z-[70]' : '',
                ]"
            >
                <div
                    :class="
                        isIconRail
                            ? 'flex flex-col items-center gap-1 rounded-md p-0.5'
                            : 'flex items-center gap-2 rounded-md p-1.5'
                    "
                >
                    <button
                        type="button"
                        class="flex min-w-0 flex-1 items-center gap-2 rounded-md text-left hover:bg-primary/10"
                        :class="isIconRail ? 'justify-center' : 'p-1'"
                        :aria-expanded="userMenuOpen"
                        aria-label="Open user settings"
                        @click="userMenuOpen = !userMenuOpen"
                    >
                        <span class="flex size-8 shrink-0 items-center justify-center rounded-lg bg-primary/10 text-xs font-semibold text-primary">
                            {{ initials }}
                        </span>
                        <span v-if="!isIconRail" class="grid min-w-0 flex-1 leading-tight">
                            <span class="truncate text-sm font-medium text-sidebar-foreground">{{ userName }}</span>
                            <span v-if="userEmail" class="truncate text-xs text-muted-foreground">{{ userEmail }}</span>
                        </span>
                        <ChevronUp
                            v-if="!isIconRail"
                            class="size-4 shrink-0 text-muted-foreground transition-transform"
                            :class="userMenuOpen ? '' : 'rotate-180'"
                        />
                    </button>
                </div>

                <div
                    v-if="userMenuOpen"
                    class="absolute bottom-full left-0 z-[80] mb-2 w-56 rounded-xl border border-border bg-popover p-1.5 text-popover-foreground shadow-xl"
                >
                    <div class="border-b border-border px-2.5 py-2">
                        <p class="truncate text-sm font-medium">{{ userName }}</p>
                        <p v-if="userEmail" class="truncate text-xs text-muted-foreground">{{ userEmail }}</p>
                    </div>
                    <div class="flex flex-col gap-1">

                        <RouterLink :to="{ name: 'settings.profile' }" class="menu-item mt-1 hover:bg-primary/10">
                            <Settings class="size-4" />
                            <span>Settings</span>
                        </RouterLink>
                        <button @click="emit('logout')" class="menu-item hover:bg-primary/10">
                            <LogOut class="size-4" />
                            <span>Logout</span>
                        </button>
                    </div>
                </div>
            </div>
        </aside>

        <Teleport to="body">
            <div
                v-if="isIconRail && hoverTooltip.visible && !collapsedGroupKey"
                class="pointer-events-none fixed z-[110] -translate-y-1/2 whitespace-nowrap rounded-md bg-foreground px-2 py-1 text-xs text-background shadow-md"
                :style="{
                    top: `${hoverTooltip.top}px`,
                    left: `${hoverTooltip.left}px`,
                }"
            >
                {{ hoverTooltip.label }}
            </div>
        </Teleport>

        <!-- Inset content: edge to edge on phones, a framed card from lg up -->
        <div
            class="flex min-h-0 min-w-0 flex-1 flex-col lg:pb-4 lg:pl-3 lg:pr-4 lg:pt-4"
        >
            <div
                class="app-content-shell flex min-h-0 min-w-0 max-w-full flex-1 flex-col overflow-hidden bg-background lg:rounded-2xl"
            >
                <!-- Shared top bar: mobile navigation plus the persistent
                     appearance control; page-specific header content can ride
                     alongside the brand when a screen provides it. -->
                <header
                    class="app-topbar relative z-50 flex h-14 shrink-0 items-center gap-2 border-b px-4 lg:px-6"
                >
                    <button
                        class="btn-ghost !h-9 !w-9 !px-0 lg:hidden"
                        aria-label="Open menu"
                        @click="drawerOpen = true"
                    >
                        <Menu class="size-5" />
                    </button>
                    <button
                        type="button"
                        class="btn-ghost hidden !h-8 !w-8 !px-0 lg:inline-flex"
                        :title="
                            isIconRail ? 'Expand sidebar' : 'Collapse sidebar'
                        "
                        :aria-label="
                            isIconRail ? 'Expand sidebar' : 'Collapse sidebar'
                        "
                        @click="sidebarCollapsed = !sidebarCollapsed"
                    >
                        <PanelLeftOpen v-if="isIconRail" class="size-4" />
                        <PanelLeftClose v-else class="size-4" />
                    </button>
                    <nav aria-label="Breadcrumb" class="min-w-0 flex-1">
                        <ol class="flex min-w-0 items-center gap-2 text-sm">
                            <template v-for="(crumb, index) in breadcrumbs" :key="`${index}-${crumb.label}`">
                                <li
                                    class="min-w-0 items-center"
                                    :class="index === breadcrumbs.length - 1 ? 'flex' : 'hidden sm:flex'"
                                >
                                    <RouterLink
                                        v-if="crumb.to"
                                        :to="crumb.to"
                                        class="truncate text-muted-foreground transition-colors hover:text-foreground"
                                    >{{ crumb.label }}</RouterLink>
                                    <span
                                        v-else
                                        class="truncate"
                                        :class="index === breadcrumbs.length - 1 ? 'font-medium text-foreground' : 'text-muted-foreground'"
                                        :aria-current="index === breadcrumbs.length - 1 ? 'page' : undefined"
                                    >{{ crumb.label }}</span>
                                </li>
                                <li v-if="index < breadcrumbs.length - 1" aria-hidden="true" class="hidden sm:block">
                                    <ChevronRight class="size-3.5 text-muted-foreground/60" />
                                </li>
                            </template>
                        </ol>
                    </nav>
                    <slot name="header" />
                    <div
                        class="ml-auto flex shrink-0 items-center gap-1 sm:gap-2"
                    >
                        <BranchSelector compact />
                        <ThemeToggle />
                    </div>
                </header>
                <main
                    class="app-scrollbar min-h-0 min-w-0 max-w-full flex-1 overflow-x-hidden overflow-y-auto p-4 sm:p-6"
                >
                    <slot />
                </main>
            </div>
        </div>
    </div>
</template>
