<?php

namespace Tests\Feature\Forum;

use App\Models\ForumBoard;
use App\Models\ForumCategory;
use App\Models\ForumPost;
use App\Models\ForumThread;
use App\Models\User;
use App\Support\Text\PlainText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A reply's `body` is HTML as the sanitiser stores it (`I don&#039;t`, `R&amp;D`), and the search of a board looked for the term in
 * that: *don't* found nothing in a reply that says exactly that, and *href*, *strong* or *nofollow* found every reply with a link or
 * bold text. It reads `body_text`, the words of the body, as the blog's search does.
 */
class BoardSearchReadsTheWordsTest extends TestCase
{
    use RefreshDatabase;

    private const BODY = '<p>I don\'t do R&amp;D, "honestly"</p><p>at <strong>the</strong> café, see <a href="https://example.com/towel">the guide</a></p>';

    private const WORDS = 'I don\'t do R&D, "honestly" at the café, see the guide';

    private User $author;

    private ForumBoard $board;

    protected function setUp(): void
    {
        parent::setUp();

        $this->author = User::factory()->create(['nickname' => 'Poster']);
        $category = ForumCategory::create(['title' => 'General', 'slug' => 'general', 'position' => 1]);
        $this->board = ForumBoard::create(['forum_category_id' => $category->id, 'title' => 'The lounge', 'slug' => 'the-lounge', 'position' => 1]);
    }

    // --- What the search finds ------------------------------------------------------------------------------

    /**
     * @return array<string, array{string}>
     */
    public static function wordsOfTheReply(): array
    {
        return [
            'an apostrophe' => ['don\'t'],
            'an ampersand' => ['R&D'],
            'quotation marks' => ['"honestly"'],
            'across two paragraphs' => ['"honestly" at the'],
            'across a change of weight' => ['at the café'],
            'the text of a link' => ['the guide'],
        ];
    }

    #[Test]
    #[DataProvider('wordsOfTheReply')]
    public function the_search_finds_the_words_a_reply_says(string $term): void
    {
        $thread = $this->thread('First');
        $this->reply($thread, self::BODY);
        $this->reply($this->thread('Second'), '<p>Something else</p>');

        $this->assertSame([$thread->id], $this->found($term));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function markupOfTheReply(): array
    {
        return [
            'the scheme of a link' => ['https'],
            'the address of a link' => ['example.com'],
            'the attribute of a link' => ['href'],
            'what the sanitiser adds to a link' => ['nofollow'],
            'a tag' => ['strong'],
            'an entity for an ampersand' => ['&amp'],
            'an entity for an apostrophe' => ['039'],
        ];
    }

    #[Test]
    #[DataProvider('markupOfTheReply')]
    public function the_search_does_not_find_the_markup_of_a_reply(string $term): void
    {
        $this->reply($this->thread('First'), self::BODY);

        $this->assertSame([], $this->found($term), 'it is not something the reply says');
    }

    #[Test]
    public function a_reply_that_is_held_or_deleted_is_still_not_searched(): void
    {
        $this->reply($this->thread('Held'), '<p>zebracorn</p>')->forceFill(['held_at' => now(), 'held_reason' => 'Words'])->save();
        $this->reply($this->thread('Deleted'), '<p>zebracorn</p>')->delete();

        $this->assertSame([], $this->found('zebracorn'));
    }

    // --- What is kept ---------------------------------------------------------------------------------------

    #[Test]
    public function writing_a_reply_keeps_the_words_of_its_body_and_they_are_not_sent_with_it(): void
    {
        $post = $this->reply($this->thread('First'), self::BODY);
        $fresh = ForumPost::query()->findOrFail($post->id);

        $this->assertSame(self::WORDS, $fresh->body_text);
        $this->assertStringContainsString('&amp;', $fresh->body, 'the body itself is still the HTML that was stored');
        $this->assertArrayNotHasKey('body_text', $fresh->toArray());
    }

    #[Test]
    public function editing_a_reply_and_restoring_what_it_said_change_the_words(): void
    {
        $thread = $this->thread('First');
        $post = $this->reply($thread, '<p>Before the change</p>');

        $this->actingAs($this->author)
            ->put(route('forum.posts.update', [$this->board, $thread, $post]), ['body' => '<p>After it, isn\'t it</p>'])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertSame('After it, isn\'t it', ForumPost::query()->findOrFail($post->id)->body_text);
        $this->assertSame([$thread->id], $this->found('isn\'t it'));

        $revision = $post->revisions()->firstOrFail();

        $this->actingAs($this->author)
            ->put(route('forum.posts.history.restore', [$this->board, $thread, $post, $revision]))
            ->assertRedirect();

        $this->assertSame('Before the change', ForumPost::query()->findOrFail($post->id)->body_text);
    }

    #[Test]
    public function sanitising_the_stored_content_keeps_the_words_in_step(): void
    {
        $post = $this->reply($this->thread('First'), '<p>Before</p>');

        DB::table('forum_posts')->where('id', $post->id)->update(['body' => '<p>After<script>alert(1)</script> &amp; more</p>', 'body_text' => 'stale']);

        $this->artisan('content:sanitize', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame('stale', ForumPost::query()->findOrFail($post->id)->body_text, 'a dry run changes nothing');

        $this->artisan('content:sanitize')->assertSuccessful();

        $fresh = ForumPost::query()->findOrFail($post->id);

        $this->assertStringNotContainsString('<script', $fresh->body);
        $this->assertSame(PlainText::of($fresh->body), $fresh->body_text);
        $this->assertStringContainsString('& more', (string) $fresh->body_text);
    }

    // --- The migration ---------------------------------------------------------------------------------------

    #[Test]
    public function the_migration_fills_in_the_words_of_the_replies_a_site_already_has(): void
    {
        $migration = require database_path('migrations/2026_12_18_000000_add_body_text_to_forum_posts_table.php');

        // DDL commits the test's transaction on MySQL, so what this test writes is removed by hand and the schema is put back before it ends.
        try {
            $thread = $this->thread('First');
            $spoken = $this->reply($thread, self::BODY);
            $held = $this->reply($thread, '<p>Held &amp; waiting</p>');
            $held->forceFill(['held_at' => now(), 'held_reason' => 'Words'])->save();
            $deleted = $this->reply($thread, '<p>Deleted, but it can come back</p>');
            $deleted->delete();

            $migration->down();
            $this->assertFalse(Schema::hasColumn('forum_posts', 'body_text'), 'a site from before this change has no such column');

            $migration->up();

            $words = fn (int $id): mixed => DB::table('forum_posts')->where('id', $id)->value('body_text');
            $this->assertSame(self::WORDS, $words($spoken->id));
            $this->assertSame('Held & waiting', $words($held->id));
            $this->assertSame('Deleted, but it can come back', $words($deleted->id));
            $this->assertStringContainsString('&amp;', (string) DB::table('forum_posts')->where('id', $spoken->id)->value('body'), 'the body is not touched');

            DB::table('forum_posts')->where('id', $held->id)->update(['body_text' => null]);
            $migration->up();
            $this->assertSame('Held & waiting', $words($held->id), 'running it again fills in what is not there');
        } finally {
            if (! Schema::hasColumn('forum_posts', 'body_text')) {
                $migration->up();
            }

            DB::table('forum_categories')->where('id', $this->board->forum_category_id)->delete();
            User::query()->whereKey($this->author->id)->delete();
        }
    }

    // --- Helpers ----------------------------------------------------------------------------------------------

    private function thread(string $title): ForumThread
    {
        return ForumThread::create([
            'forum_board_id' => $this->board->id,
            'user_id' => $this->author->id,
            'title' => $title,
            'slug' => strtolower($title),
            'excerpt' => 'An excerpt',
            'is_published' => true,
        ]);
    }

    private function reply(ForumThread $thread, string $body): ForumPost
    {
        return ForumPost::create(['forum_thread_id' => $thread->id, 'user_id' => $this->author->id, 'body' => $body]);
    }

    /**
     * @return list<int>
     */
    private function found(string $term): array
    {
        $page = $this->get(route('forum.boards.show', ['board' => $this->board->slug, 'search' => $term]))->assertOk()->viewData('page');

        return array_map(fn (array $thread): int => $thread['id'], $page['props']['threads']['data']);
    }
}
