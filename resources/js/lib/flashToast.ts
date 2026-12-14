import { useI18n } from '@/composables/useI18n';
import { firstMessage } from '@/lib/formErrors';
import { router } from '@inertiajs/vue3';
import { toast } from 'vue-sonner';

export type FlashMessages = {
    success?: string | null;
    error?: string | null;
    warning?: string | null;
    info?: string | null;
};

export function showFlashToasts(flash?: FlashMessages | null): void {
    if (!flash) {
        return;
    }

    if (flash.success) toast.success(flash.success);
    if (flash.error) toast.error(flash.error);
    if (flash.warning) toast.warning(flash.warning);
    if (flash.info) toast.info(flash.info);
}

/**
 * Whether the app shows by itself what is in a visit's errors, so that a page which puts its own errors in a toast stays quiet: a refused
 * action (App\Support\Errors\ErrorPages), or a change tried in a read-only view (App\Http\Middleware\ApplyImpersonation).
 */
export function shownByTheApp(errors: Record<string, unknown>): boolean {
    return 'refused' in errors || 'impersonation' in errors;
}

/**
 * Say in a notice why the server refused a button: the page has no field to put its error under. Pass it the errors of the visit, from
 * `onError`. What the app shows by itself (see shownByTheApp) is left to it, so the person is told once. `fallback` is for errors that
 * carry no words.
 */
export function toastRefusal(errors: Record<string, unknown>, fallback?: string): void {
    if (shownByTheApp(errors)) return;

    const message = firstMessage(errors) ?? fallback;

    if (message) toast.error(message);
}

/** The status of a request that PHP (`post_max_size`) or the web server (`client_max_body_size`) refused for its size. */
export const TOO_LARGE = 413;

/**
 * Say in a notice that what a form sent was too large. The refusal comes before the site has started (no session, so nothing can be
 * flashed) and is the framework's, or the web server's, own page, which Inertia would show in a dialog over the form. The notice replaces
 * the dialog, and the form is left as it was.
 */
function sayTooLarge(): void {
    toast.error(useI18n().t('ui.upload.too_large'));
}

/**
 * Show session flash messages (`redirect()->with('success', ...)`) as toasts.
 *
 * The `success` event only fires for responses from the server, so restoring a
 * page from browser history does not replay its flash messages.
 */
export function initializeFlashToast(initialFlash?: FlashMessages | null): void {
    router.on('success', (event) => {
        showFlashToasts(event.detail.page.props.flash as FlashMessages | undefined);
    });

    // `success` does not fire for a page that comes back with errors on it, so what it brought is shown here: anything flashed beside the
    // errors (a read-only view's refusal; the files that did go up when others did not), and the message of a refused action, which is an
    // error so that the form keeps what it had and the visit's onSuccess does not run.
    router.on('error', (event) => {
        showFlashToasts(event.detail.page?.props.flash as FlashMessages | undefined);

        const refused = (event.detail.errors as Record<string, string> | undefined)?.refused;

        if (refused) toast.error(refused);
    });

    // A page that is not the app's own (what an error looks like to a browser) is shown by Inertia in a dialog. For a request that was too
    // large that is a page of the framework's, with nothing the person can do with it, so it is replaced by a notice.
    router.on('httpException', (event) => {
        if (event.detail.response.status !== TOO_LARGE) return;

        event.preventDefault();
        sayTooLarge();
    });

    // Wait for the <Toaster> in the layout to mount before showing anything
    // flashed on the initial (full page) load.
    setTimeout(() => showFlashToasts(initialFlash), 0);
}
