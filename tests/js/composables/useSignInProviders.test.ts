import { listWithOr, useSignInProviders } from '@/composables/useSignInProviders';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { reactive } from 'vue';

const page = reactive<{ props: Record<string, any> }>({ props: {} });

vi.mock('@inertiajs/vue3', () => ({ usePage: () => page }));

beforeEach(() => {
    page.props = { settings: { website_sections: {}, oauth_providers: {}, sign_in_providers: [] } };
});

describe('listWithOr', () => {
    it('lists alternatives the way a sentence does', () => {
        expect(listWithOr([])).toBe('');
        expect(listWithOr(['Google'])).toBe('Google');
        expect(listWithOr(['Google', 'Steam'])).toBe('Google or Steam');
        expect(listWithOr(['Google', 'Discord', 'Steam'])).toBe('Google, Discord or Steam');
    });
});

describe('useSignInProviders', () => {
    it('names nothing when the site offers no provider, so the hint is not shown', () => {
        const { names, providers } = useSignInProviders();

        expect(providers.value).toEqual([]);
        expect(names.value).toBeNull();
    });

    it('names only the providers the page was given', () => {
        page.props.settings.sign_in_providers = ['Discord'];
        const { names } = useSignInProviders();

        expect(names.value).toBe('Discord');

        page.props.settings.sign_in_providers = ['Google', 'Steam'];
        expect(names.value).toBe('Google or Steam');
    });

    it('copes with a page that has no settings', () => {
        page.props = {};

        expect(useSignInProviders().names.value).toBeNull();
    });
});
