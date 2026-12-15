<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A line kept for the morning email remembers the reply or comment it is about, so that the morning job can ask again whether a
 * moderator took it down in the meantime. Null for a line that is about nothing a moderator can take down (a message), and for the
 * lines already waiting when this ran: they are sent as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('email_digest_items', function (Blueprint $table) {
            $table->string('subject_type', 120)->nullable()->after('url');
            $table->unsignedBigInteger('subject_id')->nullable()->after('subject_type');
        });
    }

    public function down(): void
    {
        Schema::table('email_digest_items', function (Blueprint $table) {
            $table->dropColumn(['subject_type', 'subject_id']);
        });
    }
};
