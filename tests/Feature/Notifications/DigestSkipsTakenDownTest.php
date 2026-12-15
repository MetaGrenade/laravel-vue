<?php

namespace Tests\Feature\Notifications;

use App\Jobs\NotifyMembers;
use App\Jobs\SendEmailDigests;
use App\Models\Blog;
use App\Models\BlogComment;
use App\Models\EmailDigestItem;
use App\Models\ForumBoard;
use App\Models\ForumCategory;
use App\Models\ForumPost;
use App\Models\ForumThread;
use App\Models\User;
use App\Notifications\BlogCommentPosted;
use App\Notifications\DailyDigest;
use App\Notifications\ForumThreadUpdated;
use App\Support\Members\DirectMessages;
use App\Support\Moderation\MemberContent;
use App\Support\Notifications\EmailDigest;
use Closure;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification as NotificationFacade;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A line kept for the morning email is not sent when what it is about was taken down in the meantime.
 *
 * The queue is only part of the wait: a member who gets one email a day has the line held for up to a day, and a moderator who clears out
 * a spammer an hour after the post was made used to leave the excerpt in the mailbox of every follower the next morning
 * (docs/email-digests.md). The line now remembers the reply or comment it is about, and the morning job asks again.
 */
class DigestSkipsTakenDownTest extends TestCase
{
    use RefreshDatabase;

    private ForumThread $thread;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();

        NotificationFacade::fake();

        $category = ForumCategory::create(['title' => 'General', 'slug' => 'general', 'description' => 'Chat', 'position' => 1]);
        $board = ForumBoard::create(['forum_category_id' => $category->id, 'title' => 'The lounge', 'slug' => 'the-lounge', 'description' => 'Chat', 'position' => 1]);
        $this->thread = ForumThread::create([
            'forum_board_id' => $board->id,
            'user_id' => User::factory()->create()->id,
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

        $this->member = User::factory()->create();

        foreach (['forums', 'blogs', 'messages'] as $category) {
            $this->member->notificationSettings()->create(['category' => $category, 'channel_mail' => true, 'channel_push' => true, 'channel_database' => true, 'daily_digest' => true]);
        }
    }

    private function reply(string $body, ?ForumThread $thread = null): ForumPost
    {
        $thread ??= $this->thread;

        return ForumPost::create(['forum_thread_id' => $thread->id, 'user_id' => $thread->user_id, 'body' => $body]);
    }

    /**
     * A second published thread, for the reply that has to stay up when the first thread is the one that is taken down.
     */
    private function anotherThread(): ForumThread
    {
        return ForumThread::create([
            'forum_board_id' => $this->thread->forum_board_id,
            'user_id' => $this->thread->user_id,
            'title' => 'Off topic',
            'slug' => 'off-topic-'.Str::random(4),
            'excerpt' => 'Off topic',
            'is_locked' => false,
            'is_pinned' => false,
            'is_published' => true,
            'views' => 0,
            'last_posted_at' => now()->subDay(),
            'last_post_user_id' => null,
        ]);
    }

    private function holdForTheMorning(Notification $notification, string $category = 'forums'): void
    {
        NotifyMembers::dispatchSync($notification, [$this->member->id], $category);
    }

    private function theMorningJob(): void
    {
        (new SendEmailDigests)->handle(app(EmailDigest::class));
    }

    private function theDigestTheMemberGot(): string
    {
        $digest = NotificationFacade::sent($this->member, DailyDigest::class)->first();
        $this->assertInstanceOf(DailyDigest::class, $digest, 'No digest was sent.');

        return (string) $digest->toMail($this->member)->render();
    }

    /**
     * @return array<string, array{Closure(ForumThread, ForumPost, User): Notification, Closure(ForumPost, ForumThread): void}>
     */
    public static function everyForumNoticeAndWhatIsDoneToItsReply(): array
    {
        return NothingToTellAboutTest::everyForumNoticeAndWhatIsDoneToItsReply();
    }

    #[Test]
    #[DataProvider('everyForumNoticeAndWhatIsDoneToItsReply')]
    public function a_reply_taken_down_after_it_was_kept_is_left_out_of_the_morning_email(Closure $notice, Closure $takeDown): void
    {
        $author = User::factory()->create();
        $elsewhere = $this->anotherThread();
        $spam = $this->reply('Buy my pills');
        $fine = $this->reply('Stay on topic', $elsewhere);

        $this->holdForTheMorning($notice($this->thread, $spam, $author));
        $this->holdForTheMorning($notice($elsewhere, $fine, $author));
        $this->assertSame(2, EmailDigestItem::query()->count());

        $takeDown($spam, $this->thread);
        $this->theMorningJob();

        $html = $this->theDigestTheMemberGot();
        $this->assertStringContainsString('Stay on topic', $html);
        $this->assertStringNotContainsString('Buy my pills', $html, 'The excerpt of a reply a moderator took down was emailed.');
        $this->assertSame(0, EmailDigestItem::query()->count(), 'The line that was left out is still waiting for another morning.');
    }

    #[Test]
    public function a_kept_line_remembers_the_reply_or_comment_it_is_about_and_a_message_remembers_nothing(): void
    {
        $reply = $this->reply('Buy my pills');
        $blog = Blog::factory()->create();
        $comment = BlogComment::factory()->create(['blog_id' => $blog->id, 'status' => BlogComment::STATUS_APPROVED]);

        $this->holdForTheMorning(new ForumThreadUpdated($this->thread, $reply));
        $this->holdForTheMorning(new BlogCommentPosted($blog, $comment), 'blogs');
        app(DirectMessages::class)->send(User::factory()->create(), $this->member, 'Hello later');

        $this->assertSame([ForumPost::class, $reply->id], $this->subjectOfTheLineIn('forums'));
        $this->assertSame([BlogComment::class, $comment->id], $this->subjectOfTheLineIn('blogs'));
        $this->assertSame([null, null], $this->subjectOfTheLineIn('messages'));
    }

    /**
     * @return array{0: string|null, 1: int|null}
     */
    private function subjectOfTheLineIn(string $category): array
    {
        $line = EmailDigestItem::query()->where('category', $category)->sole();

        return [$line->subject_type, $line->subject_id];
    }

    #[Test]
    public function a_morning_with_nothing_left_to_show_sends_no_email(): void
    {
        $spam = $this->reply('Buy my pills');

        $this->holdForTheMorning(new ForumThreadUpdated($this->thread, $spam));
        $spam->delete();
        $this->theMorningJob();

        NotificationFacade::assertNotSentTo($this->member, DailyDigest::class);
        $this->assertSame(0, EmailDigestItem::query()->count());
    }

    #[Test]
    public function a_reply_that_is_back_up_by_the_morning_is_in_the_email(): void
    {
        $post = $this->reply('Buy my pills');

        $this->holdForTheMorning(new ForumThreadUpdated($this->thread, $post));
        $post->delete();
        $post->restore();
        $this->theMorningJob();

        $this->assertStringContainsString('Buy my pills', $this->theDigestTheMemberGot(), 'It is the morning that counts, not the moment of the take-down.');
    }

    #[Test]
    public function a_reply_that_was_deleted_for_good_or_with_its_thread_is_left_out_too(): void
    {
        $gone = $this->reply('Deleted for good');
        $cascaded = $this->reply('Went with its thread');

        $this->holdForTheMorning(new ForumThreadUpdated($this->thread, $gone));
        $this->holdForTheMorning(new ForumThreadUpdated($this->thread, $cascaded));

        $gone->forceDelete();
        $this->thread->delete();
        $this->theMorningJob();

        NotificationFacade::assertNotSentTo($this->member, DailyDigest::class);
        $this->assertSame(0, EmailDigestItem::query()->count());
    }

    #[Test]
    public function a_comment_rejected_or_deleted_after_it_was_kept_is_left_out_of_the_morning_email(): void
    {
        $blog = Blog::factory()->create();
        $rejected = BlogComment::factory()->create(['blog_id' => $blog->id, 'status' => BlogComment::STATUS_APPROVED, 'body' => 'Spam comment']);
        $deleted = BlogComment::factory()->create(['blog_id' => $blog->id, 'status' => BlogComment::STATUS_APPROVED, 'body' => 'Removed comment']);
        $fine = BlogComment::factory()->create(['blog_id' => $blog->id, 'status' => BlogComment::STATUS_APPROVED, 'body' => 'Lovely article']);

        foreach ([$rejected, $deleted, $fine] as $comment) {
            $this->holdForTheMorning(new BlogCommentPosted($blog, $comment), 'blogs');
        }

        $rejected->forceFill(['status' => BlogComment::STATUS_REJECTED])->save();
        $deleted->delete();
        $this->theMorningJob();

        $html = $this->theDigestTheMemberGot();
        $this->assertStringContainsString('Lovely article', $html);
        $this->assertStringNotContainsString('Spam comment', $html);
        $this->assertStringNotContainsString('Removed comment', $html);
    }

    #[Test]
    public function a_message_and_a_line_kept_before_the_lines_knew_their_subject_are_sent_as_before(): void
    {
        $sender = User::factory()->create(['nickname' => 'Ada']);

        app(DirectMessages::class)->send($sender, $this->member, 'Hello later');

        EmailDigestItem::query()->create([
            'user_id' => $this->member->id,
            'category' => 'forums',
            'title' => 'Kept by the old code',
            'excerpt' => 'An old line',
            'url' => route('forum.index'),
        ]);

        $this->theMorningJob();

        $html = $this->theDigestTheMemberGot();
        $this->assertStringContainsString('Ada sent you a message.', $html);
        $this->assertStringContainsString('Kept by the old code', $html);
    }

    #[Test]
    public function a_line_about_something_the_site_no_longer_knows_the_kind_of_is_sent_as_it_was_kept(): void
    {
        EmailDigestItem::query()->create([
            'user_id' => $this->member->id,
            'category' => 'forums',
            'title' => 'About a kind that was renamed',
            'excerpt' => null,
            'url' => route('forum.index'),
            'subject_type' => 'App\\Models\\NoLongerThere',
            'subject_id' => 1,
        ]);

        $this->theMorningJob();

        $this->assertStringContainsString('About a kind that was renamed', $this->theDigestTheMemberGot());
    }

    #[Test]
    public function a_reply_cleared_out_by_a_moderator_is_not_in_the_morning_email(): void
    {
        $this->seed(RolePermissionSeeder::class);

        $moderator = User::factory()->create();
        $moderator->assignRole('moderator');
        $spammer = User::factory()->create();
        $spam = ForumPost::create(['forum_thread_id' => $this->thread->id, 'user_id' => $spammer->id, 'body' => 'Buy my pills']);
        $fine = $this->reply('Stay on topic');

        $this->holdForTheMorning(new ForumThreadUpdated($this->thread, $spam));
        $this->holdForTheMorning(new ForumThreadUpdated($this->thread, $fine));

        app(MemberContent::class)->takeDown($spammer, $moderator, 'Spam wave');
        $this->theMorningJob();

        $html = $this->theDigestTheMemberGot();
        $this->assertStringContainsString('Stay on topic', $html);
        $this->assertStringNotContainsString('Buy my pills', $html);
    }

    #[Test]
    public function the_morning_job_looks_the_replies_up_together_and_not_one_at_a_time(): void
    {
        foreach (range(1, 30) as $number) {
            $this->holdForTheMorning(new ForumThreadUpdated($this->thread, $this->reply("Reply {$number}")));
        }

        DB::enableQueryLog();
        $this->theMorningJob();
        $queries = collect(DB::getQueryLog())->pluck('query');
        DB::disableQueryLog();

        $this->assertStringContainsString('Reply 30', $this->theDigestTheMemberGot());
        $this->assertSame(1, $queries->filter(fn (string $sql): bool => str_contains($sql, 'from "forum_posts"') || str_contains($sql, 'from `forum_posts`'))->count(), 'The replies were looked up more than once.');
        $this->assertSame(1, $queries->filter(fn (string $sql): bool => str_contains($sql, 'from "forum_threads"') || str_contains($sql, 'from `forum_threads`'))->count(), 'The threads were looked up more than once.');
    }
}
