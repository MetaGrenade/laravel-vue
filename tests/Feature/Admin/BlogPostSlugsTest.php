<?php

namespace Tests\Feature\Admin;

use App\Models\Blog;
use App\Models\BlogRevision;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The address of a blog post (`/blogs/{slug}`) is made from its title, and `blogs.slug` is unique. Two posts that make the same address used to
 * be refused by the database, which the editor saw as an error page, and a title with no letters in it (a row of emoji, a few symbols) made an
 * empty address. The categories, the tags, the badges, the polls and the forum boards number a clash (`-1`, `-2`); the posts did not.
 */
class BlogPostSlugsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private bool $anotherEditorSaved = false;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');
    }

    /**
     * @return array<string, mixed>
     */
    private function fields(string $title, string $status = 'published'): array
    {
        return ['title' => $title, 'body' => '<p>Words.</p>', 'status' => $status];
    }

    private function write(string $title, string $status = 'published'): Blog
    {
        $this->actingAs($this->admin)
            ->post(route('acp.blogs.store'), $this->fields($title, $status))
            ->assertRedirect(route('acp.blogs.index'))
            ->assertSessionHasNoErrors();

        return Blog::query()->latest('id')->firstOrFail();
    }

    #[Test]
    public function a_second_post_with_the_same_title_gets_an_address_of_its_own(): void
    {
        $first = $this->write('Release notes');
        $second = $this->write('Release notes');

        $this->assertSame('release-notes', $first->slug);
        $this->assertSame('release-notes-1', $second->slug);

        $this->get(route('blogs.view', $first->slug))->assertOk();
        $this->get(route('blogs.view', $second->slug))->assertOk();
    }

    #[Test]
    public function titles_that_differ_only_in_punctuation_do_not_clash(): void
    {
        $first = $this->write('Hello, world!');
        $second = $this->write('Hello world');
        $third = $this->write('HELLO -- WORLD');

        $this->assertSame(['hello-world', 'hello-world-1', 'hello-world-2'], [$first->slug, $second->slug, $third->slug]);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function titlesWithNothingToMakeAnAddressFrom(): array
    {
        return [
            'emoji' => ['🎉🎉🎉'],
            'symbols' => ['!!! ???'],
            'a script with no Latin letters' => ['日本語のお知らせ'],
        ];
    }

    #[Test]
    #[DataProvider('titlesWithNothingToMakeAnAddressFrom')]
    public function a_title_with_nothing_to_make_an_address_from_still_gets_one(string $title): void
    {
        $first = $this->write($title);
        $second = $this->write($title);

        $this->assertNotSame('', $first->slug);
        $this->assertNotSame('', $second->slug);
        $this->assertNotSame($first->slug, $second->slug);

        $this->get(route('blogs.view', $first->slug))->assertOk();
        $this->get(route('blogs.view', $second->slug))->assertOk();
        $this->get(route('blogs.index'))->assertOk();
    }

    #[Test]
    public function renaming_a_post_to_the_title_of_another_gives_it_an_address_of_its_own(): void
    {
        $taken = $this->write('Taken');
        $other = $this->write('Other');

        $this->actingAs($this->admin)
            ->put(route('acp.blogs.update', $other), $this->fields('Taken'))
            ->assertRedirect(route('acp.blogs.index'))
            ->assertSessionHasNoErrors();

        $this->assertSame('taken', $taken->fresh()->slug);
        $this->assertSame('taken-1', $other->fresh()->slug);
        $this->assertSame('Taken', $other->fresh()->title);
    }

    #[Test]
    public function saving_a_post_again_with_its_title_unchanged_keeps_its_address(): void
    {
        $this->write('Same title');
        $second = $this->write('Same title');
        $this->assertSame('same-title-1', $second->slug);

        $this->actingAs($this->admin)
            ->put(route('acp.blogs.update', $second), ['body' => '<p>Other words.</p>'] + $this->fields('Same title'))
            ->assertRedirect(route('acp.blogs.index'))
            ->assertSessionHasNoErrors();

        $this->assertSame('same-title-1', $second->fresh()->slug);
    }

    #[Test]
    public function an_address_that_was_set_by_hand_is_not_made_over_by_a_save_that_leaves_the_title_alone(): void
    {
        $post = Blog::factory()->published()->create(['title' => 'Old news', 'slug' => 'shared-in-the-newsletter']);

        $this->actingAs($this->admin)
            ->put(route('acp.blogs.update', $post), $this->fields('Old news'))
            ->assertSessionHasNoErrors();

        $this->assertSame('shared-in-the-newsletter', $post->fresh()->slug);
    }

    #[Test]
    public function a_new_title_makes_a_new_address_and_an_unused_one_is_not_numbered(): void
    {
        $post = $this->write('First name');

        $this->actingAs($this->admin)
            ->put(route('acp.blogs.update', $post), $this->fields('Second name'))
            ->assertSessionHasNoErrors();

        $this->assertSame('second-name', $post->fresh()->slug);
    }

    #[Test]
    public function a_title_as_long_as_the_field_allows_still_fits_the_column_when_it_is_numbered(): void
    {
        $title = str_repeat('word ', 51); // 255 characters, an address of 254.

        $first = $this->write(trim($title));
        $second = $this->write(trim($title));

        $this->assertLessThanOrEqual(255, strlen($first->slug));
        $this->assertLessThanOrEqual(255, strlen($second->slug));
        $this->assertSame($first->slug.'-1', $second->slug);
        $this->assertStringNotContainsString('--', $second->slug);
    }

    #[Test]
    public function a_title_that_changes_only_in_case_or_punctuation_leaves_the_address_as_it_is(): void
    {
        $post = $this->write('Same title');
        $this->assertSame('same-title', $post->slug);

        $this->actingAs($this->admin)
            ->put(route('acp.blogs.update', $post), $this->fields('SAME TITLE!'))
            ->assertSessionHasNoErrors();

        $this->assertSame('SAME TITLE!', $post->fresh()->title);
        $this->assertSame('same-title', $post->fresh()->slug);
    }

    #[Test]
    public function restoring_a_revision_whose_address_has_since_been_taken_gives_the_post_another(): void
    {
        $post = $this->write('News');
        BlogRevision::recordSnapshot($post->fresh(['categories:id', 'tags:id']), $this->admin);
        $revision = BlogRevision::query()->where('blog_id', $post->id)->latest('id')->firstOrFail();
        $this->assertSame('news', $revision->slug);

        $this->actingAs($this->admin)->put(route('acp.blogs.update', $post), $this->fields('News of the week'))->assertSessionHasNoErrors();
        $newer = $this->write('News');
        $this->assertSame('news', $newer->slug);

        $this->actingAs($this->admin)
            ->put(route('acp.blogs.revisions.restore', ['blog' => $post->id, 'revision' => $revision->id]))
            ->assertRedirect(route('acp.blogs.revisions.index', ['blog' => $post->id]));

        $this->assertSame('news', $newer->fresh()->slug);
        $this->assertSame('news-1', $post->fresh()->slug);
        $this->assertSame('News', $post->fresh()->title);
    }

    #[Test]
    public function restoring_a_revision_keeps_its_own_address_when_nobody_took_it(): void
    {
        $post = $this->write('News');
        BlogRevision::recordSnapshot($post->fresh(['categories:id', 'tags:id']), $this->admin);
        $revision = BlogRevision::query()->where('blog_id', $post->id)->latest('id')->firstOrFail();

        $this->actingAs($this->admin)->put(route('acp.blogs.update', $post), $this->fields('News of the week'))->assertSessionHasNoErrors();

        $this->actingAs($this->admin)
            ->put(route('acp.blogs.revisions.restore', ['blog' => $post->id, 'revision' => $revision->id]))
            ->assertSessionHasNoErrors();

        $this->assertSame('news', $post->fresh()->slug);
    }

    #[Test]
    public function restoring_a_revision_that_has_the_address_the_post_has_now_leaves_it_as_it_is(): void
    {
        $post = $this->write('News');
        BlogRevision::recordSnapshot($post->fresh(['categories:id', 'tags:id']), $this->admin);
        $revision = BlogRevision::query()->where('blog_id', $post->id)->latest('id')->firstOrFail();

        $this->actingAs($this->admin)
            ->put(route('acp.blogs.revisions.restore', ['blog' => $post->id, 'revision' => $revision->id]))
            ->assertSessionHasNoErrors();

        $this->assertSame('news', $post->fresh()->slug);
    }

    /**
     * A post that has `$slug` as its address, a revision of it, and then a new title (so a new address), as the editor would have it.
     *
     * @return array{Blog, BlogRevision}
     */
    private function postRenamedAwayFrom(string $slug): array
    {
        $post = Blog::factory()->published()->create(['title' => 'Before the rename', 'slug' => $slug]);
        BlogRevision::recordSnapshot($post->fresh(['categories:id', 'tags:id']), $this->admin);
        $revision = BlogRevision::query()->where('blog_id', $post->id)->latest('id')->firstOrFail();
        $this->assertSame($slug, $revision->slug);

        $this->actingAs($this->admin)->put(route('acp.blogs.update', $post), $this->fields('After the rename'))->assertSessionHasNoErrors();
        $this->assertSame('after-the-rename', $post->fresh()->slug);

        return [$post, $revision];
    }

    private function restore(Blog $post, BlogRevision $revision): void
    {
        $this->actingAs($this->admin)
            ->put(route('acp.blogs.revisions.restore', ['blog' => $post->id, 'revision' => $revision->id]))
            ->assertRedirect(route('acp.blogs.revisions.index', ['blog' => $post->id]))
            ->assertSessionHasNoErrors();
    }

    #[Test]
    public function restoring_a_revision_puts_back_an_address_longer_than_the_room_kept_for_a_number(): void
    {
        // The editor takes a title of 255 characters, and that made an address of up to 255: links to it are out there.
        $long = str_repeat('a', 254).'b';
        [$post, $revision] = $this->postRenamedAwayFrom($long);

        $this->restore($post, $revision);

        $this->assertSame($long, $post->fresh()->slug);
        $this->get(route('blogs.view', $long))->assertOk();
    }

    #[Test]
    public function restoring_a_revision_puts_back_an_address_that_was_not_made_from_a_title(): void
    {
        [$post, $revision] = $this->postRenamedAwayFrom('Shared_in_2019.v2');

        $this->restore($post, $revision);

        $this->assertSame('Shared_in_2019.v2', $post->fresh()->slug);
    }

    #[Test]
    public function restoring_a_revision_whose_long_address_has_since_been_taken_makes_one_that_fits(): void
    {
        $long = str_repeat('a', 254).'b';
        [$post, $revision] = $this->postRenamedAwayFrom($long);
        $other = Blog::factory()->published()->create(['title' => 'Took it', 'slug' => $long]);

        $this->restore($post, $revision);

        $this->assertSame($long, $other->fresh()->slug);
        $this->assertSame(str_repeat('a', 240), $post->fresh()->slug);
    }

    #[Test]
    public function restoring_a_revision_with_no_address_in_it_makes_one(): void
    {
        [$post, $revision] = $this->postRenamedAwayFrom('before-the-rename');
        $revision->forceFill(['slug' => ''])->save();

        $this->restore($post, $revision);

        $this->assertSame('post', $post->fresh()->slug);
    }

    /**
     * Another editor saves a post with `$slug` between this request looking for a free address and writing the row.
     */
    private function anotherEditorTakes(string $slug): void
    {
        // The other editor is a row saved on this same connection, and a save that is refused is undone back to the savepoint it began
        // with, which takes that row with it. Only where no savepoint is used (SQLite, in the tests) does the row stay for the next
        // try. A second connection would be the real thing, and would leave a row behind for every test after this one.
        // `UniqueSlugTest` makes the database refuse an address for real, on every driver.
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('A save that is refused takes the other editor row, saved on the same connection, back with it.');
        }

        $this->anotherEditorSaved = false;

        DB::listen(function ($query) use ($slug): void {
            if ($this->anotherEditorSaved || ! str_starts_with(strtolower($query->sql), 'select') || ! str_contains($query->sql, 'blogs') || ! in_array($slug, $query->bindings, true)) {
                return;
            }

            $this->anotherEditorSaved = true;

            Blog::factory()->create(['title' => 'Somebody else', 'slug' => $slug]);
        });
    }

    #[Test]
    public function an_editor_who_loses_the_race_for_an_address_is_given_the_next_one_and_sees_no_error(): void
    {
        $this->anotherEditorTakes('racy-title');

        $this->actingAs($this->admin)
            ->post(route('acp.blogs.store'), $this->fields('Racy title', 'draft'))
            ->assertRedirect(route('acp.blogs.index'))
            ->assertSessionHasNoErrors();

        $this->assertTrue($this->anotherEditorSaved, 'The other editor never got in first.');
        $this->assertSame(['racy-title', 'racy-title-1'], Blog::query()->orderBy('id')->pluck('slug')->all());
    }

    #[Test]
    public function an_editor_who_loses_the_race_for_the_address_of_a_new_title_is_given_the_next_one(): void
    {
        $post = $this->write('Before');
        $this->anotherEditorTakes('racy-rename');

        $this->actingAs($this->admin)
            ->put(route('acp.blogs.update', $post), $this->fields('Racy rename'))
            ->assertRedirect(route('acp.blogs.index'))
            ->assertSessionHasNoErrors();

        $this->assertTrue($this->anotherEditorSaved, 'The other editor never got in first.');
        $this->assertSame('racy-rename-1', $post->fresh()->slug);
        $this->assertSame('Racy rename', $post->fresh()->title);
    }

    #[Test]
    public function an_editor_who_loses_the_race_for_the_address_of_a_revision_is_given_the_next_one(): void
    {
        $post = $this->write('Racy restore');
        BlogRevision::recordSnapshot($post->fresh(['categories:id', 'tags:id']), $this->admin);
        $revision = BlogRevision::query()->where('blog_id', $post->id)->latest('id')->firstOrFail();
        $this->actingAs($this->admin)->put(route('acp.blogs.update', $post), $this->fields('Something else'))->assertSessionHasNoErrors();

        $this->anotherEditorTakes('racy-restore');

        $this->actingAs($this->admin)
            ->put(route('acp.blogs.revisions.restore', ['blog' => $post->id, 'revision' => $revision->id]))
            ->assertSessionHasNoErrors();

        $this->assertTrue($this->anotherEditorSaved, 'The other editor never got in first.');
        $this->assertSame('racy-restore-1', $post->fresh()->slug);
    }

    #[Test]
    public function a_post_made_without_an_address_gets_one_from_its_title_and_never_a_taken_or_empty_one(): void
    {
        $columns = fn (string $title): array => ['title' => $title, 'body' => '<p>Words.</p>', 'user_id' => $this->admin->id, 'status' => 'draft'];

        $first = Blog::query()->create($columns('Made in a seeder'));
        $second = Blog::query()->create($columns('Made in a seeder'));
        $third = Blog::query()->create($columns('🎉'));
        $fourth = Blog::query()->create($columns('🎉'));

        $this->assertSame('made-in-a-seeder', $first->slug);
        $this->assertSame('made-in-a-seeder-1', $second->slug);
        $this->assertNotSame('', $third->slug);
        $this->assertNotSame('', $fourth->slug);
        $this->assertNotSame($third->slug, $fourth->slug);
    }

    #[Test]
    public function a_post_made_with_an_address_keeps_it(): void
    {
        $post = Blog::query()->create(['title' => 'Anything', 'slug' => 'the-address-i-chose', 'body' => '<p>Words.</p>', 'user_id' => $this->admin->id, 'status' => 'draft']);

        $this->assertSame('the-address-i-chose', $post->slug);
    }
}
