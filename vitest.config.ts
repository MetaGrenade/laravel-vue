import vue from '@vitejs/plugin-vue';
import { resolve } from 'node:path';
import { defineConfig } from 'vitest/config';

// The unit tests of the front end (docs/development.md, "Front-end unit tests"): the code in resources/js that runs in the browser on its
// own, which no PHP test reaches. Kept apart from vite.config.ts, whose Laravel plugin downloads fonts and writes public/hot.
//
// The tests run in a clock zone that is not UTC and has summer time, so a time that is read in the wrong zone shows (lib/localTime.ts).
// Node reads TZ when it first works out a date, and every test file runs in a worker started after this line.
process.env.TZ = 'America/Denver';

export default defineConfig({
    // As in vite.config.ts: `/brand/...` in a template is a file in public/, not a module to import.
    plugins: [vue({ template: { transformAssetUrls: { base: null, includeAbsolute: false } } })],
    resolve: {
        alias: {
            '@': resolve(import.meta.dirname, 'resources/js'),
        },
    },
    test: {
        include: ['tests/js/**/*.test.ts'],
        environment: 'happy-dom',
        restoreMocks: true,
        unstubGlobals: true,
        coverage: {
            provider: 'v8',
            include: ['resources/js/**/*.{ts,vue}'],
            // Types only, and the shadcn-vue components copied in as they are (components.json).
            exclude: ['resources/js/**/*.d.ts', 'resources/js/types/**', 'resources/js/components/ui/**'],
            reporter: ['text-summary', 'html', 'json-summary'],
            reportsDirectory: 'coverage/js',
        },
    },
});
