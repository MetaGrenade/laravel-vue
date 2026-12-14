<?php

use App\Http\Middleware\ApplyImpersonation;
use App\Http\Middleware\AuditAdminActions;
use App\Http\Middleware\EnsureEmailIsVerifiedIfRequired;
use App\Http\Middleware\EnsureEntitled;
use App\Http\Middleware\EnsureSiteIsAvailable;
use App\Http\Middleware\EnsureTokenScope;
use App\Http\Middleware\EnsureWebsiteSectionIsEnabled;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\KeepFlashForNextPage;
use App\Http\Middleware\LogTokenActivity;
use App\Http\Middleware\MeterUsage;
use App\Http\Middleware\PrefetchAssetsForMembers;
use App\Http\Middleware\PreventBannedUser;
use App\Http\Middleware\RefuseImpossibleIds;
use App\Http\Middleware\ScrubMalformedInput;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\ShareTranslationGroups;
use App\Http\Middleware\ThrottleTokenUsage;
use App\Http\Middleware\UpdateLastActivity;
use App\Jobs\AggregateSearchQueryStats;
use App\Jobs\ExpirePendingOrders;
use App\Jobs\LiftRunOutBans;
use App\Jobs\MonitorSupportTicketSlas;
use App\Jobs\PruneAuditLogs;
use App\Jobs\PruneDataExports;
use App\Jobs\PruneExpiredCacheEntries;
use App\Jobs\PruneFailedJobs;
use App\Jobs\PruneReadNotifications;
use App\Jobs\PruneSearchQueryLogs;
use App\Jobs\PruneTokenLogs;
use App\Jobs\PruneUsageEvents;
use App\Jobs\PublishDueBlogs;
use App\Jobs\SendEmailDigests;
use App\Jobs\SyncTebexCatalogue;
use App\Payments\Tebex\TebexCatalogue;
use App\Support\Errors\ErrorPages;
use App\Support\Errors\JsonErrorMessage;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Routing\Exceptions\InvalidSignatureException;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Session\Middleware\StartSession;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Middleware\RoleOrPermissionMiddleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            require __DIR__.'/../routes/cashier.php';
        },
    )
    ->withBroadcasting(__DIR__.'/../routes/channels.php')
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->encryptCookies(except: ['appearance']);

        // Before anything reads the query string or the form: bytes that are not UTF-8 cannot be put in a JSON response or an Inertia
        // page, and nothing after this would have to think about them.
        $middleware->prepend(ScrubMalformedInput::class);

        // The outermost of all (added after the line above, it runs before it). An answer that never reaches a route's own middleware
        // carries the security headers too: an address no route has, a record that is not there, a visitor sent to sign in, the
        // maintenance page.
        $middleware->prepend(SecurityHeaders::class);

        $middleware->api(
            prepend: [
                EnsureFrontendRequestsAreStateful::class,
            ],
            append: [
                PreventBannedUser::class,
                ApplyImpersonation::class,
                RefuseImpossibleIds::class,
                // A request from the site itself has the session (EnsureFrontendRequestsAreStateful).
                KeepFlashForNextPage::class,
            ]
        );

        // PreventBannedUser must run after StartSession so it can resolve the
        // session-authenticated user and invalidate their session.
        $middleware->web(
            append: [
                // A session ends when the account's password changes (see the priority list below for where it runs).
                AuthenticateSession::class,
                PreventBannedUser::class,
                EnsureSiteIsAvailable::class,
                HandleAppearance::class,
                SetLocale::class,
                HandleInertiaRequests::class,
                PrefetchAssetsForMembers::class,
                AddLinkHeadersForPreloadedAssets::class,
                UpdateLastActivity::class,
                AuditAdminActions::class,
                ApplyImpersonation::class,
                RefuseImpossibleIds::class,
                // A request that is not for a page leaves what is waiting for the next one (it runs by the priority list below).
                KeepFlashForNextPage::class,
            ]
        );

        $middleware->alias([
            'verified' => EnsureEmailIsVerifiedIfRequired::class,
            'token.throttle' => ThrottleTokenUsage::class,
            'token.activity' => LogTokenActivity::class,
            'usage' => MeterUsage::class,
            'scope' => EnsureTokenScope::class,
            'role' => RoleMiddleware::class,
            'permission' => PermissionMiddleware::class,
            'role_or_permission' => RoleOrPermissionMiddleware::class,
            'section.enabled' => EnsureWebsiteSectionIsEnabled::class,
            'entitled' => EnsureEntitled::class,
            'translations' => ShareTranslationGroups::class,
        ]);

        // The usage meter has to see a request before Laravel looks up what its address names (SubstituteBindings, which the api group
        // runs): a request for something that is not there is still a use, and an account at its limit is refused rather than told "not
        // found". It still comes after authentication, which is earlier in the list, since it needs to know whose use it is.
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: MeterUsage::class);

        // The same goes for a key's scopes, so a key that may not read tickets is told so whether or not the ticket it asked for exists,
        // and cannot find out which ticket numbers are there. Added second, it lands right after the meter.
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: EnsureTokenScope::class);

        // The audit log has to see an admin request that is refused by a route's `can:` (Authorize) or that names a record that is not
        // there (SubstituteBindings): both run before anything not in this list, so without this they would be turned away before the
        // log heard of them, and a refusal is exactly what it is for. It still comes after authentication, which is earlier in the list:
        // somebody who is not signed in is not recorded.
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: AuditAdminActions::class);

        // An address with no number where a record's number goes is "not found" before anything looks it up (a server error on
        // PostgreSQL otherwise). Added after the three above, it lands after them: they treat it as any record that is not there.
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: RefuseImpossibleIds::class);

        // A read-only view as a customer makes the request the customer's, so everything after it (the sign-in check, throttles that
        // are per person, the route bindings, the pages) sees the customer: it goes right before authentication, which is the first
        // thing that asks who is signed in. It is after the session starts, which it reads.
        $middleware->prependToPriorityList(before: AuthenticatesRequests::class, prepend: ApplyImpersonation::class);

        // A session that was started before the account's password changed is signed out (that is how changing a password, and "sign out
        // the other browsers", reach a browser that is not the one in use). It has to look at the person who is really signed in, so it
        // goes BEFORE the view as a customer: after it, the signed-in user is the customer, whose password hash the staff member's
        // session never held, and the staff member would be signed out the moment a view began. Added last, it lands right before.
        $middleware->prependToPriorityList(before: ApplyImpersonation::class, prepend: AuthenticateSession::class);

        // Right after the session starts, so that it is round everything that answers: a view as a customer turns some requests away
        // itself, and those must leave the waiting messages too.
        $middleware->appendToPriorityList(after: StartSession::class, append: KeepFlashForNextPage::class);
    })
    ->withSchedule(function (Schedule $schedule) {
        $schedule->job(new MonitorSupportTicketSlas)->everyFifteenMinutes();
        // The zip of a member's data export is deleted when its 30 minutes to download it are over (it holds everything the site keeps about them).
        $schedule->job(new PruneDataExports)->everyFifteenMinutes();
        $schedule->job(new AggregateSearchQueryStats)->dailyAt('00:30');
        $schedule->job(new PruneSearchQueryLogs)->dailyAt('01:00');
        $schedule->job(new PruneUsageEvents)->dailyAt('01:30');
        $schedule->job(new PruneAuditLogs)->dailyAt('02:00');
        // The log of requests made with an API key: every such request is a row, so it would grow for ever (30 days are kept by default).
        $schedule->job(new PruneTokenLogs)->dailyAt('02:30');
        // Password reset tokens expire after an hour but nothing deletes them (Laravel only does it when this is run): the address of a
        // member who asked and never used it, or who has since deleted their account, would stay in `password_reset_tokens` for ever.
        $schedule->command('auth:clear-resets')->dailyAt('03:00');
        // The record of a job that failed (the job and its stack trace): nothing in Laravel deletes one, so it is kept 30 days by default.
        $schedule->job(new PruneFailedJobs)->dailyAt('03:30');
        // A notification that has been read is a row nobody can see (the bell shows the ones that have not been read): kept 30 days after it was read.
        $schedule->job(new PruneReadNotifications)->dailyAt('04:00');
        // A database cache deletes a row that has run out only when its key is asked for again: every failed sign-in leaves two rows of the
        // rate limiter that are never asked for again. (Redis and files drop them by themselves; with those this finds no table to clean.)
        $schedule->job(new PruneExpiredCacheEntries)->hourly();
        // Community email that a member asked to receive once a day, instead of once per update.
        $schedule->job(new SendEmailDigests)->dailyAt('08:00');
        // A ban with an end date lifts itself when the member next tries to sign in or make a request; this is for the lists of members.
        $schedule->job(new LiftRunOutBans)->everyMinute();
        // A scheduled blog post goes live (and, with Meilisearch, into the search) when its time comes, not when somebody next opens the blog.
        $schedule->job(new PublishDueBlogs)->everyMinute();
        $schedule->job(new ExpirePendingOrders)->everyFiveMinutes();
        // Looked at every five minutes; runs when the copy of the Tebex catalogue is older than the configured interval.
        $schedule->job(new SyncTebexCatalogue)->everyFiveMinutes()->when(fn () => app(TebexCatalogue::class)->isDue());
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // A visit inside the app that is refused gets the Error page, or a notice on the page it was on (docs/error-pages.md).
        // A refusal for a client that asked for JSON never has an empty message (docs/api.md); only one callback can be registered.
        // The emailed link that confirms an address, when it has expired, goes to the page that sends a new one.
        $exceptions->render(fn (InvalidSignatureException $e, Request $request) => ErrorPages::expiredVerificationLink($request));
        $exceptions->respond(fn ($response, $e, $request) => ErrorPages::respond(JsonErrorMessage::given($response, $e), $e, $request));
    })->create();
