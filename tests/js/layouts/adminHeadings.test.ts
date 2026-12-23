import { readdirSync, readFileSync } from 'node:fs';
import { join, resolve } from 'node:path';
import { describe, expect, it } from 'vitest';

// Every admin page has one h1, and it names the page: the page's own title, or the title it hands to the admin layout, which draws it.
// The layout's "Admin control panel" is not a heading. The accessibility suite opens most admin pages and counts the h1s a browser sees
// (tests/a11y/signed-in-flows.spec.ts); this reads every page, so one the suite does not open is held to the same rule.

const root = resolve(import.meta.dirname, '../../../resources/js');
const layout = readFileSync(join(root, 'layouts/acp/AdminLayout.vue'), 'utf8');

const adminPages = readdirSync(join(root, 'pages/acp'), { recursive: true })
    .map(String)
    .filter((file) => file.endsWith('.vue'))
    .map((file) => ({ file, source: readFileSync(join(root, 'pages/acp', file), 'utf8') }))
    .filter(({ source }) => source.includes("from '@/layouts/acp/AdminLayout.vue'"));

/** The places a page's template can make an h1: its own tag, a card title raised to one, or a title given to the layout. */
const headingsOf = (source: string): string[] => [
    ...(source.match(/<h1[\s>]/g) ?? []),
    ...(source.match(/\bas="h1"/g) ?? []),
    ...(source.match(/<AdminLayout\b[^>]*\s:?title=/g) ?? []),
];

describe('the headings of the admin pages', () => {
    it('finds the admin pages', () => {
        expect(adminPages.length).toBeGreaterThan(80);
    });

    it('draws an h1 in the layout only for a page that hands it a title', () => {
        expect(layout.match(/<h1[\s>]/g)).toHaveLength(1);
        expect(layout).toMatch(/<header v-if="title"[^>]*>\s*<h1[^>]*>\{\{ title \}\}<\/h1>/);
        expect(layout).not.toMatch(/<h1[^>]*>Admin control panel/);
    });

    it.each(adminPages.map(({ file, source }) => [file, source]))('gives %s exactly one h1', (_file, source) => {
        expect(headingsOf(source)).toHaveLength(1);
    });
});
