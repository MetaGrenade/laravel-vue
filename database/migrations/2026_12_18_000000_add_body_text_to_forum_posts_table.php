<?php

use App\Support\Text\PlainText;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A reply's `body` is HTML as the sanitiser stores it (`<p>I don&#039;t</p>`), and the search of a forum board looked for the term in
 * that: a search for *don't* found nothing in a reply that says exactly that, and one for *href*, *strong* or *nofollow* found every
 * reply with a link or bold text, because it matched the markup and not the words.
 *
 * `body_text` is the words of the body (App\Support\Text\PlainText), kept by the model whenever the body is saved, and what the search
 * reads, as `blogs.body_text` is for blog posts. The replies that are there are filled in here, a chunk at a time, the held and the
 * deleted ones too, which can come back. Running it again fills in only what is not there, so a run that was stopped half way carries
 * on. `body` is not touched.
 *
 * `down()` drops the column; the search then has to be put back to `body` too, which is what the code before this did.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('forum_posts', 'body_text')) {
            Schema::table('forum_posts', function (Blueprint $table) {
                $table->longText('body_text')->nullable()->after('body');
            });
        }

        DB::table('forum_posts')
            ->select(['id', 'body'])
            ->whereNull('body_text')
            ->chunkById(500, function ($posts): void {
                foreach ($posts as $post) {
                    DB::table('forum_posts')->where('id', $post->id)->update(['body_text' => PlainText::of($post->body)]);
                }
            });
    }

    public function down(): void
    {
        if (Schema::hasColumn('forum_posts', 'body_text')) {
            Schema::table('forum_posts', function (Blueprint $table) {
                $table->dropColumn('body_text');
            });
        }
    }
};
