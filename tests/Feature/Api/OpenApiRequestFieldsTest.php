<?php

namespace Tests\Feature\Api;

use App\Models\Blog;
use App\Models\BlogComment;
use App\Models\ForumBoard;
use App\Models\ForumCategory;
use App\Models\ForumPost;
use App\Models\ForumThread;
use App\Models\Poll;
use App\Models\PollOption;
use App\Models\SupportTicket;
use App\Models\User;
use App\Support\OpenApi\Specification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The API reference says which fields a call needs, and the site says which it does when it is sent none. They must be the same list:
 * a client is written from the first, and found out about the second only by being refused (the comment call needed a `captcha_token`
 * the reference never mentioned).
 */
class OpenApiRequestFieldsTest extends TestCase
{
    use RefreshDatabase;

    /** The call that makes a key is the one that needs none. */
    private const NO_KEY = 'POST /v1/auth/token';

    #[Test]
    public function every_call_that_takes_a_body_asks_for_exactly_the_fields_the_reference_says_are_required(): void
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        $records = $this->records();
        $checked = 0;
        $differences = [];

        foreach (Specification::toArray()['paths'] as $path => $methods) {
            foreach ($methods as $method => $operation) {
                $schema = $this->bodySchema($operation);

                if ($schema === null) {
                    continue;
                }

                $name = strtoupper($method).' '.$path;

                if ($name !== self::NO_KEY) {
                    // A new member for each call: the limits count calls by member, and this is one call each.
                    $member = User::factory()->create();
                    $member->assignRole('admin');
                    Sanctum::actingAs($member, ['*']);
                }

                $response = $this->json($method, '/api'.$this->address($path, $records), []);

                $asked = array_values(array_unique(array_map(
                    fn (string $field): string => explode('.', $field)[0],
                    array_keys((array) $response->json('errors', [])),
                )));
                $said = array_values((array) ($schema['required'] ?? []));
                sort($asked);
                sort($said);

                if ($response->status() !== 422 || $asked !== $said) {
                    $differences[$name] = 'answered '.$response->status().' and asked for ['.implode(', ', $asked).'], the reference says ['.implode(', ', $said).']';
                }

                $checked++;
            }
        }

        $this->assertGreaterThan(10, $checked, 'the reference was expected to have more calls with a body than this');
        $this->assertSame([], $differences);
    }

    /**
     * @param  array<string, mixed>  $operation
     * @return array<string, mixed>|null
     */
    private function bodySchema(array $operation): ?array
    {
        $content = $operation['requestBody']['content'] ?? null;

        return $content === null ? null : (array_values($content)[0]['schema'] ?? null);
    }

    /**
     * @param  array<string, string|int>  $records
     */
    private function address(string $path, array $records): string
    {
        $path = str_starts_with($path, '/v1/polls/') ? str_replace('{slug}', (string) $records['poll'], $path) : $path;

        return strtr($path, [
            '{slug}' => (string) $records['blog'],
            '{comment}' => (string) $records['comment'],
            '{board}' => (string) $records['board'],
            '{thread}' => (string) $records['thread'],
            '{post}' => (string) $records['post'],
            '{ticket}' => (string) $records['ticket'],
        ]);
    }

    /**
     * One of everything the addresses of the calls name.
     *
     * @return array<string, string|int>
     */
    private function records(): array
    {
        $author = User::factory()->create();

        $blog = Blog::factory()->published()->create(['comments_enabled' => true]);
        $comment = BlogComment::factory()->for($blog)->for($author)->create();

        $poll = Poll::factory()->published()->create();
        PollOption::factory()->count(2)->create(['poll_id' => $poll->id]);

        $category = ForumCategory::create(['title' => 'General', 'slug' => 'general', 'description' => 'General', 'position' => 1]);
        $board = ForumBoard::create(['forum_category_id' => $category->id, 'title' => 'News', 'slug' => 'news', 'description' => 'News', 'position' => 1]);
        $thread = ForumThread::create([
            'forum_board_id' => $board->id,
            'user_id' => $author->id,
            'title' => 'A thread',
            'slug' => Str::slug('a-thread-'.Str::random(6)),
            'excerpt' => 'A thread',
            'is_locked' => false,
            'is_pinned' => false,
            'is_published' => true,
            'views' => 0,
            'last_posted_at' => now(),
            'last_post_user_id' => $author->id,
        ]);
        $post = ForumPost::create(['forum_thread_id' => $thread->id, 'user_id' => $author->id, 'body' => '<p>Body</p>']);

        $ticket = SupportTicket::factory()->create(['user_id' => $author->id, 'status' => 'open']);

        return [
            'blog' => $blog->slug,
            'comment' => $comment->id,
            'poll' => $poll->slug,
            'board' => $board->slug,
            'thread' => $thread->slug,
            'post' => $post->id,
            'ticket' => $ticket->id,
        ];
    }
}
