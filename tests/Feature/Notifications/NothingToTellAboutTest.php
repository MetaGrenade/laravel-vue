<?php

namespace Tests\Feature\Notifications;

use App\Jobs\NotifyMembers;
use App\Models\Blog;
use App\Models\BlogComment;
use App\Models\EmailDigestItem;
use App\Models\ForumBoard;
use App\Models\ForumCategory;
use App\Models\ForumPost;
use App\Models\ForumThread;
use App\Models\User;
use App\Notifications\BlogCommentPosted;
use App\Notifications\Contracts\AboutContentThatCanBeTakenDown;
use App\Notifications\DirectMessageReceived;
use App\Notifications\ForumFollowedMemberPosted;
use App\Notifications\ForumPostMentioned;
use App\Notifications\ForumThreadUpdated;
use App\Support\Members\DirectMessages;
use App\Support\Moderation\MemberContent;
use Closure;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A post that is deleted, or taken down, before the queue has told the members about it leaves nothing behind: no failed job, nothing
 * sent, nothing put in anybody's bell or kept for their morning digest.
 *
 * A moderator who removes a spammer's post a minute after it was made, with a worker some way behind, used to leave one failed job for
 * every member who followed the thread (the email and the browser alert are a job each), and the job that told them in the site as
 * well: each of them restores the post from its id, finds none, and fails with `ModelNotFoundException`. The failed jobs are kept for
 * 30 days, shown in the queue monitor, and an alert on failed jobs goes off for what is the site doing its job.
 *
 * That is the deleted post. The usual way to remove a member's content is not to delete it (MemberContent::takeDown soft-deletes the
 * replies, unpublishes the threads and rejects the blog comments), and a queued job restores a soft-deleted model all the same, so the
 * emails about it went out, with the excerpt of what had been taken down, to everybody who followed the thread.
 *
 * These tests use the database queue and a real worker (`queue:work`), because the `sync` queue the other tests use never restores a
 * model from its id.
 */
class NothingToTellAboutTest extends TestCase
{
    use RefreshDatabase;

    private ForumThread $thread;

    protected function setUp(): void
    {
        parent::setUp();

        config(['queue.default' => 'database']);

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
    }

    private function spamPost(): ForumPost
    {
        return ForumPost::create(['forum_thread_id' => $this->thread->id, 'user_id' => $this->thread->user_id, 'body' => 'Buy my pills']);
    }

    /**
     * Everything that is waiting is run, the way a worker does it.
     *
     * `--memory` is raised because a worker that finds the process past its limit (128 MB, which the whole suite's process is) stops
     * before it takes a job, with exit code 12; run alone this file never reaches it.
     */
    private function runTheWorker(): void
    {
        $this->artisan('queue:work', ['--stop-when-empty' => true, '--queue' => 'default,mail', '--tries' => 1, '--sleep' => 0, '--memory' => 4096])->assertSuccessful();
    }

    private function assertNothingFailedAndNothingLeft(): void
    {
        $this->assertSame(0, DB::table('failed_jobs')->count(), 'A job failed for a post that is gone: '.DB::table('failed_jobs')->pluck('exception')->map(fn (string $e): string => strtok($e, "\n"))->implode(' | '));
        $this->assertSame(0, DB::table('jobs')->count(), 'A job is still waiting.');
    }

    #[Test]
    public function a_post_deleted_before_the_job_that_tells_the_members_runs_leaves_no_failed_job(): void
    {
        $follower = User::factory()->create();
        $post = $this->spamPost();

        NotifyMembers::dispatchInChunks([$follower->id], new ForumThreadUpdated($this->thread, $post), 'forums');
        $this->assertSame(1, DB::table('jobs')->count());

        $post->forceDelete();
        $this->runTheWorker();

        $this->assertNothingFailedAndNothingLeft();
        $this->assertSame(0, DB::table('notifications')->count());
    }

    #[Test]
    public function a_post_deleted_after_the_members_were_told_in_the_site_but_before_their_emails_go_leaves_no_failed_job(): void
    {
        $followers = User::factory()->count(3)->create();
        $post = $this->spamPost();

        // The job that tells them runs now (the notice in the site is written), and the email and the alert of each are queued.
        NotifyMembers::dispatchSync(new ForumThreadUpdated($this->thread, $post), $followers->pluck('id')->all(), 'forums');
        $this->assertGreaterThan(0, DB::table('jobs')->count(), 'The emails and alerts were not queued.');

        $post->forceDelete();
        $this->runTheWorker();

        $this->assertNothingFailedAndNothingLeft();
    }

    #[Test]
    public function a_comment_deleted_before_the_emails_go_leaves_no_failed_job(): void
    {
        $followers = User::factory()->count(2)->create();
        $blog = Blog::factory()->create();
        $comment = BlogComment::factory()->create(['blog_id' => $blog->id]);

        NotifyMembers::dispatchSync(new BlogCommentPosted($blog, $comment), $followers->pluck('id')->all(), 'blogs');
        $this->assertGreaterThan(0, DB::table('jobs')->count(), 'The emails and alerts were not queued.');

        $comment->forceDelete();
        $this->runTheWorker();

        $this->assertNothingFailedAndNothingLeft();
    }

    #[Test]
    public function the_notices_about_a_mention_and_a_followed_member_drop_the_same_way(): void
    {
        $member = User::factory()->create();
        $author = User::factory()->create();
        $post = $this->spamPost();

        NotifyMembers::dispatchSync(new ForumPostMentioned($this->thread, $post), [$member->id], 'forums');
        NotifyMembers::dispatchSync(new ForumFollowedMemberPosted($this->thread, $post, $author), [$member->id], 'forums');
        $this->assertGreaterThan(0, DB::table('jobs')->count());

        $post->forceDelete();
        $this->runTheWorker();

        $this->assertNothingFailedAndNothingLeft();
    }

    #[Test]
    public function a_message_that_is_gone_before_the_email_goes_leaves_no_failed_job(): void
    {
        $from = User::factory()->create();
        $to = User::factory()->create();

        $message = app(DirectMessages::class)->send($from, $to, 'Buy my pills');
        $this->assertGreaterThan(0, DB::table('jobs')->count(), 'The email was not queued.');

        // The sender's account is removed (a spammer's), and their messages with it.
        $message->delete();
        $this->runTheWorker();

        $this->assertNothingFailedAndNothingLeft();
    }

    #[Test]
    public function a_post_that_is_still_there_is_told_about_as_before(): void
    {
        $followers = User::factory()->count(3)->create();
        $post = $this->spamPost();

        NotifyMembers::dispatchInChunks($followers->pluck('id')->all(), new ForumThreadUpdated($this->thread, $post), 'forums');
        $this->runTheWorker();

        $this->assertNothingFailedAndNothingLeft();
        $this->assertSame(3, DB::table('notifications')->count(), 'The notice in the site was not written for every follower.');
        $this->assertCount(3, app('mail.manager')->mailer('array')->getSymfonyTransport()->messages(), 'The email was not sent to every follower.');
    }

    #[Test]
    public function exactly_the_notifications_about_a_post_a_comment_or_a_message_are_dropped_when_it_is_gone(): void
    {
        $dropped = collect(glob(app_path('Notifications/*.php')))
            ->map(fn (string $file): string => basename($file, '.php'))
            ->filter(fn (string $name): bool => property_exists('App\\Notifications\\'.$name, 'deleteWhenMissingModels'))
            ->values()
            ->all();

        $this->assertEqualsCanonicalizing(
            [
                class_basename(BlogCommentPosted::class),
                class_basename(DirectMessageReceived::class),
                class_basename(ForumFollowedMemberPosted::class),
                class_basename(ForumPostMentioned::class),
                class_basename(ForumThreadUpdated::class),
            ],
            $dropped,
            'A notice about an order, a payment or a security change must fail (and can be retried), not be dropped: a missing row there is more likely not yet committed than deleted.',
        );
    }

    // --- Taken down, not deleted ---------------------------------------------------------------------------------------------
    //
    // A moderator who takes a member's content down (MemberContent::takeDown) does not delete rows: the replies are soft-deleted, the
    // threads are unpublished and the blog comments are rejected. The queue restores a job's models from their ids without the soft
    // delete scope, so every one of those is found, and the email about it goes out, with the excerpt of what was taken down.

    /**
     * What a moderator can do to a reply and the thread it is in.
     *
     * @return array<string, array{Closure(ForumPost, ForumThread): void}>
     */
    public static function whatIsDoneToAReply(): array
    {
        return [
            'a reply that was deleted' => [fn (ForumPost $post) => $post->delete()],
            'a reply that was held for review' => [fn (ForumPost $post) => $post->forceFill(['held_at' => now()])->save()],
            'a thread that was unpublished' => [fn (ForumPost $post, ForumThread $thread) => $thread->forceFill(['is_published' => false])->save()],
        ];
    }

    /**
     * @return array<string, array{Closure(ForumThread, ForumPost, User): Notification, Closure(ForumPost, ForumThread): void}>
     */
    public static function everyForumNoticeAndWhatIsDoneToItsReply(): array
    {
        $notices = [
            'a thread update' => fn (ForumThread $thread, ForumPost $post) => new ForumThreadUpdated($thread, $post),
            'a mention' => fn (ForumThread $thread, ForumPost $post) => new ForumPostMentioned($thread, $post),
            'a followed member posting' => fn (ForumThread $thread, ForumPost $post, User $author) => new ForumFollowedMemberPosted($thread, $post, $author),
        ];

        $cases = [];

        foreach ($notices as $notice => $make) {
            foreach (self::whatIsDoneToAReply() as $done => [$doIt]) {
                $cases["{$notice}, {$done}"] = [$make, $doIt];
            }
        }

        return $cases;
    }

    private function assertNobodyWasEmailed(): void
    {
        $this->assertCount(0, app('mail.manager')->mailer('array')->getSymfonyTransport()->messages(), 'An email was sent about something a moderator took down.');
    }

    /**
     * @param  Closure(ForumThread, ForumPost, User): Notification  $notice
     * @param  Closure(ForumPost, ForumThread): void  $takeDown
     */
    #[Test]
    #[DataProvider('everyForumNoticeAndWhatIsDoneToItsReply')]
    public function a_reply_taken_down_after_the_telling_but_before_the_emails_go_is_not_emailed(Closure $notice, Closure $takeDown): void
    {
        $followers = User::factory()->count(3)->create();
        $post = $this->spamPost();

        NotifyMembers::dispatchSync($notice($this->thread, $post, User::factory()->create()), $followers->pluck('id')->all(), 'forums');
        $this->assertGreaterThan(0, DB::table('jobs')->count(), 'The emails were not queued.');

        $takeDown($post, $this->thread);
        $this->runTheWorker();

        $this->assertNothingFailedAndNothingLeft();
        $this->assertNobodyWasEmailed();
    }

    /**
     * @param  Closure(ForumThread, ForumPost, User): Notification  $notice
     * @param  Closure(ForumPost, ForumThread): void  $takeDown
     */
    #[Test]
    #[DataProvider('everyForumNoticeAndWhatIsDoneToItsReply')]
    public function a_reply_taken_down_before_the_telling_runs_tells_nobody(Closure $notice, Closure $takeDown): void
    {
        $followers = User::factory()->count(3)->create();
        $post = $this->spamPost();

        NotifyMembers::dispatchInChunks($followers->pluck('id')->all(), $notice($this->thread, $post, User::factory()->create()), 'forums');

        $takeDown($post, $this->thread);
        $this->runTheWorker();

        $this->assertNothingFailedAndNothingLeft();
        $this->assertSame(0, DB::table('notifications')->count(), 'A notice in the site was written about something a moderator took down.');
        $this->assertNobodyWasEmailed();
    }

    #[Test]
    public function a_comment_that_was_rejected_after_the_telling_is_not_emailed(): void
    {
        $followers = User::factory()->count(2)->create();
        $blog = Blog::factory()->create();
        $comment = BlogComment::factory()->create(['blog_id' => $blog->id, 'status' => BlogComment::STATUS_APPROVED]);

        NotifyMembers::dispatchSync(new BlogCommentPosted($blog, $comment), $followers->pluck('id')->all(), 'blogs');
        $this->assertGreaterThan(0, DB::table('jobs')->count(), 'The emails were not queued.');

        $comment->forceFill(['status' => BlogComment::STATUS_REJECTED])->save();
        $this->runTheWorker();

        $this->assertNothingFailedAndNothingLeft();
        $this->assertNobodyWasEmailed();
    }

    #[Test]
    public function a_comment_that_was_rejected_before_the_telling_runs_tells_nobody(): void
    {
        $followers = User::factory()->count(2)->create();
        $blog = Blog::factory()->create();
        $comment = BlogComment::factory()->create(['blog_id' => $blog->id, 'status' => BlogComment::STATUS_APPROVED]);

        NotifyMembers::dispatchInChunks($followers->pluck('id')->all(), new BlogCommentPosted($blog, $comment), 'blogs');

        $comment->forceFill(['status' => BlogComment::STATUS_REJECTED])->save();
        $this->runTheWorker();

        $this->assertNothingFailedAndNothingLeft();
        $this->assertSame(0, DB::table('notifications')->count());
        $this->assertNobodyWasEmailed();
    }

    #[Test]
    public function a_spammers_reply_cleared_out_by_a_moderator_is_not_emailed_to_the_followers(): void
    {
        $this->seed(RolePermissionSeeder::class);

        $moderator = User::factory()->create();
        $moderator->assignRole('moderator');
        $spammer = User::factory()->create();
        $followers = User::factory()->count(3)->create();
        $post = ForumPost::create(['forum_thread_id' => $this->thread->id, 'user_id' => $spammer->id, 'body' => 'Buy my pills']);

        NotifyMembers::dispatchSync(new ForumThreadUpdated($this->thread, $post), $followers->pluck('id')->all(), 'forums');
        $this->assertGreaterThan(0, DB::table('jobs')->count(), 'The emails were not queued.');

        // The moderator's own action, as the member's page offers it: the reply is soft-deleted, nothing else about it is touched.
        app(MemberContent::class)->takeDown($spammer, $moderator, 'Spam wave');
        $this->assertTrue(ForumPost::withTrashed()->findOrFail($post->id)->trashed());

        $this->runTheWorker();

        $emailed = collect(app('mail.manager')->mailer('array')->getSymfonyTransport()->messages())
            ->flatMap(fn ($sent) => collect($sent->getEnvelope()->getRecipients())->map(fn ($address) => $address->getAddress()))
            ->all();

        $this->assertSame([], array_values(array_intersect($emailed, $followers->pluck('email')->all())), 'A follower was emailed about a reply a moderator cleared out.');
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    #[Test]
    public function exactly_the_notifications_that_can_be_taken_down_say_so(): void
    {
        $say = collect(glob(app_path('Notifications/*.php')))
            ->map(fn (string $file): string => basename($file, '.php'))
            ->filter(fn (string $name): bool => is_subclass_of('App\\Notifications\\'.$name, AboutContentThatCanBeTakenDown::class))
            ->values()
            ->all();

        $this->assertEqualsCanonicalizing(
            [
                class_basename(BlogCommentPosted::class),
                class_basename(DirectMessageReceived::class),
                class_basename(ForumFollowedMemberPosted::class),
                class_basename(ForumPostMentioned::class),
                class_basename(ForumThreadUpdated::class),
            ],
            $say,
        );
    }

    #[Test]
    public function a_reply_taken_down_before_the_telling_runs_is_not_kept_for_the_morning_digest(): void
    {
        $follower = User::factory()->create();
        $follower->notificationSettings()->create(['category' => 'forums', 'channel_mail' => true, 'channel_push' => true, 'channel_database' => true, 'daily_digest' => true]);

        $stays = $this->spamPost();
        $goes = $this->spamPost();

        NotifyMembers::dispatchInChunks([$follower->id], new ForumThreadUpdated($this->thread, $stays), 'forums');
        NotifyMembers::dispatchInChunks([$follower->id], new ForumThreadUpdated($this->thread, $goes), 'forums');

        $goes->delete();
        $this->runTheWorker();

        $this->assertNothingFailedAndNothingLeft();
        $this->assertSame(1, EmailDigestItem::query()->count(), 'The reply that is still there is kept for the digest, and only that one.');
    }

    #[Test]
    public function a_direct_message_that_is_still_there_is_emailed_as_before(): void
    {
        $from = User::factory()->create();
        $to = User::factory()->create();

        app(DirectMessages::class)->send($from, $to, 'Hello');
        $this->runTheWorker();

        $emailed = collect(app('mail.manager')->mailer('array')->getSymfonyTransport()->messages())
            ->flatMap(fn ($sent) => collect($sent->getEnvelope()->getRecipients())->map(fn ($address) => $address->getAddress()))
            ->all();

        $this->assertNothingFailedAndNothingLeft();
        $this->assertSame([$to->email], $emailed);
    }
}
