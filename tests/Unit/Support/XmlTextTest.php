<?php

namespace Tests\Unit\Support;

use App\Support\Text\XmlText;
use DOMDocument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class XmlTextTest extends TestCase
{
    /**
     * Each end of each range XML 1.0 leaves out (https://www.w3.org/TR/xml/#charsets), by its code point.
     *
     * @return array<string, array{int}>
     */
    public static function notAllowed(): array
    {
        return self::named([0x0, 0x1, 0x8, 0xB, 0xC, 0xE, 0x1B, 0x1F, 0xFFFE, 0xFFFF]);
    }

    /**
     * Each end of each range it allows, and some of what people write.
     *
     * @return array<string, array{int}>
     */
    public static function allowed(): array
    {
        return self::named([0x9, 0xA, 0xD, 0x20, 0x7F, 0x85, 0xE9, 0xD7FF, 0xE000, 0xFFFD, 0x10000, 0x1F600, 0x10FFFF]);
    }

    #[Test]
    #[DataProvider('notAllowed')]
    public function a_character_xml_cannot_hold_becomes_a_space(int $codePoint): void
    {
        $cleaned = XmlText::clean('<a>one'.mb_chr($codePoint, 'UTF-8').'two</a>');

        $this->assertSame('<a>one two</a>', $cleaned);
        $this->assertTrue((new DOMDocument)->loadXML($cleaned));
    }

    #[Test]
    #[DataProvider('allowed')]
    public function a_character_xml_can_hold_is_left_as_it_is(int $codePoint): void
    {
        $document = '<a>one'.mb_chr($codePoint, 'UTF-8').'two</a>';

        $this->assertSame($document, XmlText::clean($document));
        // The XML library agrees that it is one that can be written.
        $this->assertTrue((new DOMDocument)->loadXML($document));
    }

    #[Test]
    public function each_of_several_is_replaced(): void
    {
        $this->assertSame('<a>  one   two </a>', XmlText::clean("<a>\x01\x02one\x03\x0B\x0Ctwo\x1F</a>"));
    }

    #[Test]
    public function bytes_that_are_not_utf_8_do_not_empty_the_document(): void
    {
        // A pattern that reads characters gives nothing at all for these. Latin-1 `é`, and a lone surrogate written as bytes.
        $cleaned = XmlText::clean("<a>caf\xE9 \xED\xA0\x80 end</a>");

        $this->assertStringStartsWith('<a>caf? ', $cleaned);
        $this->assertStringEndsWith(' end</a>', $cleaned);
        $this->assertTrue((new DOMDocument)->loadXML($cleaned));
    }

    /**
     * @param  list<int>  $codePoints
     * @return array<string, array{int}>
     */
    private static function named(array $codePoints): array
    {
        $named = [];

        foreach ($codePoints as $codePoint) {
            $named[sprintf('U+%04X', $codePoint)] = [$codePoint];
        }

        return $named;
    }
}
