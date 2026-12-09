<?php

namespace Tests\Unit\Support;

use App\Support\Text\PlainText;
use App\Support\Text\Visible;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Whether a text has anything in it to see (app/Support/Text/Visible.php): `trim()` leaves a non-breaking space, a zero-width space and
 * a text-direction mark, and a post, a thread or a message made of nothing else was a post with nothing in it.
 */
class VisibleTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function textWithNothingInIt(): array
    {
        return [
            'nothing at all' => [''],
            'a space' => [' '],
            'spaces, a tab and a line break' => [" \t\r\n "],
            'a non-breaking space' => ["\u{00A0}"],
            'an ideographic space' => ["\u{3000}"],
            'a thin space and an em space' => ["\u{2009}\u{2003}"],
            'a line separator' => ["\u{2028}"],
            'a paragraph separator' => ["\u{2029}"],
            'a zero-width space' => ["\u{200B}"],
            'a zero-width non-joiner' => ["\u{200C}"],
            'a zero-width joiner' => ["\u{200D}"],
            'a word joiner' => ["\u{2060}"],
            'a byte order mark' => ["\u{FEFF}"],
            'a soft hyphen' => ["\u{00AD}"],
            'a right-to-left override' => ["\u{202E}"],
            'a left-to-right mark' => ["\u{200E}"],
            'an isolate' => ["\u{2066}"],
            'a tag character' => ["\u{E0041}"],
            'a control character' => ["\u{0007}"],
            'a variation selector' => ["\u{FE0F}"],
            'a supplementary variation selector' => ["\u{E0100}"],
            'the combining grapheme joiner' => ["\u{034F}"],
            'a Hangul filler' => ["\u{3164}"],
            'a halfwidth Hangul filler' => ["\u{FFA0}"],
            'the Braille blank' => ["\u{2800}"],
            'a Khmer inherent vowel' => ["\u{17B4}\u{17B5}"],
            'several kinds of nothing' => ["\u{200B} \u{00A0}\u{202E}\u{3000}\u{FEFF}"],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function textWithSomethingInIt(): array
    {
        return [
            'a letter' => ['a'],
            'a digit' => ['0'],
            'a full stop' => ['.'],
            'a question mark' => ['?'],
            'an angle bracket' => ['<'],
            'a letter with an accent' => ['é'],
            'a Japanese name' => ['山田'],
            'an Arabic word' => ['مرحبا'],
            'an emoji' => ["\u{1F600}"],
            'a red heart' => ["\u{2764}\u{FE0F}"],
            'a lone combining accent' => ["\u{0301}"],
            'a private-use character' => ["\u{E000}"],
            'a word with a zero-width space in it' => ["a\u{200B}b"],
            'a letter after a direction mark' => ["\u{202E}a"],
            'a letter between non-breaking spaces' => ["\u{00A0}a\u{00A0}"],
            'one visible character among nothing' => ["\u{200B}\u{200B}.\u{200B}"],
        ];
    }

    #[DataProvider('textWithNothingInIt')]
    public function test_a_text_of_characters_that_show_nothing_has_nothing_in_it(string $text): void
    {
        $this->assertTrue(Visible::nothingIn($text));
    }

    #[DataProvider('textWithSomethingInIt')]
    public function test_a_text_with_a_character_that_shows_has_something_in_it(string $text): void
    {
        $this->assertFalse(Visible::nothingIn($text));
    }

    public function test_bytes_that_are_not_text_are_not_called_nothing(): void
    {
        // They cannot be shown, which is another problem, and not an empty one: the request middleware has replaced them by now.
        $this->assertFalse(Visible::nothingIn("\xFF"));
        $this->assertFalse(Visible::nothingIn("\u{200B}\xC3"));
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function storedHtml(): array
    {
        return [
            'an empty paragraph' => ['<p></p>', true],
            'a paragraph with a line break' => ['<p><br></p>', true],
            'a paragraph with a space' => ['<p> </p>', true],
            'a paragraph with a non-breaking space entity' => ['<p>&nbsp;</p>', true],
            'a paragraph with a non-breaking space' => ["<p>\u{00A0}</p>", true],
            'a paragraph with an ideographic space' => ["<p>\u{3000}</p>", true],
            'a paragraph with a zero-width space' => ["<p>\u{200B}</p>", true],
            'a paragraph with a zero-width space as an entity' => ['<p>&#8203;</p>', true],
            'a paragraph with a direction mark' => ["<p>\u{202E}</p>", true],
            'several empty paragraphs' => ['<p></p><p>&nbsp;</p><p><br></p>', true],
            'a picture and nothing to read' => ['<p><img src="x.png"></p>', true],
            'a word' => ['<p>Hello</p>', false],
            'a word after empty paragraphs' => ['<p>&nbsp;</p><p>Hello</p>', false],
            'a less-than sign the sanitiser has escaped' => ['<p>&lt;3</p>', false],
            'text with an ampersand' => ['<p>Q&amp;A</p>', false],
            'a word in a list' => ['<ul><li>Hello</li></ul>', false],
            'a word among zero-width spaces' => ["<p>\u{200B}a\u{200B}</p>", false],
        ];
    }

    #[DataProvider('storedHtml')]
    public function test_stored_html_is_blank_when_there_is_nothing_in_it_to_read(string $html, bool $blank): void
    {
        $this->assertSame($blank, PlainText::isBlank($html));
    }

    public function test_something_that_is_not_text_is_blank(): void
    {
        $this->assertTrue(PlainText::isBlank(null));
        $this->assertTrue(PlainText::isBlank(''));
    }
}
