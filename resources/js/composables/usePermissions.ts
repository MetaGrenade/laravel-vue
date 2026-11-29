import { useRoles } from '@/composables/useRoles';
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

export function usePermissions() {
    const page = usePage();
    const { hasRole } = useRoles();
    // We assume permissions are shared as an array of permission names.
    const permissions = computed<string[]>(() => page.props.auth.permissions || []);

    /**
     * Checks if the authenticated user may do what any of the specified permissions allows.
     * Pass multiple permissions separated by a pipe (|), e.g., "users.acp.manage|blogs.acp.manage".
     *
     * An administrator may do all of it, whether or not their role lists the permission: that is the server's rule (`Gate::before` in
     * AppServiceProvider), and the names the browser is given do not say so. A permission that an upgrade adds is in no role until the
     * role seeder has run.
     * @param permission A string containing one or more permission names.
     * @returns true for an administrator, or if any permission is found; false otherwise.
     */
    function hasPermission(permission: string): boolean {
        if (hasRole('admin')) {
            return true;
        }

        const permissionsToCheck = permission.split('|').map((p) => p.trim());
        return permissions.value.some((p) => permissionsToCheck.includes(p));
    }

    return { hasPermission };
}
