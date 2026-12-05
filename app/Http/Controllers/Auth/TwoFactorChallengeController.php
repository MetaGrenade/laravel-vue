<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Commerce\GuestCarryOver;
use App\Support\Http\RequestText;
use App\Support\Security\PendingSignIn;
use App\Support\Security\TwoFactorAuthenticator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class TwoFactorChallengeController extends Controller
{
    /**
     * Wrong codes, of either kind, that one account may send in an hour. The limit on the route (five a minute) would by itself let
     * somebody who has the password try 7,200 six-digit codes a day, with three in a million right at any moment.
     */
    private const WRONG_CODES_AN_HOUR = 20;

    /**
     * Display the multi-factor authentication challenge screen.
     */
    public function create(Request $request): Response|RedirectResponse
    {
        $member = $this->memberWaiting($request);

        return $member instanceof User ? Inertia::render('auth/TwoFactorChallenge') : $member;
    }

    /**
     * Handle an incoming multi-factor authentication challenge.
     */
    public function store(Request $request): RedirectResponse
    {
        $request->validate([
            'code' => ['nullable', 'string'],
            'recovery_code' => ['nullable', 'string'],
        ]);

        $user = $this->memberWaiting($request);

        if (! $user instanceof User) {
            return $user;
        }

        $code = str(RequestText::input($request, 'code'))->trim()->value();
        $recoveryCode = Str::of(str(RequestText::input($request, 'recovery_code'))->value())
            ->upper()
            ->replace(' ', '')
            ->value();

        if ($code === '' && $recoveryCode === '') {
            throw ValidationException::withMessages([
                'code' => trans('auth.two_factor_code_required'),
            ]);
        }

        // Counted by account, so that a new session or another address brings no new tries.
        $wrongCodes = 'two-factor-wrong:'.$user->getKey();

        // Before the code is looked at: once the tries are used up, being right is no way in either.
        if (RateLimiter::tooManyAttempts($wrongCodes, self::WRONG_CODES_AN_HOUR)) {
            $minutes = max(1, (int) ceil(RateLimiter::availableIn($wrongCodes) / 60));

            throw ValidationException::withMessages([
                $code !== '' ? 'code' : 'recovery_code' => trans_choice('auth.two_factor_too_many_wrong', $minutes),
            ]);
        }

        if ($code !== '') {
            $secret = TwoFactorAuthenticator::decryptSecret($user->two_factor_secret);

            $step = $secret ? TwoFactorAuthenticator::matchingStep($secret, $code) : null;

            if ($step === null) {
                RateLimiter::hit($wrongCodes, 3600);

                throw ValidationException::withMessages([
                    'code' => trans('auth.two_factor_code_invalid'),
                ]);
            }

            if (! TwoFactorAuthenticator::claimStep($user, $step)) {
                throw ValidationException::withMessages([
                    'code' => trans('auth.two_factor_code_used'),
                ]);
            }
        } elseif (! TwoFactorAuthenticator::useRecoveryCode($user, $recoveryCode)) {
            RateLimiter::hit($wrongCodes, 3600);

            throw ValidationException::withMessages([
                'recovery_code' => trans('auth.two_factor_recovery_code_invalid'),
            ]);
        }

        $remember = PendingSignIn::wantsRemembering($request);
        PendingSignIn::forget($request);

        // The password step already moved the browser to a new session, and the shopper may have filled a cart
        // in it while the code was awaited. Signing in moves it again, so this one is noted as well.
        $carryOver = app(GuestCarryOver::class);
        $carryOver->remember($request);

        Auth::login($user, $remember);

        // Signing in is complete only now, so this is when the guest sessions' carts and orders follow.
        $carryOver->afterSignIn($user, $request);

        $request->session()->regenerate();

        return redirect()->intended(route('dashboard', absolute: false));
    }

    /**
     * The member whose sign-in is waiting for its code, or where to send a browser that has no such sign-in, or one that no longer counts.
     */
    private function memberWaiting(Request $request): User|RedirectResponse
    {
        $member = PendingSignIn::member($request);

        if (! $member || is_null($member->two_factor_confirmed_at)) {
            PendingSignIn::forget($request);

            return redirect()->route('login');
        }

        if (! PendingSignIn::passwordUnchanged($request, $member)) {
            PendingSignIn::forget($request);

            return redirect()->route('login')->withErrors(['email' => trans('auth.two_factor_sign_in_ended')]);
        }

        return $member;
    }
}
