# Browser tests

The paths a person takes through the site, driven in a real browser with [Playwright](https://playwright.dev): registering and signing in, a forum thread and a reply, a comment, a support ticket, the cart, an order that costs nothing, the admin area. Roadmap section 10 asks for "Playwright smoke suite green on the main flows"; this is it.

The feature tests (`php artisan test`) call the server and read what it sends. They cannot show that the page the server sends and the scripts that run in it work together: a button that does nothing, a form that posts to the wrong address, an editor that never loads. These tests can, and they are few on purpose: each one is a path somebody takes every day, and a failure in one means the site is broken, not that a detail changed.

There are two browser suites. They share the server script and the browser, and have a database each.

| Suite | Config | Database | Asks |
|---|---|---|---|
| Smoke (`npm run e2e`) | `tests/e2e/playwright.config.ts` | `database/smoke.sqlite`, from `SmokeFlowSeeder` | Does it work? |
| Accessibility (`npm run a11y`, [accessibility.md](accessibility.md)) | `tests/a11y/playwright.config.ts` | `database/a11y.sqlite`, from `AccessibilitySignedInFlowSeeder` | Can everybody use it? |

## What the smoke suite does

`tests/e2e/smoke.spec.ts`:

| Who | Path |
|---|---|
| The browser | Reaches the site and nothing outside it: a name that is not the site's fails to resolve, for a page's requests and for its WebSocket alike |
| A visitor | Home to the shop, the forum (a board, a thread) and the blog (a post) by their links |
| A visitor | A blog post is shown with the text styles of the editor, so a list has its bullets (a post styled with a class that nothing defines shows none) |
| A visitor | In a blog post the headings step down in size under the page title, and the bar beside a quote can be seen (3 to 1 against what it is drawn on), in light and dark |
| A visitor | The search box finds a post by its title and opens it; the search page lists what matches |
| A visitor | The cookie banner is answered once and stays answered after a reload |
| A visitor | On a phone, the end of the page (the footer) is not hidden under the cookie banner |
| A visitor | An address that is not there answers 404 on a page of the site |
| A visitor | Registers, is signed in, signs out and signs in again |
| A guest | Orders a free product, then opens the order page without its signature (asked to sign in) and with a signature cut short (says the link is wrong, not the account), and with the link as sent (opens) ([error pages](error-pages.md#the-page-of-an-order)) |
| A visitor | A password reset link that no longer works (a token the site never made stands for one used again or run out) says so on the reset page, not "This password reset token is invalid.", and "Ask for a new link" goes to the page that sends one ([error pages](error-pages.md#the-link-that-resets-a-password)) |
| A visitor | The emailed link that confirms an address, an hour late (signed in the test with the application key, from `APP_KEY` or `.env`), lands on the page that sends a new one with a banner that says the link expired, and not on the 403 page that said "Your account cannot open this page." ([error pages](error-pages.md#a-link-that-has-expired)) |
| A visitor | The sign-in pages (log in, register, forgot password) show their words and not the names of language keys, and so does a signed-in member's confirm-password page: they are sent their words by their routes only ([i18n.md](i18n.md)) |
| A member | Seven settings pages (profile, password, security, API keys, notifications, billing, addresses) show the heading and the navigation of their frame and no language key, and the header's account menu and cart sheet have their words ([i18n.md](i18n.md)). Taking `translations:settings` off the routes fails it at the heading |
| A member | Signs in and out; a wrong password is refused and says so |
| A member | Turns on a Discord notification, saves, and a reload shows it kept: the switch on that page has to carry its value to the form and back |
| A member | Presses Enable multi-factor authentication: the site sends the page that asks for the password, a wrong one is refused and nothing was started (the page has no secret and no box for a code), the right one brings the member back and still nothing has started until the button is pressed again, the secret then shows, and Cancel is one click that asks for nothing ([two-factor.md](two-factor.md#turning-it-on)). Taking the password check off the start route fails it |
| A member | Turns two-factor on (the password first) with the code an authenticator app would show, then presses Disable: the site sends the page that asks for the password and two-factor stays on behind it, a wrong password is refused and says so, the right one brings the member back to the Security page with it still on, and the same button then switches it off ([two-factor.md](two-factor.md)). Taking the password check off the route fails it at the first press |
| A member | Turns two-factor on (the password first) and is shown eight recovery codes (with the words that say it is only now); a reload hides them, says eight are left and the page source has none of them; **Show recovery codes** sends the member to the page that asks for the password, a wrong one is refused and the right one brings the same eight back for that one load; **Hide recovery codes** puts them away without leaving the page; and a new set is shown once and is not the first ([two-factor.md](two-factor.md#seeing-the-recovery-codes)). Sending the codes with every load, or taking the password check off the route, fails it |
| A member | Is signed in in a second browser (a second context), changes the password in the first, and the second one's next click lands on the sign-in page while the first carries on ([two-factor.md](two-factor.md#browser-sessions)). Taking `AuthenticateSession` out of the web group fails it |
| A member | The same two browsers: **Sign out other browsers** shows two sessions in the list, a wrong password is refused and signs nobody out, the right one shows "Other browsers signed out", leaves one session in the list and sends the second browser to the sign-in page. Taking the password check out, the row clearing or the field's connection to the form fails it |
| A member | Types a new email address on the profile page: a password field appears (and goes again when the old address is typed back, with spaces and in capitals); saving without the password and with a wrong one is refused and a reload shows the old address; the right one saves, and a reload shows the new address ([two-factor.md](two-factor.md#changing-the-email-address)). Taking the check off the request, or the field off the page, fails it |
| A member | Makes an API key: the dialog asks for the password, leaving it out and a wrong one are refused (the box is empty again, and a reload shows no key), the right one shows the secret once; then rotates the key the same way, and revoking asks for nothing ([api-keys.md](api-keys.md#asking-for-the-password)). Taking the check off either request, or either field off the page, fails it |
| A member | Makes an API key and reads what the browser kept of the page that showed it (`history.state`): it is encrypted and the secret is not in it, while the page before the key was made is kept as the site is set up; then signs out and presses Back, which lands on the sign-in page with no key on it. The two-factor setup and the recovery codes are checked the same way in the recovery codes test above, and a reload brings the Security page back as it is set up ([api-keys.md](api-keys.md#privacy), [two-factor.md](two-factor.md#seeing-the-recovery-codes)). Leaving the flag off a page that carries a secret, putting it on a page that carries none, or not clearing the history when signing out, fails it |
| A member | Gives a wrong password five times on the confirm-password page, and the sixth press is refused as too many tries: a notice on that page says so (it said nothing, since those pages had no place for a notice) |
| A member | Starts a forum thread and replies to it |
| A member | Has the reply deleted in another window, then presses **Mark as solution** on it in this one: the page says "That reply is not in this thread." in a notice (the server refused under `post_id`, and a button has no field to show that under, so it said nothing) |
| A member | Comments on a blog post |
| A member | Opens a support ticket and sees it in the list |
| A member | Has the ticket closed in another window, then sends a reply from the page that still shows the reply form: a notice says "This ticket is closed. Reopen it to reply." once, and the form is gone (the refusal came back under `body`, and the page that came back had no form to show it under, so it said nothing) |
| A member | Has the closed ticket rated in another window, then rates it from the page that still shows the rating form: a notice says "This ticket has already been rated." once (the refusal came back under `rating`, and the rating form was replaced by the rating that was given) |
| A member | Attaches 3 MB to a reply on a site whose PHP takes 2 MB a request: PHP refuses it with a 413 before the site starts, and a notice says "That was too large for this server to take" once, with no dialog of the framework's error page over the form and the reply still in its box ([error pages](error-pages.md#a-request-that-was-too-large)) |
| A member | Sends a reply that comes back as a 418 page: the page is shown as it always was (a dialog) and the notice about a request that was too large is not shown (the notice is for a 413 and no other status) |
| A member | Is refused the admin area with a 403 on a page of the site |
| A member | Opens the API reference (`/api/docs`): it is drawn with nothing refused by the content security policy and nothing asked of another site, and **Try it out** on the profile, with no key typed, sends no cookie and is answered `401` in JSON, while the same address asked with the member's cookies answers `200`. The test gives the page a small specification of its own, so it neither writes `storage/app/api-docs/openapi.json` nor depends on one written for another address. Sending the cookies, or leaving `Accept` at anything, fails it ([api.md](api.md#try-it-out)) |
| A visitor | Puts a product in the cart, changes how many, takes it out again and reaches checkout |
| A visitor | Orders a free download without paying: no payment provider is involved, and the order is shown as paid |
| An administrator | Opens the admin area and finds a member |
| An administrator | Opens **Create Token** in Admin → Tokens: nobody is chosen to begin with, so asking for the key is refused (`user id field is required`); a member is found by typing part of their address (the page does not carry the members), the key is made, its secret is shown once, and after a reload the list has the key under that member and not the secret. The dialog is taller than a laptop screen, so it has to scroll (the button could not be reached before) |
| A visitor, then an administrator | On a site with no sign-in provider set up (the test site sets none, whatever `.env` has): the sign-in and registration pages have no provider button, a provider's address answers 404, and **System settings** names the settings each provider still needs |
| An administrator | Views the site as a member, presses **Save** on the profile and is told, in one notice, that the view is read only ([impersonation.md](impersonation.md)) |
| An administrator | Leaves one poll option empty and saves: the page says which one, under its box ("Option 2 needs a label"), and stays where it is; filling it in saves the poll (the error came back under `options.1.label` and the page read only `options`, so nothing was shown) |
| An administrator | Types a plan feature of 256 characters on the third line and saves: the page says a feature is too long (it read only `features` and `features.0`) |
| An administrator | Saves the system settings and reads "updated" once, also after the page has asked for its search report by itself (it was said twice) |
| An administrator | Opens a member who has two-factor on and turns it off: the card says it is on, a reason that is too short is refused by the server with nothing changed, a real reason is accepted, the card then says nothing is set up and the button is off, and the member signs in with the password alone ([two-factor.md](two-factor.md#when-a-member-is-locked-out)). Taking the check off the route fails it |
| An administrator | Adds a Discord role mapping and flips its switches: the form sends what the switches show, the table shows what was saved, and a flipped switch is saved (the roles of the Discord server come from Discord, so the test answers that one request itself; the page asks only when the site has a Discord server and a bot, so the smoke site is given made-up ones in `tests/e2e/playwright.config.ts`, and the accessibility check's site has none, whatever `.env` has) |
| An administrator | Opens Admin → Tokens with the list of permissions the browser is given emptied (the answer is changed on its way there, to what it is when nobody gave them any): the **Audit log** link and **Create Token** are there, and with the role changed as well neither is |
| An administrator whose saved zone is Tokyo, on a computer set to Denver (`test.use({ timezoneId })`) | Opens a poll at 09:00 Tokyo time: the list says 09:00 on the 10th and the edit form says 09:00, whatever the browser's clock ([i18n.md](i18n.md#time-zones)) |
| An administrator in Tokyo (a browser in a zone that is not UTC: `test.use({ timezoneId })`) | Opens a poll at 09:00 on their own clock: the list says 09:00 on the 10th and not 18:00, the edit form says 09:00 when it is opened and again after it is saved untouched, twice (a form that sends the box as typed, or fills it from UTC, agrees with itself in UTC and fails here) |

`tests/e2e/bug-bash.spec.ts` holds what the v1.0 bug bash found in pages that read wrong, on the same site and records:

| Who | Path |
|---|---|
| A member | The privacy page says an erasure request is read by a member of staff and the account stays open meanwhile (it said the account would be switched off, which nothing does: [account-deletion.md](account-deletion.md)); on a site with no sign-in provider the security page has no *Connected accounts* card (it told the member to "Configure OAuth credentials in your environment") |
| An administrator | Reports a post and opens Admin → Forum reports: the reason is shown by its name and not also by the key it is stored under, the board of a thread that is neither unpublished nor locked has no "·" after it, and one post is "1 post" |
| An administrator | Writes a review of the hoodie and publishes it: the shop's card says "(1 review)" to a screen reader, not "(1 reviews)" |

`tests/e2e/member-pages.spec.ts` holds the member and visitor pages' loose ends that the bug bash and the design sweep left:

| Who | Path |
|---|---|
| A member | The security page lists their browsers with **This browser** and no session id ([two-factor.md](two-factor.md#the-list)) |
| A member | On a site with no sign-in provider, Security, Profile, API keys and the Delete account dialog say nothing about signing up with Google, Discord or Steam ([social-login.md](social-login.md#the-signed-up-with-hint)) |
| A new member | The support page says "No tickets found." once, with no empty bar above the table |
| A member, then an administrator | *Settings → Billing* with no Stripe key: the member reads that card payments are not available yet and nothing about keys; the administrator is told to set `STRIPE_KEY` ([payments.md](payments.md)) |
| A visitor | The home page's brand mark comes from the sized copies (`mark-32.png` at 24 px), not the 192-pixel file |

The records come from `SmokeFlowSeeder`: the accessibility records (a member, a hoodie that costs 10.00, a board with a thread, a blog post), an administrator, the roles and permissions, the support categories, and a free digital product. The two people sign in with the factory's password, `password`; the accounts exist only in this throwaway database. The administrator is given the role by name: `RolePermissionSeeder` gives it to the account with id 1, which a MySQL or PostgreSQL database that has held users before does not have (they keep counting after a rollback). `SmokeFlowSeederTest` fails in `php artisan test`, on all three databases, when the seeder stops giving the suite what it asks for, so that is found in a minute and not in the browser job.

## Running it

PHP 8.4 and Node, from the repository root. Once:

```bash
npm run build
npx playwright install chromium
```

Then:

```bash
npm run e2e
```

- **A build is needed, and a Vite dev server must not be running.** While `public/hot` exists the pages ask the dev server for their scripts, which a test browser cannot use. The script says so and stops.
- **Set `PHP_BIN`** when `php` on the path is not 8.4.
- **`E2E_BROWSER_CHANNEL=chrome`** (or `msedge`) runs the browser that is installed instead of the Chromium Playwright downloads.
- **One test:** `npm run e2e -- -g "free product"`. **See what it does:** `npm run e2e -- --headed`.
- **A site that is already running:** `E2E_BASE_URL=http://127.0.0.1:8000 npm run e2e` starts nothing and rebuilds nothing, so the people and records in `SmokeFlowSeeder` must exist there. The suite registers accounts and posts, so never point it at a real site.

A failed test leaves a screenshot and a trace in `test-results/e2e` (`npx playwright show-trace <trace.zip>`), and the log of the server, with every request and whatever the application reported, is `test-results/server-smoke.log`. In CI the report, those folders and `storage/logs` are kept for a week as the `e2e-report` artifact of the `e2e (Playwright smoke suite)` job.

## How the application is started

`tests/e2e/serve.mjs` starts the application for both suites, and is the only place that decides what they run against:

- **PHP's limits on a request are set here** (`upload_max_filesize` and `post_max_size`, 2 MB each, with `php -d`), not left to the `php.ini` of the machine: Herd has 2 MB and 2 MB, a default PHP install 2 MB and 8 MB, and a test of what a page does with a refused upload has to refuse the same size everywhere. Nothing else in the suites sends a file.
- **The database is built from nothing at every start** (`migrate:fresh` and the seeder) in a file in `database/` named by the config, and it refuses any other name. The `.env` database is never reached, whatever `.env` says, and two things make sure of it:
  - A cached configuration (`php artisan config:cache`) is read instead of `.env` and of every setting the script makes, so `migrate:fresh` would run against the database it names. The script points the configuration, route and event caches at files that never exist, so the application reads its settings from the source, as in a new checkout.
  - Before anything is dropped, the script asks Laravel which database it will use (`php artisan db:show --json`) and stops, without touching anything, unless that is the suite's own file. This holds for whatever else may one day override the settings.
- **Nothing leaves the machine.** Mail goes to the array driver, broadcasting to the log, search uses the database, and uploads and logs stay in `storage/`. The browser is held to it as well: `tests/e2e/server.ts` starts it with a rule (`--host-resolver-rules`) under which every name except this machine and the site under test fails to resolve, so a build made with a Pusher key in `.env` cannot reach Pusher (its WebSocket fails with the browser's "name not resolved" error, before anything is sent), and the members the seeders make have a picture that is a file of the site (`AccessibilityFlowSeeder::AVATAR`), not one at pravatar.cc, which the factory gives. Every credential that `phpunit.xml` blanks ([why and which](development.md#outside-services-in-a-test-run)) is blank here too, read from that file: Pusher, Stripe, Discord, Tebex and the rest. The one exception is a made-up Discord server and bot, which the smoke suite asks for. No sign-in provider is set up. The session cookie is not pinned to a domain, because the server is `http://127.0.0.1`, and that address is the one the API takes for the site itself (`SANCTUM_STATEFUL_DOMAINS`), whatever `.env` lists.
- **The server's output is a file**, because PHP's built-in server writes a line for every request.
- The built-in server answers one request at a time, so a click can wait behind the scripts a page asks for after it has drawn (`Vite::prefetch`, which only a signed-in user's page has, see [bundle-budget.md](bundle-budget.md)). The expectations wait 15 seconds for that; the whole suite takes about a minute.

`tests/e2e/server.ts` is the part of the configs the two suites share: the address, the browser and the `webServer` entry.

## Writing a test

- **Independent.** Each test signs in for itself and makes the records it needs, with names that are new for every run (`unique()`), so the tests run in any order and a site kept between runs never says "already taken". A test that changes how a member signs in (two-factor) registers a member of its own: with two-factor on every sign-in asks for a code, so a test that failed half way would leave the member the other tests use unable to get in.
- **Look at the saved thing, never at what was typed.** A test that types a reply and then looks for the text finds it in the box whether or not anything was sent. The first version of the reply test did, and passed with no request made. Look for the post (`[id^="post-"]`), the comment (`[id^="comment-"]`), the ticket in the list, or an input that was emptied because the form was saved.
- **Use what a person uses**: roles and labels (`getByRole`, `getByLabel`), not classes. The rich text editor is the one exception, since it is an editable region with no label (`typeInEditor`).
- **Check a new test can fail.** Break the code it depends on (an `abort(500)` at the top of the controller method) and run the test with `-g`: it must go red.

## Not covered

- Paying: Stripe and Tebex are external, so a paid order stops at the checkout page. The order that costs nothing takes the same path up to the provider, and the payment layers have their own tests with fake providers.
- Search through Meilisearch (`tests/Live/Meilisearch`), mail, the code that two-factor asks for at sign-in (turning it on and off is covered), file uploads, the live parts that need a websocket server.
- Sessions that are not in the database (Redis, files): the suite runs on the database driver, where the button also deletes rows. That the button signs the other browsers out by itself, and that the page shows no list, are covered by the feature tests (`SignOutOtherBrowsersTest`).
- A phone-width screen, or any browser but Chromium.
- The admin area beyond opening it and the Discord role mappings page: its forms are covered by the feature tests.

## Not built

- The suite does not run against MySQL or PostgreSQL: it uses SQLite, as the accessibility audit does. The feature tests run on all three.
- Vitest unit tests and coverage reporting are separate: see [Front-end unit tests](development.md#front-end-unit-tests) and [Coverage](development.md#coverage).
