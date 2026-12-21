<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The `local` disk holds the files nobody may reach without a check: copies of members' data, support and forum attachments, digital
 * downloads. Laravel's `serve` option on it added `GET /storage/{path}` and `PUT /storage/{path}`, which read and WRITE any file on it
 * for whoever has a link signed with APP_KEY. Nothing in the site makes such a link (every download has its own checked route), so
 * the routes are off: a leaked APP_KEY must not also be a way to write files into the private disk.
 */
class PrivateDiskIsNotServedTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_private_disk_is_not_served(): void
    {
        $this->assertFalse((bool) config('filesystems.disks.local.serve'));
        $this->assertFalse(Route::has('storage.local'));
        $this->assertFalse(Route::has('storage.local.upload'));
    }

    #[Test]
    public function a_signed_link_does_not_read_or_write_a_private_file(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('data-exports/1/export.zip', 'private');

        $this->get('/storage/data-exports/1/export.zip?expires=9999999999&signature=x')->assertNotFound();

        $status = $this->put('/storage/data-exports/1/planted.txt?expires=9999999999&signature=x', ['x' => 'y'])->getStatusCode();
        $this->assertContains($status, [404, 405]);
        $this->assertFalse(Storage::disk('local')->exists('data-exports/1/planted.txt'));
    }
}
