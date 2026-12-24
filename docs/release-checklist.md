# Release checklist for 1.0.0

What is left before MetaForger 1.0.0 can be tagged, in the order to do it. Everything else in [section 10 of the release plan](ROADMAP-v1.0.0.md#10-v100-release-gates) is ticked. The four boxes still open need things only the project's owner has: a Stripe account, a Tebex store, a server, and a clean machine. Then come the steps that only make sense at the tag itself.

> **Status:** written on 20 December 2026, against `main` at ffdf891a. None of the four gates below has been run yet. When one is done, tick its box in section 10, with the date, the commit and what was tried, as the other boxes do.

Each gate says what to set up, what to do, what to expect, and what to write down. If something does not happen as written, that is what the gate is for: open an issue with what you saw (leave out a buyer's details and every secret), and leave the box open until it is fixed.

## Before you start

- **Use a copy of the site, never your real one.** A fresh install from `main` on its own database is best ([install.md](install.md)). Never point a test at the database in your everyday `.env`.
- **Run the queue worker and the scheduler** (`composer dev` does both, or `php artisan metaforger:queue listen --tries=1` and `php artisan schedule:work`). Emails, the expiry of unpaid orders and the digests depend on them.
- **Catch the email** with Mailpit (`compose.yaml` has it) or `MAIL_MAILER=log`, so you can read every message the steps send.
- **Keep Admin → Billing → Webhooks open.** Every delivery whose signature checks out is kept there; one the shop understood and did not act on is marked **Needs a look**, with a note that says why.

## 1. A Stripe test purchase and refund

Roadmap box: *Guest and customer checkout works end to end with Stripe (physical and digital goods).* It is built and tested against a faked Stripe. This is the one real run, in test mode.

### Set it up

1. In the Stripe Dashboard stay in **test mode**. Copy the test keys into `.env` as `STRIPE_KEY` (`pk_test_...`) and `STRIPE_SECRET` (`sk_test_...`), then `php artisan config:clear` ([payments.md](payments.md#1-keys)).
2. Give Stripe a way to reach the site:
   - **On your own machine:** run `stripe listen --forward-to http://localhost:8000/stripe/webhook` (use your own address under Herd). Put the `whsec_...` it prints in `.env` as `STRIPE_CLI_WEBHOOK_SECRET`. The CLI forwards every event, so nothing has to be ticked.
   - **On a server:** add an endpoint in **Developers → Webhooks** at `https://your-site/stripe/webhook`, and put its signing secret in `STRIPE_WEBHOOK_SECRET`. Tick these events:
     - `checkout.session.completed`, `checkout.session.async_payment_succeeded`, `checkout.session.async_payment_failed`, `checkout.session.expired`
     - `refund.created`, `refund.updated`, `refund.failed`, and `charge.refunded` (optional, a second signal)
     - for plans: `customer.subscription.created`, `customer.subscription.updated`, `customer.subscription.deleted`, `customer.subscription.trial_will_end`, `invoice.payment_succeeded`, `invoice.payment_failed`

     **An endpoint made before refunds were built does not have the four refund events.** Add them, or a refund made in the Dashboard never reaches the shop.
3. Open **Admin → System settings → Payment Provider**, choose Stripe, and check that it says **Configured**.
4. The administrator holds every permission, `commerce.acp.refund` included. On a site installed before refunds existed, run `php artisan db:seed --class=RolePermissionSeeder --force` first ([upgrading.md](upgrading.md#roles-and-permissions)).
5. Make two cheap products in **Admin → Commerce → Products**:
   - **A physical one:** needs shipping, taxable, stock tracked (say 5). Add a shipping zone with a rate in **Commerce → Shipping** and a tax rate in **Commerce → Tax rates** for the country you will type.
   - **A digital one:** does not need shipping, with a file on its **Downloads** tab. Add a few keys on its **Licence keys** tab too, to try both kinds of digital delivery in one order.

### Physical goods

1. Signed out, buy the physical product with Stripe's test card `4242 4242 4242 4242` (any future date, any CVC), with an address in the zone. **Expect:** Stripe's page, then the order page, which says paid within seconds; a receipt email; the stock down by one; `checkout.session.completed` in the webhook archive; the admin order page links to the payment in Stripe.
2. On the admin order page, mark it fulfilled with a tracking number. **Expect:** a shipping email with the tracking.
3. Refund **part** of it, then **the rest**, from the order page, ticking *return the items to stock* the second time. **Expect:** each refund *succeeded*, the order *partially refunded* and then *refunded*, a refund email each time you ask for one, the refunds in Stripe's Dashboard, `refund.created` (and `refund.updated`) in the archive, and the stock back up.
4. Buy it again and refund the payment **in the Stripe Dashboard**. **Expect:** the order picks the refund up from the webhook and says refunded.

### Digital goods

1. Signed in as a member with a verified address, buy the digital product. **Expect:** the order is paid and completed; the order page has a download link that works and the licence key; the dashboard shows the order.
2. Refund it **in full** from the admin order page. **Expect:** the download link is refused and the key is hidden from the member's order page.

### The paths that go wrong

1. Pay with a card from [Stripe's test cards](https://docs.stripe.com/testing) that is declined. **Expect:** the order stays unpaid and the buyer can try again.
2. Pay with a test card that asks for 3-D Secure, and complete the step. **Expect:** paid, as above.
3. Leave one order unpaid. **Expect:** after `COMMERCE_PAYMENT_WINDOW` minutes (60 by default) the scheduler expires it and its stock comes back.
4. If you sell plans, also do step 5 of [Try it before anyone real does](payments.md#stripe-in-test-mode).

### Write it down

Tick the first box under **Functional** in section 10: the date, the commit, test mode, and the paths above. Delete the test orders and customers before the site holds real ones, or launch from a database that never had them ([Going live](payments.md#going-live)).

## 2. The Tebex live check (M2b)

Roadmap box: *Tebex purchase, refund and subscription events verified against a real store end to end (mode A; M2b).* The shop is built against Tebex's documentation and hand-written deliveries. This run checks the points listed in [Checked against a real store](tebex.md#checked-against-a-real-store).

### What you need

- A Tebex store with a few packages: a one-off package, a **recurring** package, and, if you sell for a game, a package on that platform. A **Universal** store is the simplest; a game store adds the username or Tebex sign-in step.
- **Test Mode** on (Tebex panel: **Settings → Checkout**). It adds a payment method that always succeeds and sends real webhooks. Tebex has no sandbox.
- **A public https address** for the site. On your own machine that means a tunnel. Tebex sends only from 18.209.80.3 and 54.87.231.232, and the shop checks the sender's address: behind a tunnel or proxy, list it in `TRUSTED_PROXIES` so the real address is read, or set `TEBEX_WEBHOOK_CHECK_IP=false` for the test only (the signature is still checked). Set it back afterwards.

### Set it up

Follow [Setting up](tebex.md#setting-up) and [Payments: the webhook](tebex.md#payments-the-webhook) in order:

1. `TEBEX_PUBLIC_TOKEN` and `TEBEX_PRIVATE_KEY` in `.env`, `php artisan config:clear`, then `php artisan tebex:sync`.
2. **Admin → Commerce → Tebex → Test connection.** **Expect:** the store's name and currency.
3. In the Tebex panel add the endpoint `https://your-site/webhooks/tebex` (the Tebex admin page shows the exact address), tick the payment, dispute and recurring payment events, and copy the secret it shows **once** into `TEBEX_WEBHOOK_SECRET`. Clear the config cache.
4. Press **Validate** in the Tebex panel. **Expect:** Tebex says the endpoint is validated. The shop answers the validation delivery straight away and does not keep it, so it is not in the archive; the first delivery there is the payment in the next step. The signature is checked before the answer, so a validation that passes also shows that Tebex signs it, which the shop requires.
5. Choose Tebex under **System settings → Payment Provider**. `/shop` now opens the packages.

### What to do and look for

1. **Buy the one-off package** with the default `TEBEX_CHECKOUT_MODE=redirect`. **Expect:** Tebex's page, then the order page; the order paid by a `payment.completed` delivery; no **Needs a look**. If the note says the payment *names no order*, the order's custom data did not come back where the shop looks: write down where it was in the delivery.
2. Open that delivery and check, against the order:
   - that each `products[].id` is the package's id the catalogue gave (`tebex_id`), and `quantity` is the number bought;
   - that `price_paid` is what the buyer paid, tax included and after any code;
   - where `custom` is: on each product, at the top, or both.
3. **Refund it in the Tebex panel.** **Expect:** a `payment.refunded` delivery, and the order says refunded; what the package gave the account is taken back.
4. **Buy the recurring package.** **Expect:** `recurring-payment.started`, and the first payment's `recurring_payment_reference` is that delivery's `reference`. If the store lets you, let it renew once (`recurring-payment.renewed` and a new `payment.completed`), and note whether the renewal carries the order's custom data or only the reference. Cancel it and note when `recurring-payment.ended` arrives: at once, or at the end of the period.
5. **Try the embedded checkout:** `TEBEX_CHECKOUT_MODE=popup`, then `inline`. Buy once with each, once of them from a phone. **Expect:** Tebex's frame opens for the real basket; payment completes inside it; the page goes to the order; a phone stays on the page. Watch the browser console for anything the Content Security Policy blocks: the frame should need only `https://pay.tebex.io`.
6. Note anything else Tebex sends: a dispute if you can raise one, `basket.abandoned`, `recurring-payment.status-changed`.
7. **The Checkout API** (`TEBEX_CHECKOUT_API_ENABLED`) only if Tebex has approved the store for it. Without approval it stays experimental, and the box can be ticked for mode A alone.

### Write it down

- Copy each kind of delivery the store sent (the archive keeps them, with the buyer's details taken out) and compare it with `tests/Fixtures/tebex/`. Where a real one differs from the fixture, the fixture and the shop are corrected in a pull request of their own.
- Update [Checked against a real store](tebex.md#checked-against-a-real-store): what was confirmed, and what was not.
- Tick the second box under **Functional** in section 10.
- **Turn Test Mode off and remove the test payments** before the store is public. Put `TEBEX_WEBHOOK_CHECK_IP` back to `true` if you changed it.

## 3. First-byte time on a small server

Roadmap box: *Targets in section 5.2 met.* Everything else in it is met. What is missing is a first byte under 200 ms on a small VPS with Redis. It was 50 to 90 ms on a laptop with OPcache ([performance.md](performance.md#what-it-measured-here)).

### The server

- The smallest server you would really run a site on: 1 or 2 virtual CPUs and 2 GB of memory is a fair "small". Linux (Ubuntu 24.04 LTS is what the guides assume), nginx, PHP 8.4 with PHP-FPM, MySQL 8 or PostgreSQL 16, and Redis.
- Deploy `main` as [deployment.md](deployment.md#the-first-deploy) says, and work through the [production checklist](performance.md#a-production-checklist): `composer install --no-dev --optimize-autoloader`, `php artisan optimize`, OPcache with `validate_timestamps=0`, gzip for text, the built assets cached, and **`CACHE_STORE`, `SESSION_DRIVER` and `QUEUE_CONNECTION` on Redis** ([redis.md](redis.md)).
- Give the pages something to show. The measurements so far used a small seeded site. The installer refuses `--demo` on a production site, so on this throwaway server seed it after the install: `php artisan db:seed --class=DemoSeeder --force`. Take the server down, or empty it, when you are done: the demo accounts have a password everybody knows.

### Measure

1. From the server itself, so the network is left out:

   ```bash
   npm run ttfb -- http://127.0.0.1
   ```

   With nginx, the site's host name must answer on 127.0.0.1 (an `/etc/hosts` line), or use the full address.
2. From your own machine, the way a visitor sees it:

   ```bash
   npm run ttfb -- https://your-test-server
   ```

3. Add a blog post and a product: `--path=/blogs/<a-post>` and `--path=/shop/products/<a-product>`.

**Expect:** the command exits 0. Every page's median is under 200 ms, and no page is reported as sent uncompressed. Read the medians, not a single request ([Measuring your own site](performance.md#measuring-your-own-site)).

### Write it down

Add the server (provider, size, region), PHP, the database, and the medians of both runs to [What it measured here](performance.md#what-it-measured-here), and take "a small VPS, Redis" out of the page's status line and of [What it did not measure](performance.md#what-it-did-not-measure). Then tick the **Performance** box in section 10. If a page is over 200 ms, say which and by how much, and leave the box open.

## 4. An install read on a clean Linux machine

Roadmap box: *`metaforger:install` works on a clean machine from the docs alone.* The guide was read cold on 16 November on Windows, with PHP, Composer, Node and a database already there. Not tried yet: a machine with nothing installed, and Linux.

1. Start a fresh Linux machine with nothing on it: a new virtual machine or cloud server with Ubuntu 24.04 LTS. Not a machine you develop on.
2. Read only the [README](../README.md) and [install.md](install.md), as somebody new would. Install what **Prerequisites** in the README lists: PHP 8.4 with the extensions named there, Composer 2, Node.js (24 LTS, see `.nvmrc`) and npm. Each comes from its own project's instructions; the guide only names them. Write down every command you had to find yourself.
3. Run the **Quick start** exactly as written: `git clone`, `composer install`, `npm install`, `php artisan metaforger:install` (SQLite, the default), `npm run build`, `composer dev`.
4. In a second terminal: `node scripts/check-install.mjs http://127.0.0.1:8000 <the admin email> "<the admin password>"`. **Expect:** it signs in and opens the admin area and Settings → Profile.
5. Open the site in a browser, sign in as the administrator, and open a few admin pages.
6. If you have time, also follow [Doing it by hand](install.md#doing-it-by-hand) on a second fresh machine, and [Production](install.md#production) with MySQL or PostgreSQL.

### Write it down

Each place the guide was wrong, unclear or silent is a fix to [install.md](install.md) or the README, in a pull request of its own. Then tick the last box under **Product and docs** in section 10, with the machine, the times (`composer install`, `npm install`, the installer, `npm run build`) and what was fixed.

## When the four boxes are ticked

Section 10 says a release candidate is cut only when every box is checked. Then:

1. Tag `v1.0.0-rc.1` on `main` and run the bug bash against it.
2. Fix what it finds on `main`, and tag `rc.2` and so on while fixes land.

## At the tag

What no earlier commit can do. Creating a tag or a release publishes it, so each is done by the owner.

1. **Give the Discord companion a tag.** `composer.json` declares `metagrenade/metaforge-discord` as an inline package at `dev-main`; `composer.lock` pins the commit `f818b514`, but only until somebody runs `composer update` for it. Tag the companion's repository (`MetaGrenade/MetaForge-DiscordBot`) at the commit the release should use, then in `composer.json` change the package's `version` and `source.reference` to that tag and the requirement to match. Run `composer update metagrenade/metaforge-discord` and the suite, and commit both files.
2. **Turn on private vulnerability reporting** in the repository: **Settings → Code security → Private vulnerability reporting**. `SECURITY.md` and `/.well-known/security.txt` send people there ([Reporting a vulnerability](security-contact.md)).
3. **Change the pre-1.0 lines:**
   - `SECURITY.md`: "Until 1.0.0 is tagged, only the `main` branch is supported" and the `main` (pre-1.0) row of the table become the supported 1.x line.
   - `CHANGELOG.md`: `## [Unreleased]` becomes `## [1.0.0] - <date>`, with a new empty `## [Unreleased]` above it, and the link at the bottom points at the tag.
   - The **Status: pre-1.0** paragraph at the top of the [README](../README.md) and of [features.md](features.md), and the status line of [upgrading.md](upgrading.md), which says no release has been tagged.
4. **Replace the README banner pictures.** The pictures in `docs/assets/readme/` still show the name the project had before it was renamed. The new designs keep the same file names and size (1600 × 360, a light and a dark copy each), so the README does not change. Three pairs (`security`, `setting-up-the-shop`, `testing-quality`) are not used by the README: replace them too, or delete them.
5. **Tag `v1.0.0`** on `main` and publish the release, with the 1.0.0 section of the CHANGELOG as its notes.
