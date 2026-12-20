<?php

namespace App\Rules;

use App\Support\Security\SignInMethods;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Refuses a typed address on the domain the site makes up for a member whose provider gave none (`SignInMethods::PLACEHOLDER_DOMAIN`).
 * Such an address says its member was never shown a password, so only the site may create one. It belongs wherever somebody types
 * an account's address.
 *
 * The address an account already has is never refused: a member who signed in with Steam must be able to save their profile, and
 * staff their account, with the address unchanged.
 */
final class NotAMadeUpAddress implements ValidationRule
{
    public function __construct(private readonly ?string $keeping = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        // Whether it is a string at all is for the other rules to say.
        if (! is_string($value) || ! SignInMethods::isPlaceholderEmail($value)) {
            return;
        }

        if ($this->keeping !== null && strcasecmp($value, $this->keeping) === 0) {
            return;
        }

        $fail('forms.email.made_up')->translate(['domain' => SignInMethods::PLACEHOLDER_DOMAIN]);
    }
}
