import { expectNoProblems } from './axe';
import { expect, test } from './browser-says';
import { adminPages, memberPages } from './pages';
import { signInAndKeep, stateFile } from './session';

/**
 * The pages a signed-in person opens (docs/accessibility.md, the lists are in pages.ts): a member's own pages, and the admin area for an
 * administrator.
 *
 * Every page is run through the same check as the public ones (tests/a11y/axe.ts), after it has finished loading what it asks for, and is
 * expected to leave the browser's console empty (tests/a11y/browser-says.ts). An admin page is also expected to have one h1, its own
 * name: the layout's "Admin control panel" is not a heading (tests/js/layouts/adminHeadings.test.ts reads the pages the list leaves out).
 * And an empty admin list says so once, in its own words: the pager's "No orders to display" under it would say it a second time.
 */
function signedInAs(who: string, email: string, paths: string[], adminArea = false): void {
    test.describe(`signed in as ${who}`, () => {
        test.use({ storageState: stateFile(who) });

        test.beforeAll(async ({ browser, baseURL }) => signInAndKeep(browser, baseURL, who, email));

        for (const url of paths) {
            test(url, async ({ page }) => {
                const response = await page.goto(url);

                expect(response?.ok(), `${url} returned ${response?.status()}`).toBe(true);
                expect(new URL(page.url()).pathname, `${url} sent the browser somewhere else`).toBe(url);

                // Lists and tables are filled by requests the page makes once it has loaded (a deferred prop, a count).
                await page.waitForLoadState('networkidle');
                await expectNoProblems(page, url);

                if (adminArea) {
                    const headings = (await page.locator('h1').allInnerTexts()).map((text) => text.trim());

                    expect.soft(headings, `${url} should have one h1`).toHaveLength(1);
                    expect.soft(headings[0], `${url} has an h1 that does not name the page`).not.toMatch(/^(|Admin control panel)$/);
                    await expect.soft(page.getByText(/^No .+ to display$/), `${url} says its list is empty twice`).toHaveCount(0);
                }
            });
        }
    });
}

signedInAs('a member', 'avery@example.com', memberPages);
signedInAs('an administrator', 'admin@example.com', adminPages, true);
