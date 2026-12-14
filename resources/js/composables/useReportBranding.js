import { computed } from 'vue';
import { useAuthStore } from '@/stores/auth';
import { printThemeVars } from '@/lib/printTheme';

/**
 * What a printed report's letterhead shows: the business name and logo from
 * the Appearance settings, the branch in context, and the brand colours. The
 * server PDF reads the same branding setting, so both match.
 */
export function useReportBranding() {
    const auth = useAuthStore();

    const businessName = computed(() => auth.tenant?.branding?.business_name || auth.tenant?.name || 'Restaurant');
    const logoUrl = computed(() => auth.tenant?.branding?.logo_url || '');
    const printTheme = computed(() => printThemeVars(auth.tenant?.branding?.primary_color));

    const branchLabel = computed(() => {
        const user = auth.user;
        if (!user) return 'Current branch';

        const currentId = Object.prototype.hasOwnProperty.call(user, 'current_branch_id')
            ? user.current_branch_id
            : user.branch_id ?? null;

        if (currentId === null || currentId === undefined) {
            return auth.isAdmin ? 'All branches' : 'All assigned branches';
        }

        return (user.branches || []).find((branch) => Number(branch.id) === Number(currentId))?.name || 'Current branch';
    });

    return { businessName, logoUrl, branchLabel, printTheme };
}
