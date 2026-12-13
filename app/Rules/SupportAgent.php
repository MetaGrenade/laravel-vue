<?php

namespace App\Rules;

use App\Support\SupportAgents;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * For the member a ticket, or a rule that hands tickets out, is given to: somebody who can work on tickets (SupportAgents).
 *
 * `$current` is the one who has it now, who stays as they are whatever they can do today. The edit page of a ticket sends the assignee
 * back with every save, and an agent who has since lost the permission must not make the ticket impossible to save.
 */
final class SupportAgent implements ValidationRule
{
    public function __construct(private readonly ?int $current = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        // Nothing, or something that is not an id, is for the other rules to say.
        if (! is_int($value) && ! (is_string($value) && ctype_digit($value))) {
            return;
        }

        $id = (int) $value;

        if ($id === $this->current || SupportAgents::is($id)) {
            return;
        }

        $fail('forms.support.not_an_agent')->translate();
    }
}
