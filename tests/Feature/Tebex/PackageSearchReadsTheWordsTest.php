<?php

namespace Tests\Feature\Tebex;

use App\Models\TebexCategory;
use App\Models\TebexPackage;
use App\Models\TebexSync;
use App\Payments\Tebex\TebexCatalogue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\InteractsWithCommerce;
use Tests\Support\InteractsWithTebex;
use Tests\TestCase;

/**
 * A package's `description` is HTML as the Tebex panel sends it (`Don&#39;t`, `caf&eacute;`, `<p style="...">`), and the search of
 * the package list looked for the term in that: *don't* found nothing in a package that says exactly that, and *style*, *strong*
 * or *href* found every package with formatting or a link. It reads `description_text`, the words of the description.
 */
class PackageSearchReadsTheWordsTest extends TestCase
{
    use InteractsWithCommerce;
    use InteractsWithTebex;
    use RefreshDatabase;

    private const DESCRIPTION = '<p style="text-align:center">Don&#39;t miss <strong>priority</strong>&nbsp;queue &amp; a caf&eacute;</p><p>See the <a href="https://example.com/perks">full list</a></p>';

    private const WORDS = 'Don\'t miss priority queue & a café See the full list';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpCommerce();
        $this->setUpTebex();
        $this->sellThroughTebex();
    }

    // --- What the search finds ------------------------------------------------------------------------------

    /**
     * @return array<string, array{string}>
     */
    public static function wordsOfThePackage(): array
    {
        return [
            'an apostrophe' => ['don\'t'],
            'an ampersand' => ['queue & a'],
            'a letter written as an entity' => ['café'],
            'across a change of weight and a non-breaking space' => ['priority queue'],
            'across two paragraphs' => ['café see'],
            'the text of a link' => ['full list'],
        ];
    }

    #[Test]
    #[DataProvider('wordsOfThePackage')]
    public function the_search_finds_the_words_a_description_says(string $term): void
    {
        $this->package(['name' => 'Gold', 'description' => self::DESCRIPTION]);
        $this->package(['name' => 'Silver', 'description' => '<p>Something else</p>']);

        $this->assertSame(['Gold'], $this->found($term));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function markupOfThePackage(): array
    {
        return [
            'the scheme of a link' => ['https'],
            'the address of a link' => ['example.com'],
            'the attribute of a link' => ['href'],
            'a style' => ['text-align'],
            'a tag' => ['strong'],
            'an entity for an ampersand' => ['&amp'],
            'an entity for a space' => ['nbsp'],
            'an entity for a letter' => ['eacute'],
        ];
    }

    #[Test]
    #[DataProvider('markupOfThePackage')]
    public function the_search_does_not_find_the_markup_of_a_description(string $term): void
    {
        $this->package(['name' => 'Gold', 'description' => self::DESCRIPTION]);

        $this->assertSame([], $this->found($term), 'it is not something the description says');
    }

    #[Test]
    public function a_package_is_still_found_by_its_name_with_or_without_a_description(): void
    {
        $this->package(['name' => 'Golden rank', 'description' => null]);

        $this->assertSame(['Golden rank'], $this->found('golden'));
    }

    // --- What is kept ---------------------------------------------------------------------------------------

    #[Test]
    public function synchronising_the_catalogue_keeps_the_words_and_they_are_not_sent_with_the_package(): void
    {
        $described = fn (string $html): array => $this->tebexCategoriesChanged(function (array $categories) use ($html) {
            $categories[0]['packages'][0]['description'] = $html;

            return $categories;
        });
        $vip = fn (): TebexPackage => TebexPackage::query()->where('tebex_id', 50001)->sole();

        $this->fakeTebex($described(self::DESCRIPTION));
        $this->assertSame(TebexSync::OK, app(TebexCatalogue::class)->sync(TebexSync::COMMAND)->status);

        $this->assertSame(self::WORDS, $vip()->description_text);
        $this->assertSame(self::DESCRIPTION, $vip()->description, 'the description itself is still what Tebex sent');
        $this->assertArrayNotHasKey('description_text', $vip()->toArray());

        $this->fakeTebex($described('<p>Rewritten in the panel, isn&#39;t it</p>'));
        app(TebexCatalogue::class)->sync(TebexSync::COMMAND);

        $this->assertSame('Rewritten in the panel, isn\'t it', $vip()->description_text);
        $this->assertSame([$vip()->name], $this->found('isn\'t it'));
    }

    // --- The migration ---------------------------------------------------------------------------------------

    #[Test]
    public function the_migration_fills_in_the_words_of_the_packages_a_shop_already_has(): void
    {
        $migration = require database_path('migrations/2026_12_18_000100_add_description_text_to_tebex_packages_table.php');

        // DDL commits the test's transaction on MySQL, so what this test writes is removed by hand and the schema is put back before it ends.
        try {
            $listed = $this->package(['name' => 'Listed', 'description' => self::DESCRIPTION]);
            $removed = $this->package(['name' => 'Removed', 'description' => '<p>Gone &amp; maybe back</p>', 'removed_at' => now()]);
            $bare = $this->package(['name' => 'Bare', 'description' => null]);

            $migration->down();
            $this->assertFalse(Schema::hasColumn('tebex_packages', 'description_text'), 'a shop from before this change has no such column');

            $migration->up();

            $words = fn (int $id): mixed => DB::table('tebex_packages')->where('id', $id)->value('description_text');
            $this->assertSame(self::WORDS, $words($listed->id));
            $this->assertSame('Gone & maybe back', $words($removed->id));
            $this->assertSame('', $words($bare->id));
            $this->assertSame(self::DESCRIPTION, DB::table('tebex_packages')->where('id', $listed->id)->value('description'), 'the description is not touched');

            DB::table('tebex_packages')->where('id', $removed->id)->update(['description_text' => null]);
            $migration->up();
            $this->assertSame('Gone & maybe back', $words($removed->id), 'running it again fills in what is not there');
        } finally {
            if (! Schema::hasColumn('tebex_packages', 'description_text')) {
                $migration->up();
            }

            $categories = TebexPackage::query()->pluck('tebex_category_id')->filter()->all();

            TebexPackage::query()->delete();
            TebexCategory::query()->whereKey($categories)->delete();
        }
    }

    // --- Helpers ----------------------------------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function package(array $attributes): TebexPackage
    {
        return TebexPackage::factory()->priced('10.00')->create($attributes);
    }

    /**
     * @return list<string>
     */
    private function found(string $term): array
    {
        $page = $this->get(route('shop.packages', ['search' => $term]))->assertOk()->viewData('page');

        return array_map(fn (array $package): string => $package['name'], $page['props']['packages']['data']);
    }
}
