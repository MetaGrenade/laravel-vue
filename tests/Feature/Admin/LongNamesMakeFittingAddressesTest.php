<?php

namespace Tests\Feature\Admin;

use App\Models\BlogCategory;
use App\Models\BlogTag;
use App\Models\Brand;
use App\Models\FaqCategory;
use App\Models\ForumBoard;
use App\Models\ForumCategory;
use App\Models\Poll;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductTag;
use App\Models\User;
use App\Support\Text\UniqueSlug;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Every name can be 255 characters, and so can every address (`slug` is a column of 255). The pages that number a clash (`-1`, `-2`) added the
 * number to an address that was already as long as the column: 257 characters, which MariaDB and PostgreSQL refuse (SQLite does not look at the
 * width, so a test of the saved row has to measure it) and the editor saw as an error page.
 */
class LongNamesMakeFittingAddressesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->actingAs(User::factory()->create()->assignRole('admin'));
    }

    /**
     * Each page that makes an address from a name and numbers a clash, with the number its second one gets.
     *
     * @return array<string, array{string, class-string<Model>, string}>
     */
    public static function pages(): array
    {
        return [
            'blog categories' => ['blog-category', BlogCategory::class, '-1'],
            'blog tags' => ['blog-tag', BlogTag::class, '-1'],
            'FAQ categories' => ['faq-category', FaqCategory::class, '-1'],
            'polls' => ['poll', Poll::class, '-1'],
            'forum categories' => ['forum-category', ForumCategory::class, '-1'],
            'forum boards' => ['forum-board', ForumBoard::class, '-1'],
            'products' => ['product', Product::class, '-2'],
            'brands' => ['brand', Brand::class, '-2'],
            'product categories' => ['product-category', ProductCategory::class, '-2'],
            'product tags' => ['product-tag', ProductTag::class, '-2'],
        ];
    }

    private function save(string $page, string $name): TestResponse
    {
        return match ($page) {
            'blog-category' => $this->post(route('acp.blog-categories.store'), ['name' => $name, 'slug' => '']),
            'blog-tag' => $this->post(route('acp.blog-tags.store'), ['name' => $name, 'slug' => '']),
            'faq-category' => $this->post(route('acp.support.faq-categories.store'), ['name' => $name, 'slug' => '', 'description' => '', 'order' => 1]),
            'poll' => $this->post(route('acp.polls.store'), ['title' => $name, 'status' => 'draft', 'options' => [['label' => 'Red'], ['label' => 'Blue']]]),
            'forum-category' => $this->post(route('acp.forums.categories.store'), ['title' => $name]),
            'forum-board' => $this->post(route('acp.forums.boards.store'), [
                'forum_category_id' => ForumCategory::query()->firstOrCreate(['slug' => 'general'], ['title' => 'General', 'position' => 1])->id,
                'title' => $name,
            ]),
            'product' => $this->post(route('acp.commerce.products.store'), ['name' => $name]),
            'brand' => $this->post(route('acp.commerce.taxonomy.store', 'brands'), ['name' => $name]),
            'product-category' => $this->post(route('acp.commerce.taxonomy.store', 'categories'), ['name' => $name]),
            'product-tag' => $this->post(route('acp.commerce.taxonomy.store', 'tags'), ['name' => $name]),
        };
    }

    /**
     * @param  class-string<Model>  $model
     */
    #[Test]
    #[DataProvider('pages')]
    public function the_same_name_of_255_characters_three_times_makes_three_addresses_that_fit(string $page, string $model, string $secondEnds): void
    {
        $name = str_repeat('a', 255);

        foreach ([1, 2, 3] as $time) {
            $this->save($page, $name)->assertSessionHasNoErrors();
        }

        // Only the rows made here: a seeder has made a `general` FAQ category.
        $slugs = $model::query()->where('slug', 'like', 'aaaaaaaaaa%')->orderBy('id')->pluck('slug')->all();
        $next = (int) substr($secondEnds, 1) + 1;

        // The first has no clash and keeps all 255 characters; the others are cut only as far as the number needs.
        $this->assertSame([
            $name,
            str_repeat('a', 253).$secondEnds,
            str_repeat('a', 253).'-'.$next,
        ], $slugs);

        foreach ($slugs as $slug) {
            $this->assertLessThanOrEqual(255, strlen($slug));
        }
    }

    #[Test]
    public function a_number_is_added_to_a_short_address_as_it_always_was(): void
    {
        $this->assertSame('release-notes-1', UniqueSlug::numbered('release-notes', 1));
        $this->assertSame('release-notes-12', UniqueSlug::numbered('release-notes', 12));
    }

    #[Test]
    public function an_address_that_does_not_leave_room_for_the_number_is_cut_by_what_the_number_takes(): void
    {
        // 255 = the address + a dash + the digits of the number.
        $this->assertSame(str_repeat('a', 253).'-1', UniqueSlug::numbered(str_repeat('a', 255), 1));
        $this->assertSame(str_repeat('a', 253).'-1', UniqueSlug::numbered(str_repeat('a', 254), 1));
        $this->assertSame(str_repeat('a', 253).'-1', UniqueSlug::numbered(str_repeat('a', 253), 1));
        $this->assertSame(str_repeat('a', 252).'-10', UniqueSlug::numbered(str_repeat('a', 255), 10));
        $this->assertSame(str_repeat('a', 252).'-10', UniqueSlug::numbered(str_repeat('a', 252), 10));
        $this->assertSame(str_repeat('a', 251).'-1', UniqueSlug::numbered(str_repeat('a', 251), 1));
    }

    #[Test]
    public function the_cut_never_leaves_a_dash_in_front_of_the_number(): void
    {
        // 252 letters, a dash, and more: the cut for `-1` (253 characters) falls right after the dash.
        $base = str_repeat('a', 252).'-bcd';

        $this->assertSame(str_repeat('a', 252).'-1', UniqueSlug::numbered($base, 1));
    }

    #[Test]
    public function the_width_of_the_column_can_be_asked_for(): void
    {
        $this->assertSame('abc-1', UniqueSlug::numbered('abcdefgh', 1, 5));
        $this->assertSame('abcd-12', UniqueSlug::numbered('abcdefgh', 12, 7));
    }
}
