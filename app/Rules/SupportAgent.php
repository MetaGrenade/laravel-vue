<?php

namespace App\Rules;

use App\Support\SupportAgents;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * For the member a ticket, or a rule that hands tickets out, is given to, and for the members of a team: somebody who can work on tickets
 * (SupportAgents). It takes one id, or a list of them (`member_ids`), and refuses the whole list if any one in it is not an agent, under
 * the name of the field it is on, which is the one a form shows.
 *
 * `$keeping` is who has it now, who stays as they are whatever they can do today: the assignee of a ticket (its edit page sends the
 * assignee back with every save, and an agent who has since lost the permission must not make the ticket impossible to save) or the
 * members a team has (so is the team's edit page). Only what is added is looked at.
 *
 * What counts as an id is what the `integer` rule takes, by the same test (`filter_var`): "12", but also "+12", " 12", 12.0 and `true`
 * (the member 1), which the database reads as the members they spell. Anything else is left to that rule, so this one has to be
 * used with it.
 */
final class SupportAgent implements ValidationRule
{
    /** @var list<int> */
    private readonly array $keeping;

    /**
     * @param  int|list<int>|null  $keeping
     */
    public function __construct(int|array|null $keeping = null)
    {
        $this->keeping = array_map('intval', is_array($keeping) ? $keeping : ($keeping === null ? [] : [$keeping]));
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $asked = [];

        foreach (is_array($value) ? $value : [$value] as $each) {
            $id = filter_var($each, FILTER_VALIDATE_INT);

            if ($id !== false) {
                $asked[$id] = $id;
            }
        }

        $added = array_values(array_diff($asked, $this->keeping));

        if ($added === [] || count(SupportAgents::among($added)) === count($added)) {
            return;
        }

        $fail('forms.support.not_an_agent')->translate();
    }
}
