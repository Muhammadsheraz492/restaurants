<script setup>
import { onMounted } from 'vue';
import { useRouter } from 'vue-router';
import { usePlatformAuthStore } from '@/stores/platformAuth';
import SidebarLayout from '@/layouts/SidebarLayout.vue';
import { LayoutDashboard, Building2, Tags } from 'lucide-vue-next';

const router = useRouter();
const platformAuth = usePlatformAuthStore();

onMounted(() => {
    if (!platformAuth.admin) platformAuth.fetchMe();
});

async function logout() {
    await platformAuth.logout();
    router.replace({ name: 'login' });
}

// Overview is its own single-item group so it renders as a plain link, while
// the billing section collapses like the tenant app's sections.
const groups = [
    {
        label: 'Overview',
        icon: LayoutDashboard,
        items: [{ name: 'platform.dashboard', label: 'Overview', icon: LayoutDashboard, exact: true }],
    },
    {
        label: 'Platform',
        icon: Building2,
        items: [
            { name: 'platform.tenants', label: 'Tenants', icon: Building2 },
            { name: 'platform.plans', label: 'Plans', icon: Tags },
        ],
    },
];
</script>

<template>
    <SidebarLayout
        brand="Platform Admin"
        subtitle="Restaurant POS"
        :groups="groups"
        :user-name="platformAuth.admin?.name || ''"
        :user-email="platformAuth.admin?.email || ''"
        @logout="logout"
    >
        <router-view />
    </SidebarLayout>
</template>
