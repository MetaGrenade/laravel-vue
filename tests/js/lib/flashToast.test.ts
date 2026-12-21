import { initializeFlashToast, shownByTheApp, toastRefusal, TOO_LARGE } from '@/lib/flashToast';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const { handlers, toast } = vi.hoisted(() => ({
    handlers: {} as Record<string, (event: any) => void>,
    toast: { success: vi.fn(), error: vi.fn(), warning: vi.fn(), info: vi.fn() },
}));

vi.mock('vue-sonner', () => ({ toast }));
vi.mock('@inertiajs/vue3', () => ({
    router: { on: (name: string, handler: (event: any) => void) => (handlers[name] = handler) },
    usePage: () => ({ props: { locale: 'en', translations: { 'ui.upload.too_large': 'That is too large to send.' } } }),
}));

beforeEach(() => {
    vi.useFakeTimers();
    for (const shown of Object.values(toast)) shown.mockClear();
});

describe('toastRefusal', () => {
    it('says why a button was refused', () => {
        toastRefusal({ post_id: 'That post is gone.' });

        expect(toast.error).toHaveBeenCalledExactlyOnceWith('That post is gone.');
    });

    it('stays quiet about what the app already shows, so the person is told once', () => {
        expect(shownByTheApp({ refused: 'No.' })).toBe(true);
        expect(shownByTheApp({ impersonation: 'Read only.' })).toBe(true);

        toastRefusal({ refused: 'You may not do that.' }, 'fallback');
        toastRefusal({ impersonation: 'Read only.' }, 'fallback');

        expect(toast.error).not.toHaveBeenCalled();
    });

    it('falls back to its own words for errors that carry none, and says nothing without them', () => {
        toastRefusal({ user: '' }, 'Could not follow.');
        toastRefusal({ user: '' });

        expect(toast.error).toHaveBeenCalledExactlyOnceWith('Could not follow.');
    });
});

describe('initializeFlashToast', () => {
    beforeEach(() => initializeFlashToast({ success: 'Signed in.' }));

    it('shows what was flashed on the first page once the toaster is there', () => {
        expect(toast.success).not.toHaveBeenCalled();

        vi.runAllTimers();

        expect(toast.success).toHaveBeenCalledExactlyOnceWith('Signed in.');
    });

    it('shows every kind of flash message a visit brings', () => {
        handlers.success({
            detail: { page: { props: { flash: { success: 'Saved.', error: 'But one failed.', warning: 'Careful.', info: 'FYI.' } } } },
        });

        expect(toast.success).toHaveBeenCalledWith('Saved.');
        expect(toast.error).toHaveBeenCalledWith('But one failed.');
        expect(toast.warning).toHaveBeenCalledWith('Careful.');
        expect(toast.info).toHaveBeenCalledWith('FYI.');
    });

    it('shows what a page with errors brought beside them, and a refused action', () => {
        handlers.error({ detail: { page: { props: { flash: { info: '2 of 3 files went up.' } } }, errors: { refused: 'You may not do that.' } } });

        expect(toast.info).toHaveBeenCalledWith('2 of 3 files went up.');
        expect(toast.error).toHaveBeenCalledExactlyOnceWith('You may not do that.');
    });

    it('leaves the errors of a form to the form', () => {
        handlers.error({ detail: { errors: { title: 'The title is required.' } } });

        expect(toast.error).not.toHaveBeenCalled();
    });

    it('replaces the framework’s page for a request that was too large with a notice', () => {
        const preventDefault = vi.fn();

        handlers.httpException({ detail: { response: { status: TOO_LARGE } }, preventDefault });

        expect(preventDefault).toHaveBeenCalledOnce();
        expect(toast.error).toHaveBeenCalledExactlyOnceWith('That is too large to send.');
    });

    it('lets Inertia show any other error page', () => {
        const preventDefault = vi.fn();

        handlers.httpException({ detail: { response: { status: 500 } }, preventDefault });

        expect(preventDefault).not.toHaveBeenCalled();
        expect(toast.error).not.toHaveBeenCalled();
    });
});
