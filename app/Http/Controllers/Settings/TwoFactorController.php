<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Http\RequestText;
use App\Support\Security\TwoFactorAuthenticator;
use Illuminate\Auth\Recaller;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use JsonException;

class TwoFactorController extends Controller
{
    /**
     * Generate and persist a new two-factor secret.
     */
    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();

        // A new secret clears the confirmation, so setting up again on top of a confirmed one would switch two-factor off without asking
        // anybody for anything. Turning it off asks for the password first (see the route), and only then can a new one be set up.
        if ($user->two_factor_confirmed_at) {
            return back()->with('status', 'two-factor-already-on');
        }

        $secret = TwoFactorAuthenticator::generateSecret();

        $user->forceFill([
            'two_factor_secret' => TwoFactorAuthenticator::encryptSecret($secret),
            'two_factor_confirmed_at' => null,
            'two_factor_recovery_codes' => null,
        ])->save();

        return back()->with('status', 'two-factor-secret-generated');
    }

    /**
     * Confirm two-factor authentication with the provided code.
     */
    public function confirm(Request $request): RedirectResponse
    {
        $request->validate([
            'code' => ['required', 'digits:6'],
        ]);

        $user = $request->user();

        if (! $user->two_factor_secret) {
            throw ValidationException::withMessages([
                'code' => __('forms.two_factor.not_started'),
            ]);
        }

        $secret = TwoFactorAuthenticator::decryptSecret($user->two_factor_secret);

        $step = $secret ? TwoFactorAuthenticator::matchingStep($secret, str(RequestText::input($request, 'code'))) : null;

        if ($step === null) {
            throw ValidationException::withMessages([
                'code' => __('forms.two_factor.code_invalid'),
            ]);
        }

        // Used up here too: the code that finishes a setup is not good for a sign-in afterwards.
        if (! TwoFactorAuthenticator::claimStep($user, $step)) {
            throw ValidationException::withMessages([
                'code' => __('forms.two_factor.code_used'),
            ]);
        }

        try {
            $recoveryCodes = TwoFactorAuthenticator::generateRecoveryCodes();
            $encryptedCodes = TwoFactorAuthenticator::encryptRecoveryCodes($recoveryCodes);

            $user->forceFill([
                'two_factor_confirmed_at' => Carbon::now(),
                'two_factor_recovery_codes' => $encryptedCodes,
            ])->save();
        } catch (JsonException) {
            throw ValidationException::withMessages([
                'code' => __('forms.two_factor.codes_failed'),
            ]);
        }

        $this->forgetOtherRememberedBrowsers($request, $user);

        // The first set is shown now, once: a page that is loaded later does not carry it (see SecurityController::edit).
        return back()->with('status', 'two-factor-confirmed')->with(TwoFactorAuthenticator::SHOW_RECOVERY_CODES, true);
    }

    /**
     * A browser that was left "remembered" would be let in with no code, so the account gets a new "remember me" token and the old
     * cookies stop working. Sessions that are open are left alone, and the browser doing this stays remembered if it was.
     */
    private function forgetOtherRememberedBrowsers(Request $request, User $user): void
    {
        /** @var SessionGuard $guard */
        $guard = Auth::guard('web');

        $cookie = $request->cookies->get($guard->getRecallerName());
        $recaller = is_string($cookie) ? new Recaller($cookie) : null;

        // Asked before the token changes: only a cookie that works now is replaced.
        $thisOneIsRemembered = $recaller !== null
            && $recaller->valid()
            && hash_equals((string) $user->getRememberToken(), $recaller->token());

        $guard->getProvider()->updateRememberToken($user, Str::random(60));

        if ($thisOneIsRemembered) {
            // The cookie SessionGuard writes at a sign-in, which it offers no way to ask for again.
            $guard->getCookieJar()->queue(
                $guard->getRecallerName(),
                $user->getAuthIdentifier().'|'.$user->getRememberToken().'|'.$guard->hashPasswordForCookie($user->getAuthPassword()),
                (int) config('auth.guards.web.remember', 576000),
            );
        }
    }

    /**
     * Disable two-factor authentication for the user.
     */
    public function destroy(Request $request): RedirectResponse
    {
        $user = $request->user();

        $user->forceFill([
            'two_factor_secret' => null,
            'two_factor_confirmed_at' => null,
            'two_factor_recovery_codes' => null,
        ])->save();

        return back()->with('status', 'two-factor-disabled');
    }
}
