import { expect, test, type Page } from '@playwright/test';

/**
 * What the v1.0 bug bash found in pages that read wrong (docs/e2e-tests.md). Each test signs in for itself and makes what it needs; the
 * records come from SmokeFlowSeeder, like the smoke suite's.
 */
const password = 'password';
const member = { email: 'avery@example.com', nickname: 'Avery Cole' };
const admin = { email: 'admin@example.com', nickname: 'Site Admin' };

async function signIn(page: Page, email: string): Promise<void> {
    await page.goto('/login');
    await page.getByLabel('Email address').fill(email);
    await page.getByLabel('Password', { exact: true }).fill(password);
    await page.getByRole('button', { name: 'Log in' }).click();
    await expect(page).toHaveURL(/\/dashboard$/);

    const banner = page.getByRole('button', { name: 'Necessary only' });

    if (await banner.isVisible()) {
        await banner.click();
        await expect(banner).toBeHidden();
    }
}

test.describe('the bug bash', () => {
    test('a member is told what an erasure request does, and nothing meant for whoever runs the site', async ({ page }) => {
        await signIn(page, member.email);

        // Asking for erasure only records a request for staff (docs/account-deletion.md): the account is not switched off meanwhile.
        await page.goto('/settings/privacy');
        await expect(page.getByRole('heading', { name: 'Data erasure' })).toBeVisible();
        await expect(page.getByText('deactivate your account')).toHaveCount(0);
        await expect(page.getByText('Your account stays open while we look at it.')).toBeVisible();

        // The test site has no sign-in provider: a member has nothing to connect, and is not told how to set up OAuth.
        await page.goto('/settings/security');
        await expect(page.getByRole('heading', { name: 'Multi-factor authentication' })).toBeVisible();
        await expect(page.getByText('Configure OAuth credentials')).toHaveCount(0);
        await expect(page.getByRole('heading', { name: 'Connected accounts' })).toHaveCount(0);
    });

    test('a reported post reads as words in the list of reports', async ({ page }) => {
        await signIn(page, admin.email);

        await page.goto('/forum/announcements/welcome');
        await page
            .getByRole('button', { name: `Actions for the post by ${member.nickname}` })
            .first()
            .click();
        await page.getByRole('menuitem', { name: 'Report' }).click();
        const dialog = page.getByRole('dialog');
        await dialog.getByLabel('Reason').selectOption('spam');
        await dialog.getByRole('button', { name: 'Submit report' }).click();
        await expect(page.getByText('Post reported to the moderation team.')).toBeVisible();

        await page.goto('/acp/forums/reports');
        const row = page.locator('tbody tr').filter({ hasText: 'Spam or advertising' }).first();
        await expect(row).toBeVisible();
        // The reason is shown by its name, not also by the key it is stored under.
        await expect(row.getByText('spam', { exact: true })).toHaveCount(0);
        // The board of a thread that is neither unpublished nor locked has nothing after it.
        await expect(row.getByText(/·\s*$/)).toHaveCount(0);
        // One post is one post (and a site kept from an earlier run has more than one).
        await expect(page.getByText(/\b1 (threads|posts)\b/)).toHaveCount(0);
        await expect(page.getByText(/^\d+ threads? · \d+ posts?$/).first()).toBeVisible();
        for (const totals of await page.getByText(/^\d+ threads? · \d+ posts?$/).allInnerTexts()) {
            const [, threads, threadWord, posts, postWord] = totals.match(/^(\d+) (threads?) · (\d+) (posts?)$/) ?? [];
            expect(threadWord).toBe(threads === '1' ? 'thread' : 'threads');
            expect(postWord).toBe(posts === '1' ? 'post' : 'posts');
        }
    });

    test('a product with one review says one review to a screen reader', async ({ page }) => {
        await signIn(page, admin.email);

        // The administrator writes the one review of the hoodie (a site kept from an earlier run has it already).
        await page.goto('/shop/products/hoodie');
        await expect(page.getByRole('heading', { name: 'Customer reviews' })).toBeVisible();
        const post = page.getByRole('button', { name: 'Post review' });

        if (await post.isVisible()) {
            await page.locator('label').filter({ hasText: '5 out of 5' }).click();
            await page.getByLabel('Your review').fill('Warm, and it fits as it should.');
            await post.click();
            await expect(post).toHaveCount(0);
        }

        // Whoever has not bought it waits for a member of staff (COMMERCE_REVIEWS_APPROVAL=unverified).
        await page.goto('/acp/commerce/reviews');
        const publish = page.getByRole('button', { name: 'Publish' }).first();

        if (await publish.isVisible()) {
            await publish.click();
            await expect(page.getByText('Review published.')).toBeVisible();
        }

        await page.goto('/shop');
        const card = page.locator('li').filter({ has: page.getByRole('link', { name: 'Hoodie', exact: true }) });
        // The word is there for a screen reader only, so the card's text (not what is drawn) is what is read out.
        await expect(card).toContainText('(1 review)');
        await expect(card).not.toContainText('1 reviews');
    });
});
