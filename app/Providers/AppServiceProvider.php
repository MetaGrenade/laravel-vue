<?php

namespace App\Providers;

use App\Models\Address;
use App\Models\Blog;
use App\Models\BlogComment;
use App\Models\DownloadGrant;
use App\Models\ForumBoard;
use App\Models\ForumCategory;
use App\Models\ForumPost;
use App\Models\ForumPrefix;
use App\Models\ForumThread;
use App\Models\Order;
use App\Models\PersonalAccessToken;
use App\Models\Product;
use App\Models\SupportTicket;
use App\Models\SupportTicketMessageAttachment;
use App\Models\User;
use App\Observers\ForumIndexCacheObserver;
use App\Observers\SearchIndexObserver;
use App\Payments\PaymentManager;
use App\Payments\Stripe\CashierStripeGateway;
use App\Payments\Stripe\StripeGateway;
use App\Payments\Stripe\StripeHttp;
use App\Payments\Tebex\TebexStoreProfile;
use App\Policies\AddressPolicy;
use App\Policies\BlogCommentPolicy;
use App\Policies\BlogPolicy;
use App\Policies\ForumPostPolicy;
use App\Policies\OrderPolicy;
use App\Policies\ProductPolicy;
use App\Policies\SupportTicketMessageAttachmentPolicy;
use App\Policies\SupportTicketPolicy;
use App\Support\Api\ApiKeys;
use App\Support\Audit\Audit;
use App\Support\Audit\AuditObserver;
use App\Support\Billing\SubscriptionManager;
use App\Support\Frontend\StaffAreaVite;
use App\Support\Members\EmailIgnoringCaseUserProvider;
use App\Support\Search\MeilisearchCircuitBreaker;
use App\Support\Search\MeilisearchHttp;
use App\Support\Search\SearchHealth;
use App\Support\Search\SearchTasks;
use App\Support\Security\DebugMode;
use App\Support\Security\EmailChange;
use App\Support\Security\HtmlSanitizer;
use App\Support\Security\SignInMethods;
use App\Support\Seo\Seo;
use App\Support\Settings\SettingsSnapshot;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Foundation\Vite;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Laravel\Cashier\Cashier;
use Laravel\Sanctum\Sanctum;
use Meilisearch\Client as MeilisearchClient;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Before Cashier boots and registers them: the site has its own Stripe webhook and keeps only Cashier's payment page
        // (routes/cashier.php).
        Cashier::ignoreRoutes();

        // A worker that serves many requests (Octane) or many jobs (queue:work) builds a `singleton` once and keeps it. These two hold
        // nothing that belongs to a request, so that is safe. Anything that holds the container, the session or a value read from the
        // database is `scoped` instead (docs/octane.md); tests/Unit/OctaneSafetyTest.php fails on a new one that is not listed.
        $this->app->singleton(SubscriptionManager::class);
        $this->app->singleton(HtmlSanitizer::class);
        $this->app->scoped(PaymentManager::class);
        $this->app->scoped(TebexStoreProfile::class);
        $this->app->bind(StripeGateway::class, CashierStripeGateway::class);
        $this->app->scoped(Seo::class);
        $this->app->scoped(Audit::class);
        $this->app->scoped(SettingsSnapshot::class);
        // The framework binds Vite as a singleton. This one is told for each request whether to leave the staff area out of what it
        // fetches in the background (PrefetchAssetsForMembers), so it is rebuilt for each request.
        $this->app->scoped(Vite::class, StaffAreaVite::class);
        // Scout's own client has no limit on how long it waits, so a Meilisearch that says nothing holds the request that searched for
        // ever and the circuit breaker never gets a failure to open on. This one is Scout's (same host, key and agent) with limits
        // (MeilisearchHttp). `scoped`, like the rest that is built from settings: nothing in it belongs to a request, and it costs nothing
        // to build (no connection is made until a call is).
        $this->app->scoped(MeilisearchClient::class, fn () => MeilisearchHttp::client());
        // The health check gives up on a silent Meilisearch sooner (SEARCH_HEALTH_TIMEOUT, 3 seconds) than the client Scout uses does.
        $this->app->bind(SearchHealth::class, fn ($app) => new SearchHealth(SearchHealth::clientFromConfig(), $app->make(MeilisearchCircuitBreaker::class)));
        $this->app->bind(SearchTasks::class, fn () => new SearchTasks(SearchHealth::clientFromConfig()));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // MySQL's time zone is set where the connection is made (`timezone` in config/database.php), so it is set again whenever a
        // long-lived worker reconnects. It used to be a statement here, which runs once for a process and not for its next connection.

        // The user provider that finds an account by its address whatever the case (`providers.users.driver` in config/auth.php).
        Auth::provider('eloquent-ignoring-case', fn ($app, array $config) => new EmailIgnoringCaseUserProvider($app['hash'], $config['model']));

        // `php artisan about` fails a line when a live site runs with APP_DEBUG on (the site still starts).
        if ($this->app->runningInConsole()) {
            DebugMode::addToAbout();
        }

        Gate::policy(ForumPost::class, ForumPostPolicy::class);
        Gate::policy(Blog::class, BlogPolicy::class);
        Gate::policy(BlogComment::class, BlogCommentPolicy::class);
        Gate::policy(Order::class, OrderPolicy::class);
        Gate::policy(Product::class, ProductPolicy::class);
        Gate::policy(SupportTicket::class, SupportTicketPolicy::class);
        Gate::policy(Address::class, AddressPolicy::class);
        Gate::policy(SupportTicketMessageAttachment::class, SupportTicketMessageAttachmentPolicy::class);

        Gate::before(function ($user) {
            return $user->hasRole('admin') ? true : null;
        });

        // The tag and category lists are also the pickers on a post, so writing one may load them.
        Gate::define('blogs.acp.catalogue', function (User $user): bool {
            return $user->canAny([
                'blogs.acp.view',
                'blogs.acp.create',
                'blogs.acp.edit',
            ]);
        });

        // Category lists and the member search are opened while creating or editing a ticket or an FAQ.
        Gate::define('support.acp.write', function (User $user): bool {
            return $user->canAny([
                'support.acp.create',
                'support.acp.edit',
            ]);
        });

        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);

        // Sanctum turns a key away once it has expired but knows nothing of `revoked_at`, so without this a revoked key kept working.
        Sanctum::authenticateAccessTokensUsing(fn (PersonalAccessToken $key, bool $valid): bool => $valid && ! $key->isRevoked());

        $this->configureDefaults();
        $this->configureRateLimiting();

        // A call to Stripe that never comes back is cut off after STRIPE_TIMEOUT seconds, not the library's 80.
        StripeHttp::configure();

        RateLimiter::for('blog-comments', function ($request) {
            $attempts = (int) config('rate-limits.blog_comments_per_minute', 5);

            return Limit::perMinute($attempts)->by(optional($request->user())->id ?? $request->ip());
        });

        // What changes while an admin request is open is written into its audit entry (see docs/audit-log.md).
        foreach (array_keys((array) config('audit.models', [])) as $model) {
            if (is_a($model, Model::class, true)) {
                $model::observe(AuditObserver::class);
            }
        }

        $cacheObserver = $this->app->make(ForumIndexCacheObserver::class);

        ForumCategory::observe($cacheObserver);
        ForumBoard::observe($cacheObserver);
        ForumThread::observe($cacheObserver);
        ForumPost::observe($cacheObserver);
        ForumPrefix::observe($cacheObserver);

        ForumPost::observe(SearchIndexObserver::class);

        // A setting written in a transaction that is rolled back must not stay in what this request has read of the settings.
        // Resolved when it runs, from whichever container is serving the request: `$this->app` is the one this provider was booted in,
        // and Octane serves each request from a copy of it, so the snapshot forgotten here would not be the request's own.
        Event::listen(TransactionRolledBack::class, fn () => app(SettingsSnapshot::class)->forget());
    }

    /**
     * Safer defaults: stricter passwords and no destructive commands in
     * production, and N+1 query warnings during local development. Asset
     * prefetching for faster client-side navigation is per request, and for
     * signed-in users only (PrefetchAssetsForMembers).
     */
    protected function configureDefaults(): void
    {
        $production = $this->app->isProduction();

        DB::prohibitDestructiveCommands($production);

        Password::defaults(fn () => $production
            ? Password::min(12)->letters()->mixedCase()->numbers()->uncompromised()
            : Password::min(8));

        Model::preventLazyLoading($this->app->isLocal());
        Model::handleLazyLoadingViolationUsing(function ($model, string $relation) {
            Log::warning(sprintf('N+1 query: lazy loading [%s] on model [%s].', $relation, $model::class));
        });

        if (config('app.force_https')) {
            URL::forceHttps();
        }
    }

    /**
     * Named rate limiters, for the web endpoints and for the API (a key has limits of its own as well: `token.throttle`).
     *
     * A route is always throttled by one of these names and never by bare numbers (`throttle:20,1`): Laravel keys a limit written
     * with numbers by the account alone, so every such limit in the application would be one count, and a route with two would
     * count each request twice. The limiter's name is part of its key, so each name below is a count of its own.
     * RouteThrottlesTest fails for a route that is throttled by numbers or by a name that is not here.
     */
    protected function configureRateLimiting(): void
    {
        $byUserOrIp = fn (Request $request) => $request->user()?->getAuthIdentifier() ?? $request->ip();

        // The API's numbers are in config/rate-limits.php, read when a request arrives so that a test can lower them.
        $api = fn (string $area) => fn (Request $request) => Limit::perMinute((int) config("rate-limits.api.{$area}"))->by((string) $byUserOrIp($request));

        RateLimiter::for('api-blog', $api('blog'));
        RateLimiter::for('api-polls', $api('polls'));
        RateLimiter::for('api-forum-write', $api('forum_write'));
        RateLimiter::for('api-forum-moderate', $api('forum_moderate'));
        RateLimiter::for('api-support', $api('support'));
        RateLimiter::for('api-support-write', $api('support_write'));
        RateLimiter::for('api-support-read', $api('support_read'));
        RateLimiter::for('api-support-rating', $api('support_rating'));

        // Actions that call another service or send an email, so a few a minute is plenty.
        RateLimiter::for('tebex-test', fn (Request $request) => Limit::perMinute(10)->by((string) $byUserOrIp($request)));
        RateLimiter::for('tebex-sync', fn (Request $request) => Limit::perMinute(6)->by((string) $byUserOrIp($request)));
        RateLimiter::for('email-verification', fn (Request $request) => Limit::perMinute(6)->by((string) $byUserOrIp($request)));
        RateLimiter::for('retry-payment', fn (Request $request) => Limit::perMinute(6)->by((string) $byUserOrIp($request)));

        // The email a request names, in lower case, for a limiter's key. Limiters run before validation does, so it may not be text
        // (email[]=x): that is the form's validation error to give, and all such requests share one bucket (the empty email).
        $emailOf = function (Request $request): string {
            $email = $request->input('email');

            return is_string($email) ? Str::lower($email) : '';
        };

        // Account creation and password reset emails.
        RateLimiter::for('auth', fn (Request $request) => [
            Limit::perMinute(5)->by('auth:'.$request->ip().'|'.$emailOf($request)),
            Limit::perMinute(20)->by('auth-ip:'.$request->ip()),
        ]);

        // One-time codes must not be brute-forceable.
        RateLimiter::for('two-factor', fn (Request $request) => [
            Limit::perMinute(5)->by('2fa:'.$request->session()->get('two_factor:id', $request->ip())),
            Limit::perMinute(10)->by('2fa-ip:'.$request->ip()),
        ]);

        RateLimiter::for('confirm-password', fn (Request $request) => Limit::perMinute(5)->by('confirm:'.$byUserOrIp($request)));

        // Routes that check the CURRENT password of someone who is already signed in (changing it, signing the other browsers out,
        // changing the email address, deleting the account, making or rotating an API key): a session that was stolen must not be a place
        // to guess it from. One count for all of them, so using another of them is not another five guesses, and one of its own, so they
        // do not use up the confirm page's. A save of the profile that leaves the email address alone, and a key made or an account
        // deleted by a member whose address the site made up, ask for no password, so they are not guesses and are not counted.
        // Signing the other browsers out stays counted for those members too: every press hashes a password.
        RateLimiter::for('current-password', function (Request $request) use ($byUserOrIp) {
            $user = $request->user();

            if ($request->routeIs('profile.update') && $user instanceof User && ! EmailChange::needsPassword($user, $request->input('email'))) {
                return Limit::none();
            }

            if ($request->routeIs('settings.api-keys.store', 'settings.api-keys.rotate') && ! ApiKeys::asksForPassword($user)) {
                return Limit::none();
            }

            if ($request->routeIs('profile.destroy') && $user instanceof User && ! SignInMethods::canBeAskedForPassword($user)) {
                return Limit::none();
            }

            return Limit::perMinute(5)->by('current-password:'.$byUserOrIp($request));
        });

        // Posting community content (threads, replies, tickets, messages).
        RateLimiter::for('content', fn (Request $request) => [
            Limit::perMinute(10)->by('content:'.$byUserOrIp($request)),
            Limit::perHour(120)->by('content-hourly:'.$byUserOrIp($request)),
        ]);

        // Reports, reactions, subscriptions and other lightweight interactions.
        RateLimiter::for('interactions', fn (Request $request) => Limit::perMinute(30)->by('interact:'.$byUserOrIp($request)));

        // A member's picture is decoded and drawn again on the server.
        RateLimiter::for('avatars', fn (Request $request) => Limit::perMinute(10)->by('avatars:'.$byUserOrIp($request)));

        RateLimiter::for('search', fn (Request $request) => Limit::perMinute(60)->by('search:'.$byUserOrIp($request)));

        // Each of these is a call to Stripe: starting or changing a subscription, opening the portal, cancelling or resuming one, and
        // choosing or removing a card.
        RateLimiter::for('billing', fn (Request $request) => Limit::perMinute(10)->by('billing:'.$byUserOrIp($request)));

        // Adding a card: each setup intent is a chance to find out whether a card number is good ("card testing"), and a run of them is
        // what makes Stripe look hard at the account that made them. A person adding a card needs one or two, and the pages ask for one
        // when they open, so ten a minute and sixty an hour leave room for browsing around the settings. The intent and the saving of
        // the card share it.
        RateLimiter::for('card-setup', fn (Request $request) => [
            Limit::perMinute(10)->by('card-setup:'.$byUserOrIp($request)),
            Limit::perHour(60)->by('card-setup-hourly:'.$byUserOrIp($request)),
        ]);

        // Making API keys: each one is a new credential, so a stolen session cannot be used to mint them by the hundred. A person
        // signed in is counted as themselves; one signing in over the API, as that address from that place (guessing passwords
        // there is the business of 'api-sign-in', and one address should not use up the allowance of everybody behind the same IP).
        RateLimiter::for('api-keys', function (Request $request) use ($emailOf) {
            $who = $request->user()?->getAuthIdentifier() ?? $request->ip().'|'.$emailOf($request);

            return [
                Limit::perMinute(5)->by('api-keys:'.$who),
                Limit::perHour(20)->by('api-keys-hourly:'.$who),
            ];
        });

        // Signing in over the API: every request counts, right or wrong, so one place cannot try passwords against address after
        // address (the limit above is per address). It sits after 'api-keys' on the route, so a request that address has already
        // used up is turned away first and costs the place nothing.
        RateLimiter::for('api-sign-in', fn (Request $request) => Limit::perMinute(20)->by('api-sign-in-ip:'.$request->ip()));

        // The sign-in form, the same way: LoginRequest counts wrong passwords per address and place (five, with the form's own words),
        // and this counts the place alone, every request, so one machine cannot try a password against address after address.
        RateLimiter::for('sign-in', fn (Request $request) => Limit::perMinute(max(1, (int) config('rate-limits.sign_in_per_minute', 20)))->by('sign-in-ip:'.$request->ip()));

        // A copy of a member's data reads everything they have and writes a zip that is kept until it runs out. Only one at a time
        // is taken (DataExportController); this stops a script asking again the moment each one is done.
        RateLimiter::for('data-exports', fn (Request $request) => Limit::perHour(3)->by('data-exports:'.$byUserOrIp($request)));

        // Files are big: a purchased download is limited per order and address, not just per person.
        RateLimiter::for('downloads', function (Request $request) use ($byUserOrIp) {
            $grant = $request->route('grant');
            $grant = $grant instanceof DownloadGrant ? $grant->public_id : (string) $grant;

            return Limit::perMinute(20)->by('downloads:'.$byUserOrIp($request).'|'.$grant);
        });

        // Trying discount codes: every attempt counts, right or wrong, so a code cannot be guessed.
        RateLimiter::for('coupons', fn (Request $request) => [
            Limit::perMinute(10)->by('coupons:'.$byUserOrIp($request)),
            Limit::perHour(60)->by('coupons-hourly:'.$byUserOrIp($request)),
        ]);

        // Trying promotion codes on a subscription: every attempt counts, right or wrong, and each one is a question put to Stripe.
        // It is for any request that carries a code (checking one, or starting a subscription with one, which looks it up as well),
        // and they share the allowance, so a code cannot be guessed through whichever of them is open. A request with no code is not
        // counted: that is only starting a subscription, which has its own limit.
        RateLimiter::for('promotion-codes', fn (Request $request) => filled($request->input('promotion_code')) ? [
            Limit::perMinute(10)->by('promotion-codes:'.$byUserOrIp($request)),
            Limit::perHour(60)->by('promotion-codes-hourly:'.$byUserOrIp($request)),
        ] : Limit::none());

        // The page a customer lands on after paying re-checks the payment while it is pending. It has its
        // own allowance, per order, so waiting on a slow payment never competes with starting a checkout.
        RateLimiter::for('checkout-status', function (Request $request) use ($byUserOrIp) {
            $order = $request->route('order');
            $order = $order instanceof Order ? $order->public_id : (string) $order;

            return Limit::perMinute(30)->by('checkout-status:'.$byUserOrIp($request).'|'.$order);
        });
    }
}
