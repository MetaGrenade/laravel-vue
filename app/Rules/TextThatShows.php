<?php

namespace App\Rules;

use App\Support\Text\Visible;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * For a title, a subject or a comment that a member writes as plain text: there has to be something in it to read.
 *
 * `required` refuses what is empty once Laravel's `TrimStrings` has cut the spaces and `Str::INVISIBLE_CHARACTERS` off both ends. What
 * that list does not have still passes: a non-breaking space or an ideographic space, a text-direction mark, a tag character, a control.
 * A thread whose title is one of those is in every list and every search result with a link nobody can see to click; a comment or a
 * ticket made of them is a post with nothing in it.
 *
 * This refuses only the text that has nothing in it that shows (`Visible::nothingIn()`). A title that has a zero-width space in the
 * middle, or a stray direction mark, is a title with something to read, and stays: a paste from a web page brings those along, and the
 * person did not put them there. (A nickname is held to more: `NameThatShows`.)
 *
 * For stored HTML (a forum post, a direct message) this is the wrong rule: `strip_tags` takes `<3 you` for a tag, and a body is checked
 * after the sanitiser has made `&lt;3` of it, by `PlainText::isBlank()`.
 */
final class TextThatShows implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        // Whether it is a string at all is for the other rules to say, and an empty one is for `required`.
        if (! is_string($value) || $value === '') {
            return;
        }

        if (Visible::nothingIn($value)) {
            $fail('forms.text.shows_nothing')->translate();
        }
    }
}
