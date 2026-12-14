<?php

namespace Tests\Feature\Support;

use App\Models\SupportTicket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * What a member is told when a file on a ticket is refused by the rules of the request: which file, and what is wrong with it, in
 * words. The messages were Laravel's own, which name the field by its key ("The attachments.0 field must be a file of type:" and then
 * the twelve types) and, for a size, count in kilobytes. The web pages and the API use the same requests, so they say the same.
 */
class AttachmentRefusalWordsTest extends TestCase
{
    use RefreshDatabase;

    private const TOO_LARGE = 'File 2 is larger than 10 MB. Choose a smaller file.';

    private const WRONG_TYPE = 'File 1 is not a kind of file that can be attached here. Use a picture, a PDF, a text, CSV or JSON file, a spreadsheet or a zip.';

    private const NOT_UPLOADED = 'File 1 did not upload. It may be larger than this server takes: try a smaller file.';

    private const TOO_MANY = 'You can attach up to 5 files at a time.';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
    }

    private function note(string $name = 'note.txt'): UploadedFile
    {
        return UploadedFile::fake()->create($name, 1, 'text/plain');
    }

    /** A file that PHP did not take (its own limit, `upload_max_filesize`): the request arrives with the file marked as failed. */
    private function failedUpload(): UploadedFile
    {
        return new UploadedFile(sys_get_temp_dir().DIRECTORY_SEPARATOR.'missing-upload.pdf', 'huge.pdf', 'application/pdf', UPLOAD_ERR_INI_SIZE, true);
    }

    private function headers(User $user): array
    {
        return ['Authorization' => 'Bearer '.$user->createToken('API Client')->plainTextToken, 'Accept' => 'application/json'];
    }

    public function test_a_new_ticket_says_which_file_is_too_large(): void
    {
        $this->actingAs(User::factory()->create())->post(route('support.tickets.store'), [
            'subject' => 'Two files',
            'body' => 'The second one is the log.',
            'attachments' => [$this->note(), UploadedFile::fake()->create('big.log', 10241, 'text/plain')],
        ])->assertSessionHasErrors(['attachments.1' => self::TOO_LARGE]);

        $this->assertSame(0, SupportTicket::query()->count());
    }

    public function test_a_new_ticket_says_a_file_is_not_a_kind_that_can_be_attached(): void
    {
        $this->actingAs(User::factory()->create())->post(route('support.tickets.store'), [
            'subject' => 'A document',
            'body' => 'Here is the file.',
            'attachments' => [UploadedFile::fake()->create('report.docx', 10, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document')],
        ])->assertSessionHasErrors(['attachments.0' => self::WRONG_TYPE]);
    }

    public function test_a_new_ticket_says_a_file_did_not_upload(): void
    {
        $this->actingAs(User::factory()->create())->post(route('support.tickets.store'), [
            'subject' => 'A big one',
            'body' => 'Here is the file.',
            'attachments' => [$this->failedUpload()],
        ])->assertSessionHasErrors(['attachments.0' => self::NOT_UPLOADED]);
    }

    public function test_a_new_ticket_says_how_many_files_it_takes(): void
    {
        $this->actingAs(User::factory()->create())->post(route('support.tickets.store'), [
            'subject' => 'Six files',
            'body' => 'Too many.',
            'attachments' => array_map(fn (int $n) => $this->note("part-{$n}.txt"), range(1, 6)),
        ])->assertSessionHasErrors(['attachments' => self::TOO_MANY]);
    }

    public function test_a_reply_says_the_same(): void
    {
        $user = User::factory()->create();
        $ticket = SupportTicket::factory()->create(['user_id' => $user->id, 'status' => 'open']);

        $this->actingAs($user)->post(route('support.tickets.messages.store', $ticket), [
            'body' => 'One more thing.',
            'attachments' => [$this->note(), UploadedFile::fake()->create('big.log', 10241, 'text/plain')],
        ])->assertSessionHasErrors(['attachments.1' => self::TOO_LARGE]);

        $this->actingAs($user)->post(route('support.tickets.messages.store', $ticket), [
            'body' => 'One more thing.',
            'attachments' => [UploadedFile::fake()->create('report.docx', 10, 'application/msword')],
        ])->assertSessionHasErrors(['attachments.0' => self::WRONG_TYPE]);

        $this->actingAs($user)->post(route('support.tickets.messages.store', $ticket), [
            'body' => 'One more thing.',
            'attachments' => [$this->failedUpload()],
        ])->assertSessionHasErrors(['attachments.0' => self::NOT_UPLOADED]);

        $this->actingAs($user)->post(route('support.tickets.messages.store', $ticket), [
            'body' => 'One more thing.',
            'attachments' => array_map(fn (int $n) => $this->note("part-{$n}.txt"), range(1, 6)),
        ])->assertSessionHasErrors(['attachments' => self::TOO_MANY]);
    }

    public function test_the_api_answers_in_the_same_words(): void
    {
        $user = User::factory()->create();
        $headers = $this->headers($user);
        $ticket = SupportTicket::factory()->create(['user_id' => $user->id, 'status' => 'open']);

        $this->withHeaders($headers)
            ->post('/api/v1/support/tickets', ['subject' => 'Two files', 'body' => 'The second is big.', 'attachments' => [$this->note(), UploadedFile::fake()->create('big.log', 10241, 'text/plain')]])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['attachments.1' => self::TOO_LARGE]);

        $this->withHeaders($headers)
            ->post('/api/v1/support/tickets/'.$ticket->id.'/messages', ['body' => 'A document.', 'attachments' => [UploadedFile::fake()->create('report.docx', 10, 'application/msword')]])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['attachments.0' => self::WRONG_TYPE]);
    }
}
