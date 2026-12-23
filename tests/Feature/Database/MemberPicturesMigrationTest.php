<?php

namespace Tests\Feature\Database;

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A site upgraded to 1.0 had members whose picture was an address they typed. The migration empties those and drops the column, so they
 * are shown with their initials and no page asks a host they chose for anything (docs/upgrading.md).
 *
 * DDL commits the test's transaction on MySQL, so the test puts the schema back and deletes its members in `finally`.
 */
class MemberPicturesMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const FILE = '2026_12_21_000000_keep_member_pictures_as_files.php';

    #[Test]
    public function typed_addresses_are_gone_and_the_members_are_kept(): void
    {
        /** @var Migration $migration */
        $migration = require database_path('migrations/'.self::FILE);
        $ids = [];

        try {
            $ids = User::factory()->count(3)->create()->pluck('id')->all();

            // The schema as it was before the upgrade.
            $migration->down();
            $this->assertTrue(Schema::hasColumn('users', 'avatar_url'));
            $this->assertFalse(Schema::hasColumn('users', 'avatar_path'));

            DB::table('users')->where('id', $ids[0])->update(['avatar_url' => 'https://tracker.example/pixel.png?member=1']);
            DB::table('users')->where('id', $ids[1])->update(['avatar_url' => '//cdn.example.net/me.gif']);

            $migration->up();

            $this->assertFalse(Schema::hasColumn('users', 'avatar_url'), 'the typed addresses are gone');
            $this->assertTrue(Schema::hasColumn('users', 'avatar_path'));
            $this->assertSame(3, User::query()->whereIn('id', $ids)->count(), 'every member is kept');
            $this->assertSame(0, User::query()->whereIn('id', $ids)->whereNotNull('avatar_path')->count());
            $this->assertStringNotContainsString('tracker.example', (string) json_encode(DB::table('users')->get()));

            foreach (User::query()->whereIn('id', $ids)->get() as $member) {
                $this->assertNull($member->avatar_url, 'initials');
            }

            // Running it again does nothing.
            $migration->up();
            $this->assertTrue(Schema::hasColumn('users', 'avatar_path'));
            $this->assertSame(3, User::query()->whereIn('id', $ids)->count());
        } finally {
            if (! Schema::hasColumn('users', 'avatar_path')) {
                $migration->up();
            }

            User::query()->whereIn('id', $ids)->delete();
        }
    }
}
