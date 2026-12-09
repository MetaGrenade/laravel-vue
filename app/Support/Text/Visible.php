<?php

namespace App\Support\Text;

/**
 * Whether a text has anything in it that a reader can see.
 *
 * A text that is empty to the eye is not always empty to a program: a non-breaking space (`&nbsp;`, which a paste from a word processor
 * is full of), an ideographic space, a zero-width space, a text-direction mark and a tag character all print nothing, and none of them is
 * what `trim()` or `\s` take out. `<p>&nbsp;</p>` and `<p><zero-width space></p>` are a reply, a thread, a message or a title to every
 * check that only trims, and a page then shows a post with nothing in it, or a thread whose name is a link nobody can see to click.
 *
 * What is not seen: any space (`\p{Z}`), any control (`\p{Cc}`), any format character (`\p{Cf}`: the zero-width ones, the joiners, the
 * direction marks, the tag characters), a variation selector on its own, and the few "blank" letters that are none of those (the Hangul
 * fillers, the Braille blank, the combining grapheme joiner). Everything else is something: a letter of any script, a digit, a mark,
 * a punctuation, a symbol, an emoji.
 *
 * It looks at characters and at nothing else: a text that still has tags in it has them for characters (`PlainText::isBlank()` is the one
 * for stored HTML).
 */
final class Visible
{
    /** The characters that print nothing and are neither controls, format characters nor spaces (a "blank" letter, the Braille blank). */
    public const BLANK = '\x{034F}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{2800}\x{3164}\x{FFA0}';

    /** The variation selectors (`U+FE00` to `U+FE0F`, and the supplementary ones). */
    public const SELECTORS = '\x{FE00}-\x{FE0F}\x{E0100}-\x{E01EF}';

    /**
     * True when every character of the text is one that shows nothing (or there are none).
     *
     * Bytes that are not UTF-8 are not "nothing": they are something that cannot be shown, and the middleware that scrubs a request has
     * already replaced them with a visible `?` before a form is read.
     */
    public static function nothingIn(string $text): bool
    {
        if ($text === '') {
            return true;
        }

        return preg_match('/[^\p{Z}\p{Cc}\p{Cf}'.self::BLANK.self::SELECTORS.']/u', $text) === 0;
    }
}
