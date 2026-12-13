<?php

namespace Tests\Feature\Api;

use App\Models\Blog;
use App\Models\BlogComment;
use App\Models\ForumBoard;
use App\Models\ForumCategory;
use App\Models\ForumThread;
use App\Models\User;
use App\Support\Errors\JsonErrorMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * docs/api.md says an error "always has a `message`". `abort(403)` has no words, and Laravel answered with `{"message":""}`, so a client
 * that shows the message of a refusal showed nothing.
 */
class ErrorMessagesTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_refusal_that_was_given_no_words_is_given_the_words_for_its_status(): void
    {
        $blog = Blog::factory()->published()->create(['comments_enabled' => true]);
        $author = User::factory()->create(['email_verified_at' => now()]);
        $comment = BlogComment::factory()->for($blog)->for($author)->create();

        Sanctum::actingAs($author, ['*']);

        // You may not report your own comment: a 403 the policy gives no text.
        $this->postJson(route('api.v1.blogs.comments.report', [$blog, $comment]), ['reason_category' => 'spam'])
            ->assertForbidden()
            ->assertJsonPath('message', __('errors.actions.403'));
    }

    #[Test]
    public function a_page_that_is_not_there_for_this_client_says_so_in_words(): void
    {
        $category = ForumCategory::create(['title' => 'General', 'slug' => 'general', 'description' => 'General', 'position' => 1]);
        $board = ForumBoard::create(['forum_category_id' => $category->id, 'title' => 'News', 'slug' => 'news', 'description' => 'News', 'position' => 1]);
        $thread = ForumThread::create([
            'forum_board_id' => $board->id,
            'user_id' => User::factory()->create()->id,
            'title' => 'Not out yet',
            'slug' => 'not-out-yet',
            'excerpt' => 'Not out yet',
            'is_locked' => false,
            'is_pinned' => false,
            'is_published' => false,
            'views' => 0,
            'last_posted_at' => now(),
        ]);

        $this->getJson('/api/v1/forum/threads/'.$thread->slug)
            ->assertNotFound()
            ->assertJsonPath('message', __('errors.actions.404'));
    }

    #[Test]
    public function a_refusal_that_has_words_of_its_own_keeps_them(): void
    {
        $this->postJson('/api/v1/polls/anything/vote', ['option_id' => 1])
            ->assertUnauthorized()
            ->assertJsonPath('message', 'Unauthenticated.');

        Sanctum::actingAs(User::factory()->create(), ['profile:read']);

        $this->postJson('/api/v1/polls/anything/vote', ['option_id' => 1])
            ->assertForbidden()
            ->assertJsonPath('scope', 'polls:vote');
    }

    #[Test]
    public function an_answer_that_is_not_a_refusal_is_left_alone(): void
    {
        $this->assertSame('', JsonErrorMessage::given(new JsonResponse(['message' => ''], 200))->getData(true)['message']);
        $this->assertSame(['data' => []], JsonErrorMessage::given(new JsonResponse(['data' => []], 404))->getData(true));
    }

    #[Test]
    public function only_an_empty_message_is_replaced(): void
    {
        $given = JsonErrorMessage::given(new JsonResponse(['message' => 'No.', 'errors' => ['a' => ['b']]], 422));

        $this->assertSame(['message' => 'No.', 'errors' => ['a' => ['b']]], $given->getData(true));

        $this->assertSame(
            ['message' => '', 'extra' => 1],
            JsonErrorMessage::given(new JsonResponse(['message' => '', 'extra' => 1], 399))->getData(true),
        );
    }

    #[Test]
    public function a_status_the_site_has_no_words_for_gets_the_standard_name(): void
    {
        $given = JsonErrorMessage::given(new JsonResponse(['message' => '', 'kept' => true], 409));

        $this->assertSame(['message' => 'Conflict', 'kept' => true], $given->getData(true));
        $this->assertSame(409, $given->getStatusCode());
    }

    #[Test]
    public function an_answer_that_is_not_json_is_left_alone(): void
    {
        $response = new Response('', 403);

        $this->assertSame($response, JsonErrorMessage::given($response));
        $this->assertSame('', $response->getContent());
    }
}
