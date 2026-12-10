<?php

namespace Tests\Unit\Support;

use App\Support\Text\PlainText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Text from a plain box with its tags taken out (PlainText::withoutTags()). `strip_tags` took "I <3 you" for a tag and kept "I ".
 */
class PlainTextWithoutTagsTest extends TestCase
{
    /**
     * What a person types that is not markup: a `<` before anything but a letter, `/`, `!` or `?`, or a tag that is never closed.
     *
     * @return array<string, array{string}>
     */
    public static function textThatIsNotMarkup(): array
    {
        return [
            'a heart' => ['I <3 you'],
            'only a heart' => ['<3'],
            'a comparison with spaces' => ['a < b and c > d'],
            'a comparison without spaces on the digit' => ['5<6 and 7>3'],
            'less than or equal' => ['x <= y'],
            'an arrow' => ['<- back, and -> on'],
            'empty angle brackets' => ['a <> b'],
            'a bracket before an accented letter' => ['<é> is not a tag'],
            'a tag that is never closed' => ['x <y'],
            'a bracket at the end' => ['what is <'],
            'a greater-than sign on its own' => ['5 > 3'],
            'plain words' => ['Hello there'],
            'a line break between lines' => ["one\ntwo"],
        ];
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function textWithTags(): array
    {
        return [
            'a bold word' => ['<b>hi</b>', 'hi'],
            'paragraphs on two lines' => ["<p>Hello</p>\n<b>there</b>", "Hello\nthere"],
            'a script keeps its words' => ['<script>alert(1)</script>', 'alert(1)'],
            'a picture with a handler is nothing' => ['<img src=x onerror=alert(1)>', ''],
            'a line break' => ['one<br/>two', 'onetwo'],
            'a tag in capitals with single quotes' => ["<A HREF='x'>t</A>", 't'],
            'a quoted attribute with a greater-than sign in it' => ['<a href="x>y">t</a>', 't'],
            'quoted values that are empty' => ['<a href="" title=\'\'>t</a>', 't'],
            'attributes of two kinds' => ['a <b c="1" d=\'2\'> z', 'a  z'],
            'a comment' => ['a<!-- a > b -->b', 'ab'],
            'a comment over several lines' => ["a<!--\nx > y\n-->b", 'ab'],
            'a tag over several lines' => ["a <b\nclass=\"x\"\n>z</b>", 'a z'],
            'a declaration' => ['<!DOCTYPE html>x', 'x'],
            'an instruction' => ['<?php echo 1; ?>x', 'x'],
            'a tag that looks like a comparison' => ['a<b and c>d', 'ad'],
            'a bracket in front of a tag' => ['<<b>>', '<>'],
            'a heart beside a tag' => ['<b>I <3 you</b>', 'I <3 you'],
        ];
    }

    #[DataProvider('textThatIsNotMarkup')]
    public function test_text_that_is_not_markup_is_what_was_typed(string $text): void
    {
        $this->assertSame($text, PlainText::withoutTags($text));
    }

    #[DataProvider('textWithTags')]
    public function test_tags_go_and_the_words_between_them_stay(string $text, string $expected): void
    {
        $this->assertSame($expected, PlainText::withoutTags($text));
    }

    /**
     * A tag that is as long as a box takes (a ticket takes 16,000 characters, a message 5,000 of any size, and a letter with an accent is two
     * bytes). The pattern is run byte by byte, and with PCRE's JIT a group that repeats one character at a time ran out of stack at about
     * 10,000 bytes, gave nothing back, and the text came out whole, tag and all.
     *
     * @return array<string, array{string, string, int}> the start of the attribute, what is repeated in it, and how many times
     */
    public static function longTags(): array
    {
        return [
            'a ticket of one long word in a tag' => ['', 'x', 16000],
            'a tag of 100,000 bytes' => ['', 'x', 100000],
            'a message of accented letters in an unquoted value' => ['title=', 'é', 5000],
            'a ticket of accented letters in an unquoted value' => ['title=', 'é', 16000],
            'many attributes in double quotes' => ['', 'a="x" ', 3000],
            'many attributes in single quotes' => ['', "a='x' ", 3000],
            'many accented attributes' => ['', 'é="é" ', 3000],
            'a long run of quotes' => ['', '"', 100000],
        ];
    }

    #[DataProvider('longTags')]
    public function test_a_tag_as_long_as_a_box_takes_is_still_taken_out(string $start, string $repeated, int $times): void
    {
        $tag = '<b '.$start.str_repeat($repeated, $times).'>';

        $this->assertSame('Hi there <3', PlainText::withoutTags($tag.'Hi</b> there <3'));
    }

    public function test_a_long_tag_that_is_never_closed_is_text(): void
    {
        foreach (['x' => 16000, 'é' => 8000] as $letter => $times) {
            $text = 'a <b '.str_repeat($letter, $times);

            $this->assertSame($text, PlainText::withoutTags($text));
        }
    }

    public function test_the_tags_still_go_when_the_pattern_cannot_finish(): void
    {
        $text = 'I <3 you <!--'.str_repeat('x', 5000).'--> <b>so</b> much';

        $this->assertSame('I <3 you  so much', PlainText::withoutTags($text), 'with the usual limits the pattern finishes');

        $limit = ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', '100');

        try {
            $cut = PlainText::withoutTags($text);
        } finally {
            ini_set('pcre.backtrack_limit', (string) $limit);
        }

        // PCRE gave up; what comes out has no tag in it (`strip_tags` cuts at the `<3`, as it always did) and not the whole text.
        $this->assertSame(strip_tags($text), $cut);
        $this->assertStringNotContainsString('<b>', $cut);
    }

    public function test_a_nul_byte_goes_as_it_did_with_strip_tags(): void
    {
        // PostgreSQL refuses a NUL byte in a text column.
        $this->assertSame('ab', PlainText::withoutTags("a\0b"));
        $this->assertSame('ab', strip_tags("a\0b"), 'the behaviour that is kept');
    }

    public function test_the_other_control_characters_are_left_alone(): void
    {
        $this->assertSame("a\u{0007}b\tc", PlainText::withoutTags("a\u{0007}b\tc"));
    }
}
