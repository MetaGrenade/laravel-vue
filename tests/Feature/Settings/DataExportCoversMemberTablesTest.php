<?php

namespace Tests\Feature\Settings;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\ReadsDataExport;
use Tests\TestCase;

/**
 * The data export was written when a member had comments, posts and tickets, and the tables added since did not find their way into it. So every table
 * that keeps something against a member is named here, as in the export or as left out of it, and a new one fails until somebody has decided.
 */
class DataExportCoversMemberTablesTest extends TestCase
{
    use ReadsDataExport;
    use RefreshDatabase;

    /** A table and the list of `export.json` its rows are in (`user` and `profile` are not lists). Some tables are kept inside another's list. */
    private const EXPORTED = [
        'addresses' => 'addresses',
        'badge_user' => 'badges',
        'billing_invoices' => 'invoices',
        'blog_comment_reactions' => 'reactions',
        'blog_comment_reports' => 'reports',
        'blog_comment_subscriptions' => 'blog_subscriptions',
        'blog_comments' => 'blog_comments',
        'blog_views' => 'blog_views',
        'blogs' => 'blog_posts',
        'direct_messages' => 'direct_messages',
        'discord_notification_preferences' => 'discord_notifications',
        'faq_feedback' => 'faq_feedback',
        'forum_attachments' => 'forum_posts',
        'forum_ignores' => 'ignored_members',
        'forum_post_reports' => 'reports',
        'forum_post_revisions' => 'forum_posts',
        'forum_posts' => 'forum_posts',
        'forum_thread_reads' => 'thread_reads',
        'forum_thread_reports' => 'reports',
        'forum_thread_subscriptions' => 'thread_subscriptions',
        'forum_threads' => 'forum_threads',
        'member_follows' => 'follows',
        'moderation_actions' => 'moderation',
        'orders' => 'orders',
        'payments' => 'orders',
        'personal_access_tokens' => 'api_keys',
        'poll_votes' => 'poll_votes',
        'polls' => 'polls',
        'product_reviews' => 'product_reviews',
        'provider_subscriptions' => 'shop_subscriptions',
        'refunds' => 'orders',
        'reputation_events' => 'reputation',
        'sessions' => 'sessions',
        'social_accounts' => 'linked_accounts',
        'subscriptions' => 'subscriptions',
        'support_ticket_messages' => 'support_messages',
        'support_tickets' => 'support_tickets',
        'usage_events' => 'usage',
        'user_entitlements' => 'entitlements',
        'user_notification_settings' => 'notification_settings',
        'users' => 'user',
        'wishlist_items' => 'wishlist',
    ];

    /** A table left out and why. */
    private const LEFT_OUT = [
        // What somebody else wrote, or what staff keep: the member's part of it is in the export some other way.
        'blog_revisions' => 'earlier versions of an article, often another author\'s; the articles a member wrote are in blog_posts',
        'gift_card_transactions' => 'its user is the member of staff who issued or changed a card; paying with one is on the order',
        'notifications' => 'what the site told the member, often in somebody else\'s words (a message, a reply); they are in the notification list',

        // Not the member's to have, or nothing in itself.
        'audit_log_accounts' => 'which accounts an audit entry is about; the log is the site\'s record',
        'audit_logs' => 'the site\'s own record of what staff and members changed',
        'billing_dunning_notices' => 'which reminder has been sent',
        'billing_webhook_calls' => 'the payment provider\'s messages to the site',
        'carts' => 'a basket that has not been ordered',
        'data_erasure_requests' => 'the request itself, shown on the privacy page',
        'data_exports' => 'the exports themselves',
        'direct_conversations' => 'holds two ids; the messages are what was written',
        'discord_sync_failures' => 'a fault report for staff',
        'discord_user_sync_states' => 'what the Discord bot last did',
        'email_digest_items' => 'emails waiting to be sent',
        'forum_post_mentions' => 'what somebody else wrote',
        'gift_cards' => 'who issued a card (staff); spending one is in gift_card_transactions',
        'inventory_movements' => 'who changed the stock (staff)',
        'licence_keys' => 'who added a key (staff); the keys bought are on the order page',
        'order_events' => 'the history staff keep of an order',
        'password_reset_tokens' => 'a secret that expires',
        'support_assignment_rules' => 'which member of staff tickets are given to',
        'support_team_user' => 'which staff are in a team',
        'support_ticket_audits' => 'the history staff keep of a ticket',
        'tebex_syncs' => 'who ran a catalogue sync (staff)',
        'token_logs' => 'calls made with a key, kept for a short time',
    ];

    #[Test]
    public function every_table_that_keeps_something_against_a_member_is_in_the_export_or_is_named_as_left_out(): void
    {
        $tables = [];

        foreach (Schema::getTables() as $table) {
            $name = $table['name'];
            $toMembers = array_filter(Schema::getForeignKeys($name), fn (array $key): bool => $key['foreign_table'] === 'users');
            // A record that may be a member's or a team's, or a framework table, has no foreign key to say so.
            $named = array_intersect(Schema::getColumnListing($name), ['user_id', 'owner_id', 'tokenable_id', 'notifiable_id', 'actor_id', 'email', 'ip_address']);

            if ($toMembers !== [] || $named !== []) {
                $tables[] = $name;
            }
        }

        $known = [...array_keys(self::EXPORTED), ...array_keys(self::LEFT_OUT)];

        $this->assertSame([], array_values(array_diff($tables, $known)), 'A table with a member\'s records: add it to the export, or say why not.');
        $this->assertSame([], array_values(array_diff($known, $tables)), 'Named here and no longer holds anything against a member.');
        $this->assertSame([], array_values(array_intersect(array_keys(self::EXPORTED), array_keys(self::LEFT_OUT))));
    }

    #[Test]
    public function export_json_has_the_lists_named_here_and_no_others(): void
    {
        $lists = array_keys($this->dataExportJson(User::factory()->create()));

        $this->assertEqualsCanonicalizing([...array_unique(array_values(self::EXPORTED)), 'profile'], $lists);
    }
}
