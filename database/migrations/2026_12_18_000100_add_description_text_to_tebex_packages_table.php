<?php

use App\Support\Text\PlainText;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A package's `description` is HTML as the Tebex panel sends it, and the search of the shop's package list looked for the term in
 * that: a search for *don't* found nothing in a package that says `Don&#39;t`, and one for *style*, *strong* or *href* found every
 * package with formatting or a link.
 *
 * `description_text` is the words of the description (App\Support\Text\PlainText), kept by the model whenever the description is
 * saved, and what the search reads, as `blogs.body_text` and `forum_posts.body_text` are. The packages that are there are filled in
 * here, the removed ones too, which Tebex can list again. Running it again fills in only what is not there. `description` is not
 * touched.
 *
 * `down()` drops the column; the search then has to be put back to `description` too, which is what the code before this did.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('tebex_packages', 'description_text')) {
            Schema::table('tebex_packages', function (Blueprint $table) {
                $table->longText('description_text')->nullable()->after('description');
            });
        }

        DB::table('tebex_packages')
            ->select(['id', 'description'])
            ->whereNull('description_text')
            ->chunkById(200, function ($packages): void {
                foreach ($packages as $package) {
                    DB::table('tebex_packages')->where('id', $package->id)->update(['description_text' => PlainText::of($package->description)]);
                }
            });
    }

    public function down(): void
    {
        if (Schema::hasColumn('tebex_packages', 'description_text')) {
            Schema::table('tebex_packages', function (Blueprint $table) {
                $table->dropColumn('description_text');
            });
        }
    }
};
