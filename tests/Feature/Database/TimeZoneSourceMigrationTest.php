<?php

namespace Tests\Feature\Database;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Where a member's zone came from (docs/upgrading.md, "One clock for a member").
 *
 * DDL commits the test's transaction on MySQL, so a test that changes the schema puts it back before it ends.
 */
class TimeZoneSourceMigrationTest extends TestCase
{
    use RefreshDatabase;

    private function migration(): object
    {
        return require database_path('migrations/2026_12_21_000000_add_timezone_source_to_users_table.php');
    }

    #[Test]
    public function members_who_set_a_zone_before_keep_it_and_the_rest_are_given_their_browsers(): void
    {
        $chose = User::factory()->create(['timezone' => 'Europe/Paris']);
        $defaulted = User::factory()->create(['timezone' => 'UTC']);

        $this->migration()->down();
        $this->assertFalse(Schema::hasColumn('users', 'timezone_source'));

        $this->migration()->up();
        $this->assertTrue(Schema::hasColumn('users', 'timezone_source'));

        $this->assertSame(User::TIMEZONE_CHOSEN, DB::table('users')->where('id', $chose->id)->value('timezone_source'));
        $this->assertNull(DB::table('users')->where('id', $defaulted->id)->value('timezone_source'));

        // Running it again changes nothing.
        $this->migration()->up();
        $this->assertSame(User::TIMEZONE_CHOSEN, DB::table('users')->where('id', $chose->id)->value('timezone_source'));
    }
}
