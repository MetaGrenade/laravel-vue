<?php

namespace App\Support\Text;

/**
 * Some characters cannot be in an XML 1.0 document at all, escaped or not: the control characters other than the tab and the two line
 * ends, and U+FFFE and U+FFFF. A reader refuses the whole document over one of them, so one thread title with a vertical tab in it, which
 * text pasted from another program can carry, takes the whole forum feed away. Blade's `{{ }}` leaves them as they are, and so does the
 * way in: the database holds what was typed.
 *
 * Whatever writes XML from words somebody typed passes the finished document through here. No markup uses these characters, so the whole
 * document can be cleaned at once, and a field added later is covered.
 */
final class XmlText
{
    /** Everything but the ranges XML 1.0 allows: https://www.w3.org/TR/xml/#charsets */
    private const NOT_ALLOWED = '/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u';

    /** The document with a space for each character it cannot hold, so that the words on either side of one stay apart. */
    public static function clean(string $document): string
    {
        // Bytes that are not UTF-8 become `?` first: the pattern reads characters, and gives nothing at all for a text it cannot read.
        return (string) preg_replace(self::NOT_ALLOWED, ' ', mb_scrub($document, 'UTF-8'));
    }
}
