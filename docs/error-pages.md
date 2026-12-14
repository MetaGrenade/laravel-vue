# Error pages

What somebody sees when the server refuses what they asked for: a page that is not there, one their account cannot open, a server that failed, a request that came too often, a session that ended. Roadmap section 5.1 asked for branded pages; this is how they work.

There are two kinds of page, and which one a request gets depends on how it was made.

| How it was asked | What comes back |
|---|---|
| A full page load (typing an address, a link from another site, a reload) | The standalone page, `resources/views/errors/minimal.blade.php`. No JavaScript, no layout, the indigo and gold plate. |
| A visit inside the app, asking for a page (a link, the back button, `router.visit`) | The `Error` page (`resources/js/pages/Error.vue`), in the app's own layout, with the status in the response. |
| A visit inside the app, doing something (a form, a button) | The page the person was on, with the message as an error on it, shown as a toast. What they typed stays where it was. |
| A request for JSON, an API client | Laravel's JSON error, as before. |

The Inertia client cannot show the standalone page as a page: when a visit is answered with a page that is not an Inertia response it puts it in a dialog, with an iframe, over the page the person was on. That is what an error looked like before; it is what you still get for a status this app has no words for (below).

## Which statuses

`App\Support\Errors\ErrorPages::STATUSES`: 401, 402, 403, 404, 419, 429, 500 and 503. They are the ones that have words in `lang/en/errors.php`, and a test fails when a status is added to the list without them. Anything else (405, 418 and so on) is left as it was for a visit inside the app; a full page load of one has its own page, [below](#a-status-with-no-view-of-its-own). A 413 is not in the list because it is answered before the site starts: [below](#a-request-that-was-too-large).

A 500 while `APP_DEBUG` is on is also left as it was: it is Laravel's own page with the exception on it, which is what a developer came for. With debugging off, the page says only that something went wrong. What went wrong is in the log, never on the page.

## A visit that asks for a page

The answer is an Inertia response for the `Error` page with the real status (404, 500...), so the address bar shows the address that failed, the back button goes back, and a reload loads the standalone page for the same status.

The page is built through `HandleInertiaRequests`, whether or not the request got as far as that middleware before it failed. Route model binding (`SubstituteBindings`) and the session, CSRF and ban checks run before it, so a 404 for a bound record would otherwise have no shared data: no signed-in member, no translations, no routes, and the layout would break. (A record that a controller looks up itself fails after the middleware, and the data is there already; running it again costs a few queries on a page that is an error.)

It shows:

- the status, and one line about the page (`errors.hints.<status>`);
- under it, for a 403, the message that was given to `abort(403, '...')`: a ban's reason, "Your account does not include this", why a review cannot be written. A message from a policy and one on any other status are not shown. Only a message somebody wrote for the person who is refused is meant to be read;
- under it, for a 429 or 503, when to try again, from the `Retry-After` header ("Try again in 45 seconds", "Try again in 3 minutes");
- Try again (a reload) when trying again may work (429, 500, 503), Go back, and Go to the homepage.

`Retry-After` and the `X-RateLimit-*` headers are kept on the response.

### When the page cannot be given

The visit is answered with `Inertia::location()`: the browser loads the address itself, and gets the standalone page. That happens when

- no session was started, so the shared data does not exist: an address no route has (the web middleware never ran for it) or a request that failed before it. This is not reported as a failure;
- building the page failed (the database is down, a shared prop throws). This is reported, and the visit falls back instead of becoming a second error on top of the first;
- the person's tab is from before a deploy (its asset version is not the server's). The same happens for every visit then, and is what the Inertia middleware always does.

The cost is a second request to the failing address, from people who clicked a link, never from crawlers (they do not send the Inertia header).

Maintenance mode answers a visit the same way: `EnsureSiteIsAvailable` returns a page rather than throwing, so it is told to load an address in full and the maintenance page is shown as a page, not as a dialog over the one before. For an action (a form, a button) the address is the page it was made from, not the address of the action: many of those are POST only, and loading one in full is refused as the wrong method (405) before maintenance mode is asked.

## A visit that does something

A form or a button that is refused must not replace the page with an error page: what somebody typed would be lost, and they would have to find their way back. The response is a redirect back to the page they were on (303, whatever the method, so the client asks for it again with GET rather than repeating a DELETE) with the message as an error on the page, under the key `refused` (`ErrorPages::REFUSED`), and the app shows it as a toast (`resources/js/lib/flashToast.ts`, on Inertia's `error` event). A toast needs a toast area on the page: `AppLayout` and `AuthLayout` each have one, and a new layout needs one too.

The message is an error, and not a flash message, on purpose. This is what keeps the visit from counting as a success. The Inertia client calls a visit's `onSuccess` when the page it gets back has no errors, and the callers that clear the reply that was typed, delete its saved draft or close a dialog do it there: a throttled reply or a failed one would lose what this exists to keep. With an error on the page the visit is what a form with mistakes is: `onError` runs, `onSuccess` does not, and the form keeps what it had. A form that lists its errors lists this one too, and one that does not is not affected (the key matches no field). A flash message would also be a `success` event for the toast, so the toast is made from the error instead.

What looks at the answer after the refusal is made sees a redirect. The audit log is told the status it had (`ErrorPages::statusOf()`, read by `AuditAdminActions`), so a request an editor was not allowed to make is still a *denied* entry with status 403, and not a failed one with 303. Nothing else that reads a status applies to a visit inside the app: the usage meter and the token activity log are on API routes, which never send the Inertia header.

What the notice says:

| Status | Notice |
|---|---|
| 403 with a message given to `abort()` | That message |
| 401, 402, 403, 404, 419, 429, 500, 503 | `errors.actions.<status>`, for example "That is no longer there. It may have been removed." |

If the page they are sent back to fails too (the thread was deleted, so its page is a 404), that visit is a visit that asks for a page and shows the Error page, and the notice is still in its `errors`, so it is still shown as a toast.

Anything flashed beside the errors (`->with('error', ...)->withErrors(...)`) is shown as a toast by the same handler, since the client does not count that answer as a success either. A read-only view's refusal does this ([impersonation.md](impersonation.md)), and so does an upload where some files were taken and others were not.

A page that puts its own errors in a toast should leave out what the app already shows, or the person reads it twice: `shownByTheApp(errors)` in `flashToast.ts` says when to. A button, which has no field to show an error under, passes the errors of its visit to `toastRefusal(errors, fallback)` from `onError`: it says the first message the server gave (`user`, `post_id`), unless the app shows it already, and `fallback` if there is none. A button with no `onError` says nothing when the server refuses it with an error of its own, such as ignoring a member who has become a moderator since the page was drawn.

The `flash` prop is sent with every answer, a visit for a part of a page (`only`) too (`Inertia::always()` in `HandleInertiaRequests`). The client keeps whatever a part-page answer does not mention, so without this an old message would be shown again by each such answer.

A form with mistakes is not an error: validation answers with a redirect and the errors, as before. And when there is no session (an action at an address no route has) there is nowhere to leave a notice, so the answer is left as it was.

## A status with no view of its own

Laravel has a view for 401, 402, 403, 404, 419, 429, 500 and 503. For any other status it falls back to `errors::4xx` or `errors::5xx`, and if there is none, to Symfony's last resort: an unstyled "Oops! An Error Occurred", with "Something is broken. Please let us know what you were doing when this error occurred", no way back to the site and a heading that blames it. A link in an email to a data export that has since expired (410), a bookmark of an address that only takes a form (405, `/logout` typed in the address bar) and a request the server cannot read (400) all got it.

`resources/views/errors/4xx.blade.php` and `5xx.blade.php` are those fallbacks, and both are `status.blade.php`: the standalone page, with the status as its code, the status's own name as the `<title>` ("Gone", "Method Not Allowed"), the hint `errors.hints.<status>` as its heading, and the way home. `errors.hints.default` ("Go back and try again.") is the heading for a status that has no hint of its own; 400, 405, 410 and 413 have one.

Under the heading goes the explanation the code that refused gave, `abort(410, 'This copy of your data has expired. Request a new one on the Privacy settings page.')`, and only that: a message that came from the framework (`The GET method is not supported for route logout. Supported methods: POST.`, `Invalid Host header`) is for a developer and is left out. The rule is that the exception is a plain `HttpException`, which is what `abort()` throws for a status that has no exception class of its own. The headers of the exception (`Allow` on a 405) are kept.

A visit inside the app that gets one of these is still answered as before: the Inertia client puts the framework's page in a dialog, which is what [what is not covered](#what-is-not-covered) says. Every link to a download in the app is a plain link, so the person is on the standalone page.

## A link that has expired

A link that was signed for somebody (`URL::temporarySignedRoute`) is checked by the `signed` middleware, which refuses one that has run out or been changed with a 403 and "Invalid signature.". The page for a 403 puts that under "Your account cannot open this page.", which is not what happened: the account is fine, the link is what has to be replaced. Three links in the app run out: the one in the email that confirms an address (an hour, the framework's own default: `auth.verification.expire` is not set in `config/auth.php`), the one to a data export (30 minutes, `DataExport::DOWNLOAD_TTL_MINUTES`) and the one to a purchased file that the order page makes each time it is opened (30 minutes, `commerce.downloads.link_minutes`).

- **The link that confirms an address** goes to the page that sends a new one (`/verify-email`) with a banner above its button: "That link has expired or is not valid. Send yourself a new one below." (`ErrorPages::expiredVerificationLink()`, registered with `$exceptions->render()` in `bootstrap/app.php`, for the route `verification.verify` only; the banner is the `verification-link-expired` status of `VerifyEmail.vue`). A member who is confirmed already is sent on to the dashboard without a word, and a client that asks for JSON still gets its 403. The link of another member is a different refusal ("This action is unauthorized.") and is left as it was.
- **Every other link** gets the page for a 403 with the heading `errors.hints.link` ("This link has expired or has been changed.") and the line `errors.details.link` ("Ask for a new link, or open the page it came from again.") in place of the status's words and the framework's. The status stays 403, so the audit log still records it as a refusal. `ErrorPages::isBrokenLink()` says which exception it is (`InvalidSignatureException`), and `ErrorPages::hintKey()` is read by the Error page and by the standalone page.

### The link that resets a password

The link in the reset email is not a signed route (the token is checked against the `password_reset_tokens` table when the new password is sent), so `signed` never refuses it, and the page opens whatever the token is. What fails is the form: a link that was used already, one that ran out (an hour, `auth.passwords.users.expire`), one that was changed, and one whose address has no account were all "This password reset token is invalid." under the email box (which cannot be edited), or, for an address that nobody has, "We can't find a user with that email address." That second sentence told anybody who posted to `/reset-password` whether an account exists.

`NewPasswordController` now answers all of them with one error under `token`, `passwords.token` ("This reset link has expired or has already been used. Ask for a new one."), and `ResetPassword.vue` shows it as an alert above the form with a link to the page that sends a new one ("Ask for a new link"). A password that is refused (too short, not confirmed) is still an error on its own field and does not spend the link.

### The page of an order

`/checkout/complete/{order}` opens for the signed link in the order's emails and on the way back from paying (a guest has nothing else; the link has no end time), and for the signed-in owner. It does not use the `signed` middleware, because the owner needs no signature, so `CheckoutController::complete()` checks both and tells three refusals apart, each with the words that fit it:

| Who asks | Answer |
| --- | --- |
| A link that came with a signature that does not hold (cut short in a message, changed, the id of another order swapped in), whoever opens it | The page for a broken link above: 403, "This link has expired or has been changed." (the action throws `InvalidSignatureException`, as the `signed` middleware would) |
| Nobody signed in, and no signature at all (a tab left open past the end of the session, the address from the order list, typed by hand) | A redirect to the sign-in page, which brings them back to the order afterwards. It may be the buyer's own page, and "Your account cannot open this page." is a strange thing to say to somebody who has no account in this browser |
| Somebody signed in who does not own the order, with no valid signature | 403 "Your account cannot open this page.", which is true |

An order that does not exist is a 404 for everybody, so the address says nothing about which orders there are. `tests/Feature/Commerce/OrderLinkThatNoLongerWorksTest.php` has each row (and signing in as the buyer, and as someone else); the smoke suite orders a free product as a guest and opens the page without its signature and with a cut-short one.

## Adding a status, or changing the words

1. Add the status to `ErrorPages::STATUSES`.
2. Add `errors.hints.<status>` (the page) and `errors.actions.<status>` (the notice) to every `lang/<locale>/errors.php`. `ErrorPagesTest` fails until both exist, and `php artisan lang:check` finds a locale that is missing one.

The words are Laravel translations, not part of the front-end groups in `config/i18n.php`, so they are not sent with every page: the `Error` page is handed the strings it shows. The standalone page reads the same `errors.hints.*` and `errors.home`.

## A request that was too large

PHP refuses a request that is larger than `post_max_size` (and a web server one that is larger than its own limit, `client_max_body_size` in nginx) with a 413 before the site has started. There is no session yet, so no notice can be flashed, and the answer is a page of the framework's or the server's own, which the Inertia client would put in a dialog over the form: an unstyled "Oops! An Error Occurred", with nothing in it the person could use and no sign that it was a file that was too large.

`resources/js/lib/flashToast.ts` listens for it in the browser (Inertia's `httpException` event, for the status 413 and no other), cancels the dialog and says, in a notice, what `ui.upload.too_large` says: "That was too large for this server to take. Send a smaller file, or fewer files at once, and try again." The form is left as it was, with what was typed in it, and can be sent again. The words are in the shared `ui` group because they have to be on the page already when the request fails. The same goes for a 413 that the web server itself sends.

A file that is over `upload_max_filesize` but a request that is under `post_max_size` is a different case: PHP drops the file and the request reaches the site, whose own validation says so under the field ("File 1 did not upload. It may be larger than this server takes: try a smaller file."). Both limits have to allow what the site accepts ([deployment](deployment.md), [the installer's check](install.md)).

## What is not covered

- A request that no route matches and is not a GET (a POST to a wrong address, a 405), and a 410 or 400 for a visit inside the app, are left as they were, so the Inertia client shows its dialog. Nothing in the app sends one: the links that can be answered with a 410 (a data export, a purchased file) are plain links, and a full page load of any of them gets [the standalone page](#a-status-with-no-view-of-its-own).
- Statuses that proxies and web servers produce (502, 504) never reach Laravel, so they are the server's own pages, and the Inertia client shows them in its dialog. A 413 is the exception, in the browser ([above](#a-request-that-was-too-large)).
- The standalone page has the plate artwork; the `Error` page is the plain layout. If the two should match, restyle `Error.vue`.
- The `<title>` of the standalone page ("Not Found") and the `abort()` explanation of a 403 are not in `lang/en/errors.php`: the first is Laravel's own sentence, looked up by its English text in `lang/<code>.json`, which `lang:check` does not read ([i18n.md](i18n.md#what-is-translated-today)), and the second is whatever the code that refused gave.

## Tests

The notice for a 413 is a browser test, because it is made in the browser: the smoke suite sends 3 MB to a site whose PHP takes 2 MB a request (`tests/e2e/serve.mjs` sets both limits, so it is the same on every machine) and looks for the notice, no dialog and the typed reply still in its box; a second test answers the same request with a 418 and looks for the dialog and no "too large" ([smoke suite](e2e-tests.md)).

`tests/Feature/OtherStatusPagesTest.php`: the page for an expired data export (410, with what to do), for an address that only takes a form (405, with its `Allow` header and without the framework's sentence), for the words of an `abort()` against a framework message, for a status that has no words (418, 502), the status as the code of the page, and JSON staying JSON.

`tests/Feature/ExpiredLinksTest.php`: the expired and the changed link that confirms an address (the redirect and the status it carries, a confirmed member told nothing, a good link still confirming, the link of another member, JSON), any other link on the standalone page and on the Error page (the data export link stands for them), and a refusal that is not a link keeping its words. The smoke suite has the whole path in a browser ([e2e-tests.md](e2e-tests.md)). `tests/Feature/Auth/ResetLinkThatNoLongerWorksTest.php` is the same for the reset link: used again, ran out, changed, an address nobody has (the same answer as a wrong token), a refused password that keeps the link, and a good link still resetting.

`tests/Feature/ErrorPagesTest.php`: the Error page for each case above on routes that fail on purpose and on the real ones (a missing blog post, a refused ACP page), the notice for each method, the debug exception, the fallbacks and the reporting, the standalone page and JSON staying as they were, and maintenance mode. `tests/Feature/Audit/AuditLogTest.php` has the refusal that is recorded as denied.

The client's part is small: `flashToast.ts` shows `errors.refused` as a toast on Inertia's `error` event, and everything else is what Inertia does for a form with mistakes, so the server tests check that the page it goes back to carries the error (`props.errors.refused`) and no success flash. A server test cannot tell whether a message reaches the screen, so the browser tests ([e2e-tests.md](e2e-tests.md)) do that for a refusal on a sign-in page, for a read-only view's refusal, and for a message that must be shown once. `tests/Feature/FlashMessagesTest.php` has the `flash` prop going with a part of a page.
