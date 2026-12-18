<?php

namespace App\Rules;

use App\Models\User;
use App\Support\Security\TwoFactorAuthenticator;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\RateLimiter;

/**
 * A code that shows the member holds their second factor: the one their authenticator app shows now, or one of their recovery
 * codes. As at sign-in, a code is used once and wrong ones are counted by account, towards the same limit.
 */
class SecondFactorCode implements ValidationRule
{
    public function __construct(private readonly User $user) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $wrongCodes = TwoFactorAuthenticator::wrongCodesKey($this->user);

        // Before the code is looked at: once the tries are used up, being right is no way in either.
        if (RateLimiter::tooManyAttempts($wrongCodes, TwoFactorAuthenticator::WRONG_CODES_AN_HOUR)) {
            $fail(trans_choice('auth.two_factor_too_many_wrong', max(1, (int) ceil(RateLimiter::availableIn($wrongCodes) / 60))));

            return;
        }

        $typed = str_replace(' ', '', (string) $value);

        // Six digits are the authenticator's; anything else is taken for a recovery code.
        if (preg_match('/^\d{6}$/D', $typed) !== 1) {
            if (! TwoFactorAuthenticator::useRecoveryCode($this->user, strtoupper($typed))) {
                RateLimiter::hit($wrongCodes, 3600);
                $fail(trans('auth.two_factor_recovery_code_invalid'));
            }

            return;
        }

        $secret = TwoFactorAuthenticator::decryptSecret($this->user->two_factor_secret);
        $step = $secret ? TwoFactorAuthenticator::matchingStep($secret, $typed) : null;

        if ($step === null) {
            RateLimiter::hit($wrongCodes, 3600);
            $fail(trans('auth.two_factor_code_invalid'));
        } elseif (! TwoFactorAuthenticator::claimStep($this->user, $step)) {
            $fail(trans('auth.two_factor_code_used'));
        }
    }
}
