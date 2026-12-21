import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';

// The theme is module state shared by every component, so each test loads a fresh copy of the module.
type Module = typeof import('@/composables/useAppearance');

let changeListener: ((event: { matches: boolean }) => void) | undefined;

const systemPrefers = (dark: boolean) => {
    vi.stubGlobal(
        'matchMedia',
        vi.fn(() => ({ matches: dark, addEventListener: (_: string, listener: typeof changeListener) => (changeListener = listener) })),
    );
};

const load = async (): Promise<Module> => {
    vi.resetModules();

    return import('@/composables/useAppearance');
};

/** Mounts a component that uses the composable, which is how it reaches its state after hydration. */
const use = (module: Module) => {
    let result!: ReturnType<Module['useAppearance']>;

    mount(defineComponent({ setup: () => ((result = module.useAppearance()), () => h('div')) }));

    return result;
};

const isDark = () => document.documentElement.classList.contains('dark');

beforeEach(() => {
    localStorage.clear();
    document.documentElement.className = '';
    document.cookie = 'appearance=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=/';
    changeListener = undefined;
    systemPrefers(false);
});

describe('useAppearance', () => {
    it('follows the system until a choice is stored', async () => {
        systemPrefers(true);
        const { appearance, resolvedAppearance } = use(await load());

        expect(appearance.value).toBe('system');
        expect(resolvedAppearance.value).toBe('dark');
        expect(isDark()).toBe(true);
    });

    it('applies a stored choice over what the system prefers', async () => {
        systemPrefers(true);
        localStorage.setItem('appearance', 'light');

        const { appearance, resolvedAppearance } = use(await load());

        expect(appearance.value).toBe('light');
        expect(resolvedAppearance.value).toBe('light');
        expect(isDark()).toBe(false);
        expect(document.documentElement.style.colorScheme).toBe('light');
    });

    it('ignores a stored value that is not a choice', async () => {
        localStorage.setItem('appearance', 'purple');

        expect(use(await load()).appearance.value).toBe('system');
    });

    it('applies the theme before hydration, without changing what the first render shows', async () => {
        localStorage.setItem('appearance', 'dark');
        const module = await load();

        module.initializeTheme();

        expect(isDark()).toBe(true);
        // A component set up before hydration renders with the values the server rendered with.
        expect(module.useAppearance().appearance.value).toBe('system');
    });

    it('stores a choice for the next visit and in the cookie the server renders with', async () => {
        const { appearance, updateAppearance } = use(await load());

        updateAppearance('dark');

        expect(appearance.value).toBe('dark');
        expect(isDark()).toBe(true);
        expect(localStorage.getItem('appearance')).toBe('dark');
        expect(document.cookie).toContain('appearance=dark');
    });

    it('follows the system when it changes, while the choice is the system', async () => {
        const { resolvedAppearance, updateAppearance } = use(await load());

        changeListener?.({ matches: true });
        expect(resolvedAppearance.value).toBe('dark');
        expect(isDark()).toBe(true);

        updateAppearance('light');
        changeListener?.({ matches: true });
        expect(isDark()).toBe(false);
    });

    it('still keeps the choice for the visit when storage is refused', async () => {
        const { appearance, updateAppearance } = use(await load());

        vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => {
            throw new Error('private mode');
        });

        updateAppearance('dark');

        expect(appearance.value).toBe('dark');
        expect(document.cookie).toContain('appearance=dark');
    });
});
