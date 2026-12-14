<?php

namespace App\Support;

use App\Models\SupportTicket;
use App\Models\SupportTicketMessage;
use App\Models\SupportTicketMessageAttachment;
use App\Support\Commerce\Catalogue\ImageProcessor;
use App\Support\Commerce\Catalogue\ImageRejected;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Stores support-ticket attachments on a private disk and builds the
 * authorised download links for them.
 *
 * Attachments must never be written to a disk that is served directly by the
 * web server: ticket files routinely contain logs, screenshots and personal
 * data, so every download goes through SupportAttachmentController.
 */
class SupportAttachmentStorage
{
    public const MOVED = 'moved';

    public const SKIPPED = 'skipped';

    public const MISSING = 'missing';

    public const FAILED = 'failed';

    /** The most files a message on a ticket takes, and the largest one in kilobytes: the numbers the pages and the API reference give. */
    public const MAX_FILES = 5;

    public const MAX_KILOBYTES = 10240;

    public function __construct(private readonly ImageProcessor $images) {}

    /**
     * Media types that are safe to report back on download, and the ones a ticket takes. Anything else is
     * sent as an opaque binary so a stored (possibly legacy, client-supplied)
     * type can never make a browser render the file.
     *
     * @var list<string>
     */
    private const DOWNLOADABLE_TYPES = [
        'image/jpeg',
        'image/png',
        'image/gif',
        'image/webp',
        'application/pdf',
        'text/plain',
        'text/csv',
        'application/zip',
        'application/json',
        'application/x-ndjson',
        'application/vnd.ms-excel',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    ];

    /**
     * The rules of the `attachments` field of a request that opens a ticket or answers one. A ticket, a reply from the member and a reply
     * from an agent take the same files, on the pages and in the API.
     *
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            'attachments' => ['nullable', 'array', 'max:'.self::MAX_FILES],
            'attachments.*' => ['file', 'max:'.self::MAX_KILOBYTES, 'mimetypes:'.implode(',', self::DOWNLOADABLE_TYPES)],
        ];
    }

    /**
     * What is said when one of those rules refuses a file.
     *
     * @return array<string, string>
     */
    public static function messages(): array
    {
        return AttachmentMessages::for(self::MAX_FILES, self::MAX_KILOBYTES, checksType: true);
    }

    public function disk(): string
    {
        return (string) config('support.attachments.disk', 'local');
    }

    /**
     * A disk the web server would hand out to anyone who learns the path.
     */
    public function diskIsPublic(): bool
    {
        return config('filesystems.disks.'.$this->disk().'.visibility') === 'public';
    }

    /**
     * Store every uploaded file on the message. Accepts what
     * `$request->file('attachments')` returns: a file, an array of files or null.
     */
    public function attach(SupportTicketMessage $message, SupportTicket $ticket, mixed $files): void
    {
        if ($files instanceof UploadedFile) {
            $files = [$files];
        }

        if (! is_array($files)) {
            return;
        }

        $this->keep($message, $ticket, $this->prepare($files));
    }

    /**
     * Pictures are decoded and saved again before a ticket is written. Anything else is left
     * for {@see self::store()}, so a log or a PDF is kept as it arrived.
     *
     * @return list<UploadedFile|array{bytes: string, name: string}>
     *
     * @throws ValidationException
     */
    public function prepare(mixed $files): array
    {
        if ($files instanceof UploadedFile) {
            $files = [$files];
        }

        if (! is_array($files)) {
            return [];
        }

        foreach ($files as $file) {
            if ($file instanceof UploadedFile) {
                $this->guardPrivateDisk();

                break;
            }
        }

        $prepared = [];

        foreach ($files as $index => $file) {
            if (! $file instanceof UploadedFile) {
                continue;
            }

            $prepared[] = $this->prepareOne($file, is_int($index) ? $index : 0);
        }

        return $prepared;
    }

    /**
     * @param  list<UploadedFile|array{bytes: string, name: string}>  $prepared
     */
    public function keep(SupportTicketMessage $message, SupportTicket $ticket, array $prepared): void
    {
        foreach ($prepared as $item) {
            if ($item instanceof UploadedFile) {
                $message->attachments()->create($this->store($item, $ticket));

                continue;
            }

            $message->attachments()->create($this->storePicture($ticket, $item['bytes'], $item['name']));
        }
    }

    /**
     * @return UploadedFile|array{bytes: string, name: string}
     *
     * @throws ValidationException
     */
    private function prepareOne(UploadedFile $file, int $index): UploadedFile|array
    {
        $mime = strtolower((string) $file->getMimeType());

        if (! str_starts_with($mime, 'image/')) {
            return $file;
        }

        try {
            // Kept at its own size. The pixel limit still refuses a picture that would exhaust the server,
            // and encoding again drops metadata and anything else hidden in the upload.
            $bytes = $this->images->webp($file->getContent(), (int) config('commerce.images.max_pixels', 16_000_000));
        } catch (ImageRejected $exception) {
            throw ValidationException::withMessages([
                'attachments.'.$index => $exception->getMessage(),
            ]);
        }

        return [
            'bytes' => $bytes,
            'name' => $this->pictureName($file),
        ];
    }

    /**
     * @return array{disk: string, path: string, name: string, mime_type: string, size: int}
     *
     * @throws ValidationException
     */
    private function storePicture(SupportTicket $ticket, string $bytes, string $name): array
    {
        $this->guardPrivateDisk();

        $disk = $this->disk();
        $directory = trim((string) config('support.attachments.directory', 'support-attachments'), '/')."/{$ticket->id}";
        $path = $directory.'/'.Str::lower((string) Str::ulid()).'.webp';

        if (! Storage::disk($disk)->put($path, $bytes, ['visibility' => 'private'])) {
            throw ValidationException::withMessages([
                'attachments' => __('forms.support.picture_unsaved'),
            ]);
        }

        return [
            'disk' => $disk,
            'path' => $path,
            'name' => $name,
            'mime_type' => 'image/webp',
            'size' => strlen($bytes),
        ];
    }

    /**
     * @return array{disk: string, path: string, name: string, mime_type: string, size: int}
     */
    public function store(UploadedFile $file, SupportTicket $ticket): array
    {
        $this->guardPrivateDisk();

        $disk = $this->disk();
        $directory = trim((string) config('support.attachments.directory', 'support-attachments'), '/')."/{$ticket->id}";

        // The stored name is generated (hash plus an extension guessed from the
        // file's content), never taken from the client.
        $path = $file->store($directory, ['disk' => $disk, 'visibility' => 'private']);

        return [
            'disk' => $disk,
            'path' => (string) $path,
            'name' => $this->displayName($file),
            // Detected from the file's content, not the client-declared header.
            'mime_type' => $file->getMimeType() ?: 'application/octet-stream',
            'size' => (int) ($file->getSize() ?: 0),
        ];
    }

    /**
     * Ticket files are only for people who may see the ticket. A disk the web
     * serves would hand them to anyone who learns the path.
     *
     * @throws ValidationException
     */
    private function guardPrivateDisk(): void
    {
        if (! $this->diskIsPublic()) {
            return;
        }

        throw ValidationException::withMessages([
            'attachments' => 'The support attachment disk "'.$this->disk().'" is public, so anyone could fetch these files. Set SUPPORT_ATTACHMENT_DISK to a private disk.',
        ]);
    }

    /**
     * A safe name to show to users and to send as the download filename.
     */
    public function displayName(UploadedFile $file): string
    {
        $name = (string) $file->getClientOriginalName();
        $name = str_replace('\\', '/', $name);
        $name = basename($name);
        // Control characters and anything that could break a header.
        $name = (string) preg_replace('/[\x00-\x1F\x7F"]+/u', '', $name);
        $name = trim($name, " .\t");
        $name = mb_substr($name, 0, 150);

        return $name !== '' ? $name : $file->hashName();
    }

    /**
     * The download name of a picture: the name the person chose, with the extension of the file
     * that was actually stored.
     */
    private function pictureName(UploadedFile $file): string
    {
        $stem = trim((string) pathinfo($this->displayName($file), PATHINFO_FILENAME), " .\t");
        $stem = $stem !== '' ? mb_substr($stem, 0, 120) : 'picture';

        return $stem.'.webp';
    }

    /**
     * Media type to send when downloading the attachment.
     */
    public function downloadType(SupportTicketMessageAttachment $attachment): string
    {
        $type = strtolower((string) $attachment->mime_type);

        return in_array($type, self::DOWNLOADABLE_TYPES, true) ? $type : 'application/octet-stream';
    }

    /**
     * Authorised download URL. The API variant is absolute so clients can follow it.
     */
    public function downloadUrl(SupportTicketMessageAttachment $attachment, bool $api = false): string
    {
        return $api
            ? route('api.v1.support.attachments.download', ['attachment' => $attachment->id])
            : route('support.attachments.download', ['attachment' => $attachment->id], false);
    }

    /**
     * Move an attachment from the disk it was originally stored on (the public
     * disk, before this was fixed) to the configured private disk.
     *
     * The row is only pointed at the private disk once the original has really
     * been removed. If the original cannot be deleted the row keeps naming it,
     * so the attachment stays eligible for the next run and the failure is
     * reported instead of leaving a publicly reachable copy that looks moved.
     *
     * @return self::MOVED|self::SKIPPED|self::MISSING|self::FAILED
     */
    public function privatize(SupportTicketMessageAttachment $attachment): string
    {
        if ($this->diskIsPublic()) {
            return self::FAILED;
        }

        $target = $this->disk();

        if ($attachment->disk === $target) {
            return self::SKIPPED;
        }

        $path = $attachment->path;

        if (! $path) {
            return self::MISSING;
        }

        $source = Storage::disk((string) $attachment->disk);
        $destination = Storage::disk($target);

        try {
            if (! $source->exists($path)) {
                // A previous run may have copied the file and deleted the
                // original but stopped before updating the row; finish that.
                if ($destination->exists($path)) {
                    $attachment->forceFill(['disk' => $target])->save();

                    return self::MOVED;
                }

                return self::MISSING;
            }

            $stream = $source->readStream($path);

            if (! is_resource($stream)) {
                return self::FAILED;
            }

            try {
                $written = $destination->writeStream($path, $stream, ['visibility' => 'private']);
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }

            if ($written === false) {
                return self::FAILED;
            }

            // delete() reports failure by returning false rather than throwing.
            // Leave the row on the original disk in that case so it is retried.
            if (! $source->delete($path)) {
                return self::FAILED;
            }

            $attachment->forceFill(['disk' => $target])->save();

            return self::MOVED;
        } catch (Throwable $exception) {
            report($exception);

            return self::FAILED;
        }
    }
}
