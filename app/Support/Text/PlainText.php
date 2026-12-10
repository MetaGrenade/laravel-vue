<?php

namespace App\Support\Text;

use Illuminate\Support\Str;

/**
 * The words of some stored HTML, as a reader gets them: one line of text for a notice, a preview, a search result or a feed.
 *
 * The sanitiser stores `Don't` as `Don&#039;t` and `Q&A` as `Q&amp;A`, and the editor puts no space between `</p><p>` or
 * `</li><li>`. `strip_tags` alone gives `Don&#039;tQ&amp;A` run into the next paragraph, which is what a member read in a
 * mention email, the bell, a search result and a quoted reply. The text is made in this order, and it is the order that matters:
 *
 * 1. the start and the end of a block (paragraph, list item, heading, line break...) become a space, so two paragraphs are two words;
 * 2. the tags go (inline ones, like `<strong>`, leave no space, so `<b>un</b>likely` is still one word);
 * 3. the entities are decoded, last, so `&lt;b&gt;` the member typed stays the characters `<b>` and is not taken for a tag;
 * 4. runs of white space (a non-breaking space too) are one space.
 *
 * What comes out is text, not markup: whatever puts it in a page has to escape it, as `{{ }}` and `e()` do.
 */
final class PlainText
{
    /**
     * Where a reader starts a new line: the start or the end of a block (the start counts as well, for text that runs straight into a
     * nested list or a quote), and a line break or a rule. The forum keeps paragraphs, lists, quotes and code blocks; a blog post keeps
     * the rest of these (headings, tables, sections). The name is followed by a space, a slash or the > so that <brand> is not a break.
     */
    private const BLOCK_TAG = '~</?(?:p|div|li|ul|ol|dl|dt|dd|h[1-6]|hgroup|header|footer|main|nav|aside|section|article|blockquote|pre|figure|figcaption|details|summary|table|caption|thead|tbody|tfoot|tr|td|th|br|hr)(?=[\s/>])[^>]*>~i';

    /**
     * What a browser reads as markup: a comment, a declaration (`<!DOCTYPE>`), an instruction (`<?xml ?>`) and a tag, which is a `<` straight
     * before a letter (or a `/` and a letter) up to the `>` that closes it. A quoted attribute may hold a `>`.
     *
     * Every repeat is possessive, and the attributes are taken in runs (`[^<>"\']++` is every ordinary character up to the next quote). A
     * group that may give back what it took, and takes one character at a time (`(?:[^<>"\']|"..."|'...')*`), keeps a frame on PCRE's stack
     * for each character: with the JIT (on by default) that stack ran out at about 10,000 bytes, which a ticket (16,000 characters) and a
     * message of accented letters (2 bytes each, 5,000 characters) reach, and `preg_replace` gave nothing back. The possessive repeat keeps
     * nothing to go back to; the runs are one step each, which keeps the matcher without the JIT inside its limits on a tag of a megabyte.
     * It finds what the one-at-a-time form found, because each branch starts with a character the others cannot, so a possessive repeat
     * has nothing to give back.
     */
    private const MARKUP = '~<!--.*?-->|<[!?][^>]*+>|</?[A-Za-z](?:[^<>"\']++|"[^"]*+"|\'[^\']*+\')*+>~s';

    /**
     * Text from a plain box (a message to a member) with its tags taken out, and nothing else changed: `<b>hi</b>` is `hi`, and `I <3 you`,
     * `a < b`, `x <= y` and `<-` are what the person typed.
     *
     * `strip_tags` takes the first of those for a tag: it treats a `<` that is not followed by a space as the start of one, so "I <3 you"
     * came out as "I " and a message of `<3` was refused as empty. A `<` starts a tag only before a letter, `/`, `!` or `?`, which is where
     * an HTML parser starts one too. A tag that is never closed (`x <y`) is text.
     *
     * The tags go and their content stays (`<script>alert(1)</script>` is `alert(1)`), as it did; whatever shows the text has to escape it.
     * A NUL byte goes too, as `strip_tags` took it: PostgreSQL refuses it in a text column.
     *
     * If the pattern cannot finish (PCRE gives up on a comment of about a megabyte, far over what any box here takes), `strip_tags` has the
     * tags, so that what comes out never still holds the markup that was meant to go; it may cut at a `<` as it always did.
     */
    public static function withoutTags(string $text): string
    {
        $text = str_replace("\0", '', $text);

        return preg_replace(self::MARKUP, '', $text) ?? strip_tags($text);
    }

    public static function of(mixed $html): string
    {
        $text = (string) $html;
        $text = preg_replace(self::BLOCK_TAG, ' ', $text) ?? $text;
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }

    /**
     * Whether stored HTML has nothing in it to read: no tags but empty ones (`<p></p>`, `<p><br></p>`), and no text but spaces,
     * `&nbsp;` and characters that print nothing (see `Visible`). Ask it of the HTML the sanitiser returned, which has `<3` as `&lt;3`:
     * `strip_tags` takes `<3 you` for a tag.
     */
    public static function isBlank(mixed $html): bool
    {
        return Visible::nothingIn(self::of($html));
    }

    /** The text, cut at `$limit` (with the "..." `Str::limit` puts at a cut). */
    public static function excerpt(mixed $html, int $limit): string
    {
        return Str::limit(self::of($html), $limit);
    }
}
