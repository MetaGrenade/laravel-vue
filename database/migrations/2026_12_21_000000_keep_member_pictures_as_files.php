<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A member's picture used to be any address they typed (`users.avatar_url`), and every page that showed it made each visitor's
 * browser ask that host for it, which told a host the member chose who was looking. From 1.0 a picture is a file of the site's own
 * (App\Support\Members\Avatars), kept by its path on the public disk in `avatar_path`.
 *
 * The addresses that were typed are not fetched and kept: that would be the server asking the hosts the members chose for whatever
 * they serve. They are emptied, then the column goes, so those members are shown with their initials until they upload a picture.
 * Running it again does nothing.
 *
 * `down()` gives back an empty `avatar_url` and drops `avatar_path`: the addresses are not brought back, and the files stay on the disk.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'avatar_path')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('avatar_path')->nullable()->after('nickname');
            });
        }

        if (Schema::hasColumn('users', 'avatar_url')) {
            // Emptied first: on MySQL and PostgreSQL dropping a column does not rewrite the rows, so the addresses would stay in the
            // table's files until it is rebuilt.
            DB::table('users')->whereNotNull('avatar_url')->update(['avatar_url' => null]);

            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('avatar_url');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('users', 'avatar_url')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('avatar_url')->nullable()->after('nickname');
            });
        }

        if (Schema::hasColumn('users', 'avatar_path')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('avatar_path');
            });
        }
    }
};
