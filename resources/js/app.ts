import { createInertiaApp, router } from '@inertiajs/vue3';
import { ZiggyVue } from 'ziggy-js';
import { initializeTheme } from './composables/useAppearance';
import { sendBrowserTimeZone } from './lib/dateTime';
import { initializeFlashToast, type FlashMessages } from './lib/flashToast';
import { initializeZiggyRouteSync } from './lib/ziggy';

const appName = import.meta.env.VITE_APP_NAME || 'Laravel';

let initialFlash: FlashMessages | undefined;

void createInertiaApp({
    title: (title) => (title ? `${title} - ${appName}` : appName),
    pages: './pages',
    serverHead: 'seoHead',
    withApp: (app, { page }) => {
        initialFlash = page.props.flash as FlashMessages | undefined;
        void sendBrowserTimeZone(page.props as { detectTimeZone?: boolean });

        app.use(ZiggyVue);
        initializeZiggyRouteSync(page.props.ziggy?.group);
    },
    progress: {
        // The page-loading bar. A token, so a rebrand of --primary reaches it (it is a rule inside a <style> the library writes, which takes var()).
        color: 'hsl(var(--primary))',
        delay: 150,
    },
}).then(() => initializeFlashToast(initialFlash));

// A member who signs in without a full page load is a member from the next page on: the browser's zone is stored then (lib/dateTime.ts).
router.on('navigate', (event) => void sendBrowserTimeZone(event.detail.page.props as { detectTimeZone?: boolean }));

// This will set light / dark mode on page load...
initializeTheme();
