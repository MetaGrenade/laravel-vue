import { readdirSync, readFileSync } from 'node:fs';
import { join, resolve } from 'node:path';
import { describe, expect, it } from 'vitest';

// An empty admin list says so once, in its own words ("No orders match."). The pager's line (useInertiaPagination's rangeLabel) says
// "No orders to display" when there is nothing to count, so on a list that has its own empty message it is drawn only when there is
// something to count. The accessibility suite catches it only on the lists its seed leaves empty; this reads every admin page.

const root = resolve(import.meta.dirname, '../../../resources/js/pages/acp');

/** Lists whose pager line may show with nothing in them, and why. */
const allowed: Record<string, string> = {
    // A gift card's ledger always has its first entry; its table has no empty row of its own.
    'CommerceGiftCardShow.vue': 'no empty row of its own',
    // The pager sits inside the branch that has reports; the empty branch is a panel of its own.
    'ForumReports.vue': 'drawn only beside rows',
};

const pagerLines = readdirSync(root, { recursive: true })
    .map(String)
    .filter((file) => file.endsWith('.vue') && !(file in allowed))
    .flatMap((file) => {
        const source = readFileSync(join(root, file), 'utf8');

        return Array.from(source.matchAll(/\{\{\s*[\w.]*[rR]angeLabel\s*\}\}/g), (match) => {
            const before = source.slice(0, match.index);
            const tag = before.slice(before.lastIndexOf('<'));

            return [`${file}: ${match[0]}`, tag] as const;
        });
    });

describe('the pager line of an admin list', () => {
    it('finds the pager lines', () => {
        expect(pagerLines.length).toBeGreaterThan(20);
    });

    it.each(pagerLines)('%s is drawn only when there is something to count', (_where, tag) => {
        expect(tag).toMatch(/v-if="[\w.]*[mM]eta\.total > 0"/);
    });
});
