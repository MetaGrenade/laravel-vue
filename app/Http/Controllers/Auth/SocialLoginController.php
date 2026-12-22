<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\SocialAccount;
use App\Models\User;
use App\Rules\UniqueIgnoringCase;
use App\Support\Commerce\GuestCarryOver;
use App\Support\Members\Avatars;
use App\Support\Members\EmailLookup;
use App\Support\Moderation\Moderation;
use App\Support\OAuth\Exceptions\OAuthException;
use App\Support\OAuth\OAuthManager;
use App\Support\OAuth\OAuthProviders;
use App\Support\OAuth\OAuthUser;
use App\Support\OAuth\ProviderRegistry;
use App\Support\Security\PendingSignIn;
use App\Support\Security\SignInMethods;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class SocialLoginController extends Controller
{
    public function __construct(protected OAuthManager $manager) {}

    /**
     * Redirect the user to the OAuth provider.
     */
    public function redirect(Request $request, string $provider): RedirectResponse
    {
        $provider = strtolower($provider);
        $this->ensureProvider($provider);

        if ($request->user()) {
            $request->session()->put('oauth:link_user_id', $request->user()->getKey());
            $request->session()->put('oauth:link_redirect', route('security.edit'));
        } else {
            $request->session()->forget('oauth:link_user_id');
            $request->session()->forget('oauth:link_redirect');
        }

        return $this->manager->driver($provider)->redirect();
    }

    /**
     * Handle the provider callback.
     */
    public function callback(Request $request, string $provider): RedirectResponse
    {
        $provider = strtolower($provider);
        $this->ensureProvider($provider);

        try {
            $oauthUser = $this->manager->driver($provider)->user($request);
        } catch (OAuthException $exception) {
            return $this->handleFailure($request, $exception->getMessage());
        }

        $linkingUserId = $request->session()->pull('oauth:link_user_id');
        $linkRedirect = $request->session()->pull('oauth:link_redirect');
        $currentUser = $request->user();

        if ($linkingUserId && $currentUser && (int) $linkingUserId === $currentUser->getKey()) {
            return $this->linkAccount($currentUser, $provider, $oauthUser, $linkRedirect ?: route('security.edit'));
        }

        return $this->loginWithProvider($request, $provider, $oauthUser);
    }

    protected function linkAccount(User $user, string $provider, OAuthUser $oauthUser, string $redirect): RedirectResponse
    {
        $conflictingAccount = SocialAccount::query()
            ->where('provider', $provider)
            ->where('provider_id', $oauthUser->id)
            ->where('user_id', '!=', $user->getKey())
            ->first();

        if ($conflictingAccount) {
            return redirect($redirect)->with('status', 'social-account-conflict');
        }

        $account = $user->socialAccounts()->firstOrNew(['provider' => $provider]);
        $account->fill($this->socialAccountAttributes($oauthUser));
        $account->provider_id = $oauthUser->id;
        $account->save();

        // A member with no picture of their own is given the provider's, copied to the site (docs/members.md#pictures).
        app(Avatars::class)->copyFromProvider($user, $provider, $oauthUser->avatar);

        return redirect($redirect)->with('status', 'social-account-linked');
    }

    protected function loginWithProvider(Request $request, string $provider, OAuthUser $oauthUser): RedirectResponse
    {
        $account = SocialAccount::query()
            ->where('provider', $provider)
            ->where('provider_id', $oauthUser->id)
            ->first();

        $user = $account?->user;

        // An email address is only a way to recognise an existing account if the provider has verified that the
        // person owns it: otherwise anyone could sign in as someone else by giving a provider their address.
        if (! $user && $oauthUser->emailVerified && $oauthUser->email) {
            $user = EmailLookup::find($oauthUser->email);
        }

        if (! $user) {
            $user = $this->createUserFromProvider($provider, $oauthUser);
        }

        app(Moderation::class)->liftIfRunOut($user);

        if ($user->is_banned) {
            return redirect()->route('login')->withErrors([
                'email' => app(Moderation::class)->banMessage($user),
            ]);
        }

        if (! $account) {
            $account = new SocialAccount(['provider' => $provider]);
            $account->provider_id = $oauthUser->id;
        }

        $account->user()->associate($user);
        $account->fill($this->socialAccountAttributes($oauthUser));
        $account->save();

        // Logging in changes the browser's session, so what it did as a guest is noted first.
        app(GuestCarryOver::class)->remember($request);

        Auth::login($user);

        if ($user->two_factor_confirmed_at) {
            PendingSignIn::start($request, $user, false);

            // This browser only, as after a password (AuthenticatedSessionController::store).
            Auth::logoutCurrentDevice();

            return redirect()->route('two-factor.login');
        }

        app(GuestCarryOver::class)->afterSignIn($user, $request);

        $request->session()->regenerate();

        return redirect()->intended(route('dashboard', absolute: false));
    }

    protected function createUserFromProvider(string $provider, OAuthUser $oauthUser): User
    {
        // The provider's address is used if it is free; an address another account already has is never taken
        // over, whatever the provider says about it.
        $email = $oauthUser->email && ! UniqueIgnoringCase::taken('users', 'email', $oauthUser->email)
            ? $oauthUser->email
            : $this->placeholderEmail($provider, $oauthUser->id);

        $user = User::create([
            'nickname' => $this->generateNickname($oauthUser),
            'email' => $email,
            // Verified only if the provider vouches for the address; otherwise the person confirms it by email as usual.
            'email_verified_at' => $oauthUser->emailVerified && $email === $oauthUser->email ? now() : null,
            'password' => Hash::make(Str::random(40)),
        ]);

        // The provider's picture is copied to the site, never shown from the provider's address: a failure leaves initials.
        app(Avatars::class)->copyFromProvider($user, $provider, $oauthUser->avatar);

        event(new Registered($user));

        return $user;
    }

    protected function generateNickname(OAuthUser $oauthUser): string
    {
        $base = $oauthUser->nickname ?: $oauthUser->name ?: 'player';
        $base = Str::of($base)
            ->ascii()
            ->replaceMatches('/[^A-Za-z0-9_]+/', '')
            ->trim('_');

        if ($base->isEmpty()) {
            $base = Str::of('player');
        }

        $base = (string) $base->limit(24, '');

        $nickname = $base;
        $counter = 1;

        while (UniqueIgnoringCase::taken('users', 'nickname', $nickname)) {
            $suffix = (string) $counter++;
            $nickname = Str::limit($base.$suffix, 32, '');

            if ($counter > 50) {
                $nickname = 'player_'.Str::lower(Str::random(8));
                break;
            }
        }

        return $nickname;
    }

    protected function placeholderEmail(string $provider, string $identifier): string
    {
        $base = sprintf('%s_%s@%s', $provider, Str::lower($identifier), SignInMethods::PLACEHOLDER_DOMAIN);

        if (! User::query()->where('email', $base)->exists()) {
            return $base;
        }

        do {
            $email = sprintf('%s_%s@%s', $provider, Str::lower(Str::random(12)), SignInMethods::PLACEHOLDER_DOMAIN);
        } while (User::query()->where('email', $email)->exists());

        return $email;
    }

    /**
     * Build the social account data for storage: who the person is at the provider, and nothing that would let anyone act as them
     * there. The provider's tokens do not reach this far ({@see OAuthUser}), and its raw profile is not kept.
     *
     * A sign-in that learnt no name, address or picture at all (Steam's, when the lookup for them fails) gives nothing here, so that
     * what is already kept stays.
     *
     * @return array<string, mixed>
     */
    protected function socialAccountAttributes(OAuthUser $oauthUser): array
    {
        $attributes = [
            'name' => $oauthUser->name,
            'nickname' => $oauthUser->nickname,
            'email' => $oauthUser->email,
            'avatar' => $oauthUser->avatar,
        ];

        // Against null, not emptiness: a persona name of "0" is a name.
        return array_filter($attributes, fn (mixed $value) => $value !== null) === [] ? [] : $attributes;
    }

    protected function handleFailure(Request $request, string $message): RedirectResponse
    {
        $linkRedirect = $request->session()->pull('oauth:link_redirect');
        $linkUserId = $request->session()->pull('oauth:link_user_id');

        if ($linkRedirect && $linkUserId) {
            return redirect($linkRedirect)->with('status', 'social-account-error');
        }

        return redirect()->route('login')->withErrors([
            'email' => $message,
        ]);
    }

    protected function ensureProvider(string $provider): void
    {
        if (! ProviderRegistry::supports($provider) || ! OAuthProviders::isAvailable($provider)) {
            abort(Response::HTTP_NOT_FOUND);
        }
    }
}
