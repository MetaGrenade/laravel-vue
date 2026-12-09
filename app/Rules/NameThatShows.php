<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * For the name a member is known by (a nickname): what the name is has to be what a reader sees.
 *
 * A name is "anything up to 255 characters that nobody else has" (docs/notifications.md). Laravel's `TrimStrings` cuts the spaces and the
 * characters of `Str::INVISIBLE_CHARACTERS` (zero-width spaces and joiners, a word joiner, a byte order mark, the "blank" Hangul and Braille
 * characters) off both ends of what a form sends, and `required` refuses what is then empty. Nothing else looks at the characters: the
 * same ones in the middle of a name get through, and so does every invisible character that list does not have (the text-direction
 * marks `U+202A` to `U+202E` and `U+2066` to `U+2069`, the tag characters, the controls). So a name could be:
 *
 * - made of nothing at all (a text-direction mark or a tag character on its own): a member with no name to read, to click or to
 *   mention, in every list and on every post;
 * - another member's name with something invisible in it (`Admin` and `Ad<zero-width space>min` look the same and are two names to every
 *   database but MySQL and MariaDB, whose collation ignores the character): one passes for the other, a moderator included;
 * - a name with a text-direction mark in it (`U+202E` writes what follows backwards), which turns the line around it inside out.
 *
 * This refuses a control character, a format character (the zero-width and the direction ones are of this kind), a line or paragraph
 * separator, the few "blank" letters that are none of those, any space other than the ordinary one (`U+00A0` and `U+3000` look like a
 * space and are not one), and an ordinary space at either end or twice in a row (a page shows one space where there are two).
 *
 * The two joiners, `U+200C` and `U+200D`, are kept: Persian and several Indian scripts cannot be written without them, and an emoji such
 * as a family or a flag is made with them. They are refused where they would show nothing: at either end, doubled, next to a space, or
 * between two characters of plain ASCII. The same goes for a variation selector (the one that makes `❤` a red heart): after plain ASCII it
 * shows nothing.
 *
 * Not tried: telling letters that look alike (a Cyrillic `а` for a Latin `a`). That is a list that never ends, and a staff member's badge
 * beside the name is what tells the two apart.
 *
 * A name that a member already has is judged like a new one, the next time its form is saved: staff, and the member, are asked to give it
 * another.
 */
final class NameThatShows implements ValidationRule
{
    /** The characters that print nothing and are neither controls, format characters nor spaces (a "blank" letter, the Braille blank). */
    private const BLANK = '\x{034F}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{2800}\x{3164}\x{FFA0}';

    private const JOINERS = '\x{200C}\x{200D}';

    /** The variation selectors (`U+FE00` to `U+FE0F`, and the supplementary ones). */
    private const SELECTORS = '\x{FE00}-\x{FE0F}\x{E0100}-\x{E01EF}';

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        // Whether it is a string at all is for the other rules to say.
        if (! is_string($value) || $value === '') {
            return;
        }

        $problem = self::problem($value);

        if ($problem !== null) {
            $fail("forms.names.{$problem}")->translate();
        }
    }

    /**
     * What is wrong with the name: `invisible` (something in it prints nothing), `spacing` (a space that is not an ordinary one, or one
     * in the wrong place), or null when it is fine.
     */
    public static function problem(string $name): ?string
    {
        $joiners = self::JOINERS;
        $blank = self::BLANK;
        $selectors = self::SELECTORS;

        // Bytes that are not UTF-8 cannot be shown at all (and `preg_match` answers false for them, which is not "no match").
        if (! mb_check_encoding($name, 'UTF-8')) {
            return 'invisible';
        }

        if (preg_match("/[\\p{Cc}\\p{Zl}\\p{Zp}{$blank}]|(?![{$joiners}])\\p{Cf}/u", $name) === 1) {
            return 'invisible';
        }

        // A joiner does something between two letters of a script that uses it, or inside an emoji; at an end, twice, beside a space or
        // between two ASCII characters it does nothing and shows nothing.
        if (preg_match("/^[{$joiners}]|[{$joiners}]\$|[{$joiners}]{2}| [{$joiners}]|[{$joiners}] |[\\x00-\\x7F][{$joiners}]+[\\x00-\\x7F]/u", $name) === 1) {
            return 'invisible';
        }

        // A variation selector picks the look of the character before it (an emoji's colour picture, a rare ideograph's form). After a
        // plain ASCII character, or on its own, it picks nothing and shows nothing, except in a keycap emoji (`1`, selector, `U+20E3`).
        if (preg_match("/(?<![^\\x00-\\x7F])[{$selectors}](?!\\x{20E3})/u", $name) === 1) {
            return 'invisible';
        }

        // Any space but the ordinary one; then the ordinary one at either end or twice in a row.
        if (preg_match('/[^\P{Z} ]|^ | $|  /u', $name) === 1) {
            return 'spacing';
        }

        return null;
    }
}
