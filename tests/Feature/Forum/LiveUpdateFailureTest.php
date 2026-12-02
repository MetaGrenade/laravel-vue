<?php

namespace Tests\Feature\Forum;

use App\Events\ForumPostCreated;
use App\Jobs\NotifyMembers;
use App\Models\AutomodRule;
use App\Models\ForumAttachment;
use App\Models\ForumBoard;
use App\Models\ForumCategory;
use App\Models\ForumPost;
use App\Models\ForumThread;
use App\Models\User;
use App\Notifications\ForumThreadUpdated;
use App\Support\Forum\ForumReview;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Request;
use Illuminate\Broadcasting\Broadcasters\PusherBroadcaster;
use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Contracts\Broadcasting\ShouldRescue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use Pusher\Pusher;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * A reply that is posted stays posted when the live update to the people reading the thread cannot be sent (Pusher cannot be reached,
 * or does not answer): the post is saved, the author goes on to the thread, the files are attached, the members are told and the
 * author earns the reputation, and the failure is reported for the person who runs the site.
 *
 * The live update (`ForumPostCreated`) was sent in the request, before the rest of what follows a reply, and a failure of it ended the
 * request in an error page after the reply had been saved: the author saw a 500 for a reply that was there, the files they had
 * attached were not, and neither was the reputation or the Discord crosspost, which are the listeners that run after it.
 *
 * The Pusher client here is the real one with the real broadcaster; only the HTTP client under it is replaced by one that cannot
 * connect, so what is thrown is what the site gets from an outage.
 */
class LiveUpdateFailureTest extends TestCase
{
    use RefreshDatabase;

    private ForumBoard $board;

    private ForumThread $thread;

    /** How many times a live update was tried. */
    private int $tries = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');

        foreach (['admin', 'editor', 'moderator'] as $role) {
            Role::findOrCreate($role);
        }

        $category = ForumCategory::create(['title' => 'General', 'slug' => 'general', 'description' => 'Chat', 'position' => 1]);
        $this->board = ForumBoard::create(['forum_category_id' => $category->id, 'title' => 'The lounge', 'slug' => 'the-lounge', 'description' => 'Chat', 'position' => 1]);
        $this->thread = ForumThread::create([
            'forum_board_id' => $this->board->id,
            'user_id' => $this->member()->id,
            'title' => 'Welcome',
            'slug' => 'welcome-'.Str::random(4),
            'excerpt' => 'Welcome',
            'is_locked' => false,
            'is_pinned' => false,
            'is_published' => true,
            'views' => 0,
            'last_posted_at' => now()->subDay(),
            'last_post_user_id' => null,
        ]);
    }

    private function member(array $attributes = []): User
    {
        return User::factory()->create($attributes + ['created_at' => now()->subDays(60)]);
    }

    /** Makes every live update fail the way an unreachable Pusher does, and counts the tries. */
    private function pusherCannotBeReached(): void
    {
        $guzzle = new GuzzleClient(['handler' => HandlerStack::create(function (RequestInterface $request) {
            $this->tries++;

            return Create::rejectionFor(new ConnectException('Could not resolve host: api-mt1.pusher.com', $request));
        })]);

        $pusher = new Pusher('phpunit-key', 'phpunit-secret', 'phpunit-1', ['cluster' => 'mt1', 'useTLS' => true], $guzzle);

        // A driver of its own: the default one is already in use by the time a test runs, and keeps the connection it was made with.
        Broadcast::extend('unreachable', fn () => new PusherBroadcaster($pusher));
        config(['broadcasting.connections.unreachable' => ['driver' => 'unreachable'], 'broadcasting.default' => 'unreachable']);
    }

    #[Test]
    public function a_reply_is_posted_when_pusher_cannot_be_reached(): void
    {
        Exceptions::fake();
        $this->pusherCannotBeReached();

        $author = $this->member();

        $this->actingAs($author)
            ->post(route('forum.posts.store', [$this->board, $this->thread]), ['body' => '<p>Hello, everybody.</p>'])
            ->assertRedirect()
            ->assertSessionHas('success', 'Reply posted successfully.');

        $this->assertSame(1, $this->tries, 'The live update was not tried.');

        $post = ForumPost::query()->sole();
        $this->assertSame($author->id, $post->user_id);
        $this->assertSame($author->id, $this->thread->fresh()->last_post_user_id);
        $this->assertSame(5, $author->fresh()->reputation_points, 'The reputation for the reply was not recorded.');
        $this->assertDatabaseCount('forum_thread_reads', 1);

        Exceptions::assertReported(fn (BroadcastException $e): bool => true);
    }

    #[Test]
    public function what_listens_for_a_new_reply_still_hears_of_it_when_pusher_cannot_be_reached(): void
    {
        Exceptions::fake();
        $this->pusherCannotBeReached();

        // The companion Discord package crossposts from a listener of this event, and the framework sends the live update before it runs them.
        $heard = [];
        Event::listen(ForumPostCreated::class, function (ForumPostCreated $event) use (&$heard) {
            $heard[] = $event->post->id;
        });

        $this->actingAs($this->member())
            ->post(route('forum.posts.store', [$this->board, $this->thread]), ['body' => '<p>Is anyone listening?</p>'])
            ->assertRedirect();

        $this->assertSame([ForumPost::query()->sole()->id], $heard, 'A listener of the event was not run.');
    }

    #[Test]
    public function a_reply_is_posted_after_the_limit_when_pusher_takes_the_connection_and_never_answers(): void
    {
        Exceptions::fake();

        // A socket that is listening and never answers: the operating system accepts the connection and nobody reads it.
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        $this->assertIsResource($server, "No socket to listen on: $error");
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1);

        // Built the way the site builds it from its settings (a limit of 2 seconds), pointed at that socket.
        $pusher = app(BroadcastManager::class)->pusher([
            'key' => 'phpunit-key',
            'secret' => 'phpunit-secret',
            'app_id' => 'phpunit-1',
            'options' => ['host' => '127.0.0.1', 'port' => $port, 'scheme' => 'http', 'useTLS' => false, 'timeout' => 2],
            'client_options' => ['connect_timeout' => 2],
        ]);
        Broadcast::extend('silent', fn () => new PusherBroadcaster($pusher));
        config(['broadcasting.connections.silent' => ['driver' => 'silent'], 'broadcasting.default' => 'silent']);

        $author = $this->member();

        $started = microtime(true);
        $this->actingAs($author)
            ->post(route('forum.posts.store', [$this->board, $this->thread]), ['body' => '<p>Anybody there?</p>'])
            ->assertRedirect()
            ->assertSessionHas('success', 'Reply posted successfully.');
        $took = microtime(true) - $started;

        fclose($server);

        $this->assertGreaterThan(1.8, $took, 'The live update was not waited for.');
        $this->assertLessThan(15, $took, 'The reply waited much longer than the limit of 2 seconds.');
        $this->assertSame(1, ForumPost::query()->count());
        $this->assertSame(5, $author->fresh()->reputation_points);
        Exceptions::assertReported(fn (BroadcastException $e): bool => true);
    }

    #[Test]
    public function the_files_of_the_reply_are_attached_when_pusher_cannot_be_reached(): void
    {
        Exceptions::fake();
        $this->pusherCannotBeReached();

        $this->actingAs($this->member())
            ->post(route('forum.posts.store', [$this->board, $this->thread]), [
                'body' => '<p>See the note.</p>',
                'attachments' => [UploadedFile::fake()->createWithContent('note.txt', 'hello')],
            ])
            ->assertRedirect()
            ->assertSessionHas('success', 'Reply posted successfully.');

        $this->assertSame(1, ForumAttachment::query()->count(), 'The reply was posted without its file.');
        $this->assertSame(ForumPost::query()->sole()->id, ForumAttachment::query()->sole()->forum_post_id);
    }

    #[Test]
    public function the_members_following_the_thread_are_told_when_pusher_cannot_be_reached(): void
    {
        Exceptions::fake();
        // Only this job is kept from running: the live update goes through the same dispatcher, and has to be sent for real.
        Bus::fake([NotifyMembers::class]);
        $this->pusherCannotBeReached();

        $follower = $this->member();
        $this->thread->subscribers()->attach($follower);

        $this->actingAs($this->member())
            ->post(route('forum.posts.store', [$this->board, $this->thread]), ['body' => '<p>Anyone here?</p>'])
            ->assertRedirect();

        $queued = Bus::dispatched(NotifyMembers::class);
        $this->assertCount(1, $queued, 'Nobody following the thread was told.');
        $this->assertInstanceOf(ForumThreadUpdated::class, $queued->first()->notification);
    }

    #[Test]
    public function the_api_answers_201_when_pusher_cannot_be_reached(): void
    {
        Exceptions::fake();
        $this->pusherCannotBeReached();

        Sanctum::actingAs($this->member(), ['*']);

        $this->postJson(route('api.v1.forum.posts.store', [$this->board, $this->thread]), ['body' => '<p>From the API.</p>'])
            ->assertCreated();

        $this->assertSame(1, ForumPost::query()->count());
    }

    #[Test]
    public function a_moderator_can_approve_a_held_reply_when_pusher_cannot_be_reached(): void
    {
        Exceptions::fake();
        AutomodRule::factory()->words(['cheap watches'])->create();

        $author = $this->member();
        $this->actingAs($author)->post(route('forum.posts.store', [$this->board, $this->thread]), ['body' => '<p>cheap watches</p>'])->assertRedirect();
        $held = ForumPost::query()->withoutGlobalScope(ForumPost::VISIBLE)->whereNotNull('held_at')->sole();

        $this->pusherCannotBeReached();

        $this->assertTrue(app(ForumReview::class)->approveReply($held));

        $this->assertNull($held->fresh()->held_at);
        $this->assertSame(5, $author->fresh()->reputation_points);
        $this->assertSame(1, $this->tries);
    }

    #[Test]
    public function the_live_update_is_sent_at_once_and_may_fail_without_ending_the_request(): void
    {
        $this->assertContains(ShouldBroadcastNow::class, class_implements(ForumPostCreated::class));
        $this->assertContains(ShouldRescue::class, class_implements(ForumPostCreated::class));
    }
}
