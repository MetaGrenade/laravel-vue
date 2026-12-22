# MetaForger v1.0.0 Release Plan

Status: scope decided (see section 11). Reviewed against `main` at commit `3ff2ddc` (Laravel 13, Inertia 3, Vue 3, Tailwind 4).

**Scope decisions applied in this version:** no teams in 1.0 (schema made team-ready for 1.1); Tebex Headless API in 1.0 with the Checkout API behind a feature flag; store-level payment provider; MySQL 8 and PostgreSQL 16 in CI with SQLite for local and tests; English-only with an extraction-ready i18n structure; Meilisearch search in 1.0; MIT licence; passkeys in 1.1.

How to read this: every finding is marked **Verified** (I read the code or ran a check), **Inferred** (a conclusion from what exists, or from what I could not find) or **To verify** (needs checking before acting). Effort figures are rough single-developer days, intended for ordering and sizing, not for commitments.

---

## 1. Summary

MetaForger already has a strong base: authentication with two-factor, OAuth and session management; Stripe subscriptions; a blog, forum, support desk and polls; a 166-route admin panel with role-based access; global search; SEO and server-side rendering; a hardened security layer; GDPR export and erasure; a versioned API; and 338 passing tests.

It is not yet a v1.0.0 for the three audiences you named. The blockers are:

| # | Blocker | Why it blocks 1.0 |
|---|---------|-------------------|
| 1 | **The shop cannot sell anything.** There is a catalogue, a cart and an order list, but no checkout, no order creation and no payment path. The cart's "Checkout" button has no handler. | An eCommerce boilerplate that cannot complete an order is not 1.0. |
| 2 | **Payments are hard-wired to Stripe/Cashier.** | Tebex (and any future provider) needs a provider abstraction first. |
| 3 | **Support attachments are stored on the `public` disk.** Private support-ticket files are served by URL with no authorisation check. | Privacy defect in a shipped feature. |
| 4 | **Plans do not gate anything.** Subscribing has no effect on what a user can do. | A SaaS boilerplate needs entitlements. |
| 5 | **No coupons, tax, shipping, legal pages or cookie consent.** (Teams are deliberately deferred to 1.1.) | Expected by buyers of each of the three kinds of site. |
| 6 | **Tests only run on SQLite;** production targets MySQL 8 and PostgreSQL 16. | Whole classes of bugs (full-text search, JSON, locking, case-sensitive `LIKE` on PostgreSQL) are untested. |
| 7 | **No release hygiene:** no changelog, security policy, contribution guide, Docker setup or upgrade guide; README still says "Laravel Vue Starter". | Required for a public 1.0. |

Plan: eight milestones (M0–M7) in section 9, roughly **70–100 developer-days** with the decided scope. Tebex lands in M2, immediately after the payment abstraction in M1.

---

## 2. What exists today

| Area | State | Evidence |
|------|-------|----------|
| Auth | Register, login, email verification, password reset, TOTP two-factor with recovery codes, OAuth, session management, banned-user handling | Verified (controllers, tests) |
| Authorisation | Spatie roles/permissions; `admin`/`editor`/`moderator`; per-section ACP permissions; 3 model policies | Verified |
| Billing (Stripe) | Cashier 16; plans in DB; subscribe, cancel, resume; payment methods; invoices (PDF via dompdf); webhook processing with stored calls | Verified |
| Shop | Products, variants, options, prices, brands, categories, tags, inventory items, cart | Verified (models, migrations) |
| Orders | `Order`/`OrderItem` models and a read-only "my orders" page. **Nothing creates an order.** | Verified |
| Blog | Rich text, categories, tags, scheduling, revisions, comments with reactions, reports, RSS, previews | Verified |
| Forum | Categories, boards, threads, posts, revisions, mentions, subscriptions, reports, read tracking, reputation and badges | Verified |
| Support | Tickets, teams, assignment rules, SLAs, canned replies, FAQ with feedback, ratings, audit trail | Verified |
| Polls | Polls, options, votes, admin UI, API | Verified |
| API | Versioned `/api/v1` (37 routes), Sanctum tokens, Swagger UI | Verified |
| Search | Global search across blog, forum, FAQs with analytics. Default driver is `database` (LIKE) | Verified |
| SEO | Meta, JSON-LD, sitemap, robots, working SSR | Verified |
| Security | Nonce CSP, header middleware, named rate limiters, HTML sanitising, JSON sessions, cache class allow-list, CI dependency audits | Verified |
| Privacy | Data export (queued), data erasure requests, notification preferences | Verified |
| Realtime | Pusher/Echo notifications and presence | Verified |
| Admin | Dashboard, users, ACL, content, moderation, billing, tokens, system settings, section toggles, diagnostics | Verified |
| CI | Lint, types, tests, build, dependency audit | Verified |
| Scheduler | Support SLA monitor, search stats aggregation and pruning | Verified |

---

## 3. Gap analysis by audience

### 3.1 SaaS

| Need | State |
|------|-------|
| Entitlements: plans that grant features and limits, enforced in code and UI | **Missing.** No gating helper, middleware or feature flags tied to plans. (Verified: no usage outside billing screens.) |
| Teams / organisations, invitations, per-team roles, per-team billing | **Missing, deferred to 1.1.** 1.0 ships single-user accounts but is built so teams can be added without rewriting billing or permissions (section 7.4). |
| Trials, coupons, proration, dunning | **Partial.** Cashier supports trials and proration; no UI, no coupon model, no dunning emails. |
| Usage-based billing | **Partial.** Cashier meter migrations exist; no meters or reporting wired up. |
| Tax | **Missing.** `tax_total` exists on orders but nothing computes it; Stripe Tax not enabled. |
| Customer-facing API keys | **Done** (M3): a self-service page with scopes, expiry and revoke, and scopes the API enforces; see [api-keys.md](api-keys.md). |
| Outbound webhooks for customers | **Missing.** |
| Admin impersonation, admin audit log | **Both done** (M3): [audit-log.md](audit-log.md), and read-only "view as" in [impersonation.md](impersonation.md). |
| Onboarding flow, in-app changelog/status | **Partial.** A "Get started" checklist on the dashboard is done (M3, [onboarding.md](onboarding.md)); an in-app changelog and a status page are **missing.** |
| Transactional email design | **Done** (M3): every notification, and the mails Laravel sends itself, are in one branded layout with a plain-text and a dark version; see [email.md](email.md). |

### 3.2 eCommerce

| Need | State |
|------|-------|
| Checkout (address, shipping, tax, payment, confirmation) | **Missing.** |
| Order lifecycle: pending, paid, fulfilled, cancelled, refunded; order emails | **Missing.** Orders have a `status` column and nothing that changes it. |
| Inventory reservation and decrement | **Missing.** Inventory rows exist; nothing reserves or reduces stock. |
| Shipping zones and rates; address book | **Missing.** |
| Discounts: coupons, gift cards, sales | **Missing.** `discount_total` exists with no model behind it. |
| Admin catalogue management | **Partial.** Create-only: `storeProduct`, `storeBrand`, `storeVariant`, `storePrice`, `storeInventory`. No edit, delete or order management. |
| Product media | **Missing.** No image tables. |
| Reviews, wishlists | **Missing.** |
| Digital goods: downloads, licence keys | **Missing.** |
| Refunds and returns | **Missing.** |
| Abandoned-cart recovery | **Missing.** |

### 3.3 Large communities

Strong already. Remaining gaps, in priority order:

1. **Public member profiles and a member directory.** **Done** (third slice, see [members.md](members.md)). Users have bios and social links, and a public profile and a directory now show them. Following someone is **done** ([member-follows.md](member-follows.md)).
2. **Moderation depth.** Reports exist. Warnings and ban history are **done** ([moderation.md](moderation.md)), and so are automod rules, the review queue and a spam guard on the forum's forms ([automod.md](automod.md)), and taking down everything a spammer posted, alone, with a ban or for several members at once ([moderation.md](moderation.md#taking-down-what-a-member-posted)).
3. **Thread features:** prefixes are **done** ([forum-prefixes.md](forum-prefixes.md)): one staff-defined label per thread, offered per board, optional or required when starting a thread. Solved answers are **done** ([forum-solutions.md](forum-solutions.md)): one reply marked as the answer. An ignore list is **done** ([forum-ignores.md](forum-ignores.md)): a member can hide another member's posts and stop hearing from them. Pictures and files are **done** ([forum-attachments.md](forum-attachments.md)): a post can carry a re-encoded picture or a PDF, text file or zip, served only while the post can be seen.
4. **Direct messages and following.** Following is **done** ([member-follows.md](member-follows.md)): a member can follow another member, read their public posts, and be told when they post. Direct messages are **done** ([direct-messages.md](direct-messages.md)): a member can write to another member, and an ignore stops messages in both directions.
5. **Email digests** and notification batching. **Done** (tenth slice, see [email-digests.md](email-digests.md)): forum, blog, and direct-message email can be one message a day. In-app and browser alerts stay immediate.
6. **Forum RSS** (blog has it). **Done** (eleventh slice, see [forum-rss.md](forum-rss.md)): a public feed of the latest published threads, and one feed per board. In-app ignores and follows do not change it.
7. **Leaderboards / activity feed** (reputation data already exists). **Done** (twelfth slice, see [leaderboard.md](leaderboard.md)): the top twenty members by reputation, and the latest twenty public events. An upvote and an accepted answer still do not award points.

---

## 4. Security review

### 4.1 Findings

| Sev | Finding | Status | Fix |
|-----|---------|--------|-----|
| **High** | Support-ticket attachments are written to the `public` disk (`SupportCenterController`: `$disk = 'public'`). Files are reachable without authentication or ticket authorisation. The stored MIME type is the client-supplied one. | **Done** (eleventh M5 slice, see [private-uploads.md](private-uploads.md)) | Move to a private disk; serve through an authorised controller with `Content-Disposition: attachment`; validate by sniffed MIME and extension allow-list; cap size; optional AV hook. Add a migration to move existing files. |
| High (latent) | Blog covers also use the public disk; fine for public images, but there is no image re-encoding, so crafted files are served as-is. | **Done** (second M5 slice, see [blog-covers.md](blog-covers.md)) | Re-encode and strip metadata on upload; limit dimensions. |
| Medium | Two-factor is a custom TOTP implementation (`TwoFactorAuthenticator`). Secrets are stored encrypted. No recovery-code rotation prompt. | **Done** (third M5 slice, see [two-factor.md](two-factor.md)) | Review against RFC 6238 test vectors; add tests. **Passkeys/WebAuthn are deferred to 1.1.** |
| Medium | Sanctum tokens default to abilities `['*']` and no expiry. | Verified | Default to least-privilege abilities; set `SANCTUM_EXPIRATION`; add per-token rate limits. |
| Medium | No admin audit log. Role changes, bans, refunds and settings changes are not recorded. | Verified | Add an append-only `audit_logs` table and a model observer/trait; ACP viewer. |
| Medium | Webhook handling is Stripe-specific; no replay window or idempotency key on the stored calls. | **Done** (twelfth M5 slice, see [webhooks.md](webhooks.md)) | Generalise (section 7) with unique `(provider, external_id)` and a processed-at guard. |
| Medium | No cookie-consent mechanism or legal pages (Terms, Privacy Policy). | **Done** (first M5 slice, see [legal-pages.md](legal-pages.md)) | Configurable legal pages and a consent banner. Optional scripts stay off until the visitor allows them. |
| Low | No `SECURITY.md` or `/.well-known/security.txt`. | **Done** (fourteenth M5 slice, see [security-contact.md](security-contact.md)) | Both are published, and Dependabot opens a weekly update request for Composer, npm, and GitHub Actions. |
| Low | CSP `style-src` includes `'unsafe-inline'`. | **Done** (accepted for 1.0, thirteenth M5 slice, see [security-headers.md](security-headers.md)) | Vue style bindings need inline styles. The policy is checked in CI. |
| Low | Password rules are strong in production (min 12, mixed case, numbers, uncompromised) and weak elsewhere (min 8). | Verified | Fine; document. |
| Low | `Model::preventLazyLoading` only logs and only locally. | **Done** (M6, seventh slice, see [query-budgets.md](query-budgets.md)) | The app keeps logging locally; the test suite fails on a lazy load. |
| Info | Positives: nonce CSP, `PreventRequestForgery`, sanitised rich text, named rate limiters, banned-user middleware, Stripe signature check, `.env` not tracked, dependency audits in CI. | Verified | Keep. |

### 4.2 Hardening checklist for 1.0

- [x] Private storage and authorised downloads for all user uploads (support files, forum files, product downloads and data exports; product pictures and blog covers stay public because the site shows them; eleventh M5 slice, see [private-uploads.md](private-uploads.md))
- [x] Upload pipeline: MIME sniffing, extension allow-list, size caps, image re-encode (product pictures, forum pictures, blog covers and support pictures are re-encoded; tenth M5 slice, see [blog-covers.md](blog-covers.md) and [support-attachments.md](support-attachments.md))
- [x] Admin audit log (**done in M3**: an append-only `audit_logs` table written for every change under `acp/`, with before and after for the records that matter, a viewer, and retention; see [audit-log.md](audit-log.md))
- [x] Admin impersonation, read-only (**done in M3**: staff see the site as one customer sees it, for 30 minutes, with a reason, nothing can be changed, a few pages stay closed, and every page opened is in the audit log; see [impersonation.md](impersonation.md))
- [x] Token abilities default, expiry, rate limits (**done in M3**: scopes are enforced on every API route, keys made on the settings page or by signing in over the API are least-privilege by default, expire, are limited in number and can be limited in calls, and revoking really revokes; see [api-keys.md](api-keys.md))
- [x] Per-route authorisation review: every ACP route behind a named permission (currently 166 admin routes). Blog management is behind `blogs.acp.*` (fourth M5 slice, see [blog-permissions.md](blog-permissions.md)). The users list and account form are behind `users.acp.*` (fifth M5 slice, see [moderation.md](moderation.md#permissions)). The support desk is behind the support permissions (sixth M5 slice, see [support-permissions.md](support-permissions.md)). Roles, the forum, trust and safety, badges and tokens are behind their permissions (seventh M5 slice, see [acp-permissions.md](acp-permissions.md)). The dashboard stays open to any staff member.
- [x] Policies for orders, tickets and products (eighth M5 slice, see [record-policies.md](record-policies.md)). An order follows its owner. A ticket follows the person who opened it. A product is on the shop when it is for sale.
- [x] Webhook idempotency and replay protection for all providers (Stripe's signature window, and a delivery that was already kept is not applied again, for shop payments, subscriptions and Tebex; twelfth M5 slice, see [webhooks.md](webhooks.md))
- [x] Brute-force protection on 2FA challenge and recovery codes (**done**, third M5 slice, see [two-factor.md](two-factor.md))
- [x] Security headers test in CI (every HTML response is checked for the clickjacking, sniffing, referrer, permissions and opener headers and for a nonce-based content security policy; a response that is not HTML keeps those headers and omits the policy; thirteenth M5 slice, see [security-headers.md](security-headers.md))
- [x] `SECURITY.md`, `security.txt`, dependency-update automation (Dependabot or Renovate) (`/.well-known/security.txt` names the private contact, the policy, and an expiry under a year; Dependabot opens a weekly request for Composer, npm, and GitHub Actions; fourteenth M5 slice, see [security-contact.md](security-contact.md))
- [x] Secrets scanning in CI (every commit on the branch is read, on each push and pull request and again each week, and the job fails if the scanner accepts a key; fifteenth M5 slice, see [secrets-scan.md](secrets-scan.md))
- Deferred to 1.1: a CAPTCHA provider for registration and contact forms (decided, decision 13 in section 11: registration is rate limited with `throttle:auth`, there is no contact form to protect, and the provider is a choice, with a privacy note, that each site makes for itself)
- Deferred to 1.1: passkeys (WebAuthn)

---

## 5. Performance review

### 5.1 Findings

| Impact | Finding | Status | Fix |
|--------|---------|--------|-----|
| High | **Default drivers are all database-backed:** `QUEUE_CONNECTION`, `CACHE_STORE`, `SESSION_DRIVER` = `database`. Fine for development, a bottleneck at community scale. | **Partly done** (M6, eleventh slice, see [redis.md](redis.md)) | Redis is a documented, tested setting: the cache in its own database so clearing it keeps sessions, queue and locks, a queued job held back until its transaction commits, and a CI job against a real Redis. `compose.yaml` ships Redis with persistence and no eviction. The defaults stay `database` so a clone runs with nothing else installed. Horizon is documented and not installed (decided for 1.0; M7, twenty-fifth slice): [redis.md](redis.md#adding-horizon) says what a site that wants it has to do. |
| High | **Search:** default is `LIKE` queries. The optional `mysql_fulltext` driver issues `MATCH … AGAINST` but **no FULLTEXT index migration exists**, so enabling it on MySQL would error. `LIKE` is also case-sensitive on PostgreSQL, so the default driver would behave differently there. | Verified (code); PostgreSQL behaviour Inferred | **Decision: ship Meilisearch in 1.0** (section 8A). Remove the `mysql_fulltext` driver. Make the `database` fallback portable (case-insensitive on PostgreSQL). Test both databases in CI. |
| High | **Database portability:** raw SQL and engine-specific behaviour (`MATCH … AGAINST`, JSON operators, date formatting, `GROUP BY` strictness, case-insensitive collation) have only been exercised on SQLite and MySQL. | Inferred | One-off audit of every `DB::raw`/`whereRaw`/`selectRaw` call in M0; route differences through the `Sql` helper; the CI matrix (MySQL 8, PostgreSQL 16) is the safety net. |
| High | **Foreign keys had no index on PostgreSQL and SQLite.** MySQL and MariaDB index a foreign key column themselves; PostgreSQL and SQLite do not, and the migrations only declared the constraints (124 of 174 on SQLite, 125 of 175 on PostgreSQL). A thread page read every post on the site, and deleting a member scanned every table that points at them. | **Done** (M6, fourteenth slice, see [indexes.md](indexes.md)) | Measured on PostgreSQL with 1,000,000 posts: a thread's first posts 24 ms to 0.15 ms, deleting a member 1,009 ms to 8.5 ms. One migration adds the missing indexes (a no-op on MySQL), and a test fails on any database when a new foreign key has none. |
| High | **Four lists read every row to sort them.** A foreign key index finds the rows of a parent and does not order them: the latest posts on the forum index, a board's threads, the member list and the most commented posts on a blog page each sorted everything they could show. | **Done** (M6, sixteenth slice, see [indexes.md](indexes.md#the-order-of-the-lists)) | Measured on PostgreSQL with 1,000,000 posts and 200,000 members: 142 ms to 1 ms, 7.2 ms to 0.2 ms, 21 ms to 0.03 ms, 186 ms to 23 ms (MariaDB the same shape). Four indexes in one migration, none starting with a foreign key column, each recorded so `down()` drops only those. Writes to the four tables take 10 to 20 percent longer. The leaderboard and the top threads by views were measured and left: they change on every upvote or view. |
| Medium | Very large controllers: `Admin/SupportController` 1,530 lines, `Admin/BlogController` 991, `BlogController` 673, `ForumController` 658. Hard to optimise or test. | Verified | Extract query/action classes while writing the M4 features; do not do a big-bang refactor. |
| Medium | No HTTP caching for guest traffic on blog/forum/home. Every guest GET, even `robots.txt`, started a session (a row written for each crawler and feed reader), set two cookies and sent `no-cache, private`. | **Partly done** (M6, fifteenth slice, see [http-caching.md](http-caching.md)) | The documents that are the same for everyone (robots, sitemap, `security.txt`, the manifest, the API schema, the feeds) start no session, set no cookie and carry `Cache-Control: public, max-age` with an `ETag`: headers 1.5 KB to 0.5 KB, three session queries to none, a `304` for a reader that asks. Not built: the pages themselves (the CSP nonce in each rules out an `ETag`; hashes and a separate token are a design change, decided against for 1.0 and looked at again in 1.1, with OPcache as the lever until then, see [performance.md](performance.md#whole-pages-are-not-cached-for-guests)) and the public API; fragment caches (counts, trending) want measuring one at a time. |
| Medium | Image handling: lists load full-size covers (I measured a 1080×1350 PNG shown at 388×159). | **Done** (M6, twelfth slice, see [images.md](images.md)) | A cover is kept at three widths (480, 960 and 1600), the list, the post and the recommended posts send a `srcset`, and `PUBLIC_DISK_URL` puts a CDN in front of the public files. WebP only: AVIF is not built. Product pictures already had three sizes and a `srcset` on the product page. A command (`metaforger:blog:covers:upgrade`) draws the covers already on a site again. It also found that a post with no cover asked for a default picture the repository never had. |
| Medium | Queries: lazy-loading violations are logged locally only; no query-count regression tests. | **Done** (M6, seventh slice, see [query-budgets.md](query-budgets.md)) | The suite fails on a lazy load, and 36 pages have a query budget: the same number of queries however many rows they list, and under a ceiling. |
| Low | Last-activity updates are already throttled to once a minute. | Verified | Keep. |
| Low | Front-end: client bundle is code-split; editor and charts are lazy chunks. No size budget in CI. | **Done** (M6, ninth slice, see [bundle-budget.md](bundle-budget.md)) | CI holds what every page loads, the typical page, each page and the largest script to a gzipped size. It also found that the forum thread page imported the editor itself, so a guest who could not reply needed 141 kB of it to see the page (229 kB in all); the tenth slice loads it when the reply box or the edit dialog is first drawn (90 kB). It does not cover the background prefetch of the whole build (about 980 kB gzipped), which only a signed-in user's page now has, and the admin pages in it only for staff (**done**, M7). |
| Low | No Lighthouse/Web-Vitals budget. | Inferred | Add Lighthouse CI on home, blog, forum, shop. **Done as a report, with no budget on a score** (twenty-fourth slice, [lighthouse.md](lighthouse.md)). |

### 5.2 Targets for 1.0

- Guest page TTFB under 200 ms on a small VPS with Redis and OPcache. **Measured** (M6, seventeenth slice, see [performance.md](performance.md)): 50 to 90 ms a page on a laptop with OPcache and 250 to 320 ms without it; `npm run ttfb` measures any site. Not yet measured on a small VPS, with Redis or under load
- Largest Contentful Paint under 2.5 s on 4G for home, blog post and product pages
- No N+1 queries on the top 20 pages (enforced in tests). **Done** (M6, seventh slice): 36 pages, see [query-budgets.md](query-budgets.md)
- Queue-backed email and exports. **Done**: the emails (23 notifications) and the data export are queued. A webhook delivery is kept once and applied in one transaction inside the request, and the provider retries a failure; queueing it is a 1.1 option (decision 15 in section 11)

---

## 6. Quality, DevEx and release hygiene

| Item | State | Plan |
|------|-------|------|
| PHP tests | 84 files, 338 tests, **SQLite in-memory only** | CI matrix: **MySQL 8 and PostgreSQL 16** as the supported databases; SQLite stays for local development and the fast test path only. |
| Front-end tests | None (no Vitest, no Playwright) | Add Vitest for composables and utilities; Playwright smoke suite for login, checkout, forum post, support ticket (suite **done**, nineteenth slice, see [e2e-tests.md](e2e-tests.md); Vitest **done**, see [development.md](development.md#front-end-unit-tests)). |
| Static analysis | None for PHP | Add Larastan at level 5, raise later. |
| Coverage | Not enforced | Report in CI (**done**: PCOV and V8, in the summary of the run and as artefacts, see [development.md](development.md#coverage)); threshold on new code (not set: report only for 1.0.0, like Lighthouse). |
| Flaky test | One unidentified test failed once earlier and never reproduced | Run the suite repeatedly in CI to identify it. The weekly `stability` workflow does (10 runs in random order); it failed on 4 and 11 November. One cause is found and fixed (a test that depended on the memory the suite had used by then), and the job now reports which tests fail. The runs of 18 and 25 November passed all 10, see section 10. |
| Formatting/linting | Pint, Prettier, ESLint, vue-tsc enforced | Keep. |
| Docs | README only; title still "Laravel Vue Starter"; app name inconsistent (`MetaForger`, `SPA Boilerplate`) | Rewrite README; add a `docs/` set (section 10); single source for the app name. |
| Release files | No CHANGELOG, CONTRIBUTING, SECURITY, issue/PR templates, CODEOWNERS | Add. |
| Local setup | Sail in dev dependencies; no documented Docker flow | Ship `compose.yaml` (app, MySQL, Redis, Mailpit, queue worker, Vite). |
| i18n | Only `lang/en`; 14 uses of the translator in the whole app; UI strings are hard-coded | **Decision: English-only in 1.0 with an extraction-ready structure** (section 8B). Bulk string extraction is 1.1. |
| Accessibility | Skip link, focus styles, reduced-motion support; axe on the main public flows, a member's pages and the admin area, critical, serious and moderate problems fixed and failing the check, colour contrast measured in the light and the dark theme, 28 menus, dialogs and forms with their errors opened and checked, and every page and every one of those 28 at the width of a small phone (**done**, ninth slice and seven follow-ups, see [accessibility.md](accessibility.md)) | Keep the audit in CI. |
| Error pages | A standalone branded page for a full page load; a visit inside the app got Inertia's iframe dialog (**done**, eighteenth slice, see [error-pages.md](error-pages.md)) | Keep the standalone page; an in-app visit gets an `Error` page, or a notice on the page it was on. |
| Install | Manual steps | **Done** (M7, twenty-second slice, see [install.md](install.md)): `php artisan metaforger:install` (machine checks, `.env` and key, migrate, link storage, seed roles, create admin, demo data optional). |
| Versioning | No tags | Adopt SemVer, tag `v1.0.0-rc.N`, then `v1.0.0`; write upgrade notes. |

---

## 7. Payments architecture

This is the foundation for both the shop and Tebex.

### 7.1 Provider abstraction

Introduce a provider-neutral payments layer so Stripe and Tebex are interchangeable drivers.

```
app/Payments/
  Contracts/PaymentProvider.php     // capabilities + methods below
  PaymentManager.php                // resolves the active provider(s) from config
  Providers/StripeProvider.php      // wraps existing Cashier logic
  Providers/TebexProvider.php       // section 8
  Data/CheckoutSession.php          // provider, redirect_url|embed_token, reference
  Data/PaymentResult.php
  Webhooks/WebhookReceiver.php      // shared verify → store → queue pattern
```

Contract (sketch):

- `capabilities(): array` — one-time payments, subscriptions, refunds, coupons, hosted checkout, embedded checkout
- `startCheckout(Order $order, CheckoutContext $context): CheckoutSession`
- `handleWebhook(Request $request): WebhookOutcome`
- `refund(Payment $payment, ?Money $amount): RefundResult`
- `syncCatalogue(): void` (only providers that own a catalogue, such as Tebex)

### 7.2 Data model changes

New or changed tables (all provider-neutral, and all carrying the `owner_type`/`owner_id` pair described in section 7.4):

- `payments`: `order_id`, `provider`, `provider_reference`, `status`, `amount`, `currency`, `fee`, `raw` (json), timestamps. Unique on `(provider, provider_reference)`.
- `payment_webhook_calls`: generalise the existing `BillingWebhookCall` by adding `provider`, `external_id`, `signature_valid`, `processed_at`, `attempts`, `error`. Unique on `(provider, external_id)` for idempotency.
- `orders`: add `payment_provider`, `payment_status`, `placed_at`, `paid_at`, `fulfilled_at`, billing and shipping address snapshots, `customer_email`, `idempotency_key`.
- `provider_subscriptions` (built in the recurring-payments slice): provider-neutral mirror of subscription state for providers that are not Cashier (Tebex recurring payments).
- `entitlements` and `user_entitlements`: what a plan or purchase grants (section 8.6).
- `audit_logs` (section 4).

### 7.3 Store-level provider rule (decided)

An order is paid through exactly one provider. In 1.0 the provider is a **store-level setting** in the ACP (`commerce.provider = stripe | tebex`), with a per-product override reserved for 1.1. This avoids mixed-provider carts, which would otherwise need split orders and split refunds.

Consequences to design for:
- Changing the provider while carts or pending orders exist: block the change in the ACP until pending orders are resolved, or let existing orders finish with their recorded provider (each order stores `payment_provider`).
- Subscriptions (plans) are separate from shop orders and keep using Stripe/Cashier unless the store provider is Tebex, in which case Tebex recurring packages are the subscription source. The pricing page reads from the active provider.
- Webhook routes for both providers stay registered so in-flight payments still settle after a switch.

### 7.4 Team-ready ownership model (decided: teams ship in 1.1)

1.0 has no teams, but nothing in 1.0 should have to be rewritten to add them. Rules for all new 1.0 schema and code:

- **Owner columns.** Every new billable or ownable table (`orders`, `payments`, `provider_subscriptions`, `user_entitlements`, `api tokens` metadata, `audit_logs`) carries `owner_type` and `owner_id` (a morph) in addition to any `user_id` that records the acting user. In 1.0, `owner_type` is always `App\Models\User` and `owner_id` equals the user. In 1.1 it can also be `App\Models\Team`.
- **Acting user versus owner.** Code that checks "may this person see/act on this record" goes through a policy that resolves the owner, never through `where('user_id', auth()->id())` directly. This is the main thing that makes the 1.1 change small.
- **Billing.** Provider-neutral records use the owner morph. Cashier's own tables keep `user_id` in 1.0; in 1.1 use `Cashier::useCustomerModel()` or a billable owner indirection. Keep all Cashier calls behind `SubscriptionManager` (already the case) so the swap is local.
- **Entitlements.** Resolved for an owner, not a user. A helper `Entitlements::for($owner)` returns the set; in 1.0 the owner is the user.
- **Permissions.** Keep global Spatie roles for site staff. Do not add team-scoped roles in 1.0; leave a documented extension point.
- **Tests.** Add a small test asserting that policies resolve through the owner so a future team owner cannot be bypassed.
- **Docs.** A short "Upgrading to teams (planned for 1.1)" note so adopters know what to expect.

---

## 8. Tebex support

### 8.1 What Tebex offers (from the official docs)

| Capability | Details |
|------------|---------|
| **Headless API** | `https://headless.tebex.io/api/accounts/{publicToken}/…`. Most endpoints need only the **public token**. Covers categories, packages, baskets, coupons, creator codes, gift cards, custom pages, sidebar modules and tiers. Endpoints needing user-specific data use HTTP Basic auth (public token as username, **private key** as password). |
| **Baskets** | `POST …/baskets` with `complete_url`, `cancel_url`, `custom` (your own data, returned in webhooks), `complete_auto_redirect`, and `ip_address` (required from a backend). Response includes `ident` and `links.checkout`. Packages are added with a separate endpoint; quantity can be updated and packages removed. |
| **Checkout** | Redirect to `https://pay.tebex.io/{ident}` (hosted) or embed with **Tebex.js**. |
| **Checkout API** | Lets you create baskets with **custom products on the fly**. **Requires prior approval from Tebex compliance** and is unavailable to some creators (including FiveM and RedM). |
| **Webhooks** | 13 event types: `payment.completed`, `payment.declined`, `payment.refunded`, `payment.dispute.opened/won/lost/closed`, `recurring-payment.started/renewed/ended`, `recurring-payment.cancellation.requested/aborted`, and `validation.webhook`. Payload: `{ id, type, date, subject }`. |
| **Webhook security** | `X-Signature` header: SHA-256 of the **raw body**, then HMAC-SHA-256 of that hash keyed with the webhook secret. Tebex sends only from two IPs (18.209.80.3, 54.87.231.232). Endpoint must be validated first: respond 200 and echo the validation webhook's `id`. Non-2xx triggers retries, then the webhook is marked failed. |
| **Merchant of record** | Tebex handles tax, payment methods and chargebacks. A copy of the basket is frozen when the customer begins paying. |
| **Game servers** | Tebex delivers purchased commands to game servers itself (Game Server API / plugins). Not needed by MetaForger. |

**Not verified in this review** (confirm against the docs and a sandbox store during M2): exact JSON for adding a package to a basket, the validation-webhook response format, Tebex.js script and frame hosts for the CSP, and API rate limits (none were stated in the pages I read).

### 8.2 Two supported modes

| Mode | Use when | Catalogue lives in | Notes |
|------|----------|--------------------|-------|
| **A. Headless (default for 1.0)** | Any Tebex store | Tebex (packages and categories managed in the Tebex panel) | MetaForger syncs and caches it, renders its own storefront, creates baskets, and sends customers to Tebex checkout. |
| **B. Checkout API (opt-in, behind a flag)** | Stores approved by Tebex compliance | MetaForger (its own products) | Custom products priced by MetaForger; same webhooks. Off by default (`TEBEX_CHECKOUT_API_ENABLED=false`). |

**Decision:** Headless (mode A) is the 1.0 deliverable. Mode B is built behind the flag and clearly documented as "requires Tebex approval". Because it cannot be fully tested without an approved account and sandbox, it ships as **experimental** in 1.0: covered by unit tests against recorded fixtures, documented as untested against live Tebex, and promoted to stable in 1.1 once exercised.

Both modes use the same webhook receiver, payment records and fulfilment pipeline, so B is an additional `startCheckout` path, not a second integration.

### 8.3 Implementation outline (M2)

1. **Config and secrets**: `config/payments.php` and `.env`: `TEBEX_PUBLIC_TOKEN`, `TEBEX_PRIVATE_KEY` (server-only, never sent to the browser), `TEBEX_WEBHOOK_SECRET`, `TEBEX_MODE`, `TEBEX_WEBHOOK_IPS` (configurable allow-list, since the IPs may change).
2. **HTTP client**: `TebexClient` using Laravel `Http` with timeouts, retries with backoff on 5xx/429, structured errors, and a fake for tests.
3. **Catalogue sync**: `tebex:sync` command and a scheduled job. Pulls categories with packages, upserts `tebex_categories` / `tebex_packages` (name, description, price, currency, type one-time vs subscription, image, sort, active), cached with a short TTL. The storefront reads from the local copy.
4. **Basket and checkout**: creating a basket from the MetaForger cart; set `custom` to `{ order_id, user_id, nonce }`; pass the customer's IP; pass `complete_url` and `cancel_url` pointing at MetaForger order pages; redirect to `links.checkout` (or mount Tebex.js with a CSP update). Pass-through for Tebex coupons, creator codes and gift cards (Tebex owns the discount rules).
5. **Return page**: `complete_url` shows "payment pending" and polls the order. **Never fulfil from the redirect**; only the webhook marks an order paid.
6. **Webhook endpoint** `POST /webhooks/tebex`: 404 for non-allow-listed IPs; verify `X-Signature` over the raw body with `hash_equals`; answer `validation.webhook` by echoing the `id`; store the call (unique on id); return 2xx immediately; process on the queue.
7. **Event handling** (queued, idempotent):
   - `payment.completed`: match the order via `custom.order_id`, then **verify the items and total against what MetaForger expects** (Tebex's own docs recommend this); mark paid; run fulfilment.
   - `payment.declined`: mark failed, notify.
   - `payment.refunded`: record the refund, revoke entitlements, restock where applicable.
   - `payment.dispute.*`: flag the order, notify admins, hold fulfilment of related items.
   - `recurring-payment.started/renewed/ended` and `…cancellation.requested/aborted`: maintain the provider-neutral subscription mirror (done) and the user's entitlements (done: see [entitlements.md](entitlements.md)).
8. **Fulfilment**: grant entitlements, roles or badges, licence keys and downloads; send order emails.
9. **ACP page "Tebex"**: connection test (one call to the store endpoint), last sync time and counts, webhook URL with validation steps, recent webhook calls with replay, and the mode switch.
10. **Account linking**: optional `external_accounts` row to store a Tebex username or id where a store requires one (only Minecraft/Overwolf stores require a username).
11. **Docs**: setup guide (create store, get tokens, set webhook URL, validate, test purchase), plus a troubleshooting table.

### 8.4 Tests

- Signature: valid, tampered body, wrong secret, missing header
- IP allow-list: allowed and blocked
- Validation webhook echo
- Idempotency: the same webhook id delivered twice grants once
- Amount or item mismatch rejects fulfilment and alerts
- Ordering: refund arriving before completion
- Catalogue sync: new, changed, removed packages
- Client behaviour with `Http::fake` (success, 422, 5xx, timeout)
- Subscription lifecycle events

### 8.5 Risks

- Tebex docs for the Headless API were recently reorganised; pin endpoint details against the live docs at implementation time.
- Mode B depends on Tebex compliance approval, which only you can obtain.
- Catalogue is owned by Tebex in mode A: MetaForger product editing screens do not apply to those items.
- Mixed Stripe/Tebex carts are intentionally unsupported in 1.0.

### 8.6 Entitlements (shared with the SaaS work)

A small provider-neutral entitlement layer is needed by Tebex purchases, Stripe plans and one-off products alike:

- `entitlements` (key, label, type: feature | limit | role | badge | download)
- `plan_entitlements` and `product_entitlements` (value or limit)
- `user_entitlements` (source: stripe | tebex | admin, expires_at)
- Helper `$user->can_use('feature')`, `@entitled` frontend prop, and a route middleware `entitled:feature,limit`

---

## 8A. Search with Meilisearch (decided: ships in 1.0)

**Goal:** fast, typo-tolerant, relevance-ranked search across blog, forum, FAQs and shop products that scales beyond what `LIKE` queries can, with a safe fallback for installs that do not run Meilisearch.

**Design**
- **Engine:** Laravel Scout with the Meilisearch driver. `config/search.php` `driver` becomes `meilisearch | database` (the broken `mysql_fulltext` option is removed).
- **Indexes:** `blogs`, `forum_threads` (title plus first post and replies as a bounded text field), `faqs`, `products`. Optional later: member directory.
- **Visibility is enforced at index time.** `shouldBeSearchable()` excludes drafts, unpublished threads, boards restricted by permission, inactive products. Content that changes visibility is re-indexed or removed through model observers (the forum already has `ForumIndexCacheObserver` as a pattern). **Done** for these rules (M6, first slice, see [search-index.md](search-index.md)): boards have no permission of their own yet, so a published thread is indexed.
- **Index settings** (searchable, filterable, sortable attributes, ranking rules, stop words, typo tolerance) live in code (`SearchIndexSettings`) and are applied by `php artisan metaforger:search:sync`, so a fresh install configures itself. **Done** (M6, second slice, see [search-index.md](search-index.md)): searchable attributes, ranking rules and typo tolerance for the four indexes. Filterable/sortable attributes and stop words wait until a query needs them.
- **Indexing** runs on the queue with batching; a `metaforger:search:reindex` command rebuilds from scratch (zero-downtime via index swap). **Partly done** (M6, third slice, see [search-index.md](search-index.md)): `metaforger:search:reindex` flushes and imports in-process after syncing settings. Queued import and index swap wait for a later slice.
- **Query path.** **Done** (M6, fourth slice, see [search-index.md](search-index.md)): with `SEARCH_DRIVER=meilisearch`, `/search` and `/search/results` read the blogs, forum threads and FAQs indexes.
- **Keys:** the application uses a server-side key limited to the actions it needs; the master key is never used at runtime and never sent to the browser. **Done** (M6, sixth slice, see [search-index.md](search-index.md#keys)): the docs give the key to make, and a live test checks that a key with only those actions does everything the app does. Meilisearch answers a wrong key and a key that lacks a permission alike (`403`), so the app cannot check from its side that it was not given the master key.
- **Fallback.** **Done** (M6, fifth slice, see [search-index.md](search-index.md)): `GlobalSearchService` keeps the `database` path (case-insensitive on PostgreSQL). If Meilisearch is unreachable, a short circuit breaker serves the database path and logs a warning; auth/misconfig errors still fail loudly.
- **Existing features keep working:** query logging and aggregation (`SearchQuery`, analytics page), result grouping, pagination and highlight snippets (use Meilisearch's crop/highlight output when present).
- **Operations.** **Done** (M6, sixth slice, see [search-index.md](search-index.md#checking-on-it)): a Search card on the ACP System page and `php artisan metaforger:search:health` (reachable, version, index document counts against what the database says, settings, refused updates, last sync and rebuild), the `compose.yaml` service, and a note on self-hosted versus Meilisearch Cloud. Found on the way: with Meilisearch down, saving a post fails in the request unless it is indexed on the queue. That is now the default with `SEARCH_DRIVER=meilisearch` (**done**, M7: `SCOUT_QUEUE` decides when it is set, and the rebuild sends its documents itself, see [search-index.md](search-index.md#when-meilisearch-is-down)).
- **Tests.** **Done** (M6, sixth slice): unit tests against Scout's collection engine for visibility rules; a `search (Meilisearch 1.12)` CI job that runs `tests/Live` against a Meilisearch container (relevance order, typo tolerance, removal on unpublish, the page and its fallback, the health check, the key recipe); database-fallback tests on both MySQL and PostgreSQL run with the rest of the suite. Filtering waits until a query needs a filterable attribute.
- **Effort:** 4–6 days (inside M6).

---

## 8B. Internationalisation structure (decided: English-only in 1.0)

**Goal:** make adding a language in 1.1 a translation task, not a refactor, without taking on bulk string extraction now.

**Built in 1.0**
- **Backend:** standard Laravel `lang/en/*.php` files grouped by area (`auth`, `validation`, `billing`, `shop`, `support`, `forum`, `blog`, `mail`, `ui`). A `SetLocale` middleware resolves the locale from the signed-in user's `locale` column (it already exists), then a cookie, then `Accept-Language`, limited to an allow-list in config (just `en` in 1.0).
- **Front end:** a small, SSR-safe `useI18n()` composable exposing `t(key, params)` and plural support through `Intl.PluralRules`. Translations for the active locale reach the page as a shared Inertia prop (split by area so pages do not ship every string). Chosen over a full i18n library to keep the bundle small; swapping to `vue-i18n` later stays possible because the `t()` surface is the same.
- **Formatting:** dates, numbers and currency use `Intl` with the active locale (the shared dayjs setup gets the locale too). Emails use the notifiable's locale.
- **Converted to keys in 1.0:** header, footer, auth pages, settings navigation, error pages, validation messages, all notification emails, and every new screen written in this plan (checkout, orders, entitlements, legal, Tebex admin). Remaining pages keep literal strings.
- **Conventions and tooling:** new code must use keys; `vue/no-bare-strings-in-template` runs in warning mode on the converted folders; a `metaforger:lang:check` command fails CI if a locale is missing keys that `en` has; use logical CSS utilities (`ms-`, `me-`, `ps-`, `pe-`) in new code so a right-to-left layout is feasible later.
- **Docs:** "Adding a language" guide.

**1.1:** bulk extraction of the remaining pages, first additional locales, RTL support, localised slugs and SEO `hreflang`.

- **Effort:** 4–6 days (inside M7, with the converted areas done by their owning milestone).

---

## 9. Milestones

Dependencies: M0 → M1 → M2. M3 can start after M1. M4 and M5 are independent of M2/M3. M6 follows M1 (search needs the shop's products). M7 closes. Each milestone converts its own new screens and emails to translation keys (section 8B).

### M0. Foundations and release hygiene (4–6 days)

- Fix the support-attachment privacy defect (private disk, authorised download, migration of existing files)
- Remove the broken `mysql_fulltext` search option; make the `database` fallback portable (case-insensitive on PostgreSQL)
- Database portability audit of every raw SQL call; route engine differences through the `Sql` helper
- CI matrix: **MySQL 8 and PostgreSQL 16** (SQLite remains the fast local path); Larastan; repeat-run to find the flaky test; secrets scan
- Single source for the app name; fix README title
- `SECURITY.md`, `CONTRIBUTING.md`, `CHANGELOG.md`, PR/issue templates, CODEOWNERS, Dependabot
- `compose.yaml` (MySQL, Redis, Meilisearch, Mailpit, queue worker)
- i18n infrastructure (section 8B): `SetLocale`, `useI18n()`, `lang` layout, `lang:check`
- **Exit:** CI green on MySQL 8 and PostgreSQL 16; no known high-severity findings open

### M1. Payments foundation and a working shop (15–20 days)

- Payment abstraction, `payments` and generalised webhook-calls tables; refactor Stripe behind the contract
- Team-ready ownership model on all new tables and policies (section 7.4)
- Checkout: customer details, address book, shipping zones and rates, tax (Stripe Tax or a configurable rate table), order creation, stock reservation, payment, confirmation page, emails
- Store-level provider setting (section 7.3)
- Order lifecycle and ACP order management (view, status changes, notes, refund)
- Coupons and discount codes; gift cards (first to cut if the date is at risk)
- ACP catalogue editing (update/delete), product images and media, inventory adjustments
- Digital goods: downloads with signed URLs, licence keys
- Reviews and wishlists (second to cut, after gift cards)
- **Exit:** a guest and a signed-in customer can buy physical and digital products end to end with Stripe; orders, refunds and stock are consistent; covered by feature and browser tests

### M2. Tebex integration (9–13 days)

Section 8 in full: client, catalogue sync, baskets and checkout, webhook receiver, event handlers, fulfilment, ACP page, docs, tests. Checkout API mode (B) is built behind `TEBEX_CHECKOUT_API_ENABLED` and ships as experimental.

**Sequencing (decided):** no Tebex store exists yet; one will be set up when we are ready to test. M2 is therefore split in two so it never blocks other work:
- **M2a, build against fixtures (no Tebex account needed):** the client, catalogue sync, basket creation, webhook receiver (signature, IP allow-list, validation echo, idempotency), event handlers, fulfilment, ACP page and docs, all tested with `Http::fake` and recorded/hand-written payload fixtures. Exit: the whole suite is green without network access. This is most of the work.
- **M2b, live verification (needs your store):** once the store exists, confirm the unverified points listed in section 8.1 (add-package request shape, validation-reply format, Tebex.js hosts for the CSP, rate limits), run a real test purchase, refund and recurring payment, and correct the fixtures to match reality. Plan on a short session together for this; it needs a public webhook URL (a tunnel is fine for testing).
- M2b must be done before the first release candidate, but nothing else in the plan depends on it.
- **M2a is built as nine reviewable slices** (all done; M2b, the live check, is what is left of M2) (each its own change, in this order, because each needs the one before): (1) the catalogue: client, local copy, `tebex:sync`, ACP page (done, see [tebex.md](tebex.md)); (2) baskets and checkout: the `TebexProvider`, package lines in the cart and on orders, the return page (done); (2b) **selling for the games** (decided 2026-10-15: without it there is no point having Tebex): the buyer's Minecraft or Overwolf username at checkout, and for Discord and the Steam-based games (FiveM, Rust...) Tebex's sign-in before the packages go in (done, see [tebex.md](tebex.md#what-buyers-are-asked)); (3) webhooks: the endpoint (IP allow-list, signature, validation echo), idempotent handlers for payments, refunds and disputes, and the end of `TEBEX_CHECKOUT_PREVIEW` (done, see [tebex.md](tebex.md#payments-the-webhook)); (4) **embedded checkout** with Tebex.js, so the buyer never leaves the shop (decided 2026-10-15; done, see [tebex.md](tebex.md#paying-on-the-shops-own-page-tebexjs)); (5) **recurring payments** (done, see [tebex.md](tebex.md#recurring-payments)): the provider-neutral `provider_subscriptions` mirror, each renewal recorded as a payment of the order that started it, cancellation and end, shown to staff and buyers; (5b) **entitlements** (section 8.6; split from slice 5 on 2026-10-21, because the mirror and the moment a recurring payment ends are reviewable on their own and entitlements are provider-neutral, shared with Stripe plans and one-off products; done, see [entitlements.md](entitlements.md)): the `feature` and `limit` kinds, set per Tebex package, given when an order is paid and taken back on a full refund, a lost dispute and the end of a recurring payment, read with `Entitlements::for()`, `$user->canUse()`, the `entitled` middleware and `auth.entitlements`; the role, badge and download kinds, and Stripe plans and the shop's products as sources, wait for the SaaS milestone; (6) the experimental **Checkout API mode**, split in two on 2026-10-21: (6a) the client, the products shop switched by `TEBEX_CHECKOUT_API_ENABLED` (decided: it replaces the packages shop, it does not sit beside it), pricing without shipping or tax, `POST /checkout`, webhook verification by the shop's own line references, and fulfilment (done, see [tebex.md](tebex.md#selling-the-shops-own-products-the-checkout-api-experimental)); (6b) refunds through the API (a whole payment at a time, so providers gained a `partial_refunds` capability), payment lookup for a lost delivery, and the ACP page for the mode (done, see [tebex.md](tebex.md#refunds)).
- **Embedded checkout (slice 4).** Tebex.js (`https://js.tebex.io/v/1.js`) can show Tebex's checkout inside the shop's own page, either as a popup (a new tab on mobile unless told otherwise) or inline in an iframe (`Tebex.checkout.render()`, or `<tebex-checkout inline ident height>`), taking the ident of the Headless basket the shop already makes. Plan: a `TEBEX_CHECKOUT_MODE` setting (`redirect`, the default and the fallback, `popup` or `inline`); the checkout response gives the page the basket ident instead of a redirect; on `payment:complete` the page goes to the signed order page, which already waits for the webhook. Tebex says its events must **not** be trusted as proof of payment, only webhooks, which is how the shop already works. Needs the CSP's `frame-src` (and perhaps `connect-src`) to allow Tebex's checkout hosts, which are not documented and must be read off a real store (M2b); Tebex.js itself is already allowed by the `script-src`.
- **What the official PHP SDK showed** (`tebexio/tebex-sdk-php`, read at source level 2026-10-15; the shop deliberately does not use it, see [tebex.md](tebex.md#why-not-the-official-sdk)): the *only* platform that needs no username or basket authorisation is **"Universal (No Auth)"** (the SDK refuses any platform it does not know, and every other one, Minecraft, Steam games, Discord, Overwolf, needs the buyer to authorise the basket first), so the shop sells only to such a store and must say so for any other; add-package is `POST /api/baskets/{ident}/packages` (the OpenAPI path, confirmed); Tebex sends two events its documentation does not list, `basket.abandoned` and `recurring-payment.status-changed`, which the webhook endpoint must acknowledge even when it does nothing with them; its webhook signature is the documented two-step HMAC but compared with `strcmp`, and its `Webhook::parse()` appears to fail when it reads the body itself.
- **Exit:** a test purchase in a Tebex sandbox store completes end to end in mode A; refund and dispute events reverse entitlements; webhook tests pass; docs written; mode B covered by fixture-based tests and labelled experimental.

### M3. SaaS essentials (10–14 days)

- Entitlements (section 8.6) wired to Stripe plans and the pricing page (**done**, first slice: see [entitlements.md](entitlements.md#subscription-plans)). Decided in the build: a plan's entitlements are read from the account's live Cashier subscriptions each time rather than copied into grants, so a plan change reaches the people on it at once
- Trials (**done**, see [billing.md](billing.md#free-trials)), coupons on subscriptions (**done** as promotion codes, see [billing.md](billing.md#promotion-codes)), dunning emails (**done**, see [billing.md](billing.md#when-a-payment-fails)), customer portal links (**done**, see [billing.md](billing.md#customer-portal))
- Metered usage example with reporting (**done**, see [usage.md](usage.md); billing the overage through Stripe is not built)
- Self-service API keys page with scopes and expiry (**done**, see [api-keys.md](api-keys.md); it also made scopes real: every API route that takes a key names the scope it needs, and a revoked key is refused, which `revoked_at` never did before; with an email when a key is made, one-step rotation, limits an owner sets, and least-privilege defaults for keys made by signing in over the API)
- Admin audit log (**done**, see [audit-log.md](audit-log.md)) and read-only impersonation (**done**, see [impersonation.md](impersonation.md))
- Onboarding checklist (**done**, see [onboarding.md](onboarding.md)); branded email layout (**done**, see [email.md](email.md))
- Tests asserting that policies resolve through the owner, so teams can be added in 1.1 (section 7.4; **done**, see [ownership.md](ownership.md), which also has the "Upgrading to teams" note)
- **Exit:** a plan change visibly changes what a user can do; limits are enforced; audit log records admin actions.

### M4. Community completions (8–12 days)

- Public member profiles and a directory (**done**, third slice, see [members.md](members.md)); following a member (**done**, eighth slice, see [member-follows.md](member-follows.md)); direct messages (**done**, ninth slice, see [direct-messages.md](direct-messages.md))
- Forum: thread prefixes (**done**, fourth slice, see [forum-prefixes.md](forum-prefixes.md)); solved answers (**done**, fifth slice, see [forum-solutions.md](forum-solutions.md)); an ignore list (**done**, sixth slice, see [forum-ignores.md](forum-ignores.md)); pictures and files (**done**, seventh slice, see [forum-attachments.md](forum-attachments.md)); RSS (**done**, eleventh slice, see [forum-rss.md](forum-rss.md)); a leaderboard (**done**, twelfth slice, see [leaderboard.md](leaderboard.md))
- Moderation: infractions and ban history (**done**, first slice, see [moderation.md](moderation.md)), automod rules and the spam guard extended to forum posts (**done**, second slice: see [automod.md](automod.md), and [moderation.md](moderation.md#taking-down-what-a-member-posted) for clearing out a spammer's posts)
- Email digests (**done**, tenth slice, see [email-digests.md](email-digests.md))
- Break up the largest controllers while touching them
- **Exit:** a moderator can handle a spam wave and a rule-breaking member entirely from the ACP.

### M5. Security and compliance (5–7 days)

- Section 4.2 checklist; upload pipeline; token defaults
- Legal pages (Terms, Privacy, Cookie policy) managed in the ACP; cookie-consent banner (**done**, first slice, see [legal-pages.md](legal-pages.md)); a starting text for the three pages in a seeder, written for what the software does, with `[Bracketed items]` for what only the operator knows (**done**, twenty-first M7 slice); the banner names the preference cookies (theme, side menu) that are set whichever choice is made, and keeps the end of the page clear of itself on a phone (**done**, M7)
- Blog covers are decoded and saved again as WebP (**done**, second slice, see [blog-covers.md](blog-covers.md))
- Two-factor codes match the published test times, and a used recovery code asks for a new set (**done**, third slice, see [two-factor.md](two-factor.md))
- Blog management in the admin area follows named permissions (**done**, fourth slice, see [blog-permissions.md](blog-permissions.md))
- The users list and a member's account follow named permissions (**done**, fifth slice, see [moderation.md](moderation.md#permissions))
- The support desk follows named permissions (**done**, sixth slice, see [support-permissions.md](support-permissions.md))
- Roles, the forum, trust and safety, badges and tokens follow named permissions (**done**, seventh slice, see [acp-permissions.md](acp-permissions.md)). The dashboard stays open to any staff member
- Orders, tickets and products follow policies (**done**, eighth slice, see [record-policies.md](record-policies.md))
- Accessibility pass (axe on main flows) (**done**, ninth slice, see [accessibility.md](accessibility.md))
- Support pictures are decoded and saved again as WebP (**done**, tenth slice, see [support-attachments.md](support-attachments.md))
- Support, forum and download files stay on a private disk, and a public disk is refused (**done**, eleventh slice, see [private-uploads.md](private-uploads.md))
- A webhook that was already kept is not applied again, and a Stripe signature outside its window is refused (**done**, twelfth slice, see [webhooks.md](webhooks.md))
- The security headers are checked on every CI run (**done**, thirteenth slice, see [security-headers.md](security-headers.md))
- A vulnerability is reported in private, and that contact is published at `/.well-known/security.txt`; Dependabot opens weekly dependency updates (**done**, fourteenth slice, see [security-contact.md](security-contact.md))
- Every commit on the branch is read for a secret, and the scan fails if it would accept a key (**done**, fifteenth slice, see [secrets-scan.md](secrets-scan.md))
- **Exit:** checklist complete; external dependency audit clean; no open high/medium findings. (Passkeys are deferred to 1.1.)

### M6. Search and performance (8–12 days)

- The search index keeps only what a guest can already open: a published or due blog post, a published forum thread and its visible replies, a published FAQ, and a product that is for sale (**done**, first slice, see [search-index.md](search-index.md))
- Index settings live in code and are applied with `php artisan metaforger:search:sync` (**done**, second slice, see [search-index.md](search-index.md))
- Documents are rebuilt with `php artisan metaforger:search:reindex` (**done**, third slice, see [search-index.md](search-index.md)). Settings are applied first; only searchable rows are imported. Zero-downtime index swap waits for a later slice
- Searching that index from `/search` and `/search/results` when `SEARCH_DRIVER=meilisearch` (**done**, fourth slice, see [search-index.md](search-index.md))
- Meilisearch search (section 8A): the fallback when it is unreachable (**done**, fifth slice); ACP health, the `metaforger:search:health` command and a CI job that runs the search tests against a real Meilisearch (**done**, sixth slice, see [search-index.md](search-index.md#checking-on-it)). Indexing on the queue by default is a decision for the user (see [search-index.md](search-index.md#when-meilisearch-is-down))
- Redis for production (**done**, eleventh slice, see [redis.md](redis.md)): what lives in which Redis database, workers and `retry_after`, a queued job waiting for the transaction it was pushed in, memory and persistence, and a `redis (Redis 7)` CI job that runs the app on a real Redis. Horizon is documented, not installed (twenty-fifth slice, below)
- Octane notes (**done**, thirteenth slice, see [octane.md](octane.md)): what the app keeps between requests, checked for a process that serves many requests or jobs. A rollback listener that forgot the wrong container's settings, MySQL's time zone set once for the process, three singletons that held state, and the permission package's in-memory list were fixed; a test fails on new static state. Audited and not run: Octane is not installed
- Blog covers kept at three widths with a `srcset`, a `PUBLIC_DISK_URL` for a CDN and a command for the covers already on a site (**done**, twelfth slice, see [images.md](images.md)). The missing default cover, which every post without one asked for, is replaced by a placeholder. AVIF waits
- Query-count regression tests and a suite that fails on lazy loading (**done**, seventh slice, see [query-budgets.md](query-budgets.md)). It found and fixed a cart and checkout that priced each line with two queries, and two lists that counted the posts before each post
- System settings read with one query for each request instead of one for each setting (**done**, eighth slice, see [query-budgets.md](query-budgets.md#settings-are-read-once-for-each-request)): 749 queries to 459 across the 36 budgeted pages, with nothing kept between requests
- Bundle size budget in CI (**done**, ninth slice, see [bundle-budget.md](bundle-budget.md)): `npm run bundle:check` after the build, with its own tests. The forum thread page shipped the editor to guests; that is the first thing it took off the page
- The editor loaded when it is first drawn, not with the thread page (**done**, tenth slice, see [bundle-budget.md](bundle-budget.md#the-editor-on-the-thread-page)): the page adds 90 kB instead of 229 kB, and a guest, a locked thread or a reader who cannot reply never draws it. The background prefetch (`Vite::prefetch`, about 980 kB gzipped after every page, admin pages included) still fetches it and everything else after the page has drawn, but only for a signed-in user now, and the admin pages only for staff (**done**, M7, see [bundle-budget.md](bundle-budget.md#what-it-does-not-do)); a visitor's pages are half the size and fetch nothing in the background
- Every foreign key starts an index (**done**, fourteenth slice, see [indexes.md](indexes.md)): 125 were missing on PostgreSQL, and MySQL had them all. The order of the lists is the sixteenth slice
- Documents that are the same for everyone, kept without a session (**done**, fifteenth slice, see [http-caching.md](http-caching.md)): robots, the sitemap, `security.txt`, the manifest, the API schema and the feeds send `Cache-Control: public` with an `ETag` and set no cookie. A test fails when the web group gains a middleware nobody has decided for them. Pages are not cached: the nonce in each page's Content Security Policy is the reason, and replacing it was decided against for 1.0 (twenty-fifth slice, below)
- Indexes for the order of four lists (**done**, sixteenth slice, see [indexes.md](indexes.md#the-order-of-the-lists)): the latest posts on the forum index, a board's threads, the member list and the "most commented" posts on a blog page, 8 to 600 times faster on a database of 1,000,000 posts and 200,000 members. The leaderboard, the top threads by views, the blog list, the feed and the sitemap were measured and left, with the reason; counts and a comment count kept on the post are separate changes
- Guest time to first byte measured, and a command for it (**done**, seventeenth slice, see [performance.md](performance.md)): `npm run ttfb -- <site>` asks for the guest pages and fails over 200 ms. On the reference setup every page starts answering in 50 to 90 ms with OPcache on and 250 to 320 ms with it off, so OPcache is the one setting the target depends on; a production checklist (optimise, OPcache, compression, asset caching) and the weight of a page (142 kB written, 20 kB gzipped) are in the document
- Lighthouse report in CI (**done**, M7, twenty-fourth slice, see [lighthouse.md](lighthouse.md)): `npm run lighthouse` starts the seeded site and runs Lighthouse 13 on the home page, the blog and a post, the forum, the shop and a product (mobile, simulated slow 4G), prints a table and keeps the HTML and JSON reports; the `lighthouse (report)` CI job does the same and keeps them for two weeks. No score or time fails a run, because they move with the machine; what does is an image at another aspect ratio than its file, an image enlarged past its file, an image without a width and a height, and a page that does not answer (and, for a site given with `--site`, a page sent without compression). The first run found the logo declared as 5:1 when the file is 3:1 (fixed), and three more things, which are fixed since: the blog and shop heading order and the featured post's link name (#445), and the logo sent at 1024 px to be shown at 96 to 192 px (the site now takes 200, 400 or 600 pixel copies from a `srcset`; the README keeps the large file). `lighthouse` itself is the dev dependency, not `@lhci/cli`, which installs 330 packages with 13 high advisories that have no fix
- Horizon documented and guest page caching decided against (**done**, M7, twenty-fifth slice, documentation only; the two decisions of 2026-11-02): [redis.md](redis.md#adding-horizon) says how a site adds Horizon (Redis as the queue, `pcntl` and `posix` so not on Windows, v5.50.1 resolves with Laravel 13 and PHP 8.4) and the six things this app has to tell it: every queue the app uses (`mail` as well as `default`), a `timeout` under `retry_after`, who may open the dashboard, the Content Security Policy nonce, running it instead of the worker, and the metrics snapshot. It was not run. [performance.md](performance.md#whole-pages-are-not-cached-for-guests) says why a page is not kept for guests in 1.0 (a nonce that is new in each response, the CSRF token and the session cookie; the page is sent `no-cache, private`) and that OPcache is the setting to turn on first; the question is looked at again in 1.1.
- Sign-in and password pages converted to language keys (**done**, M7, twenty-sixth slice, the first of three translation slices; decision 10 of 2026-11-02, split and ordered by the user on 2026-11-03): the seven auth pages and their layout read `lang/en/auth.php` through `useI18n()`, and only the routes that show them send those 66 strings (`translations:auth`, [i18n.md](i18n.md)), so no other page grew. `TranslationKeysTest` checks every key an auth page shows reaches it, every written-out key exists in `lang/en` and every group read is sent; `vue/no-bare-strings-in-template` warns on the converted files; the smoke suite fails on a key shown as text.
- Notification emails in the recipient's language (**done**, M7, twenty-seventh slice, the second of three translation slices): the 21 notifications read `lang/en/mail.php` (171 keys, whole sentences with `:placeholders`, `trans_choice` for counts), and the notice in the site and the browser alert are made from the same keys. A person is written to in their own language, chosen when it is sent and not the language of the request that caused it: `User` implements `HasLocalePreference` (`AppSupportLocalizationLocales`), a queued email takes the language the member has when the job runs, a digest line is made in the recipient's language when the update happens, and an order's emails (sent to the checkout address) take the buyer's language, or the site's for a guest, which no column stores yet. Laravel's own sentences in an email (verify, reset, "Regards,", "All rights reserved.") are looked up by their English text in `lang/<code>.json`, which `lang:check` does not read ([i18n.md](i18n.md#emails)). `MailLanguageTest` fails for each of the places above in the wrong language; seven breakages were each caught.
- Header, settings frame and form messages converted to language keys (**done**, M7, twenty-eighth slice, the last of three translation slices): the 26 literal places in `AppHeader.vue` and `UserMenuContent.vue` (account menu, cart sheet, notification bell, menu on a phone) are keys of `lang/en/ui.php` (+956 B, 276 B compressed, in what every page is sent); the frame of the settings pages (title, description, 13 navigation entries) is `lang/en/settings.php`, sent by the settings routes only (18 strings, 289 B compressed). The 71 sentences a member is told when a form or an action is refused are `lang/en/forms.php` (27 files, written by the server, never sent to the browser), and `validation.php` and `passwords.php` are copies of the framework's English so that `lang:check` asks a language for every message. `ServerTranslationKeysTest` (all groups, PHP and Blade) fails for a missing key and for a value a sentence asks for and is not given, and for a key the framework has and the copy has not; the smoke suite has a test for the settings pages and the header. Left in English for 1.1: the body of each settings page, the command palette, the flashed notices, the admin area, the API's messages and prices in the cart sheet ([i18n.md](i18n.md#what-is-translated-today)). Next: the documentation set, then the release candidates and the bug bash.
- **Exit:** section 5.2 targets met on a reference setup; budgets enforced in CI; search works with and without Meilisearch.

### M7. Quality, docs and release (11–15 days)

- Playwright smoke suite (**done**, nineteenth slice, see [e2e-tests.md](e2e-tests.md)): 20 paths in a real browser on a database of its own, in a CI job of its own that keeps the report of a failed run, and a test that fails first when the seeder stops giving it what it asks for. Registering and signing in, a forum thread and its reply, a comment, a support ticket, the cart, an order that costs nothing, the admin area, the 404 and 403 pages. Paying stays out (Stripe and Tebex are external). Vitest unit tests and coverage reporting are **done** too ([development.md](development.md#front-end-unit-tests)): `npm run test:unit` over the helpers, composables and components with logic of their own (`tests/js`), a `vitest` CI job, PHP coverage with PCOV in the SQLite job, and both reports kept as artefacts. Report only, no threshold
- Documentation set: install, configuration, architecture, payments (Stripe and Tebex), search, theming and rebranding, adding a language, extending modules, deployment (Forge/Docker), upgrade guide (including "teams in 1.1"), API reference. In six slices, operators first: (1) **done**, twenty-ninth slice: [configuration.md](configuration.md) (every setting, with a test that fails for a setting without a row) and [deployment.md](deployment.md) (a VPS or Forge), `npm run docs:check` for links and anchors, and the `TRUSTED_PROXIES` setting that a site behind a load balancer needed; (2) **done**, thirtieth slice: [payments.md](payments.md), one payments guide for Stripe and Tebex (choosing, setting up, trying a purchase before a real one, going live, what to look at after), which also says that a real Stripe test-mode purchase and refund and the Tebex live check (M2b) are still to do; (3) **done**, thirty-first slice: [theming.md](theming.md) (colours, fonts, logo, words and links, what is a setting and what is a file, a rebrand in order), [adding-a-language.md](adding-a-language.md) (steps, written after adding a temporary French and requesting it every way the site chooses a language; it records that no visitor can pick a language and that a new account stores `en`, both for later) and [extending.md](extending.md) (where things live, a new switchable section, the page with the recipe for each usual job, the tests that catch what is forgotten, what is not open to extension); (4) **done**, thirty-second slice: [architecture.md](architecture.md) (the parts, the order a page request and an API request really go through the middleware, measured with the router because the order a list is written in is not the order it runs in, where the code is, the data, who may do what, money, background work, what CI checks) and [api.md](api.md) (all 40 endpoints in one table with the scope and the section switch of each, conventions, errors, the limits, and the three defects found by using the API: every name is `null`, the per-minute limits are shared and counted twice, `/api/docs` is blank under the CSP; each has a task, none is fixed here), with `ApiReferenceDocsTest` failing for an endpoint without a row, a wrong scope or section, or an OpenAPI document that does not describe the routes, and `php artisan api:docs` added to the deployment guide's deploy steps; (5) **done**, thirty-third slice: [upgrading.md](upgrading.md) (the backup, a rehearsal on a copy, the steps after the migrations that are not done for you, a table of what behaves differently, checking, going back; written by upgrading a database made from the 30 November 2025 commit, and it says what that did not cover) and a [docs/README.md](README.md) index, with `DocsIndexTest` failing for a page that is not in it and `UpgradingDocsTest` failing for a command, an option or a seeder permission the guide gets wrong; and, written last, (6) **done**, thirty-fifth slice: a README of 110 lines (a third of it the section banners) that is a front page and only links (a test, `ReadmeTest`, holds it under 140 lines), with what it used to hold moved to [features.md](features.md), [development.md](development.md), [realtime.md](realtime.md), [social-login.md](social-login.md), [seo.md](seo.md), [security.md](security.md) and [support-assignment.md](support-assignment.md), the by-hand install steps in [install.md](install.md), and the two-factor, billing and contributing pages filled in; each claim was checked against the code, which turned up the gaps the new pages record (the social-login tokens are stored unencrypted, unlinking the only sign-in is not guarded, two-factor can be turned off without asking again, the sessions panel only works with database sessions, `BROADCAST_FORCE_LOG` does nothing next to `BROADCAST_CONNECTION=pusher`); none is fixed in that slice. The first is fixed since (M7: the provider's tokens and raw profile are no longer stored, and a migration removes what a site had saved, see [social-login.md](social-login.md#what-is-kept-from-a-provider)), and so are the second and third (M7: a member cannot unlink the only way they have to sign in, staff can with a second press, see [social-login.md](social-login.md#unlinking-and-the-last-way-in); turning two-factor off and making new recovery codes ask for the password, see [two-factor.md](two-factor.md#turning-it-off)). The documentation set is complete. The Docker image is its own slice (**done**, thirty-fourth slice: `Dockerfile`, `compose.production.yaml`, [docker.md](docker.md) and a CI job that builds the image and runs the site, `scripts/docker-smoke.mjs`; running it found `intl` missing from the installer's list (Settings → Profile crashed), `pcntl` missing, PHP run from the public storage folder, and a stop that waited for the kill timeout); not run: a Let's Encrypt certificate, a second worker, arm64
- `metaforger:install` command; demo seeders (**done**, twenty-second slice, see [install.md](install.md)): one command after `composer install` checks the machine before it writes anything, makes `.env` and the key, creates the tables, links storage, seeds the roles, support categories and badges and makes the first administrator by role name. It can be run again without undoing what staff changed, refuses to guess an administrator, needs `--force` in production and never adds demo data there (nor lets it reset the administrator). It reads the database as Laravel connects to it, `DB_URL` included, and `--legal-pages` adds the starting text for the legal pages on request. `BaselineSeeder` and `DemoSeeder` are the two halves of `db:seed`, which then adds the legal pages too. A CI job installs a clean checkout, installs again, serves it and signs in.
- Branded error pages (**done**, eighteenth slice, see [error-pages.md](error-pages.md)): an in-app visit that fails shows an `Error` page in the app's layout, and an action that is refused keeps the page with a notice, for 401, 402, 403, 404, 419, 429, 500 and 503. The i18n conversion of the shared chrome is done too (the auth pages, twenty-sixth slice; the emails, twenty-seventh; the header, the settings frame and the form messages, twenty-eighth)
- Third-party licence audit and `THIRD-PARTY-NOTICES.md` (**done**, twentieth slice, see [licences.md](licences.md)): `npm run licences:check` reads both lock files and the installed packages, allows permissive licences only, and fails when `THIRD-PARTY-NOTICES.md` is out of date, in a CI job of its own. 96 PHP and 295 npm packages: all permissive except four that are written down as exceptions, the three LGPL libraries behind the invoice PDF (dompdf) and `elkjs` (EPL-2.0, not in the built front end). The verbatim text of the SIL Open Font License for the two fonts is in the notices too (**done**, M7, `scripts/licence-texts/OFL-1.1.txt`)
- Project name and logo (**done**, M7): the project is called MetaForger and its home is metaforger.dev, because the domain for the earlier name could not be had. The site name, the six artisan commands, the Compose project, the default database and the documents use the new name; the logo, the mark and the icons are made from two drawings in `resources/brand/` by `scripts/build-brand-assets.php`; tests check the files and fail on the earlier name. Still to do: the README banner pictures (`docs/assets/readme/`) have the earlier name drawn into them and are kept for now until new designs replace them, and the Discord companion keeps its own names until its repository is renamed
- Prefetch for signed-in users only (**done**, M7, see [bundle-budget.md](bundle-budget.md#what-it-does-not-do) and [performance.md](performance.md#what-a-page-weighs)): `PrefetchAssetsForMembers` sets `Vite::prefetch` on each request for a signed-in user and switches it off for everybody else, so a visitor's pages are half the size (login page 71 kB instead of 142 kB written, 15.8 kB instead of 20.6 kB gzipped) and download nothing in the background. The admin pages (97 files, about 297 kB of the 980 kB gzipped) are fetched for staff only (**done**, `StaffAreaVite`): a member who is not staff is asked for 134 files, an administrator for 231. Still open: it starts with the next full page load after signing in
- Pre-release security sweep (**done**, M7, `fix/v1-security-sweep`): every route that takes a record (283) listed with its guards and the unguarded ones read by hand (no route lets a member reach another's record), uploads and downloads, the limit on every write route, every `v-html` and `{!! !!}`, and the cookie, header and `.env.example` defaults. Fixed: signing in on the form had no limit per place (20 a minute now, like the API), a copy of your data could be asked for back to back (three an hour) and the address book had no limit, `.env.example` switched off the `Secure` flag Laravel gives the session cookie over HTTPS, and the private disk's `/storage/{path}` read and write routes were on. Left for a decision: avatars are any `https` address, so each viewer's browser asks a host the member chose; nothing warns when a live site runs with `APP_DEBUG=true`; the address book has no most addresses. The owner decided on 21 December 2026, and the last two are **done**: a banner for staff, a FAIL line in the installer and in `php artisan about` ([security.md](security.md#what-the-server-sends-and-refuses)), and 20 addresses a book (`COMMERCE_ADDRESSES_MAX`, [commerce.md](commerce.md#addresses))
- Release candidates `v1.0.0-rc.1…`, bug bash, then tag `v1.0.0`. The gates were audited on 8 November (thirty-sixth slice, section 10): eleven boxes ticked with what shows them, six open with what each needs. Twelve are ticked and five open since 24 November, when the flaky-test box was ticked
- **Exit:** section 10 gates all green.

**Total: about 70–100 developer-days** for the decided scope. Teams (about 8–12 days) and passkeys (about 4–6) are out, but Meilisearch (4–6), PostgreSQL support and the i18n structure (about 4–6) are in. **No scope is being cut now.** If the date is ever at risk, the agreed cut order is: gift cards first (about 2 days), then reviews and wishlists (about 3–4 days).

---

## 10. v1.0.0 release gates

A release candidate is cut only when every box is checked.

**Audit of 8 November 2026, against `main` at 044ff3cf** (all 15 CI jobs green). A box is ticked where the repository or CI shows it, with what shows it. A box left open says what is missing and what it needs. Six were open. Two need an account or a store only the owner has (a real Stripe test purchase, the Tebex store). The security box is a decision about what "clean" means for `npm audit`. The performance box needs a server (the first-byte time) and a decision about the wording of one target. The flaky-test box needed the cause of a failed weekly run, and the install box a cold read of the guide. What can only be done at the tag is listed after the boxes.

**Since then, as of 24 November (`main` at dd572e01):** the flaky-test box is ticked, so five are open. The cold read was done on 16 November; the install box says what it did not try. The counts of `npm audit` findings, PHPStan baseline entries and notifications in the notes below were taken again.

**And as of 12 December (`main` at 8a9ab324):** the security box is ticked, after three decisions (13 to 15 in section 11): the CAPTCHA moves to 1.1, the weekly run audits every npm package, and the webhook target is reworded. Four are open: a real Stripe test purchase, the Tebex store, the first-byte time on a small server, and the install read on a machine with nothing installed (and on Linux).

**The owner's steps** that close those four, in order, and the list for the tag are in [release-checklist.md](release-checklist.md).

**Functional**
- [ ] Guest and customer checkout works end to end with Stripe (physical and digital goods). *Built and tested against a faked Stripe (`CheckoutTest`, the order, fulfilment and refund tests). Missing: one real test-mode purchase and refund of each kind of goods by hand, as [payments.md](payments.md#try-it-before-anyone-real-does) describes. It needs the owner's Stripe test keys.*
- [ ] Tebex purchase, refund and subscription events verified against a real store end to end (mode A; M2b). *Built against the documented payloads and the fixtures (M2a). It needs a Tebex store (decision 10, open question 2).*
- [x] Plans and purchases grant and revoke entitlements. *`tests/Feature/Entitlements/`: a subscription gives what its plan gives only while Cashier counts it as live, swapping plans changes it at once, a grant taken back or run out does not count; `TebexEntitlementsTest`: a refund in full takes back what the order gave and a recurring payment that expires takes it back.*
- [x] Support, forum, blog, polls, shop and search work on MySQL 8 **and** PostgreSQL 16. *The whole suite runs on both (`ci-mysql`, `ci-pgsql`), green on `main`.*
- [x] Search works with Meilisearch and falls back cleanly without it. *The `search` job runs the live suite against Meilisearch 1.12; `GlobalSearchMeilisearchFallbackTest` is the fall back to the database when it cannot be reached.*

**Security**
- [x] All items in section 4.2 done; `composer audit` and `npm audit` clean. *Every item in 4.2 is ticked; the optional CAPTCHA is deferred to 1.1 (decision 13 in section 11). `composer audit` is clean. `npm audit --omit=dev --audit-level=high`, which looks at what ships, runs on every change and is clean. A plain `npm audit` (every package, the tools that build and test the site too) is clean as well: 0 findings on 12 December, after `chore/npm-audit-fix` cleared four in those tools (`cross-spawn` critical, `ws` high, `glob` and `minimatch` moderate) that the check CI ran could not see. Decision 14 in section 11 closes that gap: the weekly run of the `security` workflow, and a run started by hand, now also runs `npm audit --audit-level=high` over every package (`tests/Unit/NpmAuditWorkflowTest.php` keeps it there). Its first scheduled run is the Monday after this is merged.*
- [x] Private uploads; authorised downloads. *Section 4.2, first item.*
- [x] Webhook endpoints verified and idempotent for both providers. *A delivery is kept once and not applied twice, a bad signature is refused, and a stale one too; tests for Stripe and Tebex ([webhooks.md](webhooks.md)). Against a real Tebex store is the M2b box above.*

**Quality**
- [x] CI green on the MySQL 8 and PostgreSQL 16 matrix; Larastan clean at the agreed level. *Level 5, in the `quality` job. "Clean" is with a baseline of 66 entries (92 occurrences): 44 of the occurrences are `?->` on a relation the tool takes to be always present, and most of the rest are checks the tool says cannot fail. Every relation in `app/Models` has its generics written down (M7, `chore/type-the-relations`; it took the baseline from 204 entries). The baseline had hidden three real bugs (API users' `name` was always `null`; the Stripe webhook answered 500; the subscription's `name` on the billing page was always `null`, M7 `chore/type-the-properties`), and reading all of it (M7, `fix/phpstan-baseline-audit`) found five more: the SLA settings answered 500 to text that is not a time and the job that applies them stopped on one stored, `Product::optionValues()` could not be called, a subscription with no payment method ended in a call to a method Cashier does not have, and a policy was registered under a class that does not exist (the other 23 entries it removed were types the tool could not follow). It is not a gate.*
- [x] Playwright smoke suite green on the main flows. *`npm run e2e`, the `e2e` job.*
- [x] No flaky tests; no lazy-loading violations in the test suite (the second half is enforced by the suite itself since M6, seventh slice). *The weekly `stability` job (10 runs in random order) of 18 November passed all 10, against `main` at 2b67a101 (57 minutes; each run used between 391 and 400 MB of memory). On 24 November, 20 commits later (dd572e01), three more random orders of the whole suite passed here with the settings CI uses (`.env.example`), but for `ProductImagesTest` (the web-shell fixture), which antivirus on Windows breaks. The weekly run of 25 November, on that same commit, passed all 10 too (between 407 and 414 MB). The job had failed on 4 November (6 of the 10 runs) and 11 November (4 of the 10). One cause was found by running random orders here: `RequirementsTest::the_probe_reads_a_size_setting_in_bytes`, added with the installer on 2 November, lowered `memory_limit` to 256M, which PHP refuses once the process uses more, so it failed whenever an order put it late (fixed, `fix/stability-random-order`). The failure of 7 October (after 4 minutes) is older than that test and its cause was never found; the runs of 14, 21 and 28 October passed. Each run now reports its failed tests, seed and time as annotations, which can be read without a GitHub sign-in. A later run that fails opens this box again. Memory, of which `phpunit.xml` allows 512 MB, was growing: the most a run of the job used went from 400 MB on 18 November to 414 MB on 25 November, and runs here went from 370 to 390 MB on 11 November to 436 to 442 MB on 24 November. Much of it was the route files, compiled again for every test. The suite now reads them once ([development.md](development.md#memory-of-a-test-run)), and three full runs here used 292 MB. What the job uses with that change will show in its first run after it.*
- [x] `lang:check` passes. *The `quality` job runs it (`lint.yml`).*

**Performance**
- [ ] Targets in section 5.2 met; budgets enforced in CI. *Met: Largest Contentful Paint 1.1 s on mobile emulation with simulated slow 4G (home, post, product; a report, no score budget, by decision), no N+1 queries on 36 pages, the bundle budget, and the queue target as it is now worded (decision 15 in section 11): the emails (23 notifications) and the data export are queued, and a webhook delivery is kept once and applied in one transaction inside the request. Missing: a first-byte time under 200 ms on a small VPS with Redis (50 to 90 ms on a laptop with OPcache; `npm run ttfb` against a real server measures it).*

**Product and docs**
- [x] Legal pages, cookie consent and error pages shipped. *Section 4.1 (first M5 slice), the cookie banner, and the error pages (eighteenth slice).*
- [x] README, install guide, payments guides, upgrade guide, API reference (the documentation set, M7; `npm run docs:check` keeps its links)
- [x] `CHANGELOG.md`, `SECURITY.md`, `CONTRIBUTING.md`, templates, `THIRD-PARTY-NOTICES.md` (the last is in, and CI keeps it current). *All present, with the issue and pull request templates and `CODEOWNERS`. Two lines in them change at the tag, below.*
- [ ] `metaforger:install` works on a clean machine from the docs alone (the `install` CI job runs it on a clean checkout; reading the docs cold is part of the release-candidate pass). *Read cold on 16 November, from a fresh clone of `main` on GitHub (Windows, Herd's PHP 8.4, SQLite): `composer install` (3 min 40 s), `npm install`, the installer (7 s, 155 migrations), `npm run build` (5 s), `composer dev` and `scripts/check-install.mjs` worked as written, and so did the by-hand steps, the Production section, and what the guide says happens with an extension missing (`FAIL: missing: intl, zip`, nothing written), a password that is too short, a database that cannot be reached, and a production `.env` without `--force`. On the empty site 131 pages answered without an error, as a guest and as the administrator. It found one fault, fixed in `fix/install-address-default`: Enter at the address prompt took `http://localhost` (port 80) and the command printed a sign-in address that `composer dev` does not answer on. The guide also says now that nothing is asked after `composer setup`, and that the tables are confirmed first. Not tried, and not something I can: a machine with nothing installed (PHP, Composer, Node, a database are not the command's job), and Linux.*

**At the tag** (what no earlier commit can do)
- Give the Discord companion a tag. `composer.lock` has pinned a commit of it since 7 November, but `composer.json` still asks for `dev-main`, so a release is only reproducible while nobody runs `composer update` for that package.
- Turn on private vulnerability reporting (Settings, Code security): `SECURITY.md` sends people to it.
- Change `SECURITY.md` ("Until 1.0.0 is tagged, only the `main` branch is supported") and `CHANGELOG.md` (`[Unreleased]` becomes the version).
- The README banner pictures have the earlier name drawn into them; the new designs replace them (to do, see the project-name item in M7).

---

## 11. Decisions

### Resolved

| # | Question | Decision |
|---|----------|----------|
| 1 | Teams/organisations in 1.0? | **No.** Ship 1.0 without teams; schema and policies are team-ready (section 7.4); teams arrive in 1.1. |
| 2 | Tebex mode | **Headless API for 1.0.** Checkout API built behind a flag and shipped as experimental. |
| 3 | Provider scope | **Store-level** provider setting for 1.0 (section 7.3). Per-product override in 1.1. |
| 4 | Databases | **MySQL 8 and PostgreSQL 16 in CI.** SQLite for local development and tests only. |
| 5 | Languages | **English-only** with an extraction-ready structure (section 8B). |
| 6 | Search at scale | **Meilisearch ships in 1.0** (section 8A). |
| 7 | Licence | **MIT** (my recommendation; see below). |
| 8 | Passkeys | **1.1.** |
| 9 | Scope trims | **None for now.** If needed later, cut gift cards first, then reviews/wishlists. |
| 10 | Tebex test access | **Not available yet.** A store will be created when ready to test; M2 is split into M2a (fixtures) and M2b (live verification). |
| 11 | Tebex Checkout API approval | **Will be requested when ready to test.** Mode B stays experimental until then. |
| 12 | Meilisearch hosting | **Accepted:** self-hosted via `compose.yaml` as the documented path, Meilisearch Cloud as the alternative. |
| 13 | The optional CAPTCHA | **Moved to 1.1** (12 December). Registration is rate limited (`throttle:auth`) and there is no contact form to protect; a CAPTCHA provider is a choice, with a privacy note, that each site makes for itself. |
| 14 | What "`npm audit` clean" means | **Both** (12 December). Every change is checked for the packages that ship (`npm audit --omit=dev --audit-level=high`). The weekly run, and a run started by hand, also checks every package, the build and test tools included (`npm audit --audit-level=high`), so a finding there is seen within a week and an unrelated pull request is not turned red by it. |
| 15 | Queue-backed webhook processing | **Reworded for 1.0** (12 December). A delivery is kept once and applied in one transaction inside the request, and the provider retries a failure; queueing it is a 1.1 option. The emails and the data export are queued. |

### Licence recommendation: keep MIT

The repository is already MIT (`LICENSE.md` and `"license": "MIT"` in `composer.json`). I recommend keeping it:

- It matches the Laravel ecosystem and the official starter kits. Adopters of a boilerplate expect to fork it, rebrand it and sell what they build, which MIT allows without friction.
- **The dependencies' licences are now audited** (twentieth slice, see [licences.md](licences.md)): everything shipped is under a permissive licence except four packages, which are decisions written in `scripts/licence-policy.json`: the three LGPL libraries behind the invoice PDF (`dompdf/*`, used unmodified as installed from Packagist) and `elkjs` (EPL-2.0, not in the built front end). Nothing is under the GPL or AGPL. The audit also covers the Outfit and Source Sans 3 fonts (SIL OFL 1.1) and the technology logos on the home page (Simple Icons, CC0; the trademarks are the owners' and are not covered by MIT).
- A permissive licence does not stop you earning from the project: paid support, a hosted version, premium add-on modules, templates and services are the usual routes.
- **Trade-off to know:** MIT cannot be taken back for versions already released. If you might want a commercial licence or a paid "pro" edition later, decide before tagging 1.0; future versions can be licensed differently, but anyone who already has 1.0 keeps MIT rights to it.
- Tidy-up (**done**): `LICENSE.md` names the company, Dead Pixel Labs, LLC, and its contact address as the copyright holder, in place of a person and a personal email.

This is a recommendation, not legal advice; have a lawyer review it if the licence matters commercially.

### Still open

1. ~~**Copyright holder line** in `LICENSE.md`~~ **Done**: it names Dead Pixel Labs, LLC (contact@deadpixellabs.com).
2. **When to set up the Tebex store** (for M2b). Nothing is needed before then.
3. ~~**The optional CAPTCHA** (section 4.2)~~ **Decided 12 December:** moved to 1.1 (decision 13).
4. ~~**What "`npm audit` clean" means** (section 10)~~ **Decided 12 December:** both; the weekly run looks at every package (decision 14).
5. ~~**Queue-backed webhook processing** (section 5.2)~~ **Decided 12 December:** reworded for 1.0; queueing it is a 1.1 option (decision 15).

---

## 12. Out of scope for 1.0 (candidates for 1.x)

**Planned for 1.1:** teams/organisations (with team-scoped roles and billing), passkeys (WebAuthn), per-product payment provider, Tebex Checkout API promoted from experimental to stable, bulk string extraction and the first additional locales (including RTL), a CAPTCHA provider for registration (and for a contact form, if one is added), and an option to queue webhook deliveries.

**Later candidates:** multi-vendor marketplace, native mobile apps, a GraphQL API, a public plugin marketplace, multi-currency price lists with live FX, advanced analytics and BI exports, live chat, a visual page builder, A/B testing, game-server delivery integrations beyond what Tebex already provides, a virus scan for support attachments (the choices it needs are written in [support-attachments.md](support-attachments.md#not-built)), and live updates on an open support ticket ([realtime.md](realtime.md#not-built)).

---

## Appendix A. Evidence

- Shop controllers: `Ecommerce/CartController`, `Ecommerce/OrderController` (read-only), `Ecommerce/ProductCatalogController`. No checkout route in `routes/web.php`.
- Admin commerce: `Admin/CommerceController` has only `storeProduct`, `storeBrand`, `storeOption`, `storeOptionValue`, `storeVariant`, `storePrice`, `storeInventory`.
- Attachments: `SupportCenterController` lines ~329–360, `$disk = 'public'`.
- Search: `config/search.php` default `database`; `GlobalSearchService::supportsFullText()`; no FULLTEXT migration anywhere in `database/`.
- Defaults: `.env.example` has `QUEUE_CONNECTION=database`, `CACHE_STORE=database`, `SESSION_DRIVER=database`.
- Tests: `phpunit.xml` uses SQLite in-memory; CI runs `php artisan test` only.
- Scheduler: three jobs in `bootstrap/app.php`.
- Policies: `BlogCommentPolicy`, `BlogPolicy`, `ForumPostPolicy`.

## Appendix B. Tebex sources

- Headless API: <https://docs.tebex.io/developers/headless-api/guides/baskets/create-a-basket>
- Authorization: <https://docs.tebex.io/developers/headless-api/authorization>
- Checkout API: <https://docs.tebex.io/developers/checkout-api/overview>
- Webhooks: <https://docs.tebex.io/developers/webhooks/overview>
- Checkout webhooks: <https://docs.tebex.io/developers/checkout-api/checkout-webhooks>
- Tebex.js: <https://docs.tebex.io/developers/tebex.js/overview>
