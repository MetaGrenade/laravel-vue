<?php

namespace Tests\Feature\Mail;

use App\Models\User;
use App\Notifications\AccountBanned;
use App\Notifications\BanLifted;
use App\Support\Mail\MailText;
use Illuminate\Notifications\Messages\MailMessage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Text somebody typed, in an email (docs/email.md): the lines of a notification are read as Markdown, so it has to be put in as the
 * words it is.
 */
class MailTextTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function awkwardText(): array
    {
        return [
            'a link' => ['Read [the rules](https://evil.example/login) first'],
            'a bare address' => ['Go to https://evil.example/login or mail me@evil.example'],
            'emphasis' => ['This is *very* __bad__ and ~~deleted~~'],
            'code' => ['Run `rm -rf` now'],
            'a tag' => ['<script>alert(1)</script> <img src=x onerror=alert(1)>'],
            'a heading and a list' => ["# Title\n- one\n- two\n1. three"],
            'a table' => ["| a | b |\n|---|---|\n| 1 | 2 |"],
            'a backslash' => ['C:\\Users\\me and a trailing \\'],
            'an image' => ['![x](https://evil.example/pixel.png)'],
            'an html entity' => ['Tom &amp; Jerry &lt;3'],
            'a backslash before a star' => ['\\*not emphasis* but *this is*'],
            'a nested quotation' => ['> a quotation of its own'],
            'a fence made of tildes' => ["~~~\ncode\n~~~"],
            'a list made of plus signs' => ["+ one\n+ two"],
            'a link written as a reference' => ["[click]: https://evil.example/login\nSee [click] and [other][click]"],
            'a heading underlined with equals signs' => ["Title\n====="],
            'a heading underlined with dashes' => ["Title\n-----"],
            'code made by indenting' => ['    indented like code'],
        ];
    }

    #[Test]
    #[DataProvider('awkwardText')]
    public function text_in_a_quotation_comes_out_as_the_words_it_is(string $text): void
    {
        $line = $this->lineOf(MailText::quoted($text));

        // Nothing it held became a link, an image, a tag or any other element.
        $this->assertSame(0, $line->getElementsByTagName('*')->length, "an element came of: $text");

        // And what is left is what was typed, a line at a time, each with the mark of a quotation in front of it.
        $quoted = implode(' ', array_map(fn (string $row) => '> '.$row, preg_split('/\R/', trim($text))));
        $this->assertSame($this->words($quoted), $this->words($line->textContent));
    }

    #[Test]
    #[DataProvider('awkwardText')]
    public function text_in_a_sentence_comes_out_as_the_words_it_is(string $text): void
    {
        $line = $this->lineOf('About '.MailText::inline($text).' today.');

        $this->assertSame(0, $line->getElementsByTagName('*')->length, "an element came of: $text");
        $this->assertSame($this->words('About '.$text.' today.'), $this->words($line->textContent));
    }

    #[Test]
    #[DataProvider('awkwardText')]
    public function the_plain_text_copy_has_the_words_without_the_backslashes(string $text): void
    {
        $this->assertSame($this->words($text), $this->words(MailText::unescape(MailText::inline($text))));
    }

    #[Test]
    public function the_plain_text_copy_leaves_a_code_span_as_it_is(): void
    {
        // A name in a code span (ApiKeyCreated::literal) has no escapes of the site's in it, so a backslash in it is the name's own.
        $this->assertSame('A key called `backup\_prod and C:\new\.dir` was made', MailText::unescape('A key called `backup\_prod and C:\new\.dir` was made'));
        $this->assertSame('`a\*b` and `c\.d`', MailText::unescape('`a\*b` and `c\.d`'));
        // Outside one it still undoes what MailText did.
        $this->assertSame('Dr. Who - see [this]', MailText::unescape(MailText::inline('Dr. Who - see [this]')));
    }

    #[Test]
    #[DataProvider('awkwardText')]
    public function a_backtick_that_was_typed_does_not_open_a_code_span_in_the_plain_text_copy(string $text): void
    {
        // What somebody typed has its own backticks put after a backslash, so a pair of them is not taken for a code span, and the text
        // after them is still unescaped, whatever is around it.
        $typed = MailText::inline("`{$text}` and {$text} and `");
        $around = 'Key `backup\_prod` made. '.$typed.' Key `x\.y` made.';

        $this->assertSame(
            'Key `backup\_prod` made. '.$this->words("`{$text}` and {$text} and `").' Key `x\.y` made.',
            preg_replace('/\s+/', ' ', MailText::unescape($around)),
        );
    }

    #[Test]
    public function the_ampersand_and_the_angle_brackets_are_left_to_the_template_which_makes_entities_of_them(): void
    {
        // A backslash in front of one would reach the reader as the entity itself ("&amp;").
        $this->assertSame('Q&A <3 5 > 4', MailText::inline('Q&A <3 5 > 4'));
        $this->assertStringContainsString('Q&amp;A &lt;3', (string) (new MailMessage)->line(MailText::inline('Q&A <3'))->render());
        $this->assertSame('Q&A <3', $this->lineOf(MailText::inline('Q&A <3'))->textContent);
    }

    #[Test]
    public function a_quotation_keeps_its_lines_and_an_inline_one_is_a_single_line(): void
    {
        $this->assertSame("> one\n> two\n> three", MailText::quoted("one\r\ntwo\rthree"));
        $this->assertSame('one two three', MailText::inline("one\n  two\t\tthree "));
        $this->assertSame('> hello', MailText::quoted("  hello  \n"));
    }

    #[Test]
    public function every_character_markdown_could_read_is_put_after_a_backslash(): void
    {
        // Some are not needed by the Markdown Laravel reads emails with, and are here for a site that adds to it (`mail.markdown.extensions`).
        $this->assertSame('> \\\\\\`\\*\\_\\{\\}\\[\\]\\(\\)\\#\\+\\-\\.\\!\\|<>\\~&\\:\\@\\=', MailText::quoted('\\`*_{}[]()#+-.!|<>~&:@='));
    }

    #[Test]
    public function the_notices_of_a_ban_show_the_reason_as_text(): void
    {
        $member = new User(['nickname' => 'Ada']);
        $reason = 'See [appeals](https://evil.example/appeal) *now*';

        foreach ([new AccountBanned($reason, now()->addDay()), new BanLifted(false, $reason)] as $notice) {
            $html = (string) $notice->toMail($member)->render();

            $this->assertStringNotContainsString('href="https://evil.example', $html, $notice::class);
            $this->assertStringContainsString('https://evil.example/appeal', $html, $notice::class);
        }
    }

    #[Test]
    public function a_ban_email_says_until_when_and_a_permanent_one_does_not(): void
    {
        $member = new User(['nickname' => 'Ada', 'timezone' => 'UTC']);

        $mail = (new AccountBanned('Spam', now()->addDays(3)->setTime(23, 59, 59)))->toMail($member);
        $this->assertSame('Your account has been suspended', $mail->subject);
        $until = (string) $mail->render();
        $this->assertStringContainsString('suspended your account until', $until);
        $this->assertStringContainsString(now()->addDays(3)->format('Y'), $until);

        $permanent = (new AccountBanned('Spam'))->toMail($member);
        $this->assertSame('Your account has been banned', $permanent->subject);
        $forGood = (string) $permanent->render();
        $this->assertStringContainsString('has banned your account', $forGood);
        $this->assertStringNotContainsString('suspended until', $forGood);
    }

    /**
     * The paragraph that a line becomes in a real email, as a browser reads it: the line goes through the template (which turns `&`, `<`
     * and `>` into entities) and then through Markdown, which is where its characters can turn into something else.
     */
    private function lineOf(string $line): \DOMElement
    {
        libxml_use_internal_errors(true);
        $page = new \DOMDocument;
        $page->loadHTML('<?xml encoding="utf-8" ?>'.(new MailMessage)->greeting('Hello')->line($line)->render());

        // The first paragraph of the page is the line: the greeting is a heading, and the closing words come after it.
        return $page->getElementsByTagName('p')->item(0);
    }

    /**
     * The words of a text, whatever the layout: for comparing what was typed with what is shown.
     */
    private function words(string $text): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $text));
    }
}
