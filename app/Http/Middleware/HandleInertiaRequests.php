<?php

namespace App\Http\Middleware;

use App\Support\Commerce\CartManager;
use App\Support\EmailVerification;
use App\Support\Entitlements\Entitlements;
use App\Support\Impersonation\Impersonation;
use App\Support\Legal\CookieConsent;
use App\Support\Legal\LegalPages;
use App\Support\Localization\DateFormatter;
use App\Support\Localization\FrontendTranslations;
use App\Support\OAuth\OAuthProviders;
use App\Support\Routing\ZiggyRouteGroup;
use App\Support\Security\DebugMode;
use App\Support\Security\TwoFactorAuthenticator;
use App\Support\Seo\Seo;
use App\Support\WebsiteSections;
use Closure;
use Illuminate\Foundation\Inspiring;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Middleware;
use Symfony\Component\HttpFoundation\Response;
use Tighten\Ziggy\Ziggy;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * A page that carries a secret the site has just made (a new API key) is kept in the browser's history encrypted, not in the clear: the
     * browser keeps that history for the whole tab, and Back shows the page again. Said on every request, with the operator's own choice
     * (`INERTIA_ENCRYPT_HISTORY`) as the base, because the Inertia factory is built once and a worker that serves many requests would
     * otherwise keep the flag a request that needed it set. A page that builds its own secret says so in its controller.
     */
    public function handle(Request $request, Closure $next): Response
    {
        Inertia::encryptHistory(
            (bool) config('inertia.history.encrypt', false) || ($request->hasSession() && $request->session()->has('plain_text_token')),
        );

        return parent::handle($request, $next);
    }

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();
        $formatter = DateFormatter::for($user);
        $websiteSections = WebsiteSections::all();

        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'locale' => app()->getLocale(),
            'locales' => array_values((array) config('i18n.supported', ['en'])),
            // The zone every time on the page is written in (resources/js/lib/dateTime.ts): the member's saved zone. Null for a guest, and
            // for a member the site has no zone for yet, whose page uses the browser's clock and sends it to be stored (docs/i18n.md).
            'timeZone' => $user !== null && $user->timezone_source !== null ? $user->timezone : null,
            'detectTimeZone' => $user !== null && $user->timezone_source === null && ! Impersonation::isActive($request),
            // Resolved when the page is built, after the route's middleware has said which more groups its pages need.
            'translations' => fn () => FrontendTranslations::forGroups(array_values(array_unique([
                ...(array) config('i18n.shared_groups', ['ui']),
                ...ShareTranslationGroups::groups($request),
            ]))),
            'quote' => function () {
                [$message, $author] = str(Inspiring::quotes()->random())->explode('-');

                return [
                    'message' => trim($message),
                    'author' => trim($author),
                ];
            },
            // With every answer, one for a part of a page too: the browser keeps what the page was last told, so a message left out of such
            // an answer would be said again by it, and one flashed for it would never be said.
            'flash' => Inertia::always([
                'success' => $request->session()->get('success'),
                'error' => $request->session()->get('error'),
                'warning' => $request->session()->get('warning'),
                'info' => $request->session()->get('info'),
                'plain_text_token' => $request->session()->get('plain_text_token'),
            ]),
            'auth' => [
                'user' => $user ? $user->load(['roles', 'badges']) : null,
                'permissions' => $user
                    ? $user->getAllPermissions()->pluck('name')
                    : [],
                // What the user has been given by a purchase: the features that are on and the limits. For showing or
                // hiding things; the server checks again (the `entitled` middleware, `canUse()`).
                'entitlements' => fn () => $user
                    ? app(Entitlements::class)->forUser($user)->toArray()
                    : ['features' => [], 'limits' => []],
                // The site asks for a verified address and this member's is not one yet, so what they post would be refused. Hidden
                // while viewing as a customer: the link it offers is closed there.
                'verifyEmail' => fn (): bool => ! Impersonation::isActive($request) && EmailVerification::blocks($user),
                // A full set has been used down, so the signed-in member should make a new one (docs/two-factor.md).
                // Hidden while viewing as a customer: that view cannot change the codes, and it does not reveal them.
                'replaceRecoveryCodes' => function () use ($request, $user): bool {
                    if (! $user || $user->two_factor_confirmed_at === null || Impersonation::isActive($request)) {
                        return false;
                    }

                    $stored = $user->two_factor_recovery_codes;

                    return TwoFactorAuthenticator::needsNewRecoveryCodes(is_string($stored) ? $stored : null);
                },
            ],
            // Set while a staff member is viewing as this customer (docs/impersonation.md): the bar at the top of every page.
            'impersonation' => fn () => app(Impersonation::class)->banner($request),
            // APP_DEBUG on a live site: the banner across the admin area. Only ever true for staff (docs/security.md).
            'debugModeExposed' => fn (): bool => DebugMode::warns($user),
            'notifications' => fn () => $user ? (function () use ($user, $formatter) {
                // The relation is already newest first (`HasDatabaseNotifications::notifications()`); a second `latest()` repeats the
                // term in the ORDER BY, and SQLite sorts the rows for the repeat even when the index delivers them in order.
                $unreadQuery = $user->unreadNotifications();

                $unreadCount = (clone $unreadQuery)->count();

                $items = $unreadQuery
                    ->limit(10)
                    ->get()
                    ->map(function ($notification) use ($formatter) {
                        $data = $notification->data ?? [];

                        return [
                            'id' => $notification->id,
                            'type' => $notification->type,
                            'title' => $data['title'] ?? $data['thread_title'] ?? 'Notification',
                            'excerpt' => $data['excerpt'] ?? null,
                            'url' => $data['url'] ?? null,
                            'data' => $data,
                            'created_at' => $formatter->iso($notification->created_at),
                            'created_at_for_humans' => $formatter->human($notification->created_at),
                            'read_at' => $formatter->iso($notification->read_at),
                        ];
                    })
                    ->values()
                    ->all();

                return [
                    'items' => $items,
                    'unread_count' => $unreadCount,
                    'has_more' => $unreadCount > count($items),
                ];
            })() : [
                'items' => [],
                'unread_count' => 0,
                'has_more' => false,
            ],
            'ziggy' => fn () => $this->ziggy($request),
            // Rendered into <head> by Inertia's `serverHead` option (see resources/js/app.ts).
            'seoHead' => fn () => app(Seo::class)->headElements(),
            'billing' => [
                'stripeKey' => config('cashier.key'),
            ],
            'settings' => [
                'website_sections' => $websiteSections,
                'oauth_providers' => OAuthProviders::all(),
                // The names of the providers a member can sign in with now (switched on and set up), for the "Signed up with … and never
                // chose a password?" hints: none is shown on a site that offers none, and a provider the site does not offer is not named.
                'sign_in_providers' => fn () => array_map(
                    static fn (array $option): string => (string) $option['label'],
                    OAuthProviders::availableOptions(),
                ),
            ],
            'legal' => fn () => [
                'pages' => app(LegalPages::class)->publishedSlugs(),
                'consent' => CookieConsent::choice($request),
            ],
            'cart' => function () use ($request, $websiteSections) {
                if (! $websiteSections['commerce']) {
                    return null;
                }

                $cart = CartManager::forRequest($request);

                return CartManager::summary($cart);
            },
        ];
    }

    /**
     * Ziggy data for the page.
     *
     * The browser receives the route map for its group once, via the @routes
     * Blade directive, and reports that group on every Inertia request (the
     * X-Ziggy-Group header, see resources/js/lib/ziggy.ts). The map is only
     * sent again when it is needed:
     *
     * - on Inertia visits where the user's group has changed, e.g. a staff
     *   member signing in from the guest login page, or signing out;
     * - on initial page loads rendered by the SSR server.
     *
     * @return array<string, mixed>
     */
    protected function ziggy(Request $request): array
    {
        $group = ZiggyRouteGroup::for($request->user());

        $data = [
            'location' => $request->fullUrl(),
            'group' => $group,
        ];

        $needsRoutes = $request->inertia()
            ? $request->header(ZiggyRouteGroup::HEADER) !== $group
            : (bool) config('inertia.ssr.enabled');

        if (! $needsRoutes) {
            return $data;
        }

        return [...(new Ziggy($group))->toArray(), ...$data];
    }
}
