<?php

namespace Tests\Feature\Settings;

use App\Enums\PaymentStatus;
use App\Enums\RefundStatus;
use App\Models\Badge;
use App\Models\BillingInvoice;
use App\Models\Blog;
use App\Models\BlogComment;
use App\Models\BlogCommentReaction;
use App\Models\BlogCommentReport;
use App\Models\BlogView;
use App\Models\Entitlement;
use App\Models\Faq;
use App\Models\FaqFeedback;
use App\Models\ForumAttachment;
use App\Models\ForumBoard;
use App\Models\ForumCategory;
use App\Models\ForumIgnore;
use App\Models\ForumPost;
use App\Models\ForumPostReport;
use App\Models\ForumThread;
use App\Models\ForumThreadRead;
use App\Models\ForumThreadReport;
use App\Models\ForumThreadSubscription;
use App\Models\MemberFollow;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Poll;
use App\Models\PollOption;
use App\Models\PollVote;
use App\Models\ProviderSubscription;
use App\Models\Refund;
use App\Models\ReputationEvent;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Models\UserEntitlement;
use App\Models\UserNotificationSetting;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\ReadsDataExport;
use Tests\TestCase;

/**
 * The second half of what a member's data export owed them: what they chose (follows, ignores, subscriptions, votes, reactions, reports, settings),
 * what they earned, what they paid and were given, what the site notes about their use of it, and, for staff, what they wrote as authors. Each part is
 * checked for what is in it and for what must not be: somebody else's choice, what staff wrote or decided, and secrets.
 */
class DataExportActivityTest extends TestCase
{
    use ReadsDataExport;
    use RefreshDatabase;

    private const AT = '2026-10-15T12:00:00+00:00';

    private int $threads = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-10-15 12:00:00'));
    }

    /**
     * @return array{json: array<string, mixed>, raw: string}
     */
    private function export(User $user): array
    {
        $files = $this->dataExportOf($user);

        return ['json' => json_decode($files['json'], true, flags: JSON_THROW_ON_ERROR), 'raw' => $files['json'].$files['csv']];
    }

    private function thread(User $author, string $title): ForumThread
    {
        $this->threads++;
        $category = ForumCategory::create(['title' => 'General', 'slug' => 'general-'.$this->threads, 'description' => 'Chat', 'position' => 1]);
        $board = ForumBoard::create(['forum_category_id' => $category->id, 'title' => 'News', 'slug' => 'news-'.$this->threads, 'description' => 'News', 'position' => 1]);

        return ForumThread::create([
            'forum_board_id' => $board->id,
            'user_id' => $author->id,
            'title' => $title,
            'slug' => 'thread-'.$this->threads,
            'excerpt' => 'Thread',
            'is_published' => true,
        ]);
    }

    private function order(User $owner): Order
    {
        return Order::factory()->create(['user_id' => $owner->id, 'owner_type' => $owner->getMorphClass(), 'owner_id' => $owner->id]);
    }

    // --- What the member chose ------------------------------------------------------------------------------------------------------

    #[Test]
    public function the_members_they_follow_and_ignore_are_in_it_and_not_who_follows_or_ignores_them(): void
    {
        $user = User::factory()->create();
        $followed = User::factory()->create(['nickname' => 'FollowedOne']);
        $ignored = User::factory()->create(['nickname' => 'IgnoredOne']);
        $fan = User::factory()->create(['nickname' => 'SecretFan']);
        $hater = User::factory()->create(['nickname' => 'SecretIgnorer']);

        MemberFollow::query()->forceCreate(['user_id' => $user->id, 'followed_user_id' => $followed->id]);
        ForumIgnore::query()->forceCreate(['user_id' => $user->id, 'ignored_user_id' => $ignored->id]);
        MemberFollow::query()->forceCreate(['user_id' => $fan->id, 'followed_user_id' => $user->id]);
        ForumIgnore::query()->forceCreate(['user_id' => $hater->id, 'ignored_user_id' => $user->id]);

        $export = $this->export($user);

        $this->assertSame(['FollowedOne'], array_column($export['json']['follows'], 'member'));
        $this->assertSame(['IgnoredOne'], array_column($export['json']['ignored_members'], 'member'));
        $this->assertStringNotContainsString('SecretFan', $export['raw']);
        $this->assertStringNotContainsString('SecretIgnorer', $export['raw']);
    }

    #[Test]
    public function the_threads_and_articles_they_follow_and_what_they_have_read_are_in_it_and_nobody_elses(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $thread = $this->thread($other, 'Followed thread');
        $read = $this->thread($other, 'Read thread');
        $unrelated = $this->thread($other, 'Somebody else follows this');
        $blog = Blog::factory()->create(['title' => 'Followed article']);
        $viewed = Blog::factory()->create(['title' => 'Viewed article']);
        $otherBlog = Blog::factory()->create(['title' => 'Somebody else reads this']);

        ForumThreadSubscription::query()->forceCreate(['forum_thread_id' => $thread->id, 'user_id' => $user->id]);
        ForumThreadSubscription::query()->forceCreate(['forum_thread_id' => $unrelated->id, 'user_id' => $other->id]);
        DB::table('blog_comment_subscriptions')->insert(['blog_id' => $blog->id, 'user_id' => $user->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('blog_comment_subscriptions')->insert(['blog_id' => $otherBlog->id, 'user_id' => $other->id, 'created_at' => now(), 'updated_at' => now()]);
        ForumThreadRead::query()->forceCreate(['forum_thread_id' => $read->id, 'user_id' => $user->id, 'last_read_at' => now()]);
        ForumThreadRead::query()->forceCreate(['forum_thread_id' => $unrelated->id, 'user_id' => $other->id, 'last_read_at' => now()]);
        BlogView::factory()->create(['user_id' => $user->id, 'blog_id' => $viewed->id, 'view_count' => 3]);
        BlogView::factory()->create(['user_id' => $other->id, 'blog_id' => $otherBlog->id]);

        $export = $this->export($user);
        $json = $export['json'];

        $this->assertSame(['Followed thread'], array_column($json['thread_subscriptions'], 'thread'));
        $this->assertSame([['id' => $json['blog_subscriptions'][0]['id'], 'blog_id' => $blog->id, 'blog' => 'Followed article', 'created_at' => self::AT, 'updated_at' => self::AT]], $json['blog_subscriptions']);
        $this->assertSame(['Read thread'], array_column($json['thread_reads'], 'thread'));
        $this->assertSame(self::AT, $json['thread_reads'][0]['last_read_at']);
        $this->assertSame([['Viewed article', 3]], array_map(fn (array $view) => [$view['blog'], $view['views']], $json['blog_views']));
        $this->assertStringNotContainsString('Somebody else', $export['raw']);
    }

    #[Test]
    public function their_votes_reactions_and_answers_to_the_help_pages_are_in_it_and_nobody_elses(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $poll = Poll::factory()->create(['title' => 'Best map?']);
        $mine = PollOption::factory()->create(['poll_id' => $poll->id, 'label' => 'Desert']);
        $theirs = PollOption::factory()->create(['poll_id' => $poll->id, 'label' => 'Jungle']);
        PollVote::query()->forceCreate(['poll_id' => $poll->id, 'poll_option_id' => $mine->id, 'vote_key' => 0, 'user_id' => $user->id]);
        PollVote::query()->forceCreate(['poll_id' => $poll->id, 'poll_option_id' => $theirs->id, 'vote_key' => 0, 'user_id' => $other->id]);

        $comment = BlogComment::factory()->create(['user_id' => $other->id]);
        BlogCommentReaction::query()->forceCreate(['blog_comment_id' => $comment->id, 'user_id' => $user->id, 'reaction' => 'heart']);
        BlogCommentReaction::query()->forceCreate(['blog_comment_id' => $comment->id, 'user_id' => $other->id, 'reaction' => 'laugh']);

        $faq = Faq::factory()->create(['question' => 'How do I reset my password?']);
        FaqFeedback::query()->forceCreate(['faq_id' => $faq->id, 'user_id' => $user->id, 'is_helpful' => false]);

        $export = $this->export($user);
        $json = $export['json'];

        $this->assertSame([['Best map?', 'Desert']], array_map(fn (array $vote) => [$vote['poll'], $vote['answer']], $json['poll_votes']));
        $this->assertSame([[$comment->id, 'heart']], array_map(fn (array $reaction) => [$reaction['blog_comment_id'], $reaction['reaction']], $json['reactions']));
        $this->assertSame([['How do I reset my password?', false]], array_map(fn (array $answer) => [$answer['question'], $answer['helpful']], $json['faq_feedback']));
        $this->assertStringNotContainsString('Jungle', $export['raw']);
        $this->assertStringNotContainsString('laugh', $export['raw']);
        // The comment reacted to is somebody else's: it is named by its id, not its words.
        $this->assertStringNotContainsString((string) $comment->body, $export['raw']);
    }

    #[Test]
    public function a_report_says_what_was_reported_and_why_and_not_who_looked_at_it_or_what_was_reported_in_full(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create(['nickname' => 'ReportedMember']);
        $moderator = User::factory()->create(['nickname' => 'ModeratorMo']);
        $thread = $this->thread($other, 'A rude thread title');
        $post = ForumPost::create(['forum_thread_id' => $thread->id, 'user_id' => $other->id, 'body' => 'Rude words in a post']);
        $comment = BlogComment::factory()->create(['user_id' => $other->id, 'body' => 'Rude words in a comment']);

        ForumThreadReport::create(['forum_thread_id' => $thread->id, 'reporter_id' => $user->id, 'reason_category' => 'spam', 'reason' => 'Thread is spam', 'status' => 'pending']);
        ForumPostReport::create([
            'forum_post_id' => $post->id,
            'reporter_id' => $user->id,
            'reason_category' => 'abuse',
            'reason' => 'Post is abusive',
            'evidence_url' => 'https://example.test/screenshot',
            'status' => 'resolved',
            'reviewed_by' => $moderator->id,
            'reviewed_at' => now(),
        ]);
        BlogCommentReport::create(['blog_comment_id' => $comment->id, 'reporter_id' => $user->id, 'reason_category' => 'other', 'reason' => 'Comment is off topic', 'status' => 'dismissed']);
        // Another member's report of the same post: theirs.
        ForumPostReport::create(['forum_post_id' => $post->id, 'reporter_id' => $other->id, 'reason_category' => 'abuse', 'reason' => 'Somebody else reported this', 'status' => 'pending']);

        $export = $this->export($user);
        $reports = $export['json']['reports'];

        $this->assertSame(
            [
                ['forum_thread', $thread->id, 'spam', 'Thread is spam', null, 'pending'],
                ['forum_post', $post->id, 'abuse', 'Post is abusive', 'https://example.test/screenshot', 'resolved'],
                ['blog_comment', $comment->id, 'other', 'Comment is off topic', null, 'dismissed'],
            ],
            array_map(fn (array $report) => [$report['about'], $report['about_id'], $report['reason_category'], $report['reason'], $report['evidence_url'], $report['status']], $reports),
        );

        foreach ($reports as $report) {
            $this->assertArrayNotHasKey('reviewed_by', $report);
        }

        foreach (['ModeratorMo', 'ReportedMember', 'A rude thread title', 'Rude words', 'Somebody else reported this'] as $leak) {
            $this->assertStringNotContainsString($leak, $export['raw']);
        }
    }

    #[Test]
    public function their_notification_settings_are_in_it_on_the_site_and_on_discord(): void
    {
        $user = User::factory()->create();
        UserNotificationSetting::factory()->create([
            'user_id' => $user->id,
            'category' => 'forums',
            'channel_mail' => false,
            'channel_push' => true,
            'channel_database' => true,
            'team_notifications' => false,
        ]);
        UserNotificationSetting::factory()->create(['category' => 'billing']);
        DB::table('discord_notification_preferences')->insert(['user_id' => $user->id, 'category' => 'forum_replies', 'enabled' => false, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('discord_notification_preferences')->insert(['user_id' => User::factory()->create()->id, 'category' => 'somebody_elses', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);

        $json = $this->export($user)['json'];

        $this->assertCount(1, $json['notification_settings']);
        $this->assertSame(
            ['forums', false, true, true, false],
            array_map(fn (string $field) => $json['notification_settings'][0][$field], ['category', 'email', 'push', 'on_the_site', 'team_notifications']),
        );
        $this->assertSame([['forum_replies', false, self::AT]], array_map(fn (array $row) => [$row['category'], $row['enabled'], $row['created_at']], $json['discord_notifications']));
    }

    // --- What the member earned -----------------------------------------------------------------------------------------------------

    #[Test]
    public function their_badges_and_reputation_are_in_it_and_not_who_gave_the_points(): void
    {
        $user = User::factory()->create();
        $giver = User::factory()->create(['nickname' => 'PointGiver']);
        $badge = Badge::create(['name' => 'First Post', 'slug' => 'first-post', 'description' => 'Wrote a post', 'points_required' => 0, 'is_active' => true]);
        $notMine = Badge::create(['name' => 'Veteran', 'slug' => 'veteran', 'description' => 'Ten years', 'points_required' => 0, 'is_active' => true]);
        $user->badges()->attach($badge->id, ['awarded_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $giver->badges()->attach($notMine->id, ['awarded_at' => now()]);
        ReputationEvent::create(['user_id' => $user->id, 'event' => 'reaction_received', 'points' => 2, 'metadata' => ['from' => 'PointGiver']]);
        ReputationEvent::create(['user_id' => $giver->id, 'event' => 'somebody_elses_points', 'points' => 9]);

        $export = $this->export($user);

        $this->assertSame([['First Post', 'Wrote a post', self::AT]], array_map(fn (array $row) => [$row['badge'], $row['description'], $row['awarded_at']], $export['json']['badges']));
        $this->assertSame([['reaction_received', 2]], array_map(fn (array $row) => [$row['event'], $row['points']], $export['json']['reputation']));
        $this->assertStringNotContainsString('PointGiver', $export['raw']);
        $this->assertStringNotContainsString('Veteran', $export['raw']);
        $this->assertStringNotContainsString('somebody_elses_points', $export['raw']);
    }

    // --- What the member wrote, kept alongside it -----------------------------------------------------------------------------------

    #[Test]
    public function a_posts_files_and_earlier_versions_are_in_it_and_not_where_the_file_is_kept_or_who_edited(): void
    {
        $user = User::factory()->create();
        $moderator = User::factory()->create(['nickname' => 'EditingModerator']);
        $other = User::factory()->create();
        $thread = $this->thread($user, 'My thread');
        $post = ForumPost::create(['forum_thread_id' => $thread->id, 'user_id' => $user->id, 'body' => 'What I say now']);
        $post->revisions()->create(['body' => 'What I said first', 'edited_at' => null, 'edited_by_id' => $user->id]);
        $post->revisions()->create(['body' => 'What I said second', 'edited_at' => now(), 'edited_by_id' => $moderator->id]);
        ForumAttachment::create([
            'forum_post_id' => $post->id,
            'user_id' => $user->id,
            'disk' => 'local',
            'path' => 'forum-attachments/stored-name-x1y2z3.png',
            'name' => 'holiday.png',
            'mime_type' => 'image/png',
            'size' => 2048,
        ]);
        // The member, as a moderator, edited somebody else's post: those words are that member's.
        $theirs = ForumPost::create(['forum_thread_id' => $thread->id, 'user_id' => $other->id, 'body' => 'Their post now']);
        $theirs->revisions()->create(['body' => 'Their words before my edit', 'edited_by_id' => $user->id]);

        $export = $this->export($user);
        $mine = collect($export['json']['forum_posts'])->firstWhere('id', $post->id);

        $this->assertSame([['name' => 'holiday.png', 'type' => 'image/png', 'size' => 2048]], $mine['attachments']);
        $this->assertSame(['What I said first', 'What I said second'], array_column($mine['earlier_versions'], 'body'));
        $this->assertSame([self::AT, self::AT], array_column($mine['earlier_versions'], 'written_at'));
        $this->assertCount(1, $export['json']['forum_posts']);

        foreach (['stored-name-x1y2z3', 'EditingModerator', 'Their words before my edit', 'edited_by'] as $leak) {
            $this->assertStringNotContainsString($leak, $export['raw']);
        }
    }

    // --- Money ----------------------------------------------------------------------------------------------------------------------

    #[Test]
    public function an_orders_payments_and_refunds_are_in_it_and_not_what_the_provider_sent_or_what_staff_wrote(): void
    {
        $user = User::factory()->create();
        $staff = User::factory()->create(['nickname' => 'RefundingStaff']);
        $order = $this->order($user);
        $payment = Payment::factory()->create([
            'order_id' => $order->id,
            'provider' => 'stripe',
            'provider_reference' => 'cs_test_reference',
            'status' => PaymentStatus::Succeeded,
            'amount' => '12.50',
            'currency' => 'USD',
            'fee' => '0.66',
            'checkout_url' => 'https://checkout.example.test/pay/secret-link',
            'paid_at' => now(),
            'raw' => ['customer_details' => ['risk' => 'provider-only-detail']],
        ]);
        Refund::create([
            'order_id' => $order->id,
            'payment_id' => $payment->id,
            'user_id' => $staff->id,
            'idempotency_key' => Str::uuid()->toString(),
            'status' => RefundStatus::Succeeded,
            'amount' => '2.50',
            'currency' => 'USD',
            'reason' => 'fraudulent',
            'note' => 'Staff think this customer is trouble',
            'failure_reason' => null,
            'restock' => false,
            'notify_customer' => true,
            'processed_at' => now(),
        ]);
        Payment::factory()->create(['order_id' => $this->order(User::factory()->create())->id, 'provider_reference' => 'cs_test_somebody_else']);

        $export = $this->export($user);
        $exported = $export['json']['orders'][0];

        $this->assertSame(
            [['provider' => 'stripe', 'reference' => 'cs_test_reference', 'status' => 'succeeded', 'amount' => '12.50', 'currency' => 'USD', 'paid_at' => self::AT, 'created_at' => self::AT]],
            $exported['payments'],
        );
        $this->assertSame(
            [['status' => 'succeeded', 'amount' => '2.50', 'currency' => 'USD', 'to_gift_card' => false, 'processed_at' => self::AT, 'created_at' => self::AT]],
            $exported['refunds'],
        );

        foreach (['provider-only-detail', 'secret-link', '0.66', 'fraudulent', 'Staff think', 'RefundingStaff', 'cs_test_somebody_else'] as $leak) {
            $this->assertStringNotContainsString($leak, $export['raw']);
        }
    }

    #[Test]
    public function subscriptions_invoices_and_what_the_account_was_given_are_in_it_and_nobody_elses(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $plan = SubscriptionPlan::factory()->create(['name' => 'Gold Plan', 'stripe_price_id' => 'price_gold']);

        ProviderSubscription::factory()->create([
            'owner_type' => $user->getMorphClass(),
            'owner_id' => $user->id,
            'package_name' => 'VIP (monthly)',
            'reference' => 'tbx-r-mine',
            'cancel_reason' => 'Provider internal reason',
            'raw' => ['secret' => 'provider-payload'],
        ]);
        ProviderSubscription::factory()->create(['owner_type' => $other->getMorphClass(), 'owner_id' => $other->id, 'package_name' => 'Somebody else package']);

        $vip = Entitlement::factory()->create(['key' => 'vip.role', 'label' => 'VIP role']);
        UserEntitlement::factory()->revoked('Staff took it back for a reason')->create([
            'owner_type' => $user->getMorphClass(),
            'owner_id' => $user->id,
            'entitlement_id' => $vip->id,
        ]);
        UserEntitlement::factory()->create(['owner_type' => $other->getMorphClass(), 'owner_id' => $other->id, 'entitlement_id' => Entitlement::factory()->create(['label' => 'Somebody else perk'])->id]);

        $user->subscriptions()->create(['type' => 'default', 'stripe_id' => 'sub_mine', 'stripe_status' => 'active', 'stripe_price' => 'price_gold', 'quantity' => 1]);
        $other->subscriptions()->create(['type' => 'default', 'stripe_id' => 'sub_somebody_else', 'stripe_status' => 'active', 'stripe_price' => 'price_gold', 'quantity' => 1]);

        BillingInvoice::factory()->create([
            'user_id' => $user->id,
            'subscription_plan_id' => $plan->id,
            'stripe_id' => 'in_mine',
            'stripe_customer_id' => 'cus_hidden',
            'status' => 'paid',
            'total' => 1999,
            'data' => ['lines' => ['stripe-only-detail']],
        ]);
        BillingInvoice::factory()->create(['user_id' => $other->id, 'stripe_id' => 'in_somebody_else']);

        $export = $this->export($user);
        $json = $export['json'];

        $this->assertSame([['VIP (monthly)', 'tbx-r-mine', 'active']], array_map(fn (array $row) => [$row['package'], $row['reference'], $row['status']], $json['shop_subscriptions']));
        // The factory takes a grant back an hour ago.
        $this->assertSame([['VIP role', 'vip.role', 'admin', '2026-10-15T11:00:00+00:00']], array_map(fn (array $row) => [$row['entitlement'], $row['key'], $row['source'], $row['revoked_at']], $json['entitlements']));
        $this->assertSame([['Gold Plan', 'active', 1]], array_map(fn (array $row) => [$row['plan'], $row['status'], $row['quantity']], $json['subscriptions']));
        $this->assertSame([['in_mine', 'Gold Plan', 'paid', 1999]], array_map(fn (array $row) => [$row['reference'], $row['plan'], $row['status'], $row['total']], $json['invoices']));

        foreach (['Provider internal reason', 'provider-payload', 'Staff took it back', 'cus_hidden', 'stripe-only-detail', 'Somebody else', 'somebody_else'] as $leak) {
            $this->assertStringNotContainsString($leak, $export['raw']);
        }
    }

    // --- What the site notes about the member ---------------------------------------------------------------------------------------

    #[Test]
    public function the_browsers_they_are_signed_in_on_are_in_it_and_never_the_session_or_what_it_holds(): void
    {
        config(['session.driver' => 'database']);
        $user = User::factory()->create();
        $sessionId = Str::random(40);
        DB::table('sessions')->insert([
            'id' => $sessionId,
            'user_id' => $user->id,
            'ip_address' => '203.0.113.9',
            'user_agent' => 'Mozilla/5.0 Firefox/140.0',
            'payload' => base64_encode('secret-session-payload'),
            'last_activity' => now()->getTimestamp(),
        ]);
        DB::table('sessions')->insert([
            'id' => Str::random(40),
            'user_id' => User::factory()->create()->id,
            'ip_address' => '198.51.100.77',
            'user_agent' => 'Somebody else browser',
            'payload' => 'x',
            'last_activity' => now()->getTimestamp(),
        ]);

        $export = $this->export($user);

        $this->assertSame(
            [['ip_address' => '203.0.113.9', 'browser' => 'Mozilla/5.0 Firefox/140.0', 'last_active_at' => self::AT]],
            $export['json']['sessions'],
        );

        foreach ([$sessionId, base64_encode('secret-session-payload'), '198.51.100.77', 'Somebody else browser'] as $leak) {
            $this->assertStringNotContainsString($leak, $export['raw']);
        }
    }

    #[Test]
    public function the_sessions_are_read_where_session_connection_and_session_table_say_and_not_from_the_default_table(): void
    {
        $user = User::factory()->create();
        // Rows left in the default connection's table, from before the sessions moved.
        DB::table('sessions')->insert(['id' => Str::random(40), 'user_id' => $user->id, 'ip_address' => '192.0.2.1', 'user_agent' => 'Stale browser', 'payload' => 'x', 'last_activity' => now()->getTimestamp()]);

        config([
            'database.connections.session_store' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false],
            'session.driver' => 'database',
            'session.connection' => 'session_store',
            'session.table' => 'web_sessions',
        ]);
        DB::connection('session_store')->getSchemaBuilder()->create('web_sessions', function ($table) {
            $table->string('id')->primary();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity');
        });
        DB::connection('session_store')->table('web_sessions')->insert(['id' => Str::random(40), 'user_id' => $user->id, 'ip_address' => '203.0.113.20', 'user_agent' => 'Current browser', 'payload' => 'x', 'last_activity' => now()->getTimestamp()]);

        $export = $this->export($user);

        $this->assertSame(['Current browser'], array_column($export['json']['sessions'], 'browser'));
        $this->assertStringNotContainsString('Stale browser', $export['raw']);
    }

    #[Test]
    public function with_another_session_driver_no_sessions_are_listed_and_rows_left_in_the_table_are_not_read(): void
    {
        config(['session.driver' => 'redis']);
        $user = User::factory()->create();
        DB::table('sessions')->insert(['id' => Str::random(40), 'user_id' => $user->id, 'ip_address' => '192.0.2.1', 'user_agent' => 'Stale browser', 'payload' => 'x', 'last_activity' => now()->getTimestamp()]);

        $export = $this->export($user);

        $this->assertSame([], $export['json']['sessions']);
        $this->assertStringNotContainsString('Stale browser', $export['raw']);
    }

    // --- What staff wrote as authors ------------------------------------------------------------------------------------------------

    #[Test]
    public function the_articles_and_polls_they_wrote_are_in_it_without_the_preview_link(): void
    {
        $user = User::factory()->create();
        $blog = Blog::factory()->create(['user_id' => $user->id, 'title' => 'My article', 'body' => '<p>What I wrote</p>', 'status' => 'published']);
        Blog::query()->whereKey($blog->id)->update(['preview_token' => 'preview-secret-token']);
        Blog::factory()->create(['title' => 'Somebody else article']);
        $poll = Poll::factory()->create(['user_id' => $user->id, 'title' => 'My poll', 'description' => 'Pick one']);
        PollOption::factory()->create(['poll_id' => $poll->id, 'label' => 'Yes', 'sort_order' => 1]);
        PollOption::factory()->create(['poll_id' => $poll->id, 'label' => 'No', 'sort_order' => 2]);
        Poll::factory()->create(['title' => 'Somebody else poll']);

        $export = $this->export($user);
        $json = $export['json'];

        $this->assertSame([['My article', '<p>What I wrote</p>', 'published']], array_map(fn (array $row) => [$row['title'], $row['body'], $row['status']], $json['blog_posts']));
        $this->assertSame([['My poll', 'Pick one', ['Yes', 'No']]], array_map(fn (array $row) => [$row['title'], $row['description'], $row['options']], $json['polls']));
        $this->assertStringNotContainsString('preview-secret-token', $export['raw']);
        $this->assertStringNotContainsString('Somebody else', $export['raw']);
    }
}
