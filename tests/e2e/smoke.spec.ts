import { expect, test, type Browser, type Page } from '@playwright/test';
import { createHash, createHmac } from 'node:crypto';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import { root } from './server';

/**
 * The paths a person takes through the site, driven in a browser (docs/e2e-tests.md): what the feature tests cannot show, that the pages
 * the server sends and the scripts that run in them work together. The records come from SmokeFlowSeeder.
 *
 * Each test makes what it needs and signs in for itself, so none depends on another. What a test checks after it has typed something is
 * the saved record (a post, a comment, a ticket in the list), never the text it typed: that is still in the box if nothing was sent.
 */
const password = 'password';
const member = { email: 'avery@example.com', nickname: 'Avery Cole' };
const admin = { email: 'admin@example.com', nickname: 'Site Admin' };

/** A name that is new for every run, so a site that is kept between runs never says "already taken". */
const unique = (prefix: string) => `${prefix} ${Date.now().toString(36)}`;

async function chooseNecessaryCookiesOnly(page: Page): Promise<void> {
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
    await chooseNecessaryCookiesOnly(page);
}

async function signOut(page: Page): Promise<void> {
    await page.getByRole('button', { name: 'Account menu' }).click();
    await page.getByRole('menuitem', { name: 'Log out' }).click();
    await expect(page.getByRole('button', { name: 'Account menu' })).toHaveCount(0);
    await expect(page.getByRole('link', { name: 'Log in' }).first()).toBeVisible();
}

/**
 * What the browser keeps in its history for the page on screen (Back shows it again). Inertia stores the page there with all its props:
 * as an ArrayBuffer when the page said its history is encrypted, as a plain object when it did not, and then a secret among the props can
 * be read straight out of it. `text` is that entry as JSON, which for an encrypted one has nothing in it.
 */
async function historyEntry(page: Page): Promise<{ encrypted: boolean; text: string }> {
    return page.evaluate(() => {
        const entry = window.history.state;

        return { encrypted: entry?.page instanceof ArrayBuffer, text: JSON.stringify(entry ?? null) };
    });
}

/**
 * A member of its own, made through the registration form and left signed in on this page: a test that changes how a member signs in
 * (two-factor, the password) must not touch the members the other tests use. Returns the address, to sign in with from another browser.
 */
async function registerMember(page: Page, prefix: string): Promise<string> {
    const nickname = unique(prefix);
    const email = `${nickname.toLowerCase().replace(/\s+/g, '-')}@example.com`;

    await page.goto('/register');
    await chooseNecessaryCookiesOnly(page);
    await page.getByLabel('Nickname').fill(nickname);
    await page.getByLabel('Email address').fill(email);
    await page.getByLabel('Password', { exact: true }).fill(password);
    await page.getByLabel('Confirm password').fill(password);
    await page.getByRole('button', { name: 'Create account' }).click();
    await expect(page.getByRole('button', { name: 'Account menu' })).toBeVisible();

    return email;
}

/** The key that signs the links the site emails: set for the run, or in the `.env` the site reads it from. */
function applicationKey(): string {
    if (process.env.APP_KEY) {
        return process.env.APP_KEY;
    }

    const line = readFileSync(path.join(root, '.env'), 'utf8')
        .split(/\r?\n/)
        .find((entry) => entry.startsWith('APP_KEY='));
    const key = line
        ?.slice('APP_KEY='.length)
        .trim()
        .replace(/^["']|["']$/g, '');

    if (!key) {
        throw new Error('There is no APP_KEY in the environment or in .env, so the test cannot sign a link the way the site does.');
    }

    return key;
}

/** The link in the email that confirms an address (a temporary signed route, good for an hour), signed as the site signs it and run out a minute ago. */
function expiredVerificationLink(origin: string, email: string): string {
    const unsigned = `${origin}/verify-email/1/${createHash('sha1').update(email).digest('hex')}?expires=${Math.floor(Date.now() / 1000) - 60}`;

    return `${unsigned}&signature=${createHmac('sha256', applicationKey()).update(unsigned).digest('hex')}`;
}

/** A second browser: its own cookies and so its own session, signed in as the member and left on the security page. */
async function signInFromAnotherBrowser(browser: Browser, baseURL: string | undefined, email: string): Promise<Page> {
    const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true });
    const other = await context.newPage();

    await signIn(other, email);
    await other.goto('/settings/security');
    await expect(other.getByRole('button', { name: 'Sign out other browsers' })).toBeVisible();

    return other;
}

/** A ticket the signed-in member opens through the form, left open on the ticket's own page. */
async function openTicketPage(page: Page, subject: string): Promise<void> {
    await page.goto('/support');
    await page.getByLabel('Subject').fill(subject);
    await page.getByPlaceholder('Describe your issue...').fill('Something to look at.');
    await page.getByRole('button', { name: 'Submit Ticket' }).click();
    await expect(page.getByLabel('Subject')).toHaveValue('');
    await page.getByRole('button', { name: `Actions for ticket ${subject}` }).click();
    await page.getByRole('menuitem', { name: 'View Ticket' }).click();
    await expect(page).toHaveURL(/\/support\/tickets\/\d+$/);
}

/** Closes a ticket from the support list, as the member does. */
async function closeTicketFromList(page: Page, subject: string): Promise<void> {
    await page.goto('/support');
    await page.getByRole('button', { name: `Actions for ticket ${subject}` }).click();
    await page.getByRole('menuitem', { name: 'Close Ticket' }).click();
    await expect(page.locator('[data-sonner-toast]').filter({ hasText: 'Ticket closed.' })).toBeVisible();
}

/** Waits until the page has drawn what it had been given, before something is counted: a second notice would be drawn with the first. */
async function drawn(page: Page): Promise<void> {
    await page.evaluate(() => new Promise((done) => requestAnimationFrame(() => requestAnimationFrame(done))));
}

/** The rich text editor is an editable region, not a form field, so it has no label to look it up by. */
async function typeInEditor(page: Page, text: string): Promise<void> {
    const editor = page.locator('.tiptap[contenteditable="true"]').first();

    await editor.click();
    await page.keyboard.type(text);
}

/**
 * What an authenticator app shows for a secret (RFC 6238: a base32 secret, SHA-1, 30 seconds, 6 digits). `stepsAhead` gives the code it
 * will show that many half-minutes from now.
 */
function authenticatorCode(secret: string, stepsAhead = 0): string {
    const alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    const bits = [...secret.toUpperCase().replace(/[^A-Z2-7]/g, '')].map((char) => alphabet.indexOf(char).toString(2).padStart(5, '0')).join('');
    const key = Buffer.from((bits.match(/.{8}/g) ?? []).map((byte) => parseInt(byte, 2)));
    const counter = Buffer.alloc(8);
    counter.writeBigUInt64BE(BigInt(Math.floor(Date.now() / 1000 / 30) + stepsAhead));

    const hash = createHmac('sha1', key).update(counter).digest();
    const offset = hash[hash.length - 1] & 0x0f;

    return String(hash.readUInt32BE(offset) & 0x7fffffff)
        .slice(-6)
        .padStart(6, '0');
}

/**
 * Starts a two-factor setup and leaves the page showing the secret and the box for the code. Starting one asks for the password first
 * (the site sends the page that asks and then the page the member came from), so the button is pressed twice.
 */
async function startTwoFactorSetup(page: Page): Promise<void> {
    await page.goto('/settings/security');
    await page.getByRole('button', { name: 'Enable multi-factor authentication' }).click();
    await expect(page).toHaveURL(/\/confirm-password$/);
    await page.getByLabel('Password').fill(password);
    await page.getByRole('button', { name: 'Confirm password' }).click();
    await expect(page).toHaveURL(/\/settings\/security$/);
    await page.getByRole('button', { name: 'Enable multi-factor authentication' }).click();
    await expect(page.getByLabel('Verification code')).toBeVisible();
}

/**
 * Signs out and in again as a member who has two-factor on, and leaves the page on the security settings. The new session has not given
 * the password, so whatever asks for it asks again (what was given to set two-factor up is good for three hours). A code works once,
 * and the one that finished the setup may still be on the app's screen, so this gives the next one (the site accepts one step ahead).
 */
async function signInAgainWithTwoFactor(page: Page, email: string, secret: string): Promise<void> {
    await signOut(page);
    await page.goto('/login');
    await page.getByLabel('Email address').fill(email);
    await page.getByLabel('Password', { exact: true }).fill(password);
    await page.getByRole('button', { name: 'Log in' }).click();
    await expect(page).toHaveURL(/\/two-factor-challenge$/);
    await page.getByLabel('Authentication code').fill(authenticatorCode(secret, 1));
    await page.getByRole('button', { name: 'Continue' }).click();
    await expect(page).toHaveURL(/\/dashboard$/);
    await page.goto('/settings/security');
}

/**
 * The browser the suites use can reach the site and nothing else (tests/e2e/server.ts, onlyTheSite): a build with a Pusher key in .env opens a
 * WebSocket to Pusher's servers from every signed-in page, which would otherwise be a real connection to a real service.
 */
test.describe('the browser', () => {
    // The site's pages have a content security policy that refuses an address outside the site, which would hide a browser that can reach one.
    // It is off here so that what is shown is what the browser itself does.
    test.use({ bypassCSP: true });

    test('reaches the site and nothing outside it', async ({ page, baseURL }) => {
        await page.goto('/');

        // A name that is not the site's fails to resolve, for the page's WebSocket as for its requests: they share the lookup.
        const reach = (url: string) =>
            page.evaluate(
                (target) =>
                    fetch(target, { mode: 'no-cors' }).then(
                        () => 'reached',
                        () => 'refused',
                    ),
                url,
            );

        expect(await reach(new URL('/', baseURL).href)).toBe('reached');
        expect(await reach('http://example.com/')).toBe('refused');
    });
});

test.describe('visitors', () => {
    test('the home page, the shop, the forum and the blog open and link to each other', async ({ page }) => {
        await page.goto('/');
        await chooseNecessaryCookiesOnly(page);
        await expect(page).toHaveTitle(/MetaForger/);

        await page.getByRole('link', { name: 'Shop', exact: true }).first().click();
        await expect(page).toHaveURL(/\/shop$/);
        await expect(page.getByRole('link', { name: /Hoodie/ }).first()).toBeVisible();

        await page.goto('/forum');
        await page.getByRole('link', { name: 'Announcements' }).first().click();
        await expect(page).toHaveURL(/\/forum\/announcements$/);
        await page.getByRole('link', { name: 'Welcome' }).first().click();
        await expect(page.getByRole('heading', { name: 'Welcome', level: 1 })).toBeVisible();
        await expect(page.getByText('Hello from the forum.')).toBeVisible();

        await page.goto('/blogs');
        await page.getByRole('link', { name: 'A first post' }).first().click();
        await expect(page).toHaveURL(/\/blogs\/a-first-post$/);
        await expect(page.getByText('The post itself.')).toBeVisible();
    });

    test('a blog post is shown with the text styles of the editor, so a list has its bullets', async ({ page }) => {
        await page.goto('/blogs/a-first-post');

        // Tailwind takes the bullets off every list. The rich text styles (.tiptap) put them back; a post without them is a column of lines.
        await expect(page.getByRole('listitem').filter({ hasText: 'A first point' })).toHaveCSS('list-style-type', 'disc');
    });

    test('in a blog post the headings step down in size under the page title, and the bar beside a quote can be seen, in light and dark', async ({
        page,
    }) => {
        for (const colorScheme of ['light', 'dark'] as const) {
            await page.emulateMedia({ colorScheme });
            await page.goto('/blogs/a-first-post');

            const text = page.locator('.tiptap', { has: page.getByRole('heading', { name: 'A first section' }) });
            const measured = await text.evaluate((root) => {
                const sizeOf = (element: Element | null) => parseFloat(getComputedStyle(element!).fontSize);
                const canvas = document.createElement('canvas');
                canvas.width = canvas.height = 1;
                const context = canvas.getContext('2d', { willReadFrequently: true })!;

                /** The colour that results from painting these on top of each other, as red, green, blue and alpha. */
                const paint = (...colours: string[]) => {
                    context.clearRect(0, 0, 1, 1);
                    for (const colour of colours) {
                        context.fillStyle = colour;
                        context.fillRect(0, 0, 1, 1);
                    }

                    return [...context.getImageData(0, 0, 1, 1).data];
                };
                const luminance = ([red, green, blue]: number[]) => {
                    const channel = (value: number) => (value / 255 <= 0.03928 ? value / 255 / 12.92 : ((value / 255 + 0.055) / 1.055) ** 2.4);

                    return 0.2126 * channel(red) + 0.7152 * channel(green) + 0.0722 * channel(blue);
                };

                // What the bar is drawn on: the first thing behind the text that is not see-through.
                let surface = 'rgb(255, 255, 255)';
                for (let node: Element | null = root; node; node = node.parentElement) {
                    const colour = getComputedStyle(node).backgroundColor;
                    if (paint(colour)[3] === 255) {
                        surface = colour;
                        break;
                    }
                }
                const bar = getComputedStyle(root.querySelector('blockquote')!).borderLeftColor;
                const [lighter, darker] = [luminance(paint(surface)), luminance(paint(surface, bar))].sort((a, b) => b - a);

                return {
                    title: sizeOf(document.querySelector('h1')),
                    h2: sizeOf(root.querySelector('h2')),
                    h3: sizeOf(root.querySelector('h3')),
                    paragraph: sizeOf(root.querySelector('p')),
                    contrast: (lighter + 0.05) / (darker + 0.05),
                };
            });

            // Sizes: the page title, then the headings in the text, then the text. Equal sizes were what showed a heading as a bold line.
            expect(measured.title, `${colorScheme}: the page title is larger than a heading in the text`).toBeGreaterThan(measured.h2);
            expect(measured.h2, `${colorScheme}: h2 is larger than h3`).toBeGreaterThan(measured.h3);
            expect(measured.h3, `${colorScheme}: h3 is larger than the text`).toBeGreaterThan(measured.paragraph);
            // 3 to 1 is what WCAG asks of a mark that is needed to see what something is; the old bar was 1.05 to 1 in light mode.
            expect(measured.contrast, `${colorScheme}: the quote bar against what it is drawn on`).toBeGreaterThanOrEqual(3);
        }
    });

    test('the search box finds a post by its title and opens it', async ({ page }) => {
        await page.goto('/');
        await chooseNecessaryCookiesOnly(page);

        await page.getByRole('button', { name: /Search…/ }).click();
        await page.getByPlaceholder('Search blogs, forum threads, and FAQs').fill('first');
        await page
            .getByRole('link', { name: /A first post/ })
            .first()
            .click();

        await expect(page).toHaveURL(/\/blogs\/a-first-post$/);
    });

    test('the search page lists what matches', async ({ page }) => {
        await page.goto('/search/results?q=welcome');

        await expect(page.getByRole('link', { name: /Welcome/ }).first()).toBeVisible();
    });

    test('the cookie banner is answered once and stays answered', async ({ page }) => {
        await page.goto('/');
        const banner = page.getByRole('button', { name: 'Necessary only' });

        await expect(banner).toBeVisible();
        await banner.click();
        await expect(banner).toBeHidden();

        await page.reload();
        await expect(page.getByRole('link', { name: 'Log in' }).first()).toBeVisible();
        await expect(banner).toBeHidden();
    });

    test('the cookie banner does not cover the end of the page, on a phone either', async ({ page }) => {
        // The banner is fixed to the bottom of the window and grows when the screen is narrow, so this is where a fixed-height gap fails.
        await page.setViewportSize({ width: 375, height: 812 });
        await page.goto('/');

        const banner = page.getByRole('region', { name: /Necessary cookies/ });
        await expect(banner).toBeVisible();

        await page.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));

        const footer = await page.locator('footer').last().boundingBox();
        const covering = await banner.boundingBox();

        expect(footer).not.toBeNull();
        expect(covering).not.toBeNull();
        // Nothing of the footer is under the banner: the footer ends where the banner begins, or above it.
        expect(footer!.y + footer!.height).toBeLessThanOrEqual(covering!.y + 1);
    });

    test('an address that is not there answers 404 on a page of the site', async ({ page }) => {
        const response = await page.goto('/forum/announcements/there-is-no-such-thread');

        expect(response?.status()).toBe(404);
        await expect(page.getByText('404').first()).toBeVisible();
        await expect(page.getByRole('link', { name: /home/i }).first()).toBeVisible();
    });
});

test.describe('accounts', () => {
    test('a visitor registers, is signed in, and can sign out and back in', async ({ page }) => {
        const nickname = unique('Newcomer');
        const email = `${nickname.toLowerCase().replace(/\s+/g, '-')}@example.com`;

        await page.goto('/register');
        await chooseNecessaryCookiesOnly(page);
        await page.getByLabel('Nickname').fill(nickname);
        await page.getByLabel('Email address').fill(email);
        await page.getByLabel('Password', { exact: true }).fill(password);
        await page.getByLabel('Confirm password').fill(password);
        await page.getByRole('button', { name: 'Create account' }).click();

        await expect(page).not.toHaveURL(/\/register$/);
        await expect(page.getByRole('button', { name: 'Account menu' })).toBeVisible();

        await signOut(page);
        await signIn(page, email);
        await expect(page.getByRole('button', { name: 'Account menu' })).toBeVisible();
    });

    test('a link to confirm an address that has run out lands on the page that sends a new one, and says why', async ({ page }) => {
        const email = await registerMember(page, 'Lapsed');

        // The signature is checked before whose link it is, so what the link names does not matter: it is the one in the email, an hour late.
        await page.goto(expiredVerificationLink(new URL(page.url()).origin, email));

        await expect(page).toHaveURL(/\/verify-email$/);
        await expect(page.getByText('That link has expired or is not valid.')).toBeVisible();
        await expect(page.getByRole('button', { name: 'Resend verification email' })).toBeVisible();
        await expect(page.getByText('Your account cannot open this page.')).toHaveCount(0);
        await expect(page.getByText('Invalid signature')).toHaveCount(0);
    });

    test('a reset link that no longer works says so on the reset page and offers a new one', async ({ page }) => {
        // A token the site never made is what a link used a second time, or one that ran out, is to it: refused the same way.
        await page.goto(`/reset-password/not-a-link-the-site-made?email=${encodeURIComponent(member.email)}`);
        await page.getByLabel('Password', { exact: true }).fill('a-Better-pass-9');
        await page.getByLabel('Confirm password').fill('a-Better-pass-9');
        await page.getByRole('button', { name: 'Reset password' }).click();

        await expect(page.getByText('This reset link has expired or has already been used.')).toBeVisible();
        await expect(page.getByText('This password reset token is invalid.')).toHaveCount(0);

        await page.getByRole('link', { name: 'Ask for a new link' }).click();
        await expect(page).toHaveURL(/\/forgot-password$/);
    });

    test('a member signs in, sees the dashboard and signs out', async ({ page }) => {
        await signIn(page, member.email);
        await expect(page.getByRole('button', { name: 'Account menu' })).toBeVisible();

        await signOut(page);
    });

    test('a wrong password is refused and says so', async ({ page }) => {
        await page.goto('/login');
        await chooseNecessaryCookiesOnly(page);
        await page.getByLabel('Email address').fill(member.email);
        await page.getByLabel('Password', { exact: true }).fill('not-the-password');
        await page.getByRole('button', { name: 'Log in' }).click();

        await expect(page).toHaveURL(/\/login$/);
        await expect(page.getByText(/do not match|credentials/i)).toBeVisible();
        await expect(page.getByRole('button', { name: 'Account menu' })).toHaveCount(0);
    });

    test('the sign-in pages show their words, not the names of language keys, signed in or not', async ({ page }) => {
        // The words come with the page, from a language group that only these routes send (docs/i18n.md). A page that was not sent them
        // shows `auth.login.title` where its heading should be.
        const pages = [
            { path: '/login', heading: 'Log in to your account' },
            { path: '/register', heading: 'Create an account' },
            { path: '/forgot-password', heading: 'Forgot password' },
        ];

        for (const { path, heading } of pages) {
            await page.goto(path);
            await expect(page.getByRole('heading', { name: heading, level: 1 })).toBeVisible();
            await expect(page.getByRole('link', { name: 'Back to site' })).toBeVisible();
            expect(await page.locator('body').innerText(), `${path} shows a language key`).not.toMatch(/\b(?:auth|ui)\.[a-z_]+\.[a-z_]+/);
        }

        // The pages for a signed-in member are on another group of routes, which asks for the words too.
        await signIn(page, member.email);
        await page.goto('/confirm-password');
        await expect(page.getByRole('heading', { name: 'Confirm your password', level: 1 })).toBeVisible();
        await page.getByLabel('Password').fill(password);
        await page.getByRole('button', { name: 'Confirm password' }).click();
        await expect(page).not.toHaveURL(/\/confirm-password$/);
    });
});

test.describe('members', () => {
    test('the settings pages and the header show their words, not the names of language keys', async ({ page }) => {
        // The frame of the settings pages (docs/i18n.md) is sent by the routes of those pages only, and the header's words go with every
        // page. A page that was not sent them shows `settings.title` where its heading should be.
        await signIn(page, member.email);

        const pages = [
            '/settings/profile',
            '/settings/password',
            '/settings/security',
            '/settings/api-keys',
            '/settings/notifications',
            '/settings/billing',
            '/settings/addresses',
        ];

        for (const path of pages) {
            await page.goto(path);
            await expect(page.getByRole('heading', { name: 'Settings', level: 1 })).toBeVisible();
            await expect(page.getByRole('navigation', { name: 'Settings sections' }).last().getByRole('link', { name: 'Profile' })).toBeVisible();
            expect(await page.locator('body').innerText(), `${path} shows a language key`).not.toMatch(/\b(?:ui|settings)\.[a-z_]+(?:\.[a-z_]+)?\b/);
        }

        await page.getByRole('button', { name: 'Account menu' }).click();
        await expect(page.getByRole('menuitem', { name: 'Settings' })).toBeVisible();
        await page.keyboard.press('Escape');

        await page.getByRole('button', { name: 'Open cart' }).click();
        await expect(page.getByRole('dialog').getByText('Your cart', { exact: true })).toBeVisible();
    });

    test('turning two-factor on asks for the password first, and nothing starts without it', async ({ page }) => {
        // Turning it on from a browser that was left signed in would put somebody else's authenticator on the account, so it asks.
        await registerMember(page, 'Starter');

        await page.goto('/settings/security');
        await expect(page.getByTestId('setup-asks-for-password')).toBeVisible();
        await page.getByRole('button', { name: 'Enable multi-factor authentication' }).click();
        await expect(page).toHaveURL(/\/confirm-password$/);
        await page.getByLabel('Password').fill('wrong-password');
        await page.getByRole('button', { name: 'Confirm password' }).click();
        await expect(page.getByText('The provided password is incorrect.')).toBeVisible();

        // Nothing was started: the page the member goes back to offers the button, and has no secret and no box for a code.
        await page.goto('/settings/security');
        await expect(page.getByRole('button', { name: 'Enable multi-factor authentication' })).toBeVisible();
        await expect(page.getByLabel('Verification code')).toHaveCount(0);

        // With the password it comes back to the same page, and still has not started: the button does that.
        await page.getByRole('button', { name: 'Enable multi-factor authentication' }).click();
        await expect(page).toHaveURL(/\/confirm-password$/);
        await page.getByLabel('Password').fill(password);
        await page.getByRole('button', { name: 'Confirm password' }).click();
        await expect(page).toHaveURL(/\/settings\/security$/);
        await expect(page.getByLabel('Verification code')).toHaveCount(0);
        await page.getByRole('button', { name: 'Enable multi-factor authentication' }).click();
        await expect(page.getByLabel('Verification code')).toBeVisible();
        await expect(page.locator('input[readonly]').first()).not.toHaveValue('');

        // Cancelling a setup that was never confirmed is one click and asks for nothing.
        await page.getByRole('button', { name: 'Cancel' }).click();
        await expect(page.getByRole('button', { name: 'Enable multi-factor authentication' })).toBeVisible();
        await expect(page).toHaveURL(/\/settings\/security$/);
    });

    test('turning two-factor off asks for the password first, and the page does it once it is given', async ({ page }) => {
        // A member of its own: with two-factor on every sign-in asks for a code, and a test that failed half way must not leave that on the
        // member the other tests sign in as.
        const email = await registerMember(page, 'Careful');

        await startTwoFactorSetup(page);
        const secret = await page.locator('input[readonly]').first().inputValue();
        await page.getByLabel('Verification code').fill(authenticatorCode(secret));
        await page.getByRole('button', { name: 'Confirm setup' }).click();
        await expect(page.getByText('Multi-factor authentication is enabled')).toBeVisible();

        // Setting it up was given the password, which is good for three hours: come back as a member who has not given it.
        await signInAgainWithTwoFactor(page, email, secret);
        await expect(page.getByText('Multi-factor authentication is enabled')).toBeVisible();

        // The button does not switch it off: the site sends the page that asks for the password, and two-factor stays on behind it.
        const disable = page.getByRole('button', { name: 'Disable multi-factor authentication' });
        await disable.click();
        await expect(page).toHaveURL(/\/confirm-password$/);
        await page.getByLabel('Password').fill('wrong-password');
        await page.getByRole('button', { name: 'Confirm password' }).click();
        await expect(page).toHaveURL(/\/confirm-password$/);
        await expect(page.getByText('The provided password is incorrect.')).toBeVisible();

        await page.getByLabel('Password').fill(password);
        await page.getByRole('button', { name: 'Confirm password' }).click();

        // Back on the page the member came from, still on; now the same button does it.
        await expect(page).toHaveURL(/\/settings\/security$/);
        await expect(page.getByText('Multi-factor authentication is enabled')).toBeVisible();
        await disable.click();
        await expect(page.getByRole('button', { name: 'Enable multi-factor authentication' })).toBeVisible();
        await expect(page).toHaveURL(/\/settings\/security$/);
    });

    test('the recovery codes come once, and again only after the password is given', async ({ page }) => {
        // A member of its own, as in the test above.
        const email = await registerMember(page, 'Keeper');

        await startTwoFactorSetup(page);
        const secret = await page.locator('input[readonly]').first().inputValue();

        // The page that shows the secret is kept in the browser's history encrypted, so Back cannot show the secret in the clear.
        const waiting = await historyEntry(page);
        expect(waiting.encrypted).toBe(true);
        expect(waiting.text, 'the history entry of the page that showed the secret').not.toContain(secret);

        await page.getByLabel('Verification code').fill(authenticatorCode(secret));
        await page.getByRole('button', { name: 'Confirm setup' }).click();
        await expect(page.getByText('Multi-factor authentication is enabled')).toBeVisible();

        const card = page.getByTestId('recovery-codes');
        const codes = card.locator('li > span:first-child');
        const shownCodes = async () => (await codes.allInnerTexts()).map((code) => code.trim());

        // Right after setup the eight codes are on the page, with the words that say they are shown only now.
        await expect(codes).toHaveCount(8);
        const first = await shownCodes();
        expect(first.every((code) => /^[A-Z0-9]{4}-[A-Z0-9]{4}-[A-Z0-9]{4}$/.test(code))).toBe(true);
        await expect(card.getByText('they are shown only this once')).toBeVisible();

        // They are not readable in the browser's history either, which Back would show again.
        const shown = await historyEntry(page);
        expect(shown.encrypted).toBe(true);
        expect(shown.text, 'the history entry of the page that showed the codes').not.toContain(first[0]);

        // Loading the page again hides them, and they are not in the page source either: only how many are left. Nothing secret is on
        // that page, so it is kept as the site is set up.
        await page.reload();
        expect((await historyEntry(page)).encrypted).toBe(false);
        await expect(card.getByTestId('recovery-codes-left')).toContainText('8 recovery codes are left');
        await expect(codes).toHaveCount(0);
        expect(await page.content(), 'the page source after a reload').not.toContain(first[0]);

        // Setting it up was given the password, which is good for three hours: come back as a member who has not given it.
        await signInAgainWithTwoFactor(page, email, secret);

        // Asking for them asks for the password first, and a wrong one shows nothing.
        await card.getByRole('button', { name: 'Show recovery codes' }).click();
        await expect(page).toHaveURL(/\/confirm-password$/);
        await page.getByLabel('Password').fill('wrong-password');
        await page.getByRole('button', { name: 'Confirm password' }).click();
        await expect(page.getByText('The provided password is incorrect.')).toBeVisible();
        await page.getByLabel('Password').fill(password);
        await page.getByRole('button', { name: 'Confirm password' }).click();

        // Then it comes back to the security page with the same eight, for that one load.
        await expect(page).toHaveURL(/\/settings\/security$/);
        await expect(codes).toHaveCount(8);
        expect(await shownCodes()).toEqual(first);
        await page.reload();
        await expect(codes).toHaveCount(0);

        // The password was given a moment ago, so now it goes straight there; "Hide" puts them away without leaving the page.
        await card.getByRole('button', { name: 'Show recovery codes' }).click();
        await expect(codes).toHaveCount(8);
        await card.getByRole('button', { name: 'Hide recovery codes' }).click();
        await expect(codes).toHaveCount(0);
        await expect(card.getByTestId('recovery-codes-left')).toBeVisible();
        await expect(page).toHaveURL(/\/settings\/security$/);

        // A new set is shown once as well, and it is not the old one.
        await card.getByRole('button', { name: 'Generate new recovery codes' }).click();
        await expect(codes).toHaveCount(8);
        expect(await shownCodes()).not.toEqual(first);
        await page.reload();
        await expect(codes).toHaveCount(0);
    });

    test('changing the password signs the other browser out and keeps this one', async ({ page, browser, baseURL }) => {
        // A member of its own, whose password this test changes.
        const email = await registerMember(page, 'Rotated');
        const other = await signInFromAnotherBrowser(browser, baseURL, email);

        await page.goto('/settings/password');
        await page.getByLabel('Current password').fill(password);
        await page.getByLabel('New password').fill('a-new-password-1');
        await page.getByLabel('Confirm password').fill('a-new-password-1');
        await page.getByRole('button', { name: 'Save password' }).click();
        await expect(page.getByText('Saved.')).toBeVisible();

        // This browser carries on, on the next page and the one after.
        await page.getByRole('link', { name: 'Security', exact: true }).first().click();
        await expect(page).toHaveURL(/\/settings\/security$/);
        await expect(page.getByRole('button', { name: 'Sign out other browsers' })).toBeVisible();

        // The other one is still showing the page it had. The next link it follows is answered with the sign-in page, not an error.
        await other.getByRole('link', { name: 'Profile', exact: true }).first().click();
        await expect(other).toHaveURL(/\/login$/);
        await expect(other.getByRole('button', { name: 'Log in' })).toBeVisible();
        await expect(other.getByRole('button', { name: 'Account menu' })).toHaveCount(0);

        await other.context().close();
    });

    test('"Sign out other browsers" asks for the password, then signs the other browser out and clears it from the list', async ({
        page,
        browser,
        baseURL,
    }) => {
        const email = await registerMember(page, 'Guarded');
        const other = await signInFromAnotherBrowser(browser, baseURL, email);

        await page.goto('/settings/security');
        const signOutOthers = page.getByRole('button', { name: 'Sign out other browsers' });
        // Each signed-in browser is a card that says when it was last active (the session id itself is not shown).
        const listed = page.getByText(/Last active /);

        // Two browsers are signed in, and both are listed (the test site keeps its sessions in the database).
        await expect(listed).toHaveCount(2);
        await expect(signOutOthers).toBeDisabled();

        // A wrong password changes nothing: the other browser's next page opens as before.
        await page.getByLabel('Your password').fill('wrong-password');
        await signOutOthers.click();
        await expect(page.getByText('The password is incorrect.')).toBeVisible();
        await expect(page.getByLabel('Your password')).toHaveValue('');
        await expect(listed).toHaveCount(2);
        await other.getByRole('link', { name: 'Password', exact: true }).first().click();
        await expect(other).toHaveURL(/\/settings\/password$/);

        await page.getByLabel('Your password').fill(password);
        await signOutOthers.click();

        // The notice is what the page said happened; the list is what the site says is true.
        await expect(page.getByText('Other browsers signed out')).toBeVisible();
        await expect(listed).toHaveCount(1);
        await expect(page.getByRole('button', { name: 'Account menu' })).toBeVisible();

        // The password that was accepted is not left in the box (the button waits for a new one).
        await expect(page.getByLabel('Your password')).toHaveValue('');
        await expect(signOutOthers).toBeDisabled();

        await other.getByRole('link', { name: 'Security', exact: true }).first().click();
        await expect(other).toHaveURL(/\/login$/);
        await expect(other.getByRole('button', { name: 'Account menu' })).toHaveCount(0);

        await other.context().close();
    });

    test('a sign-in waiting for its code ends when the password changes, and the sign-in page says so', async ({ page, browser, baseURL }) => {
        // A member of its own: with two-factor on, and a password this test changes twice.
        const email = await registerMember(page, 'Waiting');

        await startTwoFactorSetup(page);
        const secret = await page.locator('input[readonly]').first().inputValue();
        await page.getByLabel('Verification code').fill(authenticatorCode(secret));
        await page.getByRole('button', { name: 'Confirm setup' }).click();
        await expect(page.getByText('Multi-factor authentication is enabled')).toBeVisible();

        const changePassword = async (from: string, to: string) => {
            await page.goto('/settings/password');
            await page.getByLabel('Current password').fill(from);
            await page.getByLabel('New password').fill(to);
            await page.getByLabel('Confirm password').fill(to);
            await page.getByRole('button', { name: 'Save password' }).click();
            await expect(page.getByText('Saved.')).toBeVisible();
        };

        // A second browser gives the password and stops at the code.
        const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true });
        const other = await context.newPage();
        const giveThePassword = async (given: string) => {
            await other.getByLabel('Email address').fill(email);
            await other.getByLabel('Password', { exact: true }).fill(given);
            await other.getByRole('button', { name: 'Log in' }).click();
            await expect(other).toHaveURL(/\/two-factor-challenge$/);
        };
        const ended = other.getByText('This sign-in is no longer valid. Please sign in again.');

        await other.goto('/login');
        await chooseNecessaryCookiesOnly(other);
        await giveThePassword(password);

        // Loading the code page again, after the change, lands on the sign-in page with the reason on it.
        await changePassword(password, 'a-new-password-1');
        await other.reload();
        await expect(other).toHaveURL(/\/login$/);
        await expect(ended).toBeVisible();

        // And so does sending a code from a code page that was open all along.
        await giveThePassword('a-new-password-1');
        await changePassword('a-new-password-1', 'a-new-password-2');
        await other.getByLabel('Authentication code').fill(authenticatorCode(secret, 1));
        await other.getByRole('button', { name: 'Continue' }).click();
        await expect(other).toHaveURL(/\/login$/);
        await expect(ended).toBeVisible();
        await expect(other.getByRole('button', { name: 'Account menu' })).toHaveCount(0);

        await context.close();
    });

    test('a press that is refused on a sign-in page says why', async ({ page }) => {
        // Those pages have a layout of their own, and a refusal comes as a notice that needs somewhere there to appear. Five tries a minute
        // are taken at the password (for a member of its own, so no other test meets the limit).
        await registerMember(page, 'Hasty');
        await page.goto('/confirm-password');

        const box = page.getByLabel('Password');
        const press = async () => {
            await box.fill('not-the-password');
            await page.getByRole('button', { name: 'Confirm password' }).click();
            // The box is emptied when the answer has come.
            await expect(box).toHaveValue('');
        };
        const notice = page.locator('[data-sonner-toast]').filter({ hasText: 'Too many attempts.' });

        for (let tries = 0; tries < 5; tries++) {
            await press();
        }

        await expect(notice).toHaveCount(0);
        await press();
        await expect(notice).toBeVisible();
        await expect(page).toHaveURL(/\/confirm-password$/);
    });

    test('a new email address asks for the password, and the profile keeps it only with the right one', async ({ page }) => {
        // A member of its own: the address is what the other tests sign in with.
        const email = await registerMember(page, 'Moving');
        const newEmail = email.replace('@example.com', '-new@example.com');

        await page.goto('/settings/profile');
        const address = page.getByLabel('Email address');
        const asked = page.getByLabel('Your password', { exact: true });

        // The password is asked for only when the address typed is another one (spaces and case make no difference).
        await expect(asked).toHaveCount(0);
        await address.fill(newEmail);
        await expect(asked).toBeVisible();
        await address.fill(`  ${email.toUpperCase()} `);
        await expect(asked).toHaveCount(0);
        await address.fill(newEmail);

        // Saving without it, and with a wrong one, keeps the address the account has.
        await page.getByRole('button', { name: 'Save', exact: true }).click();
        await expect(page.getByText('The current password field is required.')).toBeVisible();
        await asked.fill('wrong-password');
        await page.getByRole('button', { name: 'Save', exact: true }).click();
        await expect(page.getByText('The password is incorrect.')).toBeVisible();
        await expect(asked).toHaveValue('');
        await page.reload();
        await expect(address).toHaveValue(email);

        // The right one saves it: what the page shows after a reload is what the account has.
        await address.fill(newEmail);
        await asked.fill(password);
        await page.getByRole('button', { name: 'Save', exact: true }).click();
        await expect(page.getByText('Saved.')).toBeVisible();
        await expect(asked).toHaveCount(0);

        // The password that was accepted is not kept: a third address asks again, with an empty box.
        await address.fill(`again-${newEmail}`);
        await expect(asked).toBeVisible();
        await expect(asked).toHaveValue('');
        await page.reload();
        await expect(address).toHaveValue(newEmail);
    });

    test('making a key asks for the password and makes nothing without the right one, and rotating a key does the same', async ({ page }) => {
        // A key goes on working after the session that made it ends, so a browser that was left signed in must not be enough to make one,
        // or to replace one (rotating with "Not at all" would stop a key something depends on).
        await registerMember(page, 'Keyholder');
        await page.goto('/settings/api-keys');

        const name = unique('Smoke key');
        const noKeys = page.getByText('You have no API keys yet.');
        const secret = page.getByLabel('Your new API key');

        // --- Making one -----------------------------------------------------------------------------------------------------------
        await page.getByRole('button', { name: 'Create key' }).click();
        const making = page.getByRole('dialog', { name: 'Create an API key' });
        const makingPassword = making.getByLabel('Your password', { exact: true });
        await making.getByLabel('Name', { exact: true }).fill(name);
        await making.getByRole('checkbox', { name: /profile:read/ }).click();
        await expect(makingPassword).toBeVisible();

        await making.getByRole('button', { name: 'Create key' }).click();
        await expect(making.getByText('Enter your password to make or replace a key.')).toBeVisible();

        await makingPassword.fill('wrong-password');
        await making.getByRole('button', { name: 'Create key' }).click();
        await expect(making.getByText('The password is incorrect.')).toBeVisible();
        // A password that was not accepted does not stay in the box.
        await expect(makingPassword).toHaveValue('');

        // Nothing was made: what the page shows after a reload is what the account has.
        await page.reload();
        await expect(noKeys).toBeVisible();

        await page.getByRole('button', { name: 'Create key' }).click();
        await making.getByLabel('Name', { exact: true }).fill(name);
        await making.getByRole('checkbox', { name: /profile:read/ }).click();
        await makingPassword.fill(password);
        await making.getByRole('button', { name: 'Create key' }).click();
        await expect(page.getByRole('dialog', { name: 'Copy your new key now' })).toBeVisible();
        await expect(secret).toHaveValue(/.+/);
        await page.getByRole('button', { name: 'I have copied it' }).click();
        await expect(noKeys).toHaveCount(0);
        await expect(page.getByText(name, { exact: true })).toHaveCount(1);

        // --- Rotating it ----------------------------------------------------------------------------------------------------------
        const rotating = page.getByRole('dialog', { name: `Rotate ${name}?` });
        const rotatingPassword = rotating.getByLabel('Your password', { exact: true });
        const replaced = page.getByText('Being replaced', { exact: true });

        // Five tries a minute are all the password checks allow, and making a key took three of them: rotating has one wrong try, and
        // the right one. (Leaving the password out is the same refusal, and is in the feature tests.)
        await page.getByRole('button', { name: `Rotate ${name}` }).click();
        await expect(rotatingPassword).toBeVisible();
        await rotatingPassword.fill('wrong-password');
        await rotating.getByRole('button', { name: 'Rotate key' }).click();
        await expect(rotating.getByText('The password is incorrect.')).toBeVisible();
        await expect(rotatingPassword).toHaveValue('');

        // Nothing was replaced, and no second key was made.
        await page.reload();
        await expect(replaced).toHaveCount(0);
        await expect(page.getByText(name, { exact: true })).toHaveCount(1);

        await page.getByRole('button', { name: `Rotate ${name}` }).click();
        await rotatingPassword.fill(password);
        await rotating.getByRole('button', { name: 'Rotate key' }).click();
        await expect(page.getByRole('dialog', { name: 'Copy your new key now' })).toBeVisible();
        await page.getByRole('button', { name: 'I have copied it' }).click();
        await expect(replaced).toBeVisible();
        await expect(page.getByText(name, { exact: true })).toHaveCount(2);

        // --- Taking one away asks for nothing -------------------------------------------------------------------------------------
        await page
            .getByRole('button', { name: `Revoke ${name}` })
            .first()
            .click();
        await page.getByRole('button', { name: 'Revoke key' }).click();
        await expect(page.getByText('Revoked', { exact: true }).first()).toBeVisible();
    });

    test('a new key is kept in encrypted history, and Back after signing out does not bring it back', async ({ page }) => {
        // The browser keeps every page it showed for as long as the tab lives, and Back shows one again. The page that shows a new key
        // once must not be in that history in the clear, and signing out must make what was kept unreadable: a computer that was left
        // behind a signed-out account must not give the key to whoever presses Back.
        await registerMember(page, 'Historian');
        await page.goto('/settings/api-keys');

        // Nothing secret is on the page yet, so it is kept as the site is set up.
        expect((await historyEntry(page)).encrypted).toBe(false);

        await page.getByRole('button', { name: 'Create key' }).click();
        const making = page.getByRole('dialog', { name: 'Create an API key' });
        await making.getByLabel('Name', { exact: true }).fill(unique('History key'));
        await making.getByRole('checkbox', { name: /profile:read/ }).click();
        await making.getByLabel('Your password', { exact: true }).fill(password);
        await making.getByRole('button', { name: 'Create key' }).click();
        await expect(page.getByRole('dialog', { name: 'Copy your new key now' })).toBeVisible();

        // The key is on the screen, and not readable in what the browser keeps of this page.
        const key = await page.getByLabel('Your new API key').inputValue();
        const token = key.includes('|') ? key.split('|')[1] : key;
        expect(token.length).toBeGreaterThan(20);
        const kept = await historyEntry(page);
        expect(kept.encrypted).toBe(true);
        expect(kept.text, 'the history entry of the page that showed the key').not.toContain(token);
        await page.getByRole('button', { name: 'I have copied it' }).click();

        // Signing out clears the history: Back goes to the page that showed the key, which is not there for a visitor, and the key is not on it.
        await signOut(page);
        await page.goBack();
        await expect(page).toHaveURL(/\/login$/);
        await expect(page.getByRole('button', { name: 'Log in' })).toBeVisible();
        await expect(page.getByLabel('Your new API key')).toHaveCount(0);
        expect(await page.content(), 'the page after Back').not.toContain(token);
    });

    test('a member starts a forum thread and replies to it', async ({ page }) => {
        const title = unique('Smoke thread');
        const reply = unique('A reply');

        await signIn(page, member.email);
        await page.goto('/forum/announcements/threads/create');
        await page.getByLabel('Thread title').fill(title);
        await typeInEditor(page, 'The first message of the thread.');
        await page.getByRole('button', { name: 'Publish thread' }).first().click();

        await expect(page.getByRole('heading', { name: title, level: 1 })).toBeVisible();
        await expect(page.locator('[id^="post-"]').filter({ hasText: 'The first message of the thread.' })).toHaveCount(1);

        await typeInEditor(page, reply);
        await page.getByRole('button', { name: 'Submit Reply' }).click();

        await expect(page.locator('[id^="post-"]').filter({ hasText: reply })).toHaveCount(1);
    });

    test('a reply that was deleted in another window cannot be marked as the solution, and the page says so', async ({ page, browser, baseURL }) => {
        const title = unique('Solution thread');
        const reply = unique('A reply that goes');

        await signIn(page, member.email);
        await page.goto('/forum/announcements/threads/create');
        await page.getByLabel('Thread title').fill(title);
        await typeInEditor(page, 'The question of the thread.');
        await page.getByRole('button', { name: 'Publish thread' }).first().click();
        await expect(page.getByRole('heading', { name: title, level: 1 })).toBeVisible();
        await typeInEditor(page, reply);
        await page.getByRole('button', { name: 'Submit Reply' }).click();
        const post = page.locator('[id^="post-"]').filter({ hasText: reply });
        await expect(post).toHaveCount(1);

        // The same member, in another window, deletes the reply. This page still shows it.
        const other = await signInFromAnotherBrowser(browser, baseURL, member.email);
        await other.goto(page.url());
        await other
            .locator('[id^="post-"]')
            .filter({ hasText: reply })
            .getByRole('button', { name: /^Actions for the post/ })
            .click();
        await other.getByRole('menuitem', { name: 'Delete' }).click();
        await other.getByRole('button', { name: 'Delete post' }).click();
        await expect(other.locator('[id^="post-"]').filter({ hasText: reply })).toHaveCount(0);

        // The server refuses the answer to a reply that is not there; the button has no field to show that under, so it is said in a notice.
        await post.getByRole('button', { name: /^Actions for the post/ }).click();
        await page.getByRole('menuitem', { name: 'Mark as solution' }).click();
        await expect(page.locator('[data-sonner-toast]').filter({ hasText: 'That reply is not in this thread.' })).toBeVisible();
        await other.context().close();
    });

    test('a member comments on a blog post', async ({ page }) => {
        const comment = unique('A comment');

        await signIn(page, member.email);
        await page.goto('/blogs/a-first-post');
        await page.getByPlaceholder('Share your thoughts...').fill(comment);
        await page.getByRole('button', { name: 'Post Comment' }).click();

        await expect(page.locator('[id^="comment-"]').filter({ hasText: comment })).toHaveCount(1);
    });

    test('a member opens a support ticket and sees it in the list', async ({ page }) => {
        const subject = unique('Smoke ticket');

        await signIn(page, member.email);
        await page.goto('/support');
        await page.getByLabel('Subject').fill(subject);
        await page.getByPlaceholder('Describe your issue...').fill('Something to look at.');
        await page.getByRole('button', { name: 'Submit Ticket' }).click();

        // The form is emptied only when the ticket was saved, and the ticket is then in the list.
        await expect(page.getByLabel('Subject')).toHaveValue('');
        await expect(page.getByText(subject).first()).toBeVisible();
    });

    test('a reply to a ticket that was closed in another window is refused, and the page says so', async ({ page, browser, baseURL }) => {
        const subject = unique('Closed elsewhere');

        await signIn(page, member.email);
        await openTicketPage(page, subject);
        await page.getByLabel('Reply to support').fill('One more question.');

        // The same member closes the ticket in another window. This page still shows the reply form.
        const other = await signInFromAnotherBrowser(browser, baseURL, member.email);
        await closeTicketFromList(other, subject);

        // The server refuses a reply to a closed ticket under `body`; the page now shows the ticket closed and no form, so there is nothing
        // to put that under and it is said in a notice.
        await page.getByRole('button', { name: 'Send message' }).click();
        const notice = page.locator('[data-sonner-toast]').filter({ hasText: 'This ticket is closed. Reopen it to reply.' });
        await expect(notice).toBeVisible();
        await drawn(page);
        await expect(notice).toHaveCount(1);
        await expect(page.getByLabel('Reply to support')).toHaveCount(0);
        await other.context().close();
    });

    test('a rating for a ticket that was rated in another window is refused, and the page says so', async ({ page, browser, baseURL }) => {
        const subject = unique('Rated elsewhere');

        await signIn(page, member.email);
        await openTicketPage(page, subject);
        const ticketUrl = page.url();

        const other = await signInFromAnotherBrowser(browser, baseURL, member.email);
        await closeTicketFromList(other, subject);

        // Both windows now show the closed ticket with its rating form; the other one rates it.
        await page.reload();
        await other.goto(ticketUrl);
        await other.getByRole('button', { name: '5', exact: true }).click();
        await other.getByRole('button', { name: 'Submit rating' }).click();
        await expect(other.locator('[data-sonner-toast]').filter({ hasText: 'Thanks for sharing your feedback.' })).toBeVisible();

        // This window rates it too: refused under `rating`, and the rating form is replaced by the rating that was given.
        await page.getByRole('button', { name: '4', exact: true }).click();
        await page.getByRole('button', { name: 'Submit rating' }).click();
        const notice = page.locator('[data-sonner-toast]').filter({ hasText: 'This ticket has already been rated.' });
        await expect(notice).toBeVisible();
        await drawn(page);
        await expect(notice).toHaveCount(1);
        await other.context().close();
    });

    test("a file larger than the server takes is refused with a notice, not with the framework's error page in a dialog", async ({ page }) => {
        const subject = unique('Too large');

        await signIn(page, member.email);
        await openTicketPage(page, subject);
        await page.getByLabel('Reply to support').fill('Here is the log you asked for.');

        // The test site's PHP takes 2 MB a request (tests/e2e/serve.mjs sets it, so it is the same on every machine). PHP refuses a larger one
        // with a 413 before the site has started, which the page showed as an unstyled page of the framework's in a dialog, with nothing to do.
        const line = 'request handled in 12ms status=200 path=/api/v1/blogs\n';
        const log = line.repeat(Math.ceil((3 * 1048576) / line.length)).slice(0, 3 * 1048576);
        await page.getByLabel('Attachments').setInputFiles({ name: 'big.log', mimeType: 'text/plain', buffer: Buffer.from(log) });
        await page.getByRole('button', { name: 'Send message' }).click();

        const notice = page.locator('[data-sonner-toast]').filter({ hasText: 'too large for this server' });
        await expect(notice).toBeVisible();
        await drawn(page);
        await expect(notice).toHaveCount(1);
        // The dialog is an iframe holding the page that came back.
        await expect(page.locator('iframe')).toHaveCount(0);
        // Nothing was sent, and the form is as it was: the reply is still in its box and the button can be pressed again.
        await expect(page.getByLabel('Reply to support')).toHaveValue('Here is the log you asked for.');
        await expect(page.getByRole('button', { name: 'Send message' })).toBeEnabled();
    });

    test('an error page of some other status is shown as it was, and not called too large', async ({ page }) => {
        await signIn(page, member.email);
        await openTicketPage(page, unique('Teapot'));
        await page.getByLabel('Reply to support').fill('One more question.');

        // Only a request that was refused for its size is told so: a 413 is the one status whose page says nothing the person could use.
        // Anything else that comes back as a page of its own (a 418 here) is shown as it always was.
        await page.route(/\/support\/tickets\/\d+\/messages$/, (route) =>
            route.fulfill({ status: 418, contentType: 'text/html', body: '<!doctype html><title>Teapot</title><p>I am a teapot.</p>' }),
        );
        await page.getByRole('button', { name: 'Send message' }).click();

        await expect(page.locator('iframe')).toHaveCount(1);
        await expect(page.locator('[data-sonner-toast]').filter({ hasText: 'too large for this server' })).toHaveCount(0);
    });

    test('a member turns on a Discord notification, saves, and the page shows it kept', async ({ page }) => {
        await signIn(page, member.email);
        await page.goto('/settings/discord-notifications');

        // The categories are listed in the order of config/discord.php, and their switches have no name of their own: the second is
        // "Order shipped updates".
        const switches = page.getByRole('switch');
        await expect(switches).toHaveCount(3);
        await expect(switches.nth(1)).not.toBeChecked();

        for (const turnedOn of [true, false]) {
            await switches.nth(1).click();

            const saved = page.waitForResponse(
                (response) => response.request().method() === 'PUT' && response.url().endsWith('/discord/user/notification-preferences'),
            );
            await page.getByRole('button', { name: 'Save preferences' }).click();
            expect((await saved).request().postDataJSON()).toEqual({
                preferences: { support_ticket_reply: false, order_shipped: turnedOn, account_moderation: false },
            });

            // What the site kept, not what is on the screen.
            await page.reload();
            await expect(switches).toHaveCount(3);
            await expect(switches.nth(1)).toBeChecked({ checked: turnedOn });
        }
    });

    test('a member cannot open the admin area and is told so on a page of the site', async ({ page }) => {
        await signIn(page, member.email);
        const response = await page.goto('/acp/dashboard');

        expect(response?.status()).toBe(403);
        await expect(page.getByText('403').first()).toBeVisible();
    });

    test('the API reference is drawn, and its Try it out is not answered for whoever is signed in', async ({ page, baseURL }) => {
        await signIn(page, member.email);

        // The site writes its specification to a file once, with the address in APP_URL at that moment, and Try it out calls that
        // address. The test gives a small one of its own, so it neither writes that file nor depends on one written for another address.
        await page.route('**/api/docs/openapi.json', (route) =>
            route.fulfill({
                json: {
                    openapi: '3.0.3',
                    info: { title: 'The API', version: '1' },
                    servers: [{ url: '/api' }],
                    paths: { '/v1/profile': { get: { summary: 'Your profile', responses: { 200: { description: 'OK' } } } } },
                },
            }),
        );
        await page.addInitScript(() => {
            const refused: string[] = [];
            Object.assign(window, { refused });
            document.addEventListener('securitypolicyviolation', (event) => refused.push(`${event.violatedDirective} ${event.blockedURI}`));
        });
        const elsewhere: string[] = [];
        page.on('request', (request) => {
            if (request.url().startsWith('http') && new URL(request.url()).origin !== new URL(baseURL!).origin) {
                elsewhere.push(request.url());
            }
        });

        await page.goto('/api/docs');
        await page
            .getByRole('button', { name: /\/v1\/profile/ })
            .first()
            .click();
        await page.getByRole('button', { name: 'Try it out' }).click();
        const answered = page.waitForResponse((response) => new URL(response.url()).pathname === '/api/v1/profile');
        await page.getByRole('button', { name: 'Execute' }).click();
        const response = await answered;

        // No key was typed, so the API refuses, although the browser is signed in: the same address asked with its cookies answers.
        expect(response.status()).toBe(401);
        expect(await response.request().headerValue('cookie')).toBeNull();
        expect(await page.evaluate(async () => (await fetch('/api/v1/profile', { headers: { Accept: 'application/json' } })).status)).toBe(200);
        await expect(page.getByText('Unauthenticated.')).toBeVisible();

        expect(await page.evaluate(() => (window as unknown as { refused: string[] }).refused)).toEqual([]);
        expect(elsewhere).toEqual([]);
    });
});

test.describe('shop', () => {
    test('a visitor puts a product in the cart, changes how many, takes it out again and reaches checkout', async ({ page }) => {
        await page.goto('/shop/products/hoodie');
        await chooseNecessaryCookiesOnly(page);
        await page.getByRole('button', { name: 'Add to cart' }).click();

        await page.goto('/cart');
        await expect(page.getByRole('heading', { name: 'Your cart' })).toBeVisible();
        await expect(page.getByText('$10.00').first()).toBeVisible();

        await page.getByLabel('Quantity for Hoodie').fill('2');
        await page.getByLabel('Quantity for Hoodie').blur();
        await expect(page.getByText('$20.00').first()).toBeVisible();

        await page.goto('/checkout');
        await expect(page).toHaveURL(/\/checkout$/);
        await expect(page.getByLabel('Email address')).toBeVisible();

        await page.goto('/cart');
        await page.getByRole('button', { name: 'Remove Hoodie' }).click();
        await expect(page.getByText('Your cart is empty.')).toBeVisible();
    });

    test('a free product is ordered without paying, and the order is shown', async ({ page }) => {
        await page.goto('/shop/products/starter-guide');
        await chooseNecessaryCookiesOnly(page);
        await page.getByRole('button', { name: 'Add to cart' }).click();

        await expect(page.getByRole('button', { name: 'Open cart' })).toBeVisible();
        await page.goto('/checkout');
        await page.getByLabel('Email address').fill(`buyer-${Date.now().toString(36)}@example.com`);
        await page.getByRole('button', { name: 'Place your order' }).click();

        await expect(page).toHaveURL(/\/checkout\/complete\//);
        await expect(page.getByRole('heading', { name: 'Thank you for your order' })).toBeVisible();
        await expect(page.getByText(/Order MF-\d+ is confirmed/)).toBeVisible();
        await expect(page.getByText('Paid', { exact: true })).toBeVisible();
        await expect(page.getByText('Starter guide').first()).toBeVisible();
    });
});

test.describe('an order page and its link', () => {
    test('opened without its link a guest is asked to sign in, and a link that was cut short says it is the link', async ({ page }) => {
        await page.goto('/shop/products/starter-guide');
        await chooseNecessaryCookiesOnly(page);
        await page.getByRole('button', { name: 'Add to cart' }).click();

        await expect(page.getByRole('button', { name: 'Open cart' })).toBeVisible();
        await page.goto('/checkout');
        await page.getByLabel('Email address').fill(`buyer-${Date.now().toString(36)}@example.com`);
        await page.getByRole('button', { name: 'Place your order' }).click();

        await expect(page.getByRole('heading', { name: 'Thank you for your order' })).toBeVisible();
        const link = page.url();
        expect(link).toContain('signature=');

        // The address with its signature taken off: nobody is signed in, so this may be the buyer's own page.
        await page.goto(link.split('?')[0]);
        await expect(page).toHaveURL(/\/login$/);

        // The link as it might arrive after a message app cut its end off: it is the link that is wrong, not an account.
        await page.goto(link.slice(0, -6));
        await expect(page.getByText('This link has expired or has been changed.')).toBeVisible();
        await expect(page.getByText('Your account cannot open this page.')).toHaveCount(0);

        // And the link as it was sent still opens the order.
        await page.goto(link);
        await expect(page.getByRole('heading', { name: 'Thank you for your order' })).toBeVisible();
    });
});

test.describe('staff', () => {
    test('an administrator opens the admin area and finds a member', async ({ page }) => {
        await signIn(page, admin.email);
        await page.goto('/acp/dashboard');
        await expect(page).toHaveURL(/\/acp\/dashboard$/);
        await expect(page.getByText(admin.nickname).first()).toBeVisible();

        await page.goto('/acp/users');
        await expect(page.getByText(member.email)).toBeVisible();
    });

    test('an administrator is shown the links and buttons of permissions their role does not list', async ({ page }) => {
        // The browser is given the names of the permissions a person has been given. The server goes by the role for an administrator, and a
        // permission that an upgrade adds is in no list until the role seeder has run: the page is served here with the list emptied, as it
        // would be then. The second time the role is changed too, which shows that the page goes by what is changed here.
        let role = 'admin';
        const pageData = /(<script data-page="app" type="application\/json">)(.*?)(<\/script>)/s;
        await page.route('**/acp/tokens', async (route) => {
            const response = await route.fetch();
            const body = (await response.text()).replace(pageData, (_, open, json, close) => {
                const data = JSON.parse(json);
                data.props.auth.permissions = [];
                data.props.auth.user.roles = [{ ...data.props.auth.user.roles[0], name: role }];

                return open + JSON.stringify(data).replace(/</g, '\\u003C') + close;
            });
            await route.fulfill({ response, body });
        });

        await signIn(page, admin.email);
        await page.goto('/acp/tokens');
        await expect(page.getByRole('link', { name: 'Audit log' })).toBeVisible();
        await expect(page.getByRole('button', { name: 'Create Token' })).toBeVisible();

        role = 'moderator';
        await page.reload();
        await expect(page.getByRole('link', { name: 'Dashboard' }).first()).toBeVisible();
        await expect(page.getByRole('link', { name: 'Audit log' })).toHaveCount(0);
        await expect(page.getByRole('button', { name: 'Create Token' })).toHaveCount(0);
    });

    test('an administrator makes a key for a member found by typing, and its secret is shown once', async ({ page }) => {
        await signIn(page, admin.email);
        await page.goto('/acp/tokens');
        await page.getByRole('button', { name: 'Create Token' }).click();

        const dialog = page.getByRole('dialog');
        const name = unique('Smoke key');
        await dialog.getByLabel('Token name').fill(name);
        await dialog.getByRole('checkbox', { name: /Full access/ }).click();

        // Nobody is chosen to begin with (the list used to start on whoever came first), so asking for the key is refused and says why.
        await dialog.getByRole('button', { name: 'Create token' }).click();
        await expect(dialog.getByText(/user id field is required/i)).toBeVisible();

        // The page does not carry the members: they are looked up as the address is typed, and the one that is clicked is the choice.
        await dialog.getByPlaceholder('Search by nickname or email').fill(member.email.slice(0, 6));
        await dialog.getByRole('button', { name: new RegExp(member.email) }).click();
        await expect(dialog.getByText(member.nickname)).toBeVisible();

        await dialog.getByRole('button', { name: 'Create token' }).click();

        // The secret is shown, once. Closing it and reloading shows the key in the list, under the member it was made for, and not the secret.
        const secret = await page.getByLabel('Token secret').inputValue();
        expect(secret).toMatch(/^\d+\|\w{20,}$/);
        await page.getByRole('dialog').getByRole('button', { name: 'Close' }).first().click();
        await page.reload();
        const row = page.getByRole('row').filter({ hasText: name });
        await expect(row).toContainText(member.nickname);
        await expect(page.getByText(secret)).toHaveCount(0);
    });

    test.describe('in a zone that is not UTC', () => {
        // A time box holds the admin's wall clock, with no zone. The site keeps moments, in UTC: the form has to send the moment the box
        // names and to fill the box from the moment it is given (docs/upgrading.md, "Times typed in the admin area"). In UTC the two are the
        // same number, so only a browser in another zone can tell a form that does it from one that does not.
        test.use({ timezoneId: 'Asia/Tokyo' });

        test('an administrator opens a poll at 09:00 on their own clock, and the form says 09:00 when it is opened again and when it is saved untouched', async ({
            page,
        }) => {
            await signIn(page, admin.email);
            await page.goto('/acp/polls/create');

            const title = unique('Smoke poll');
            await page.getByLabel('Title', { exact: true }).fill(title);
            await page.getByLabel('Option 1').fill('Red');
            await page.getByLabel('Option 2').fill('Blue');
            await page.getByLabel('Starts at').fill('2030-03-10T09:00');
            await page.getByLabel('Ends at').fill('2030-03-11T09:00');
            await page.getByRole('button', { name: 'Save poll' }).first().click();
            await expect(page).toHaveURL(/\/acp\/polls$/);

            // What the list shows is the moment on the administrator's clock: 09:00 on the 10th (Tokyo), not 18:00 (what 09:00 UTC is there).
            const row = page.getByRole('row').filter({ hasText: title });
            await expect(row).toContainText('Mar 10, 2030 9:00 AM');
            await expect(row).toContainText('Mar 11, 2030 9:00 AM');

            await row.getByRole('link', { name: 'Edit' }).click();
            await expect(page.getByLabel('Starts at')).toHaveValue('2030-03-10T09:00');
            await expect(page.getByLabel('Ends at')).toHaveValue('2030-03-11T09:00');

            // Saved as it is, twice: nothing moves.
            for (let save = 0; save < 2; save++) {
                await page.getByRole('button', { name: 'Save changes' }).first().click();
                await expect(page).toHaveURL(/\/acp\/polls$/);
                await page.getByRole('row').filter({ hasText: title }).getByRole('link', { name: 'Edit' }).click();
                await expect(page.getByLabel('Starts at')).toHaveValue('2030-03-10T09:00');
                await expect(page.getByLabel('Ends at')).toHaveValue('2030-03-11T09:00');
            }
        });
    });

    test.describe('on a computer whose clock is in another zone than the one saved', () => {
        // A member's saved zone wins over the browser's clock, on every page and in the admin's time boxes (docs/i18n.md, "Time zones").
        // The bug bash found one member reading 12:06 PM on a ticket and 7:05 PM on a forum post: one page used the browser's clock.
        test.use({ timezoneId: 'America/Denver' });

        test('an administrator whose saved zone is Tokyo opens a poll at 09:00 Tokyo time, and every page says 09:00', async ({ page }) => {
            await signIn(page, admin.email);
            await page.goto('/settings/profile');
            await page.getByLabel('Timezone').selectOption('Asia/Tokyo');
            await page.getByRole('button', { name: 'Save' }).first().click();
            await expect(page.getByText('Saved.')).toBeVisible();

            await page.goto('/acp/polls/create');
            const title = unique('Smoke poll zone');
            await page.getByLabel('Title', { exact: true }).fill(title);
            await page.getByLabel('Option 1').fill('Red');
            await page.getByLabel('Option 2').fill('Blue');
            await page.getByLabel('Starts at').fill('2030-03-10T09:00');
            await page.getByLabel('Ends at').fill('2030-03-11T09:00');
            await page.getByRole('button', { name: 'Save poll' }).first().click();
            await expect(page).toHaveURL(/\/acp\/polls$/);

            // 09:00 in Tokyo, not 09:00 in Denver (a day later there) and not what 09:00 Tokyo is in Denver (17:00 the day before).
            const row = page.getByRole('row').filter({ hasText: title });
            await expect(row).toContainText('Mar 10, 2030 9:00 AM');
            await expect(row).toContainText('Mar 11, 2030 9:00 AM');

            await row.getByRole('link', { name: 'Edit' }).click();
            await expect(page.getByLabel('Starts at')).toHaveValue('2030-03-10T09:00');
            await expect(page.getByLabel('Ends at')).toHaveValue('2030-03-11T09:00');
        });
    });

    // A list is checked item by item and an error comes back under the item's own key (options.1.label, features.2). A page that read the
    // key of the list alone showed nothing, and the form seemed to do nothing when it was saved (docs/development.md, "Errors under a list").
    test('an administrator who leaves a poll option empty is told which one, and fixing it saves the poll', async ({ page }) => {
        await signIn(page, admin.email);
        await page.goto('/acp/polls/create');

        const title = unique('Smoke poll options');
        await page.getByLabel('Title', { exact: true }).fill(title);
        await page.getByLabel('Option 1', { exact: true }).fill('Red');
        await page.getByRole('button', { name: 'Add option' }).click();
        await page.getByLabel('Option 3', { exact: true }).fill('Green');
        await page.getByRole('button', { name: 'Save poll' }).first().click();

        // Option 2 was left empty: the page says so, under that box, and stays where it is.
        await expect(page.getByText('Option 2 needs a label. Fill it in or remove it.')).toBeVisible();
        await expect(page.getByLabel('Option 2', { exact: true })).toHaveAttribute('aria-invalid', 'true');
        await expect(page).toHaveURL(/\/acp\/polls\/create$/);

        await page.getByLabel('Option 2', { exact: true }).fill('Blue');
        await page.getByRole('button', { name: 'Save poll' }).first().click();
        await expect(page).toHaveURL(/\/acp\/polls$/);
        await expect(page.getByRole('row').filter({ hasText: title })).toBeVisible();
    });

    test('an administrator whose third plan feature is too long is told so, and not only when the first one is', async ({ page }) => {
        await signIn(page, admin.email);
        await page.goto('/acp/billing/plans/create');

        await page.getByLabel('Name', { exact: true }).fill(unique('Smoke plan'));
        await page.getByLabel('Stripe price ID').fill('price_smoke_features');
        await page.getByLabel('Price', { exact: true }).fill('9.99');
        await page.getByLabel('Plan features').fill(['Unlimited projects', 'Priority support', 'x'.repeat(256)].join('\n'));
        await page.getByRole('button', { name: 'Save plan' }).first().click();

        await expect(page.getByText('Each feature can be 255 characters at most.')).toBeVisible();
        await expect(page).toHaveURL(/\/acp\/billing\/plans\/create$/);
    });

    test('a site with no sign-in provider set up offers no provider button, and the system settings say what each still needs', async ({
        page,
        request,
    }) => {
        // A visitor sees the email form and no "Continue with" button, on either page. (The settings of the test site have no credentials.)
        for (const path of ['/login', '/register']) {
            await page.goto(path);
            await expect(page.getByLabel('Email address')).toBeVisible();
            // ("Continue with" on the sign-in page, "Sign up with" on the registration page.)
            await expect(page.getByRole('button', { name: /^(Continue|Sign up) with (Google|Discord|Steam)/ })).toHaveCount(0);
        }

        // The addresses of a provider that is not set up lead nowhere (404), rather than to the provider's own error page.
        expect((await request.get('/auth/oauth/google/redirect', { maxRedirects: 0 })).status()).toBe(404);

        // The administrator is told why: it is the credentials that are missing, and which.
        await signIn(page, admin.email);
        await page.goto('/acp/system');
        await expect(page.getByTestId('oauth-provider-google-missing')).toContainText('GOOGLE_CLIENT_ID and GOOGLE_CLIENT_SECRET');
        await expect(page.getByTestId('oauth-provider-discord-missing')).toContainText('DISCORD_CLIENT_ID and DISCORD_CLIENT_SECRET');
        await expect(page.getByTestId('oauth-provider-steam-missing')).toContainText('STEAM_API_KEY');
    });

    test('an administrator turns two-factor off for a member who lost their app, and the member signs in with the password alone', async ({
        page,
    }) => {
        // A member of its own, who sets two-factor up and then cannot use it (they are signed out, which is all a lost phone is to the site).
        const email = await registerMember(page, 'Locked');
        await startTwoFactorSetup(page);
        await page.getByLabel('Verification code').fill(authenticatorCode(await page.locator('input[readonly]').first().inputValue()));
        await page.getByRole('button', { name: 'Confirm setup' }).click();
        await expect(page.getByText('Multi-factor authentication is enabled')).toBeVisible();
        await signOut(page);

        // The member is found in the list and opened. The card says what the account has.
        await signIn(page, admin.email);
        await page.goto(`/acp/users?search=${encodeURIComponent(email)}`);
        await page
            .getByRole('row')
            .filter({ hasText: email })
            .getByRole('link', { name: /^Locked/ })
            .click();
        const card = page.getByTestId('reset-two-factor-card');
        await expect(card.getByTestId('two-factor-state')).toContainText('Two-factor is on');

        // A reason is asked for: one that is too short is refused by the server, with nothing changed.
        await card.getByRole('button', { name: 'Turn two-factor off' }).click();
        const dialog = page.getByRole('dialog');
        await dialog.getByLabel('Why are you turning it off?').fill('abc');
        await dialog.getByRole('button', { name: 'Turn two-factor off' }).click();
        await expect(dialog.getByText('Say a little more about why')).toBeVisible();
        await expect(card.getByTestId('two-factor-state')).toContainText('Two-factor is on');

        // With a reason it is done, the card says so, and there is nothing left to turn off.
        await dialog.getByLabel('Why are you turning it off?').fill('Ticket 4411: lost the phone');
        await dialog.getByRole('button', { name: 'Turn two-factor off' }).click();
        await expect(page.getByText('Two-factor was turned off for this account')).toBeVisible();
        await expect(dialog).toBeHidden();
        await expect(card.getByTestId('two-factor-state')).toContainText('Two-factor is not set up');
        await expect(card.getByRole('button', { name: 'Turn two-factor off' })).toBeDisabled();

        // The member signs in with the password alone: no code is asked for (signIn waits for the dashboard).
        await signOut(page);
        await signIn(page, email);
        await expect(page).toHaveURL(/\/dashboard$/);
    });

    test('somebody who tries to change something while viewing as a member is told it was refused', async ({ page }) => {
        const email = await registerMember(page, 'Viewed');
        const subject = unique('Read only ticket');
        await page.goto('/support');
        await page.getByLabel('Subject').fill(subject);
        await page.getByPlaceholder('Describe your issue...').fill('Something to look at.');
        await page.getByRole('button', { name: 'Submit Ticket' }).click();
        await expect(page.getByLabel('Subject')).toHaveValue('');
        await signOut(page);

        await signIn(page, admin.email);
        await page.goto(`/acp/users?search=${encodeURIComponent(email)}`);
        await page
            .getByRole('row')
            .filter({ hasText: email })
            .getByRole('link', { name: /^Viewed/ })
            .click();
        await page.getByRole('button', { name: 'View as this user' }).click();
        const dialog = page.getByRole('dialog');
        await dialog.getByLabel('Why are you viewing as this person?').fill('Ticket 4412: cannot save the profile');
        await dialog.getByRole('button', { name: 'Start viewing' }).click();
        await expect(page.getByTestId('impersonation-banner')).toBeVisible();

        // The refusal comes back with an error beside it, so the page counts the visit as failed. The words are still shown, once.
        await page.goto('/settings/profile');
        await page.getByRole('button', { name: 'Save', exact: true }).click();
        const notice = page.locator('[data-sonner-toast]').filter({ hasText: 'This is a read-only view' });
        await expect(notice).toBeVisible();
        await drawn(page);
        await expect(notice).toHaveCount(1);
        await expect(page).toHaveURL(/\/settings\/profile$/);

        // The support page puts its own errors in a notice too, and leaves this one to the app: said once, not twice.
        await page.goto('/support');
        await page.getByRole('button', { name: `Actions for ticket ${subject}` }).click();
        await page.getByRole('menuitem', { name: 'Close Ticket' }).click();
        await expect(notice).toBeVisible();
        await drawn(page);
        await expect(notice).toHaveCount(1);
    });

    test('a message is shown once, and not again when a part of the page is asked for', async ({ page }) => {
        await signIn(page, admin.email);
        await page.goto('/acp/system');
        await expect(page.getByTestId('search-health')).toBeVisible();

        // Saving comes back to the page, which then asks for the search report by itself: two answers, and one thing to say.
        await page.evaluate(() => {
            const counted = window as unknown as { answers: number };
            counted.answers = 0;
            document.addEventListener('inertia:success', () => counted.answers++);
        });
        await page.getByRole('button', { name: 'Save Changes' }).click();
        await page.waitForFunction(() => (window as unknown as { answers: number }).answers === 2);
        await drawn(page);

        await expect(page.locator('[data-sonner-toast]').filter({ hasText: 'System settings were updated successfully.' })).toHaveCount(1);
    });

    test('an administrator adds a Discord role mapping, and its switches show what was saved and save what is flipped', async ({ page }) => {
        // The roles of the Discord server come from Discord, which a test cannot reach. The test site is told it has a server and a bot
        // (made-up, tests/e2e/playwright.config.ts), so the page asks the site for the roles, and the answer is given here instead of
        // letting the site ask Discord. Everything else is the site's own.
        await page.route('**/discord/admin/discord-roles', (route) => route.fulfill({ json: { data: [{ id: '4242424242', name: 'Moderators' }] } }));

        await signIn(page, admin.email);
        await page.goto('/acp/discord/role-mappings');

        const syncTo = page.getByRole('switch', { name: 'Sync to Discord' });
        const syncFrom = page.getByRole('switch', { name: /^Sync from Discord/ });
        // A mapping's own switches have no name; they are the two switches of its row, "To Discord" and then "From Discord".
        const row = page.getByRole('row').filter({ hasText: '4242424242' });

        // The form starts as the site means it to: sync to Discord on, from Discord off. A switch that is not tied to the form shows off.
        await expect(syncTo).toBeChecked();
        await expect(syncFrom).not.toBeChecked();

        await page.getByLabel('Spatie role').selectOption('moderator');
        await expect(page.getByLabel('Discord role').locator('option', { hasText: 'Moderators' })).toHaveCount(1);
        await page.getByLabel('Discord role').selectOption('4242424242');

        // Flip both, so that neither is what the form would send had the switches done nothing.
        await syncTo.click();
        await syncFrom.click();
        await expect(syncTo).not.toBeChecked();
        await expect(syncFrom).toBeChecked();

        const created = page.waitForRequest((request) => request.method() === 'POST' && request.url().endsWith('/discord/admin/role-mappings'));
        await page.getByRole('button', { name: 'Add mapping' }).click();
        expect((await created).postDataJSON()).toMatchObject({ sync_to_discord: false, sync_from_discord: true });

        // The row is drawn from what the site saved.
        await expect(row).toBeVisible();
        await expect(row.getByRole('switch').nth(0)).not.toBeChecked();
        await expect(row.getByRole('switch').nth(1)).toBeChecked();

        // A flipped switch is sent, and a reload shows what the site kept.
        for (const [index, field] of [
            [0, 'sync_to_discord'],
            [1, 'sync_from_discord'],
        ] as const) {
            const updated = page.waitForResponse(
                (response) => response.request().method() === 'PUT' && /\/discord\/admin\/role-mappings\/\d+$/.test(response.url()),
            );
            await row.getByRole('switch').nth(index).click();
            expect((await updated).request().postDataJSON()).toEqual({ [field]: index === 0 });
        }

        await page.reload();
        await expect(row).toBeVisible();
        await expect(row.getByRole('switch').nth(0)).toBeChecked();
        await expect(row.getByRole('switch').nth(1)).not.toBeChecked();

        // Leave the table as it was found.
        await row.getByRole('button', { name: 'Delete' }).click();
        await expect(row).toHaveCount(0);
    });

    test('when Discord does not give the role list the page says so, shows the mappings meanwhile, and asks again on request', async ({ page }) => {
        // What the companion package answers when Discord cannot be reached (502 with a message), and an answer that is a whole error page.
        // The first answer is held back, to see what the page does while Discord is slow. Nothing here asks Discord: a test cannot reach it.
        let asked = 0;
        let release!: () => void;
        const held = new Promise<void>((resolve) => {
            release = resolve;
        });

        await page.route('**/discord/admin/discord-roles', async (route) => {
            asked += 1;

            if (asked === 1) {
                await held;

                return route.fulfill({ status: 502, json: { message: 'Could not reach Discord: cURL error 28: Operation timed out' } });
            }

            if (asked === 2) {
                return route.fulfill({ status: 502, json: { message: `<html>${'Bad gateway page. '.repeat(60)}</html>` } });
            }

            return route.fulfill({ json: { data: [{ id: '4242424242', name: 'Moderators' }] } });
        });

        await signIn(page, admin.email);
        await page.goto('/acp/discord/role-mappings');

        const roles = page.getByLabel('Discord role');
        const problem = page.getByRole('alert').filter({ hasText: 'The Discord roles could not be loaded' });

        // Discord has not answered yet, and the site's own mappings are not kept waiting for it.
        await expect(roles.locator('option', { hasText: 'Loading Discord roles…' })).toHaveCount(1);
        await expect(page.getByText('Loading…', { exact: true })).toBeHidden();
        await expect(problem).toHaveCount(0);

        // It fails: the page says why, offers another try, and the dropdown says it has nothing to offer.
        release();
        await expect(problem).toContainText('Could not reach Discord: cURL error 28');
        await expect(roles.locator('option', { hasText: 'Discord roles unavailable' })).toHaveCount(1);
        await expect(roles).toHaveAccessibleDescription(/could not be loaded/);

        // Again, and the answer is a whole page: it is cut short.
        await problem.getByRole('button', { name: 'Try again' }).click();
        await expect(problem).toContainText('Bad gateway page.');
        await expect(problem).not.toContainText('Bad gateway page. '.repeat(25));

        // The third time Discord answers: the message goes and the role is offered.
        await problem.getByRole('button', { name: 'Try again' }).click();
        await expect(roles.locator('option', { hasText: 'Moderators' })).toHaveCount(1);
        await expect(problem).toHaveCount(0);
        expect(asked).toBe(3);
    });

    test('a Discord role mapping is added only to a list that has arrived, and a list that cannot be loaded says so', async ({ page }) => {
        // A list still on its way can be older than a mapping added meanwhile, and took it off the page again when it landed. Here the
        // first answer is held back and then fails, and the answer to the second try is the list as it was then, held back too.
        let asked = 0;
        const release: Array<() => void> = [];
        const held = [0, 1].map(() => new Promise<void>((resolve) => release.push(resolve)));

        await page.route('**/discord/admin/discord-roles', (route) => route.fulfill({ json: { data: [{ id: '5353535353', name: 'Editors' }] } }));
        await page.route('**/discord/admin/role-mappings', async (route) => {
            if (route.request().method() !== 'GET') {
                return route.fallback();
            }

            asked += 1;

            if (asked === 1) {
                await held[0];

                return route.fulfill({ status: 500, json: { message: 'Server Error' } });
            }

            const asItWas = await route.fetch();
            await held[1];

            return route.fulfill({ response: asItWas });
        });

        await signIn(page, admin.email);
        await page.goto('/acp/discord/role-mappings');

        const add = page.getByRole('button', { name: 'Add mapping' });
        const problem = page.getByRole('alert').filter({ hasText: 'The mappings could not be loaded' });
        const row = page.getByRole('row').filter({ hasText: '5353535353' });

        // Discord has answered, so the form can be filled in; the list has not, so nothing can be added to it yet.
        await page.getByLabel('Spatie role').selectOption('editor');
        await page.getByLabel('Discord role').selectOption('5353535353');
        await expect(add).toBeDisabled();

        // The list fails: the page says so, not that there are no mappings, and adding still waits.
        release[0]();
        await expect(problem).toContainText('Server Error');
        await expect(page.getByText('No mappings yet.')).toBeHidden();
        await expect(add).toBeDisabled();
        await expect(add).toHaveAccessibleDescription(/could not be loaded/);

        // Asked again: the message goes, and adding waits for this answer too.
        await problem.getByRole('button', { name: 'Try again' }).click();
        await expect(problem).toHaveCount(0);
        await expect(add).toBeDisabled();

        // The list arrives: the mapping can be added, and it stays.
        release[1]();
        await expect(add).toBeEnabled();
        await add.click();
        await expect(row).toBeVisible();
        expect(asked).toBe(2);

        // Leave the table as it was found.
        await row.getByRole('button', { name: 'Delete' }).click();
        await expect(row).toHaveCount(0);
    });
});
