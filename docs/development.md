# Developing on your own machine

Running the site while you work on it: the ways to start it, the backing services, the commands you will use, and a few things about the code that save time. To set a site up in the first place, see [Installing](install.md); to put one on a server, see [Deploying](deployment.md); to send a change back, see [CONTRIBUTING.md](../CONTRIBUTING.md).

> **Status:** current for `main`. The commands were checked against `composer.json`, `package.json` and `php artisan list`.

## Starting the site

After the install (`php artisan metaforger:install`, then `npm run build` once), one command runs everything:

```bash
composer dev
```

It starts four processes side by side, named in the output: `server` (`php artisan serve`), `queue` (`php artisan metaforger:queue listen --tries=1`), `scheduler` (`php artisan schedule:work`) and `vite` (`npm run dev`, with hot reloading). `composer dev:ssr` builds the server-rendering bundle first and runs the SSR server and a log tail (`pail`) instead of Vite ([Search engines and sharing](seo.md#rendering-on-the-server)).

The same four, one to a terminal:

```bash
php artisan serve
php artisan metaforger:queue listen --tries=1
php artisan schedule:work
npm run dev
```

Under **Laravel Herd** or **Valet** the web server is already running at your `.test` address, so start only the last three. Use that address as `APP_URL`, or `http://localhost:8000` for `php artisan serve`.

**Why a queue worker and a scheduler at all?** The queue sends every email except the two that Laravel sends itself, pushes browser alerts and runs the shop's background jobs. The scheduler puts the timed jobs on that queue: unpaid orders expire and release their stock (every five minutes), suspensions that have ended are lifted (every minute), support tickets are checked against their service levels (every fifteen), and the search, usage and audit tables are tidied once a day. Without them a page works but something waits.

**Why `metaforger:queue`, not `queue:work`?** The notification emails wait on their own queue, `mail`, and `queue:work` and `queue:listen` read only one queue, so a worker started with them never sends an email. `metaforger:queue listen` reads the connection's own queue, `default` and `mail`, and takes the options of `queue:listen` (`metaforger:queue work` does the same for `queue:work`). [Running on Redis](redis.md#the-queue) has the production version.

## Backing services with Docker

SQLite and the log mailer need nothing. For the engines CI uses, `compose.yaml` provides them while the application keeps running on your machine:

```bash
docker compose up -d mysql redis mailpit               # choose what you need
docker compose --profile pgsql up -d pgsql             # PostgreSQL is opt-in
docker compose --profile search up -d meilisearch      # optional; then SEARCH_DRIVER=meilisearch
```

| Service | What for | On your machine (the `FORWARD_*_PORT` settings change the ports) |
| --- | --- | --- |
| `mysql` | MySQL 8 | port 3306 |
| `pgsql` (profile `pgsql`) | PostgreSQL 16 | port 5432 |
| `redis` | The cache, queue and sessions if you switch them ([Running on Redis](redis.md)) | port 6379 |
| `mailpit` | Catches every email: set `MAIL_MAILER=smtp`, `MAIL_HOST=127.0.0.1`, `MAIL_PORT=1025` | inbox at http://localhost:8025 |
| `meilisearch` (profile `search`) | The search index ([Search index](search-index.md)) | port 7700 |

Then point `.env` at them. Unless `DB_DATABASE` and `DB_PASSWORD` are set in `.env`, the containers use the database `metaforger` and the password `password` (user `root` on MySQL, `postgres` on PostgreSQL). [CONTRIBUTING.md](../CONTRIBUTING.md#testing-on-other-databases) shows how to run the tests against each. This file is for developing; the production image has its own, [Running in Docker](docker.md).

## Where things are

[Architecture](architecture.md#where-the-code-is) lists every folder and what lives in it, and how a request travels through the middleware. For a new feature, [Extending MetaForger](extending.md) says where each kind of thing goes.

## Working on the code

- **The browser app.** `resources/js/app.ts` registers Inertia, Ziggy and the progress bar and starts the theme; `resources/js/ssr.ts` mirrors it for server rendering and exposes the routes, so `route()` works there too.
- **Light and dark.** `useAppearance()` keeps the choice in `localStorage` and a cookie, so the server and the browser agree:

  ```ts
  const { appearance, updateAppearance } = useAppearance();
  updateAppearance('dark');
  ```

  Use the colour tokens (`bg-card`, `text-muted-foreground` and so on) and not raw colours ([Theming](theming.md)).
- **Roles and permissions in the interface.** Guard what is shown with the composables; the server still decides what is allowed. `hasPermission` is true for an administrator whatever it asks about, as the server's checks are:

  ```ts
  const { hasRole } = useRoles();
  const { hasPermission } = usePermissions();

  const isAdmin = computed(() => hasRole('admin|super-admin'));
  const canManageUsers = computed(() => hasPermission('users.acp.manage'));
  ```
- **Errors under a list.** A form that is a list (the options of a poll, the features of a plan) is checked item by item, and an error comes back under the key of the item that failed: `options.1.label`, `features.7`. The key of the list (`options`, `features`) holds only what is wrong with the list as a whole, such as too few items. A page that reads `form.errors.features`, or `form.errors['features.0']` for "the first one", never shows the rest, and the form seems to do nothing when it is saved. Read a list and every item in it with `firstErrorUnder` (`resources/js/lib/formErrors.ts`), or put each item's error under its own box:

  ```vue
  <Input v-model="option.label" :aria-invalid="!!firstErrorUnder(form.errors, `options.${index}`) || undefined" />
  <InputError :message="firstErrorUnder(form.errors, `options.${index}`)" />
  ```

  ESLint refuses a key with a list position written into it (`errors['features.0']`). The request says which item in words, with `:position` in `messages()` (`PollRequest`): `options.1.label` becomes "Option 2 needs a label", not "The options.1.label field is required". Where blank items are dropped before the check (the features of a plan), a position is not a line number, so the message names none.
- **A button that is refused.** A button (`router.put(...)`) has no field to show an error under, so a refusal the server gives with a reason of its own (`user`, `post_id`) is lost unless the call says it: `onError: (errors) => toastRefusal(errors)` from `resources/js/lib/flashToast.ts`. It leaves out what the app already shows (a refused action, a read-only view), so a page that toasts its own errors calls `shownByTheApp(errors)` first ([Error pages](error-pages.md)). The same goes for a form whose refusal takes it off the page: the ticket page's reply and rating forms are shown only while the ticket allows them, so a page left open after the ticket changed gets an error back for a field that is no longer there. They call `toastRefusal` only when the form is gone (`if (!props.canReply)`), and leave the message under its field while it is still there.
- **Words.** New interface text goes through `useI18n()` (`t()` and `tc()`) with its keys in `lang/en` ([Internationalisation](i18n.md)). The shop's pages still use literal English.
- **Queries.** In the `local` environment a relation that is loaded lazily is logged as a warning in `storage/logs`, and in the tests it is an error: load what a list shows for the whole list ([Query budgets](query-budgets.md)).
- **Layout height.** `html`, `body` and `#app` are `height: 100%` in `resources/views/app.blade.php`, so flex layouts and `h-full` panels fill the window.
- **Uploads.** `php artisan storage:link` exposes `storage/app/public` (product pictures, blog covers). Support attachments, forum files and digital downloads are on private disks and are only served through authorised routes ([Private uploads](private-uploads.md)).

## Addresses worth knowing

| Address | What is there |
| --- | --- |
| `/shop`, `/cart`, `/checkout`, `/orders` | The storefront, the cart, checkout and a customer's order history. `/settings/addresses` is the address book. A file is delivered from `/downloads/{grant}/{file}` as a signed, rate-limited link |
| `/settings/billing`, `/settings/security` | Plans, payment methods and invoices; two-factor, sessions and linked accounts |
| `/acp/commerce`, `/acp/billing/invoices`, `/acp/support/…` | The shop, the invoice browser and the support desk in the admin area |
| `/api/docs`, `/api/docs/openapi.json` | Swagger UI and the schema it reads ([HTTP API](api.md)) |
| `/stripe/webhook`, `/broadcasting/auth` | Where Stripe sends its events, and where the browser asks to join a live channel ([Payments](payments.md), [Live updates](realtime.md)) |
| `/sitemap.xml`, `/robots.txt` | Generated; see [Search engines and sharing](seo.md) |

## Commands

| Command | What it does |
|---------|--------------|
| `php artisan metaforger:install` | Set up a new site: check the machine, make `.env` and the key, create the tables, link storage, add the roles, categories and badges, make the first administrator. Safe to run again; `--demo` adds demo data (never in production); `--legal-pages` adds a starting text for the legal pages. See [Installing](install.md). |
| `composer setup` | First-time setup of the code: install dependencies, create `.env`, generate the key, migrate and build assets. Follow it with `metaforger:install`. |
| `composer dev` / `composer dev:ssr` | Run the server, queue worker, scheduler and Vite (the SSR variant builds SSR first and adds log tailing and the SSR server). |
| `php artisan metaforger:queue listen` / `work` | A queue worker that also reads the `mail` queue. |
| `php artisan commerce:expire-orders` | Cancel unpaid orders past their payment window and release their stock, now and in this process (the scheduler queues the same work every five minutes, in small jobs; see [commerce.md](commerce.md#stock)). |
| `php artisan tebex:sync` | Refresh the shop's copy of a Tebex store ([Tebex](tebex.md)). |
| `php artisan metaforger:search:sync` / `reindex` / `health` | Apply the Meilisearch settings, rebuild its documents, and check that it is reachable and holds what it should ([Search index](search-index.md)). |
| `php artisan lang:check` | Fail if a language is missing keys the fallback language has. |
| `php artisan api:docs` | Regenerate the OpenAPI schema used by Swagger UI. |
| `php artisan content:sanitize [--dry-run]` | Re-sanitise stored forum and blog HTML. |
| `php artisan support:attachments:privatize [--dry-run]` | Move support attachments from the public disk to the private one. |
| `php artisan metaforger:blog:covers:upgrade` | Draw blog covers again at every size ([Pictures](images.md)). |
| `php artisan metaforger:blog:covers:prune [--dry-run]` | Delete the files in `blog-covers/` that no post names ([Blog covers](blog-covers.md#files-nobody-names)). |
| `php artisan metaforger:forum:attachments:prune [--dry-run]` | Delete the forum attachment files that no attachment names ([Pictures and files](forum-attachments.md#files-nobody-names)). |
| `php artisan metaforger:members:forget-leftovers [--dry-run]` | Delete what accounts deleted by an earlier version left behind ([Deleting an account](account-deletion.md)). |

Checking your work (`vendor/bin/pint`, `composer analyse`, `php artisan test`, `npm run lint:check`, `npm run types:check`, `npm run format:check` and the rest) is in [CONTRIBUTING.md](../CONTRIBUTING.md#checks). Tests use an in-memory SQLite database whatever `.env` says, so they never touch your data.

## Front-end unit tests

The code in `resources/js` that decides something on its own, in the browser, is tested with [Vitest](https://vitest.dev/): the helpers in `resources/js/lib` (prices, sizes, times typed into a form, errors under a list, translations, the notification bell, the Discord API calls), the composables (pagination, the confirm dialog, roles and permissions, the theme) and a few components with rules of their own (a Switch bound with `v-model`, the star rating, a price with its saving). No PHP test reaches any of it: a wrong page count, a time read in the wrong zone or a switch that changes nothing passes the whole PHP suite.

```powershell
npm run test:unit            # once
npx vitest                   # again on every change
npm run test:unit:coverage   # with coverage, into coverage/js (open coverage/js/index.html)
```

The tests are in `tests/js`, one folder per kind (`lib`, `composables`, `components`, `layouts`, `pages`), and the setup is `vitest.config.ts`, apart from `vite.config.ts` (whose Laravel plugin downloads fonts and writes `public/hot`). They run in [happy-dom](https://github.com/capricorn86/happy-dom), and components are mounted with [Vue Test Utils](https://test-utils.vuejs.org/). A few things to know when writing one:

- **The clock is Denver's** (`TZ=America/Denver`, set in `vitest.config.ts`): not UTC, and with summer time, so a time read in the wrong zone fails. `lib/localTime.ts` has a test for the hour that happens twice when the clocks go back: a `datetime-local` box cannot say which of the two it means, and the browser takes the first. `tests/js/lib/dateTime.test.ts` gives the page a member's zone (`timeZone`) to show that a signed-in member's times ignore Denver's clock.
- **Inertia is mocked, not started.** A composable that reads the shared props gets a reactive `page` from `vi.mock('@inertiajs/vue3', () => ({ usePage: () => page }))` (`tests/js/composables/pageProps.test.ts`), and `router.on` is caught the same way (`tests/js/lib/flashToast.test.ts`). `route()` (Ziggy) is not there, so a component that calls it needs a stub.
- **A page is mounted without its layouts.** `tests/js/pages/discordRoleMappings.test.ts` replaces `AppLayout` and `AdminLayout` with a component that only draws its slot, and the page's API module with `vi.fn()`s. A `vi.mock` factory runs before the file's imports, so what it uses comes from `vi.hoisted()` or a dynamic `import('vue')` inside it.
- **Module state is shared between the tests of a file.** `useAppearance` keeps the theme in the module, so its tests load a fresh copy with `vi.resetModules()` and a dynamic `import()`.
- Test what the code decides, not the markup: the page designs change, and a test that checks classes or snapshots fails for a change that broke nothing.

Vitest is not the browser suites: [the smoke tests](e2e-tests.md) and [the accessibility checks](accessibility.md) run the whole site in Chromium. A rule that only shows in a real browser (focus, a click on a visually hidden radio) belongs there.

## Coverage

Both halves report how much of their code the tests run, as a report and not a gate: no figure fails a job.

| | Measured by | In CI | Kept as |
| --- | --- | --- | --- |
| PHP (`app/`) | PCOV, in the SQLite job (`ci`) of the `tests` workflow; no other job turns a driver on, as it slows every test | The summary of the run | Artefact `php-coverage` (HTML and Clover), two weeks |
| Front end (`resources/js`, without `types/` and the copied-in `components/ui`) | V8, in the `vitest` job | The summary of the run | Artefact `js-coverage` (HTML and JSON), two weeks |

Locally, `npm run test:unit:coverage` writes `coverage/js`. PHP coverage needs PCOV or Xdebug, which Herd's PHP does not have; with one installed, `php -d pcov.directory=app vendor/bin/phpunit --coverage-html=coverage/php/html` writes the report. Call PHPUnit itself: `php artisan test` starts it in a process of its own, which does not get the `-d`. With coverage the whole suite needs more memory than the 512 MB `phpunit.xml` allows (the first CI run ran out at 89%), and `phpunit.xml` sets its limit in a way that beats a `-d`, so CI runs it with a copy, `phpunit.coverage.xml`, that allows 2 GB; do the same for a full run. It is also slower: about 14 minutes in CI against 5. `coverage/` and `phpunit.coverage.xml` are not committed.

The figures when this started (20 December 2026): the front end **2.4% of lines** overall (399 of 16,932), because the 137 pages and most components are not unit tested and are left to the browser suites; `composables/` 91% and `lib/` 76% of lines (what is left there is `echo.ts`, `ziggy.ts`, `stripeAppearance.ts` and `dayjs.ts`, which set up a library more than they decide anything). The PHP figures, from the `ci` job on `main` on 23 December 2026 (after the 1.0 loose ends were merged): **94.3% of lines** in `app/` (28,636 of 30,360), 85.0% of methods and 64.8% of classes (PHPUnit counts a class only when every line of every method in it is run). The least-run areas are the form requests in `app/Http/Requests` (89.9%), the controllers (91.2%), and `app/Models` and the loose classes of `app/Support` (both 92.0%). The front end on the same run: 3.3% of lines (562 of 17,018). [`tests/Unit/CoverageWorkflowTest.php`](../tests/Unit/CoverageWorkflowTest.php) fails when a job stops keeping its report, a second job turns a driver on, or a threshold is added.

## Outside services in a test run

A test run reads `.env`, and yours may hold the keys of real services. `phpunit.xml` sets each of those to nothing, or to a made-up value, with `force="true"`, so neither `.env` nor your shell can change it: Pusher and Ably, Stripe, Discord (the bot, its webhooks and its channels), Tebex, Meilisearch, the mail server, Slack and Papertrail logging, and S3. Broadcasting and logs go to `storage/logs`, mail to the array driver and uploads to the local disk. On top of that, `Tests\TestCase` refuses a request of Laravel's HTTP client that a test has not faked: it is an error, and nothing is sent. The clients of Pusher, Stripe and Meilisearch are their own, and for them the blank settings are what counts.

A test that needs a service to look set up gives it made-up settings with `config([...])` and fakes what it would send. When a config file starts to read a new credential, add `<env name="THE_NAME" value="" force="true"/>` to `phpunit.xml`: [`tests/Feature/TestsStayOffRealServicesTest.php`](../tests/Feature/TestsStayOffRealServicesTest.php) fails until you do, and the [browser tests](e2e-tests.md) blank whatever is blank there. The tests in `tests/Live` talk to a real Meilisearch or Redis on purpose: `php artisan test` does not run them, and they take the address from settings of their own ([CONTRIBUTING.md](../CONTRIBUTING.md#testing-on-redis)).

## Memory of a test run

The whole suite runs in one PHP process, and `phpunit.xml` allows it 512 MB. PHP keeps part of every file it compiles until the process ends, so a file that is compiled again for every test is paid for thousands of times. The route files were such files: they left about 31 KB behind for every test that boots the application. `Tests\TestCase` therefore uses Laravel's `WithCachedRoutes`: the route files are read for the first application of a run, and every later one is given the same routes compiled, as a site has them after `php artisan optimize`.

For a test that means:

- A route the test registers itself is tried only when no route of the application matches the request, so give it an address of its own.
- A compiled route that was given no name has a made-up one (`generated::…`). A deployed site does the same, so code must not take "has a name" to mean "was named".
- Changing configuration before an application is built does not change which routes it has.

[`tests/Feature/SuiteRouteCacheTest.php`](../tests/Feature/SuiteRouteCacheTest.php) fails when a later application is not given the compiled routes, or when those differ from what the route files declare. The framework puts the cache in place in its own `createApplication()`, so `Tests\TestCase` must not define one.

The weekly `stability` job gives the memory of each of its runs in its annotations.

## Running the suite on a later date

A test with a date written into it passes until that date and then fails, on every branch at once. A Tebex test did from 6 December 2026. Setting the clock to a later day finds such a test before that day comes:

```powershell
$env:SHIFT_CLOCK_TO = '2027-06-01 12:00:00'
vendor/bin/phpunit --bootstrap tests/Support/shift-the-clock.php
```

Without `SHIFT_CLOCK_TO` the bootstrap does nothing. The weekly `later` job in the `stability` workflow runs the suite this way for a day six months away and a day fourteen months away. A test that fails there fails for every contributor from that day on, so give it a date of its own: `travelTo()` before the test creates anything, so that the rows it makes and the dates it writes agree.

[`tests/Support/shift-the-clock.php`](../tests/Support/shift-the-clock.php) does two things:

- Carbon's `now()` starts at the given moment and keeps running. A frozen clock is no help: a lock waited for with `block()` waits for a deadline on the clock, never reaches it, and the run hangs (the first version of this did, for eight hours).
- `time()`, `date()`, `gmdate()` and `strtotime()` follow it in the tests, in `app/`, in `database/` and in the Discord package. They read the PHP clock, not Carbon's, so a test that signs a Stripe webhook with `time()` would otherwise be 14 days away from an app that checks it with `now()` and get a 400.

A test that travels to a date of its own freezes the clock there, as it always does. Laravel clears the clock after every test, so it is moved again before the next.

What it cannot move is the clock of the database, the modification time of a file, calls inside the framework and other packages, and a compiled Blade view. A test that fails only on a later date may have compared one of those with a moved one; look at what it compared before changing the date it uses. `BrandedMailTest` is the one case so far: the email footer prints the year with `date()` from a view, so the test asks for the same function with a leading backslash.

[`tests/Feature/ShiftedClockTest.php`](../tests/Feature/ShiftedClockTest.php) runs a small PHPUnit of its own over `tests/Fixtures/ShiftedClock/ClockProbeTest.php`, with a date and without, and fails when a clock does not follow, when the clock stops, or when it is not put back after a test clears it.

## Tools used

[Laravel](https://laravel.com/docs/13.x), [Vue](https://vuejs.org/guide/quick-start.html), [Inertia](https://inertiajs.com/docs/v3/getting-started/index), the [Vue starter kit](https://laravel.com/docs/13.x/starter-kits#vue), [Tailwind CSS](https://tailwindcss.com/docs), [shadcn-vue](https://www.shadcn-vue.com/), [Lucide icons](https://lucide.dev/icons/), [Vue Sonner](https://vue-sonner.vercel.app/), [Tiptap](https://tiptap.dev/docs/editor/getting-started/install/vue3) and the [Stripe CLI](https://docs.stripe.com/stripe-cli).
