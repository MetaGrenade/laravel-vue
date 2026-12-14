<?php

namespace Tests\Feature\Api;

use App\Models\ForumBoard;
use App\Models\ForumCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The answer to a call that makes something is the thing as it is in memory, and a column the call did not give is filled in by the
 * database, so a thread said `"is_locked": null` and a ticket `"status": null` where a read of the same record says `false` and `pending`.
 * A client that follows the reference (`status` is a string) broke on the first answer and not on any later one.
 */
class CreatedAnswersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'editor', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'moderator', 'guard_name' => 'web']);
    }

    #[Test]
    public function a_new_thread_says_what_a_read_of_it_says(): void
    {
        Notification::fake();
        Event::fake();

        $category = ForumCategory::create(['title' => 'General', 'slug' => 'general', 'description' => 'General', 'position' => 1]);
        $board = ForumBoard::create(['forum_category_id' => $category->id, 'title' => 'News', 'slug' => 'news', 'description' => 'News', 'position' => 1]);

        Sanctum::actingAs(User::factory()->create(), ['*']);

        $made = $this->postJson(route('api.v1.forum.threads.store', $board), ['title' => 'Made over the API', 'body' => '<p>First content</p>'])
            ->assertCreated()
            ->assertJsonPath('thread.is_locked', false)
            ->assertJsonPath('thread.is_pinned', false)
            ->assertJsonPath('thread.views', 0)
            ->json('thread');

        $read = $this->getJson('/api/v1/forum/threads/'.$made['slug'])->assertOk()->json('data');

        $this->assertSame($this->nullFields($read), $this->nullFields($made), 'the new thread has a null where a read of it does not, or the other way round');
    }

    #[Test]
    public function a_new_ticket_says_what_a_read_of_it_says(): void
    {
        $user = User::factory()->create();

        Sanctum::actingAs($user, ['*']);

        $made = $this->postJson('/api/v1/support/tickets', ['subject' => 'Made over the API', 'body' => 'Need some help.'])
            ->assertCreated()
            ->assertJsonPath('status', 'pending')
            ->json();

        $read = $this->getJson('/api/v1/support/tickets/'.$made['id'])->assertOk()->json();

        $this->assertSame('pending', $read['status']);
        $this->assertSame($this->nullFields($read), $this->nullFields($made), 'the new ticket has a null where a read of it does not, or the other way round');
    }

    /**
     * The fields of an answer that are null, by name.
     *
     * @param  array<string, mixed>  $answer
     * @return list<string>
     */
    private function nullFields(array $answer): array
    {
        $names = array_keys(array_filter($answer, fn ($value) => $value === null));

        sort($names);

        return $names;
    }
}
