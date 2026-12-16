<?php

namespace App\Support\Mail;

use Illuminate\Support\Facades\Lang;
use Illuminate\Support\HtmlString;

/**
 * Text somebody typed, put in an email (docs/email.md). The lines of a notification are read as Markdown, so a `[link](https://...)`
 * or a `*` in what a moderator wrote would become a link or emphasis in the email.
 *
 * `&`, `<` and `>` are not given a backslash: the template turns them into entities (`&amp;`, `&lt;`, `&gt;`) before the Markdown is
 * read, which is all they need, and a backslash in front of one makes the reader see the entity itself. (quoted() is not turned by
 * the template, and makes them itself.)
 *
 * And the few words that every notification needs in the same form, in the language of the person it is sent to (docs/i18n.md).
 */
final class MailText
{
    /**
     * "Hi Avery!", or "Hi there!" for somebody with no name to say.
     */
    public static function greeting(object $notifiable): string
    {
        $name = $notifiable->nickname ?? $notifiable->name ?? null;

        return $name === null ? __('mail.greeting_anonymous') : __('mail.greeting', ['name' => self::inline((string) $name)]);
    }

    /**
     * The name of a stored value (a ticket's status, how often a plan bills) as the language files have it, `<group>.<value>`; the
     * fallback, or else the value as it is stored, when they have none: a status that was added later is still said, in English.
     */
    public static function label(string $group, string $value, ?string $fallback = null): string
    {
        return Lang::has("{$group}.{$value}") ? __("{$group}.{$value}") : ($fallback ?? $value);
    }

    /**
     * The text as a quotation: a block of its own, each line where it was typed, each shown as the words it is. For a line of its own,
     * `->line(MailText::quoted($reason))`.
     *
     * An `Htmlable`, not a string: `MailMessage::line()` joins the lines of a string into one, and the template turns `>` into `&gt;`,
     * so the marks of a quotation arrived as characters in the middle of a paragraph. The template leaves an `Htmlable` as it is, so
     * `&`, `<` and `>` are made into entities here. A line's leading blanks are dropped (four of them would make it a piece of code),
     * and two spaces at its end keep the next line on a line of its own.
     */
    public static function quoted(string $text): HtmlString
    {
        $lines = explode("\n", trim(str_replace(["\r\n", "\r"], "\n", $text)));

        return new HtmlString(implode("\n", array_map(
            fn (string $line) => '> '.htmlspecialchars(self::escape(trim($line)), ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8').'  ',
            $lines,
        )));
    }

    /**
     * The text on one line, in the middle of a sentence, shown as the words it is.
     */
    public static function inline(string $text): string
    {
        return self::escape(trim((string) preg_replace('/\s+/', ' ', $text)));
    }

    /**
     * The words of text made safe by inline() or quoted(), for a place that is not read as Markdown (the plain-text copy of an email),
     * where the backslashes would show: `Dr\. Who` is `Dr. Who` again.
     *
     * A code span is left as it is: ApiKeyCreated::literal() puts a name in one without a backslash for anything, so a backslash in it
     * (`backup\_prod`) is the name's own. The scan goes from the start, and a backtick that somebody typed has a backslash before it
     * (escape()), which is taken with it, so only the site's own code span is ever skipped.
     */
    public static function unescape(string $text): string
    {
        return (string) preg_replace_callback(
            '/(`[^`]*`)|\\\\([\\\\`*_{}\[\]()#+\-.!|~:@=])/',
            fn (array $found): string => $found[1] ?? $found[2],
            $text,
            flags: PREG_UNMATCHED_AS_NULL,
        );
    }

    /**
     * Each character that Markdown reads as something is put after a backslash, which Markdown takes to mean the character itself.
     */
    private static function escape(string $line): string
    {
        return (string) preg_replace('/([\\\\`*_{}\[\]()#+\-.!|~:@=])/', '\\\\$1', $line);
    }
}
