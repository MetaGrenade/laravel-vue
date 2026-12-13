<?php

namespace Tests\Feature\Forum;

use App\Models\ForumBoard;
use App\Models\ForumCategory;
use App\Models\ForumPost;
use App\Models\ForumThread;
use App\Models\User;
use App\Support\OpenApi\Specification;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The opening post of a thread may be as long as a reply and as long as an edit of any post: 5,000 characters (docs/upgrading.md, "Text
 * that was longer than its column"). It had no limit, so a long one could be made and then not be edited without cutting it, and one
 * request could carry megabytes.
 */
class OpeningPostLengthTest extends TestCase
{
    use RefreshDatabase;

    private const LIMIT = 5000;

    private ForumBoard $board;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        $category = ForumCategory::create(['title' => 'General', 'slug' => 'general', 'description' => 'Chat', 'position' => 1]);

        $this->board = ForumBoard::create([
            'forum_category_id' => $category->id,
            'title' => 'Help',
            'slug' => 'help-board',
            'description' => 'Questions',
            'position' => 1,
        ]);
    }

    public function test_a_thread_can_be_started_with_an_opening_post_of_the_longest_length(): void
    {
        $this->actingAs(User::factory()->create())
            ->post(route('forum.threads.store', $this->board), $this->thread(str_repeat('a', self::LIMIT)))
            ->assertSessionDoesntHaveErrors()
            ->assertRedirect();

        $this->assertSame(1, ForumThread::count());
        $this->assertSame(1, ForumPost::count());
    }

    public function test_an_opening_post_one_character_too_long_is_refused_and_nothing_is_saved(): void
    {
        $response = $this->actingAs(User::factory()->create())
            ->post(route('forum.threads.store', $this->board), $this->thread(str_repeat('a', self::LIMIT + 1)))
            ->assertSessionHasErrors('body');

        $this->assertStringContainsString((string) self::LIMIT, $response->baseResponse->getSession()->get('errors')->first('body'));
        $this->assertSame(0, ForumThread::count());
        $this->assertSame(0, ForumPost::count());
    }

    public function test_a_megabyte_in_an_opening_post_is_refused_before_it_is_read_any_further(): void
    {
        $this->actingAs(User::factory()->create())
            ->post(route('forum.threads.store', $this->board), $this->thread(str_repeat('a', 1_000_000)))
            ->assertSessionHasErrors('body');

        $this->assertSame(0, ForumThread::count());
        $this->assertSame(0, ForumPost::count());
    }

    public function test_the_length_is_counted_in_characters_and_not_in_bytes(): void
    {
        $author = User::factory()->create();

        $this->actingAs($author)
            ->post(route('forum.threads.store', $this->board), $this->thread(str_repeat('é', self::LIMIT)))
            ->assertSessionDoesntHaveErrors();

        $this->actingAs($author)
            ->post(route('forum.threads.store', $this->board), $this->thread(str_repeat('é', self::LIMIT + 1), 'Another'))
            ->assertSessionHasErrors('body');

        $this->assertSame(1, ForumThread::count());
    }

    public function test_an_opening_post_that_was_accepted_can_be_edited_without_shortening_it(): void
    {
        $author = User::factory()->create();
        $body = str_repeat('a', self::LIMIT);

        $this->actingAs($author)
            ->post(route('forum.threads.store', $this->board), $this->thread($body))
            ->assertSessionDoesntHaveErrors();

        $thread = ForumThread::query()->firstOrFail();
        $post = ForumPost::query()->firstOrFail();

        $this->actingAs($author)
            ->put(route('forum.posts.update', [$this->board, $thread, $post]), ['body' => $body])
            ->assertSessionDoesntHaveErrors()
            ->assertRedirect();
    }

    public function test_the_api_takes_the_longest_opening_post_and_refuses_one_more_character(): void
    {
        Sanctum::actingAs(User::factory()->create(), ['*']);

        $this->postJson(route('api.v1.forum.threads.store', $this->board), $this->thread(str_repeat('a', self::LIMIT)))
            ->assertCreated();

        $refused = $this->postJson(route('api.v1.forum.threads.store', $this->board), $this->thread(str_repeat('a', self::LIMIT + 1), 'Another'))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('body');

        $this->assertStringContainsString((string) self::LIMIT, $refused->json('errors.body.0'));
        $this->assertSame(1, ForumThread::count());
        $this->assertSame(1, ForumPost::count());
    }

    public function test_the_api_refuses_a_megabyte_and_saves_nothing(): void
    {
        Sanctum::actingAs(User::factory()->create(), ['*']);

        $this->postJson(route('api.v1.forum.threads.store', $this->board), $this->thread(str_repeat('a', 1_000_000)))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('body');

        $this->assertSame(0, ForumThread::count());
        $this->assertSame(0, ForumPost::count());
    }

    public function test_the_api_reference_says_how_long_an_opening_post_can_be(): void
    {
        $schema = Specification::toArray()['paths']['/v1/forum/boards/{board}/threads']['post']['requestBody']['content']['application/json']['schema'];

        $this->assertSame(self::LIMIT, $schema['properties']['body']['maxLength']);
    }

    /**
     * @return array{title: string, body: string}
     */
    private function thread(string $body, string $title = 'Where do I start?'): array
    {
        return ['title' => $title, 'body' => $body];
    }
}
