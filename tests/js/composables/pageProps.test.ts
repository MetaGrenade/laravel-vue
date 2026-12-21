import { useEntitlements } from '@/composables/useEntitlements';
import { useI18n } from '@/composables/useI18n';
import { usePermissions } from '@/composables/usePermissions';
import { useRoles } from '@/composables/useRoles';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { reactive } from 'vue';

// What the shared Inertia props (HandleInertiaRequests) hand the page: the signed-in user, what they may do and the translations.
const page = reactive<{ props: Record<string, any> }>({ props: {} });

vi.mock('@inertiajs/vue3', () => ({ usePage: () => page }));

const signedInAs = (roles: string[], permissions: string[] = []) => {
    page.props.auth = { user: { id: 1, roles: roles.map((name) => ({ name })) }, permissions, entitlements: { features: [], limits: {} } };
};

beforeEach(() => {
    page.props = { auth: { user: null, permissions: [], entitlements: { features: [], limits: {} } }, locale: 'en', translations: {} };
});

describe('useRoles', () => {
    it('matches any of the roles named with a pipe', () => {
        signedInAs(['moderator']);
        const { hasRole } = useRoles();

        expect(hasRole('admin | moderator')).toBe(true);
        expect(hasRole('admin|editor')).toBe(false);
    });

    it('gives a guest no role', () => {
        expect(useRoles().hasRole('admin')).toBe(false);
    });
});

describe('usePermissions', () => {
    it('matches any of the permissions named with a pipe', () => {
        signedInAs(['editor'], ['blogs.acp.manage']);
        const { hasPermission } = usePermissions();

        expect(hasPermission('users.acp.manage|blogs.acp.manage')).toBe(true);
        expect(hasPermission('users.acp.manage')).toBe(false);
    });

    it('lets an administrator do what their role does not list, as the server does', () => {
        signedInAs(['admin'], []);

        expect(usePermissions().hasPermission('a.permission.an.upgrade.added')).toBe(true);
    });

    it('follows the props when the user signs in during a visit', () => {
        const { hasPermission } = usePermissions();

        expect(hasPermission('forum.acp.manage')).toBe(false);

        signedInAs(['editor'], ['forum.acp.manage']);

        expect(hasPermission('forum.acp.manage')).toBe(true);
    });
});

describe('useEntitlements', () => {
    it('holds a feature that is on and a limit above nothing', () => {
        page.props.auth.entitlements = { features: ['priority_support'], limits: { projects: 25, seats: 0 } };
        const { can, limit } = useEntitlements();

        expect(can('priority_support')).toBe(true);
        expect(can('projects')).toBe(true);
        expect(can('seats')).toBe(false);
        expect(limit('projects')).toBe(25);
        expect(limit('unknown')).toBe(0);
    });

    it('reads an empty set sent as a list, and a guest with none', () => {
        page.props.auth.entitlements = { features: [], limits: [] };
        expect(useEntitlements().limit('projects')).toBe(0);

        page.props.auth.entitlements = undefined;
        expect(useEntitlements().can('projects')).toBe(false);
    });
});

describe('useI18n', () => {
    it('translates a key with its replacements', () => {
        page.props.translations = { 'ui.footer.rights': '© :year :name' };

        expect(useI18n().t('ui.footer.rights', { year: 2027, name: 'Acme' })).toBe('© 2027 Acme');
    });

    it('picks the form for the count, and fills in the count', () => {
        page.props.translations = { 'shop.items': 'one item|:count items' };
        const { tc } = useI18n();

        expect(tc('shop.items', 1)).toBe('one item');
        expect(tc('shop.items', 3)).toBe('3 items');
    });

    it('uses the plural rules of the page’s language', () => {
        page.props.locale = 'fr';
        page.props.translations = { files: 'un fichier|:count fichiers' };

        expect(useI18n().tc('files', 0)).toBe('un fichier');
    });

    it('shows the key itself for a missing translation, and warns once', () => {
        const warn = vi.spyOn(console, 'warn').mockImplementation(() => {});
        const { t, tc, has } = useI18n();

        expect(t('ui.missing.once')).toBe('ui.missing.once');
        expect(tc('ui.missing.once', 2)).toBe('ui.missing.once');
        expect(has('ui.missing.once')).toBe(false);
        expect(warn).toHaveBeenCalledOnce();
    });

    it('follows a change of language during a visit', () => {
        const { t, locale } = useI18n();

        page.props.locale = 'nl';
        page.props.translations = { 'ui.nav.home': 'Start' };

        expect(locale.value).toBe('nl');
        expect(t('ui.nav.home')).toBe('Start');
    });
});
