<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Where a member's time zone came from (docs/i18n.md, "Time zones").
 *
 * `users.timezone` always holds a zone (the site's, UTC, until it is set), so it cannot say whether the member picked it. Every time on
 * the site is written in the saved zone, and a member who never picked one is given their browser's, once; one they picked is never
 * written over. `timezone_source` says which: null (never set: the site's own), `browser` (stored from the browser) or `chosen` (picked in
 * Settings).
 *
 * A member whose zone is not the site's set it in Settings before this, so it is marked chosen. The rest are left unset and get their
 * browser's zone on the next page they open, which also changes the zone of a member who did pick UTC on purpose (docs/upgrading.md,
 * "One clock for a member"). Running it again changes nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'timezone_source')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('timezone_source', 16)->nullable()->after('timezone');
            });
        }

        DB::table('users')
            ->whereNull('timezone_source')
            ->where('timezone', '!=', (string) config('app.timezone'))
            ->update(['timezone_source' => User::TIMEZONE_CHOSEN]);
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'timezone_source')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('timezone_source');
            });
        }
    }
};
