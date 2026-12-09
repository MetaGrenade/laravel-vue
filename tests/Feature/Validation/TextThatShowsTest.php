<?php

namespace Tests\Feature\Validation;

use App\Http\Requests\Commerce\ProductReviewRequest;
use App\Models\Blog;
use App\Models\DirectMessage;
use App\Models\ForumBoard;
use App\Models\ForumCategory;
use App\Models\ForumPost;
use App\Models\ForumThread;
use App\Models\SupportTicket;
use App\Models\SupportTicketMessage;
use App\Models\User;
use App\Rules\TextThatShows;
use App\Support\Spam\CommentGuard;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A title, a subject, a comment, a reply or a message with nothing in it to read is refused (app/Rules/TextThatShows.php,
 * app/Support/Text/Visible.php).
 *
 * `required` refuses what is empty once Laravel's `TrimStrings` has cut the spaces and `Str::INVISIBLE_CHARACTERS` off both ends. A
 * text-direction mark is not on that list, and `&nbsp;` is not a space to `strip_tags` and `trim`: a thread named `U+202E`, or a reply of
 * `<p>&nbsp;</p>`, was published.
 */
class TextThatShowsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    /**
     * What `TrimStrings` leaves on a one-line title: it takes the spaces and its own list off the ends, and not these.
     *
     * @return array<string, array{string}>
     */
    public static function titlesWithNothingInThem(): array
    {
        return [
            'a right-to-left override' => ["\u{202E}"],
            'an isolate' => ["\u{2066}"],
            'a tag character' => ["\u{E0041}"],
            'a control character' => ["\u{0007}"],
            'direction marks and nothing else' => ["\u{202E}\u{202C}"],
            'a zero-width space in the middle of spaces' => [" \u{200B}\u{202E}\u{200B} "],
            'a variation selector' => ["\u{FE0F}"],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function bodiesWithNothingInThem(): array
    {
        return [
            'a non-breaking space entity' => ['<p>&nbsp;</p>'],
            'two empty paragraphs with a non-breaking space' => ['<p></p><p>&nbsp;&nbsp;</p>'],
            'an ideographic space' => ["<p>\u{3000}</p>"],
            'a zero-width space' => ["<p>\u{200B}</p>"],
            'a text-direction mark' => ["<p>\u{202E}</p>"],
        ];
    }

    public function test_the_rule_refuses_a_text_with_nothing_to_read_and_says_so_in_words(): void
    {
        $validator = Validator::make(['title' => "\u{202E}"], ['title' => ['required', new TextThatShows]]);

        $this->assertTrue($validator->fails());
        $this->assertSame('The title needs something to read in it, not only spaces or characters that show as nothing.', $validator->errors()->first('title'));
    }

    public function test_the_rule_keeps_a_text_that_has_something_in_it_whatever_else_is_in_it(): void
    {
        // A paste from a web page brings zero-width spaces and soft hyphens along; the person did not put them there.
        foreach (['A title', "A\u{200B}title", "Pasted\u{00AD}title", "\u{202E}title", 'Two  spaces', "\u{00A0}title\u{00A0}", '<3', '山田'] as $text) {
            $this->assertFalse(Validator::make(['title' => $text], ['title' => [new TextThatShows]])->fails(), 'the rule refused '.json_encode($text));
        }
    }

    public function test_the_rule_leaves_what_is_not_text_to_the_other_rules(): void
    {
        foreach ([null, '', ['Ada'], 12] as $value) {
            $this->assertFalse(Validator::make(['title' => $value], ['title' => [new TextThatShows]])->fails(), 'the rule judged '.json_encode($value));
        }
    }

    #[DataProvider('titlesWithNothingInThem')]
    public function test_a_thread_cannot_be_started_with_a_title_that_shows_nothing(string $title): void
    {
        [$board] = $this->forum();
        $member = User::factory()->create();

        $this->actingAs($member)->post(route('forum.threads.store', $board), ['title' => $title, 'body' => '<p>A real post.</p>'])
            ->assertSessionHasErrors('title');

        // The one the fixture made is the only thread.
        $this->assertSame(1, ForumThread::query()->count());
    }

    public function test_a_thread_with_a_title_that_has_a_zero_width_space_in_it_is_still_started(): void
    {
        [$board] = $this->forum();
        $member = User::factory()->create();

        $this->actingAs($member)->post(route('forum.threads.store', $board), ['title' => "Pasted\u{200B} title", 'body' => '<p>A real post.</p>'])
            ->assertSessionHasNoErrors();

        $this->assertSame(1, ForumThread::query()->where('title', "Pasted\u{200B} title")->count());
    }

    #[DataProvider('bodiesWithNothingInThem')]
    public function test_a_thread_cannot_be_started_with_an_opening_post_that_shows_nothing(string $body): void
    {
        [$board] = $this->forum();
        $member = User::factory()->create();

        $this->actingAs($member)->post(route('forum.threads.store', $board), ['title' => 'A real title', 'body' => $body])
            ->assertSessionHasErrors('body');

        $this->assertSame(1, ForumThread::query()->count());
        $this->assertSame(1, ForumPost::query()->count());
    }

    #[DataProvider('bodiesWithNothingInThem')]
    public function test_a_reply_cannot_be_posted_that_shows_nothing(string $body): void
    {
        [$board, $thread] = $this->forum();
        $member = User::factory()->create();

        $this->actingAs($member)->post(route('forum.posts.store', [$board, $thread]), ['body' => $body])
            ->assertSessionHasErrors('body');

        $this->assertSame(1, ForumPost::query()->count());
    }

    #[DataProvider('bodiesWithNothingInThem')]
    public function test_a_post_cannot_be_edited_into_one_that_shows_nothing(string $body): void
    {
        [$board, $thread, $post] = $this->forum();

        $this->actingAs($post->author)->put(route('forum.posts.update', [$board, $thread, $post]), ['body' => $body])
            ->assertSessionHasErrors('body');

        $this->assertSame('<p>The opening post.</p>', $post->fresh()->body);
    }

    public function test_a_reply_with_a_sign_in_it_that_is_not_a_tag_is_still_posted(): void
    {
        [$board, $thread] = $this->forum();
        $member = User::factory()->create();

        $this->actingAs($member)->post(route('forum.posts.store', [$board, $thread]), ['body' => '<p>&lt;3</p>'])
            ->assertSessionHasNoErrors();
        $this->actingAs($member)->post(route('forum.posts.store', [$board, $thread]), ['body' => '<p>I <3 you</p>'])
            ->assertSessionHasNoErrors();

        $this->assertSame(3, ForumPost::query()->count());
    }

    public function test_a_thread_cannot_be_renamed_to_one_that_shows_nothing(): void
    {
        [$board, $thread] = $this->forum();

        $this->actingAs($thread->author)->put(route('forum.threads.update', [$board, $thread]), ['title' => "\u{202E}"])
            ->assertSessionHasErrors('title');

        $this->assertSame('The opening thread', $thread->fresh()->title);
    }

    public function test_the_api_refuses_what_the_forum_form_refuses(): void
    {
        [$board, $thread, $post] = $this->forum();
        $member = User::factory()->create();

        Sanctum::actingAs($member, ['*']);

        $this->postJson(route('api.v1.forum.threads.store', $board), ['title' => "\u{202E}", 'body' => '<p>Real.</p>'])
            ->assertUnprocessable()->assertJsonValidationErrors('title');
        $this->postJson(route('api.v1.forum.threads.store', $board), ['title' => 'Real', 'body' => '<p>&nbsp;</p>'])
            ->assertUnprocessable()->assertJsonValidationErrors('body');
        $this->postJson(route('api.v1.forum.posts.store', [$board, $thread]), ['body' => '<p>&nbsp;</p>'])
            ->assertUnprocessable()->assertJsonValidationErrors('body');

        Sanctum::actingAs($post->author, ['*']);

        $this->patchJson(route('api.v1.forum.posts.update', [$board, $thread, $post]), ['body' => "<p>\u{200B}</p>"])
            ->assertUnprocessable()->assertJsonValidationErrors('body');
        $this->patchJson(route('api.v1.forum.threads.update', [$board, $thread]), ['title' => "\u{202E}"])
            ->assertUnprocessable()->assertJsonValidationErrors('title');

        $this->assertSame(1, ForumThread::query()->count());
        $this->assertSame(1, ForumPost::query()->count());
        $this->assertSame('<p>The opening post.</p>', $post->fresh()->body);
    }

    public function test_a_comment_that_shows_nothing_is_refused(): void
    {
        $blog = Blog::factory()->published()->create(['comments_enabled' => true]);
        $member = User::factory()->create();

        foreach (["\u{202E}", "\u{E0041}"] as $body) {
            $this->actingAs($member)
                ->withSession([CommentGuard::SESSION_TOKEN_KEY => 'token-123'])
                ->postJson(route('blogs.comments.store', ['blog' => $blog->slug]), ['body' => $body, 'captcha_token' => 'token-123', 'honeypot' => ''])
                ->assertUnprocessable()->assertJsonValidationErrors('body');
        }

        Sanctum::actingAs($member, ['*']);

        $this->withSession([CommentGuard::SESSION_TOKEN_KEY => 'token-123'])
            ->postJson(route('api.v1.blogs.comments.store', $blog), ['body' => "\u{202E}", 'captcha_token' => 'token-123', 'honeypot' => ''])
            ->assertUnprocessable()->assertJsonValidationErrors('body');

        $this->assertSame(0, $blog->comments()->count());
    }

    public function test_a_support_ticket_and_its_reply_that_show_nothing_are_refused(): void
    {
        $member = User::factory()->create();

        $this->actingAs($member)->post(route('support.tickets.store'), ['subject' => "\u{202E}", 'body' => 'A real question.', 'priority' => 'medium'])
            ->assertSessionHasErrors('subject');
        $this->actingAs($member)->post(route('support.tickets.store'), ['subject' => 'A real subject', 'body' => "\u{202E}\u{202E}\u{202E}", 'priority' => 'medium'])
            ->assertSessionHasErrors('body');

        $this->assertSame(0, SupportTicket::query()->count());

        $ticket = SupportTicket::factory()->create(['user_id' => $member->id, 'status' => 'open']);

        $this->actingAs($member)->post(route('support.tickets.messages.store', $ticket), ['body' => "\u{202E}\u{202E}\u{202E}"])
            ->assertSessionHasErrors('body');

        $this->assertSame(0, SupportTicketMessage::query()->count());
    }

    public function test_a_message_to_a_member_that_shows_nothing_is_not_sent(): void
    {
        $sender = User::factory()->create();
        $recipient = User::factory()->create();

        // `&nbsp;` is the one a word processor puts in; the others are what `trim` does not take off.
        foreach (['&nbsp;', "\u{202E}", '<p>&#8203;</p>', "\u{3000}\u{200B}\u{2060}\u{202E}"] as $body) {
            $this->actingAs($sender)->post(route('messages.store', $recipient), ['body' => $body])
                ->assertSessionHasErrors('body');
        }

        $this->assertSame(0, DirectMessage::query()->count());
    }

    public function test_a_review_that_shows_nothing_is_refused(): void
    {
        $rules = (new ProductReviewRequest)->rules();

        $nothing = Validator::make(['rating' => 5, 'title' => "\u{202E}", 'body' => str_repeat("\u{202E}", 12)], $rules);

        $this->assertTrue($nothing->errors()->has('title'));
        $this->assertTrue($nothing->errors()->has('body'));

        $something = Validator::make(['rating' => 5, 'title' => 'Great', 'body' => 'Works exactly as described.'], $rules);

        $this->assertFalse($something->fails());
    }

    /**
     * @return array{0: ForumBoard, 1: ForumThread, 2: ForumPost}
     */
    private function forum(): array
    {
        $category = ForumCategory::create(['title' => 'General', 'slug' => 'general', 'description' => 'General', 'position' => 1]);
        $board = ForumBoard::create(['forum_category_id' => $category->id, 'title' => 'Announcements', 'slug' => 'announcements', 'description' => 'Announcements', 'position' => 1]);
        $author = User::factory()->create();

        $thread = ForumThread::create([
            'forum_board_id' => $board->id,
            'user_id' => $author->id,
            'title' => 'The opening thread',
            'slug' => 'the-opening-thread',
            'is_locked' => false,
            'is_pinned' => false,
            'is_published' => true,
            'views' => 0,
            'last_posted_at' => now(),
            'last_post_user_id' => $author->id,
        ]);

        $post = ForumPost::create(['forum_thread_id' => $thread->id, 'user_id' => $author->id, 'body' => '<p>The opening post.</p>']);

        return [$board, $thread, $post];
    }
}
