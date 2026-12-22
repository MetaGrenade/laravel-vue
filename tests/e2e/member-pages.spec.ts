import { expect, test, type Page } from '@playwright/test';

/**
 * Loose ends on member and visitor pages that the v1.0 bug bash and design sweep left (docs/e2e-tests.md). Records come from
 * SmokeFlowSeeder; the test site has no sign-in provider and no Stripe key (tests/e2e/serve.mjs).
 */
const password = 'password';
const member = { email: 'avery@example.com' };
const admin = { email: 'admin@example.com' };

async function closeCookieBanner(page: Page): Promise<void> {
    const banner = page.getByRole('button', { name: 'Necessary only' });

    if (await banner.isVisible()) {
        await banner.click();
        await expect(banner).toBeHidden();
    }
}

async function signIn(page: Page, email: string): Promise<void> {
    await page.goto('/login');
    await page.getByLabel('Email address').fill(email);
    await page.getByLabel('Password', { exact: true }).fill(password);
    await page.getByRole('button', { name: 'Log in' }).click();
    await expect(page).toHaveURL(/\/dashboard$/);
    await closeCookieBanner(page);
}

async function registerMember(page: Page): Promise<void> {
    const nickname = `Loose ${Date.now().toString(36)}`;

    await page.goto('/register');
    await closeCookieBanner(page);
    await page.getByLabel('Nickname').fill(nickname);
    await page.getByLabel('Email address').fill(`${nickname.toLowerCase().replace(/\s+/g, '-')}@example.com`);
    await page.getByLabel('Password', { exact: true }).fill(password);
    await page.getByLabel('Confirm password').fill(password);
    await page.getByRole('button', { name: 'Create account' }).click();
    await expect(page.getByRole('button', { name: 'Account menu' })).toBeVisible();
}

test.describe('member page loose ends', () => {
    test('the Security page lists browsers without their session ids', async ({ page }) => {
        await signIn(page, member.email);
        await page.goto('/settings/security');

        await expect(page.getByText('This browser')).toBeVisible();
        await expect(page.getByText('Session ID')).toHaveCount(0);
        // (That the page's data holds no id is BrowserSessionKeysTest's: the cookie the browser has is encrypted, so it cannot be compared here.)
    });

    test('two-factor setup shows a QR code drawn by the site, and the secret goes nowhere else', async ({ page }) => {
        await registerMember(page);

        // Every address the page asks for while the setup is shown: none may be outside the site, and none may carry the secret.
        const requested: string[] = [];
        page.on('request', (request) => requested.push(request.url()));

        await page.goto('/settings/security');
        await page.getByRole('button', { name: 'Enable multi-factor authentication' }).click();
        await expect(page).toHaveURL(/\/confirm-password$/);
        await page.getByLabel('Password').fill(password);
        await page.getByRole('button', { name: 'Confirm password' }).click();
        await expect(page).toHaveURL(/\/settings\/security$/);
        await page.getByRole('button', { name: 'Enable multi-factor authentication' }).click();
        await expect(page.getByLabel('Verification code')).toBeVisible();

        const qr = page.getByTestId('two-factor-qr-code');
        await expect(qr).toBeVisible();
        await expect(qr).toHaveAttribute('src', /^data:image\/svg\+xml;base64,/);
        // The picture loaded: an SVG with a size, not a broken image.
        expect(await qr.evaluate((img: HTMLImageElement) => img.complete && img.naturalWidth > 0)).toBe(true);
        await expect(page.getByText('QR code generator')).toHaveCount(0);

        const secret = await page.getByLabel('Authenticator secret').inputValue();
        expect(secret).toMatch(/^[A-Z2-7]{16,}$/);

        const origin = new URL(page.url()).origin;
        for (const url of requested) {
            if (url.startsWith('data:')) {
                continue;
            }
            expect(new URL(url).origin, url).toBe(origin);
            expect(decodeURIComponent(url), url).not.toContain(secret);
        }
    });

    test('no page names a sign-in provider when the site offers none', async ({ page }) => {
        await signIn(page, member.email);

        for (const url of ['/settings/security', '/settings/profile', '/settings/api-keys']) {
            await page.goto(url);
            await expect(page.locator('main')).toBeVisible();
            await expect(page.getByText(/Signed up with/)).toHaveCount(0);
        }

        // The Delete account dialog asks for the password without the hint.
        await page.goto('/settings/profile');
        await page.getByRole('button', { name: 'Delete account' }).click();
        await expect(page.getByRole('dialog').getByPlaceholder('Password')).toBeVisible();
        await expect(page.getByRole('dialog').getByText(/Signed up with/)).toHaveCount(0);
    });

    test('a member with no tickets is told so once', async ({ page }) => {
        await registerMember(page);
        await page.goto('/support');

        await expect(page.getByText('No tickets found.')).toHaveCount(1);
        await expect(page.getByText('No tickets to display')).toHaveCount(0);
        await expect(page.getByTestId('tickets-range-bar')).toHaveCount(0);
    });

    test('a member is not told to set a Stripe key, and staff are', async ({ page }) => {
        await signIn(page, member.email);
        await page.goto('/settings/billing');
        await expect(page.getByText('Card payments are not available yet. Please check back later.').first()).toBeVisible();
        await expect(page.getByText(/publishable key|STRIPE_KEY/)).toHaveCount(0);

        await page.context().clearCookies();
        await signIn(page, admin.email);
        await page.goto('/settings/billing');
        await expect(page.getByText(/STRIPE_KEY in \.env.*Only staff see this/).first()).toBeVisible();
    });

    test('the brand mark is fetched at about the size it is shown', async ({ page }) => {
        await page.goto('/');

        // The product preview on the home page shows the mark 24 px wide.
        const mark = page.locator('img[src^="/brand/mark"]').first();
        await mark.scrollIntoViewIfNeeded();
        await expect(mark).toBeVisible();
        await expect(mark).toHaveAttribute('srcset', /mark-32\.png 32w/);
        await expect(mark).toHaveAttribute('sizes', '24px');
        // On a 1x screen that is the 32 px copy (64 on a 2x one), not the 192 px file.
        expect(await mark.evaluate((img: HTMLImageElement) => img.currentSrc)).toMatch(/\/brand\/mark-(32|64)\.png$/);
    });
});
