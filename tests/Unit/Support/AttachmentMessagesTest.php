<?php

namespace Tests\Unit\Support;

use App\Support\AttachmentMessages;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AttachmentMessagesTest extends TestCase
{
    /** @return array<string, array{int, string}> */
    public static function sizes(): array
    {
        return [
            'a kilobyte' => [1, '1 KB'],
            'just under a megabyte' => [1023, '1023 KB'],
            'a megabyte' => [1024, '1 MB'],
            'a fraction is cut, so that "larger than" is true of every refused file' => [1500, '1.4 MB'],
            'a half' => [1536, '1.5 MB'],
            'the size of a ticket file' => [10240, '10 MB'],
            'the size of a forum file' => [4096, '4 MB'],
        ];
    }

    #[Test]
    #[DataProvider('sizes')]
    public function a_size_is_said_as_a_person_says_it(int $kilobytes, string $said): void
    {
        $this->assertSame($said, AttachmentMessages::size($kilobytes));
    }

    #[Test]
    public function the_type_message_is_there_only_when_the_rules_check_the_type(): void
    {
        $this->assertArrayNotHasKey('attachments.*.mimetypes', AttachmentMessages::for(5, 4096));
        $this->assertArrayHasKey('attachments.*.mimetypes', AttachmentMessages::for(5, 4096, checksType: true));
    }

    #[Test]
    public function one_file_is_not_a_plural(): void
    {
        $this->assertSame('You can attach up to 1 file at a time.', AttachmentMessages::for(1, 4096)['attachments.max']);
        $this->assertSame('You can attach up to 5 files at a time.', AttachmentMessages::for(5, 4096)['attachments.max']);
    }
}
