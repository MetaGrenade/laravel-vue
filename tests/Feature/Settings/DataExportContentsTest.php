<?php

namespace Tests\Feature\Settings;

use App\Models\Address;
use App\Models\DirectConversation;
use App\Models\DirectMessage;
use App\Models\ForumBoard;
use App\Models\ForumCategory;
use App\Models\ForumPost;
use App\Models\ForumThread;
use App\Models\Order;
use App\Models\Payment;
use App\Models\SupportTicket;
use App\Models\SupportTicketMessage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\ReadsDataExport;
use Tests\TestCase;

/**
 * What a member typed and what they gave the shop is in their data export. It used to hold their comments, posts and reviews and only the subject of a
 * ticket: not what they wrote in it, not a thread's title, not a message, and none of the name, address and email their orders and address book keep.
 */
class DataExportContentsTest extends TestCase
{
    use ReadsDataExport;
    use RefreshDatabase;

    private function thread(User $user, string $title): ForumThread
    {
        $category = ForumCategory::create(['title' => 'General', 'slug' => 'general', 'description' => 'Chat', 'position' => 1]);
        $board = ForumBoard::create(['forum_category_id' => $category->id, 'title' => 'News', 'slug' => 'news', 'description' => 'News', 'position' => 1]);

        return ForumThread::create([
            'forum_board_id' => $board->id,
            'user_id' => $user->id,
            'title' => $title,
            'slug' => 'a-thread',
            'excerpt' => 'Thread',
            'is_published' => true,
        ]);
    }

    private function order(User $owner, array $attributes = []): Order
    {
        return Order::factory()->create($attributes + [
            'user_id' => $owner->id,
            'owner_type' => $owner->getMorphClass(),
            'owner_id' => $owner->id,
        ]);
    }

    private function conversation(User $a, User $b): DirectConversation
    {
        return DirectConversation::create([
            'user_low_id' => min($a->id, $b->id),
            'user_high_id' => max($a->id, $b->id),
            'last_message_at' => now(),
        ]);
    }

    /**
     * The rows of export.csv of one type, as their summaries.
     *
     * @return list<string>
     */
    private function csvSummaries(string $csv, string $type): array
    {
        $handle = fopen('php://memory', 'r+');
        fwrite($handle, $csv);
        rewind($handle);

        $summaries = [];

        while (($row = fgetcsv($handle, escape: '')) !== false) {
            if ($row[0] === $type) {
                $summaries[] = $row[2];
            }
        }

        fclose($handle);

        return $summaries;
    }

    #[Test]
    public function the_saved_addresses_are_in_it_and_nobody_elses(): void
    {
        $user = User::factory()->create();
        Address::factory()->create([
            'owner_id' => $user->id,
            'label' => 'Home',
            'name' => 'Sam Member',
            'company' => 'Member Ltd',
            'line1' => '1 High Street',
            'line2' => 'Flat 2',
            'city' => 'Leeds',
            'region' => 'Yorkshire',
            'postal_code' => 'LS1 1AA',
            'country' => 'GB',
            'phone' => '0113 000 0000',
            'is_default' => true,
        ]);
        Address::factory()->create(['line1' => '9 Somebody Else Road']);

        $files = $this->dataExportOf($user);
        $addresses = json_decode($files['json'], true, flags: JSON_THROW_ON_ERROR)['addresses'];

        $this->assertCount(1, $addresses);
        $this->assertSame(
            ['Home', 'Sam Member', 'Member Ltd', '1 High Street', 'Flat 2', 'Leeds', 'Yorkshire', 'LS1 1AA', 'GB', '0113 000 0000', true],
            array_map(fn (string $field) => $addresses[0][$field], ['label', 'name', 'company', 'line1', 'line2', 'city', 'region', 'postal_code', 'country', 'phone', 'is_default']),
        );
        $this->assertStringNotContainsString('Somebody Else Road', $files['json'].$files['csv']);
        $this->assertSame(['Home: Sam Member, 1 High Street, Leeds'], $this->csvSummaries($files['csv'], 'address'));
    }

    #[Test]
    public function the_orders_are_in_it_with_their_lines_and_where_they_went(): void
    {
        $user = User::factory()->create();
        $order = $this->order($user, [
            'customer_name' => 'Sam Member',
            'customer_email' => 'sam@example.test',
            'grand_total' => '12.50',
            'subtotal' => '10.00',
            'shipping_total' => '2.50',
            'coupon_code' => 'TENOFF',
            'shipping_method' => 'Post',
            'shipping_address' => ['name' => 'Sam Member', 'line1' => '1 High Street', 'city' => 'Leeds'],
            'billing_address' => ['name' => 'Sam Member', 'line1' => '2 Low Street', 'city' => 'York'],
            'notes' => 'A note nobody showed the customer',
            'metadata' => ['shipment' => ['carrier' => 'Royal Mail', 'tracking_number' => 'RM123']],
        ]);
        $order->items()->create(['description' => 'A blue mug', 'quantity' => 2, 'unit_price' => '5.00', 'subtotal' => '10.00']);
        Payment::factory()->create(['order_id' => $order->id, 'provider' => 'tebex', 'raw' => ['buyer' => ['username' => 'SamPlays', 'username_id' => '1']]]);
        // Somebody else's order, and a guest's with the same email address: neither is this account's.
        $this->order(User::factory()->create(), ['customer_name' => 'Somebody Else']);
        Order::factory()->create(['customer_email' => $user->email, 'customer_name' => 'A Guest']);

        $files = $this->dataExportOf($user);
        $orders = json_decode($files['json'], true, flags: JSON_THROW_ON_ERROR)['orders'];

        $this->assertCount(1, $orders);
        $this->assertSame($order->number, $orders[0]['number']);
        $this->assertSame('pending', $orders[0]['status']);
        $this->assertSame('unpaid', $orders[0]['payment_status']);
        $this->assertSame('12.50', $orders[0]['grand_total']);
        $this->assertSame('TENOFF', $orders[0]['coupon_code']);
        $this->assertSame('Sam Member', $orders[0]['customer_name']);
        $this->assertSame('sam@example.test', $orders[0]['customer_email']);
        $this->assertSame('1 High Street', $orders[0]['shipping_address']['line1']);
        $this->assertSame('2 Low Street', $orders[0]['billing_address']['line1']);
        $this->assertSame('RM123', $orders[0]['shipment']['tracking_number']);
        $this->assertSame('SamPlays', $orders[0]['game_account']);
        $this->assertSame([['description' => 'A blue mug', 'quantity' => 2, 'unit_price' => '5.00', 'subtotal' => '10.00']], $orders[0]['items']);
        $this->assertStringNotContainsString('A note nobody showed the customer', $files['json']);
        $this->assertStringNotContainsString('Somebody Else', $files['json']);
        $this->assertStringNotContainsString('A Guest', $files['json']);
        $this->assertSame([$order->number.': 12.50 '.$order->currency], $this->csvSummaries($files['csv'], 'order'));
    }

    #[Test]
    public function the_linked_sign_in_accounts_are_in_it(): void
    {
        $user = User::factory()->create();
        $user->socialAccounts()->create([
            'provider' => 'discord',
            'provider_id' => '998877',
            'name' => 'Sam on Discord',
            'nickname' => 'sam',
            'email' => 'sam@discord.example.test',
            'avatar' => 'https://cdn.example.test/sam.png',
        ]);
        User::factory()->create()->socialAccounts()->create(['provider' => 'discord', 'provider_id' => '111', 'name' => 'Somebody Else']);

        $files = $this->dataExportOf($user);
        $accounts = json_decode($files['json'], true, flags: JSON_THROW_ON_ERROR)['linked_accounts'];

        $this->assertCount(1, $accounts);
        $this->assertSame(
            ['discord', '998877', 'Sam on Discord', 'sam', 'sam@discord.example.test', 'https://cdn.example.test/sam.png'],
            array_map(fn (string $field) => $accounts[0][$field], ['provider', 'provider_id', 'name', 'nickname', 'email', 'avatar_url']),
        );
        $this->assertSame(['discord: Sam on Discord'], $this->csvSummaries($files['csv'], 'linked_account'));
    }

    #[Test]
    public function the_titles_of_their_threads_and_the_replies_nobody_else_can_see_are_in_it(): void
    {
        $user = User::factory()->create();
        $thread = $this->thread($user, 'Where do I put my server rules?');
        $post = fn (string $body): ForumPost => ForumPost::create(['forum_thread_id' => $thread->id, 'user_id' => $user->id, 'body' => $body]);
        $post('A reply anybody can read');
        $held = $post('A reply waiting for review');
        $held->forceFill(['held_at' => now()])->saveQuietly();
        $removed = $post('A reply that was removed');
        $removed->delete();

        $files = $this->dataExportOf($user);
        $json = json_decode($files['json'], true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(['Where do I put my server rules?'], array_column($json['forum_threads'], 'title'));
        $this->assertSame(['Where do I put my server rules?'], $this->csvSummaries($files['csv'], 'forum_thread'));

        $bodies = array_column($json['forum_posts'], 'body');
        $this->assertSame(['A reply anybody can read', 'A reply waiting for review', 'A reply that was removed'], $bodies);
        $this->assertSame([false, true, false], array_map(fn (array $item): bool => $item['held_for_review_at'] !== null, $json['forum_posts']));
        $this->assertSame([false, false, true], array_map(fn (array $item): bool => $item['removed_at'] !== null, $json['forum_posts']));
    }

    #[Test]
    public function the_messages_they_sent_are_in_it_and_not_the_ones_sent_to_them(): void
    {
        $user = User::factory()->create();
        $friend = User::factory()->create(['nickname' => 'Robin']);
        $conversation = $this->conversation($user, $friend);
        DirectMessage::create(['direct_conversation_id' => $conversation->id, 'user_id' => $user->id, 'body' => 'Are you coming on Friday?']);
        DirectMessage::create(['direct_conversation_id' => $conversation->id, 'user_id' => $friend->id, 'body' => 'What Robin wrote back']);

        $files = $this->dataExportOf($user);
        $messages = json_decode($files['json'], true, flags: JSON_THROW_ON_ERROR)['direct_messages'];

        $this->assertCount(1, $messages);
        $this->assertSame('Robin', $messages[0]['to']);
        $this->assertSame('Are you coming on Friday?', $messages[0]['body']);
        $this->assertStringNotContainsString('What Robin wrote back', $files['json'].$files['csv']);
        $this->assertSame(['to Robin: Are you coming on Friday?'], $this->csvSummaries($files['csv'], 'direct_message'));

        // And for the other side of the same conversation, it is the other way round.
        $theirs = $this->dataExportJson($friend)['direct_messages'];
        $this->assertSame(['What Robin wrote back'], array_column($theirs, 'body'));
        $this->assertSame([$user->nickname], array_column($theirs, 'to'));
    }

    #[Test]
    public function a_ticket_is_in_it_with_what_was_written_on_both_sides(): void
    {
        $user = User::factory()->create();
        $agent = User::factory()->create(['nickname' => 'AgentNickname']);
        $ticket = SupportTicket::factory()->for($user)->create(['subject' => 'Refund', 'body' => 'My mug arrived broken.', 'customer_satisfaction_rating' => 4]);
        $mine = $ticket->messages()->create(['user_id' => $user->id, 'body' => 'Here is a picture.']);
        $mine->attachments()->create(['disk' => 'local', 'path' => 'support/a.jpg', 'name' => 'broken-mug.jpg', 'mime_type' => 'image/jpeg', 'size' => 10]);
        $ticket->messages()->create(['user_id' => $agent->id, 'body' => 'We will send another.']);
        $ticket->messages()->create(['user_id' => null, 'body' => 'Written by someone whose account is gone.']);
        $theirs = SupportTicket::factory()->create(['body' => 'Somebody else\'s problem']);
        $theirs->messages()->create(['user_id' => $theirs->user_id, 'body' => 'Somebody else\'s reply']);
        // A member of staff answering a customer: the reply is part of the customer's ticket, not of the staff member's export.
        SupportTicket::factory()->create()->messages()->create(['user_id' => $user->id, 'body' => 'An answer given to a customer']);

        $files = $this->dataExportOf($user);
        $json = json_decode($files['json'], true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(['My mug arrived broken.'], array_column($json['support_tickets'], 'body'));
        $this->assertSame([4], array_column($json['support_tickets'], 'rating'));
        $this->assertSame(
            ['Here is a picture.', 'We will send another.', 'Written by someone whose account is gone.'],
            array_column($json['support_messages'], 'body'),
        );
        $this->assertSame(['you', 'support', 'support'], array_column($json['support_messages'], 'from'));
        $this->assertSame([$ticket->id, $ticket->id, $ticket->id], array_column($json['support_messages'], 'support_ticket_id'));
        $this->assertSame([['broken-mug.jpg'], [], []], array_column($json['support_messages'], 'attachments'));
        $this->assertStringNotContainsString('AgentNickname', $files['json'].$files['csv']);
        $this->assertStringNotContainsString('Somebody else', $files['json'].$files['csv']);
        $this->assertStringNotContainsString('An answer given to a customer', $files['json'].$files['csv']);
        $this->assertCount(3, $this->csvSummaries($files['csv'], 'support_message'));
        $this->assertSame(3, SupportTicketMessage::query()->where('support_ticket_id', $ticket->id)->count());
    }
}
