<?php

namespace Tests\Feature\Auth;

use App\Models\Blog;
use App\Models\BlogComment;
use App\Models\ForumBoard;
use App\Models\ForumCategory;
use App\Models\ForumPost;
use App\Models\ForumPostRevision;
use App\Models\ForumThread;
use App\Models\Poll;
use App\Models\PollOption;
use App\Models\SystemSetting;
use App\Models\User;
use App\Support\Impersonation\Impersonation;
use App\Support\Members\DirectMessages;
use App\Support\Spam\CommentGuard;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Where the site asks for a verified email address, a member who has not verified theirs cannot put anything in front of another member.
 * Reading, their own account, support and the shop stay open (docs/configuration.md).
 */
class UnverifiedMemberTest extends TestCase
{
    use RefreshDatabase;

    /** Every web write that reaches another member. A new one goes here or in OPEN_ON_PURPOSE. */
    private const WEB_WRITES = [
        'forum.threads.store',
        'forum.threads.update',
        'forum.threads.solution',
        'forum.posts.store',
        'forum.posts.update',
        'forum.posts.history.restore',
        'forum.follows.store',
        'messages.store',
        'blogs.comments.store',
        'blogs.comments.update',
        'blogs.comments.react',
        'blogs.comments.report',
    ];

    private const API_WRITES = [
        'api.v1.forum.threads.store',
        'api.v1.forum.threads.update',
        'api.v1.forum.threads.solution',
        'api.v1.forum.posts.store',
        'api.v1.forum.posts.update',
        'api.v1.blogs.comments.store',
        'api.v1.blogs.comments.update',
        'api.v1.blogs.comments.react',
        'api.v1.blogs.comments.report',
        'api.v1.polls.vote',
    ];

    /** Taking your own words or follow back, things only you see, and reports, which only staff hear of. */
    private const OPEN_ON_PURPOSE = [
        'forum.posts.destroy',
        'forum.posts.report',
        'forum.threads.report',
        'forum.threads.subscribe',
        'forum.threads.unsubscribe',
        'forum.threads.mark-read',
        'forum.boards.mark-read',
        'forum.follows.destroy',
        'forum.ignores.store',
        'forum.ignores.destroy',
        'blogs.comments.destroy',
        'blogs.comments.subscriptions.store',
        'blogs.comments.subscriptions.destroy',
        'api.v1.forum.threads.subscribe',
        'api.v1.forum.threads.unsubscribe',
        'api.v1.blogs.comments.destroy',
        'api.v1.blogs.comments.subscriptions.store',
        'api.v1.blogs.comments.subscriptions.destroy',
    ];

    private User $me;

    private User $other;

    private ForumBoard $board;

    private ForumThread $mine;

    private ForumThread $theirs;

    private ForumPost $myPost;

    private ForumPost $theirPost;

    private ForumPostRevision $revision;

    private Blog $blog;

    private BlogComment $myComment;

    private BlogComment $theirComment;

    private Poll $poll;

    private PollOption $option;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();

        $this->other = User::factory()->create();

        $category = ForumCategory::create(['title' => 'Talk', 'slug' => 'talk', 'position' => 1]);
        $this->board = ForumBoard::create(['forum_category_id' => $category->id, 'title' => 'General', 'slug' => 'general', 'position' => 1]);
    }

    /**
     * The member who does the writing, and what they wrote before: an address can stop being verified (a new one is set, or the site
     * starts to ask), so they have a thread, a post and a comment to change.
     */
    private function signedInAs(bool $verified): User
    {
        $factory = User::factory();
        $this->me = ($verified ? $factory : $factory->unverified())->create();

        [$this->mine, $this->myPost] = $this->thread($this->me, 'mine');
        [$this->theirs, $this->theirPost] = $this->thread($this->other, 'theirs');

        ForumPost::create(['forum_thread_id' => $this->mine->id, 'user_id' => $this->other->id, 'body' => '<p>An answer</p>']);

        $this->revision = ForumPostRevision::create([
            'forum_post_id' => $this->myPost->id,
            'edited_by_id' => $this->me->id,
            'body' => '<p>As it was before</p>',
            'edited_at' => now()->subHour(),
        ]);

        $this->blog = Blog::factory()->published()->create(['user_id' => $this->other->id]);
        $this->myComment = BlogComment::factory()->for($this->blog)->create(['user_id' => $this->me->id]);
        $this->theirComment = BlogComment::factory()->for($this->blog)->create(['user_id' => $this->other->id]);

        $this->poll = Poll::factory()->published()->create();
        $this->option = PollOption::factory()->create(['poll_id' => $this->poll->id]);

        $this->actingAs($this->me);

        return $this->me;
    }

    /**
     * @return array{ForumThread, ForumPost}
     */
    private function thread(User $author, string $slug): array
    {
        $thread = ForumThread::create([
            'forum_board_id' => $this->board->id,
            'user_id' => $author->id,
            'title' => ucfirst($slug),
            'slug' => $slug,
            'is_published' => true,
            'last_posted_at' => now(),
        ]);

        return [$thread, ForumPost::create(['forum_thread_id' => $thread->id, 'user_id' => $author->id, 'body' => '<p>First</p>'])];
    }

    /**
     * One write, with a payload that is accepted from a member who may make it.
     *
     * @return array{string, string, array<string, mixed>}
     */
    private function write(string $name): array
    {
        $mine = [$this->board, $this->mine];
        $theirs = [$this->board, $this->theirs];
        $report = ['reason_category' => array_key_first(config('forum.report_reasons'))];

        return match (str_replace('api.v1.', '', $name)) {
            'forum.threads.store' => ['post', route($name, $this->board), ['title' => 'Hello', 'body' => '<p>Hello</p>']],
            'forum.threads.update' => [str_starts_with($name, 'api.') ? 'patch' : 'put', route($name, $mine), ['title' => 'A new title']],
            'forum.threads.solution' => ['put', route($name, $mine), ['post_id' => ForumPost::query()->where('forum_thread_id', $this->mine->id)->max('id')]],
            'forum.posts.store' => ['post', route($name, $theirs), ['body' => '<p>A reply</p>']],
            'forum.posts.update' => [str_starts_with($name, 'api.') ? 'patch' : 'put', route($name, [...$mine, $this->myPost]), ['body' => '<p>Changed</p>']],
            'forum.posts.history.restore' => ['put', route($name, [...$mine, $this->myPost, $this->revision]), []],
            'forum.follows.store' => ['put', route($name, $this->other), []],
            'messages.store' => ['post', route($name, $this->other), ['body' => 'Hello']],
            'blogs.comments.store' => ['post', route($name, $this->blog), ['body' => 'A comment', 'captcha_token' => 'token-123', 'honeypot' => '']],
            'blogs.comments.update' => [str_starts_with($name, 'api.') ? 'patch' : 'put', route($name, [$this->blog, $this->myComment]), ['body' => 'Changed', 'captcha_token' => 'token-123']],
            'blogs.comments.react' => ['post', route($name, [$this->blog, $this->theirComment]), ['reaction' => 'like']],
            'blogs.comments.report' => ['post', route($name, [$this->blog, $this->theirComment]), $report],
            'polls.vote' => ['post', route($name, $this->poll), ['option_id' => $this->option->id]],
        };
    }

    private function send(string $name, bool $json = false): TestResponse
    {
        [$method, $url, $data] = $this->write($name);

        $this->withSession([CommentGuard::SESSION_TOKEN_KEY => 'token-123']);

        return $json ? $this->json($method, $url, $data) : $this->{$method}($url, $data);
    }

    /** Everything another member could come to see. */
    private function written(): string
    {
        $tables = [
            'forum_threads', 'forum_posts', 'forum_post_revisions', 'member_follows', 'direct_messages', 'blog_comments',
            'blog_comment_reactions', 'blog_comment_reports', 'poll_votes',
        ];

        return collect($tables)->mapWithKeys(fn (string $table) => [$table => DB::table($table)->orderBy('id')->get()])->toJson();
    }

    public static function webWrites(): iterable
    {
        foreach (self::WEB_WRITES as $name) {
            yield $name => [$name];
        }
    }

    public static function apiWrites(): iterable
    {
        foreach (self::API_WRITES as $name) {
            yield $name => [$name];
        }
    }

    #[Test]
    #[DataProvider('webWrites')]
    public function an_unverified_member_is_sent_to_verify_and_nothing_is_written(string $name): void
    {
        SystemSetting::set('email_verification_required', true);
        $this->signedInAs(verified: false);
        $before = $this->written();

        $this->send($name)->assertRedirect(route('verification.notice'));

        $this->assertSame($before, $this->written());
    }

    #[Test]
    #[DataProvider('apiWrites')]
    public function an_api_key_of_an_unverified_member_is_refused_in_words(string $name): void
    {
        SystemSetting::set('email_verification_required', true);
        Sanctum::actingAs($this->signedInAs(verified: false), ['*']);
        $before = $this->written();

        // Without `Accept: application/json` as well: a client that leaves it out is not sent to a page.
        foreach ([false, true] as $json) {
            $this->send($name, $json)->assertForbidden()->assertJsonPath('message', 'Your email address is not verified.');
        }

        $this->assertSame($before, $this->written());
    }

    #[Test]
    #[DataProvider('webWrites')]
    public function a_verified_member_can_where_the_site_asks(string $name): void
    {
        SystemSetting::set('email_verification_required', true);
        $this->signedInAs(verified: true);
        $before = $this->written();

        $response = $this->send($name, str_starts_with($name, 'blogs.'))->assertSessionHasNoErrors();

        $this->assertLessThan(400, $response->getStatusCode());
        $this->assertNotSame($before, $this->written(), 'the payload has to be one that writes, or the refusal proves nothing');
    }

    #[Test]
    #[DataProvider('apiWrites')]
    public function a_verified_members_key_can_where_the_site_asks(string $name): void
    {
        SystemSetting::set('email_verification_required', true);
        Sanctum::actingAs($this->signedInAs(verified: true), ['*']);
        $before = $this->written();

        $this->send($name, json: true)->assertSuccessful();

        $this->assertNotSame($before, $this->written());
    }

    #[Test]
    public function nothing_is_held_back_where_the_site_does_not_ask(): void
    {
        SystemSetting::set('email_verification_required', false);
        $this->signedInAs(verified: false);

        foreach (['forum.threads.store', 'forum.posts.store', 'messages.store', 'forum.follows.store'] as $name) {
            $before = $this->written();
            $this->send($name)->assertSessionHasNoErrors();
            $this->assertNotSame($before, $this->written(), $name);
        }
    }

    #[Test]
    public function support_reports_and_taking_things_back_stay_open(): void
    {
        SystemSetting::set('email_verification_required', true);
        $this->signedInAs(verified: false);

        $this->post(route('support.tickets.store'), ['subject' => 'My email has not come', 'body' => 'Help, please.', 'priority' => 'low'])
            ->assertSessionHasNoErrors()->assertRedirect(route('support'));
        $this->assertDatabaseCount('support_tickets', 1);

        $this->post(route('forum.posts.report', [$this->board, $this->theirs, $this->theirPost]), ['reason_category' => array_key_first(config('forum.report_reasons'))])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseCount('forum_post_reports', 1);

        $this->put(route('forum.ignores.store', $this->other))->assertSessionHasNoErrors();
        $this->assertDatabaseCount('forum_ignores', 1);

        $this->post(route('forum.threads.subscribe', [$this->board, $this->theirs]))->assertSessionHasNoErrors();
        $this->assertDatabaseCount('forum_thread_subscriptions', 1);

        $this->delete(route('blogs.comments.destroy', [$this->blog, $this->myComment]))->assertSuccessful();
        $this->assertModelMissing($this->myComment);
    }

    #[Test]
    #[DataProvider('verifiedOrNot')]
    public function the_pages_offer_only_what_will_be_accepted(bool $verified): void
    {
        SystemSetting::set('email_verification_required', true);
        $this->signedInAs($verified);

        $this->get(route('forum.threads.show', [$this->board, $this->mine]))->assertInertia(fn (Assert $page) => $page
            ->where('auth.verifyEmail', ! $verified)
            ->where('thread.permissions.canReply', $verified)
            ->where('thread.permissions.canEdit', $verified)
            ->where('thread.permissions.canMarkSolution', $verified)
            ->where('posts.data.0.permissions.canEdit', $verified));

        $this->get(route('forum.posts.history', [$this->board, $this->mine, $this->myPost]))->assertInertia(fn (Assert $page) => $page
            ->where('post.permissions.canRestore', $verified));

        $this->get(route('messages.show', $this->other))->assertInertia(fn (Assert $page) => $page
            ->where('blocked', $verified ? null : 'unverified'));

        $this->get(route('members.show', $this->other))->assertInertia(fn (Assert $page) => $page
            ->where('follow.can', $verified)
            ->where('message.can', $verified));

        $this->get(route('blogs.view', $this->blog->slug))->assertInertia(fn (Assert $page) => $page
            ->where('comments.data', fn ($comments) => collect($comments)->pluck('permissions.can_update', 'id')->get($this->myComment->id) === $verified)
            ->where('comments.data', fn ($comments) => collect($comments)->pluck('permissions.can_report', 'id')->get($this->theirComment->id) === $verified));

        // A new thread is refused before it is written, not after.
        $create = $this->get(route('forum.threads.create', $this->board));
        $verified ? $create->assertOk() : $create->assertRedirect(route('verification.notice'));
    }

    public static function verifiedOrNot(): iterable
    {
        yield 'verified' => [true];
        yield 'not verified' => [false];
    }

    #[Test]
    public function the_messaging_service_refuses_too(): void
    {
        SystemSetting::set('email_verification_required', true);

        try {
            app(DirectMessages::class)->send(User::factory()->unverified()->create(), $this->other, 'Hello');
            $this->fail('the message was sent');
        } catch (ValidationException $refusal) {
            $this->assertSame(['Verify your email address to send messages.'], $refusal->errors()['user']);
        }

        $this->assertDatabaseCount('direct_messages', 0);
    }

    #[Test]
    public function staff_viewing_as_the_member_are_not_shown_the_banner(): void
    {
        $this->seed(RolePermissionSeeder::class);
        SystemSetting::set('email_verification_required', true);
        $member = User::factory()->unverified()->create();

        $this->actingAs(User::factory()->create()->assignRole('admin'))
            ->post(route('acp.users.impersonate', $member), ['reason' => 'Looking into a ticket.'])
            ->assertSessionHas(Impersonation::SESSION_KEY);

        $this->get(route('messages.index'))->assertInertia(fn (Assert $page) => $page
            ->where('auth.user.id', $member->id)
            ->where('auth.verifyEmail', false));
    }

    #[Test]
    public function the_verification_page_asks_for_an_address_where_the_site_made_one_up(): void
    {
        foreach (['steam_123@oauth.local' => true, 'someone@example.com' => false] as $email => $madeUp) {
            $this->actingAs(User::factory()->unverified()->create(['email' => $email]))
                ->get(route('verification.notice'))
                ->assertInertia(fn (Assert $page) => $page->component('auth/VerifyEmail')->where('madeUpAddress', $madeUp));
        }
    }

    #[Test]
    public function every_write_in_the_community_is_either_held_back_or_open_on_purpose(): void
    {
        $writes = [...self::WEB_WRITES, ...self::API_WRITES];
        $found = [];

        foreach (Route::getRoutes() as $route) {
            $name = (string) $route->getName();
            $middleware = $route->gatherMiddleware();

            if (array_intersect($route->methods(), ['POST', 'PUT', 'PATCH', 'DELETE']) === []
                || ! preg_match('/^(api\.v1\.)?(forum|blogs\.comments|messages|polls)\./', $name)
                || preg_grep('/^role:/', array_filter($middleware, 'is_string')) !== []) {
                continue;
            }

            $found[] = $name;
            $this->assertContains($name, [...$writes, ...self::OPEN_ON_PURPOSE], "{$name}: does it put something in front of another member? Add `verified` to the route and list it here, or list it as open.");
            $this->assertSame(in_array($name, $writes, true), in_array('verified', $middleware, true), $name);
        }

        $this->assertEqualsCanonicalizing([...$writes, ...self::OPEN_ON_PURPOSE], $found);
    }
}
