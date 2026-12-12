<?php

namespace Tests\Feature\Mail;

use App\Models\BillingInvoice;
use App\Models\Blog;
use App\Models\BlogComment;
use App\Models\DirectMessage;
use App\Models\ForumBoard;
use App\Models\ForumPost;
use App\Models\ForumThread;
use App\Models\Order;
use App\Models\Refund;
use App\Models\SubscriptionPlan;
use App\Models\SupportTicket;
use App\Models\SupportTicketMessage;
use App\Models\User;
use App\Notifications\AccountBanned;
use App\Notifications\ApiKeyCreated;
use App\Notifications\BanLifted;
use App\Notifications\BlogCommentPosted;
use App\Notifications\DailyDigest;
use App\Notifications\DirectMessageReceived;
use App\Notifications\ForumFollowedMemberPosted;
use App\Notifications\ForumPostMentioned;
use App\Notifications\ForumThreadUpdated;
use App\Notifications\OrderConfirmation;
use App\Notifications\OrderShipped;
use App\Notifications\RefundIssued;
use App\Notifications\SubscriptionCancelledForNonPayment;
use App\Notifications\SubscriptionPaymentFailed;
use App\Notifications\SubscriptionPaymentRecovered;
use App\Notifications\SubscriptionTrialEnding;
use App\Notifications\TicketOpened;
use App\Notifications\TicketReplied;
use App\Notifications\TicketStatusUpdated;
use App\Notifications\WarningIssued;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Markdown;
use Illuminate\Notifications\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * What somebody typed is shown in an email as the words it is (docs/email.md): the lines are read as Markdown, so a typed
 * `[Verify your account](https://...)` would otherwise be a link, in an email that comes from the site, and `![](https://...)` a picture
 * that is fetched when the email is opened.
 *
 * Every field of every email that holds typed text is given a link of its own, named for the field, and the email is read as a browser
 * reads it: no link and no picture may lead to the address, and the field must still be there as the words that were typed.
 */
class TypedTextInEmailsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Emails that hold nothing anybody typed (the site's own words, dates, a masked address, links the site made).
     */
    private const NOTHING_TYPED = [
        'EmailAddressChanged' => 'The new address is masked and shown as code.',
        'TwoFactorWasReset' => 'Only a date.',
        'UserDataExportReady' => 'Only the site\'s own words and a link it made.',
    ];

    /**
     * What a person could type: a link that would lead off the site, named for the field it was typed in.
     * (The longest it may be is the shortest column it goes in: an order's coupon code holds 40 characters, which PostgreSQL enforces and SQLite does not.)
     */
    private static function typed(string $field): string
    {
        return "[{$field}](https://evil.example/{$field})";
    }

    /**
     * @return array<string, array{class-string<Notification>, Closure(self): Notification, list<string>}>
     */
    public static function emails(): array
    {
        $typed = self::typed(...);

        return [
            'a direct message' => [
                DirectMessageReceived::class,
                fn (self $test) => new DirectMessageReceived(
                    (new User)->forceFill(['id' => 1, 'nickname' => $typed('sender')]),
                    (new DirectMessage)->forceFill(['id' => 1, 'body' => $typed('message')]),
                ),
                ['greeting', 'sender', 'message'],
            ],
            'a blog comment' => [
                BlogCommentPosted::class,
                fn (self $test) => new BlogCommentPosted(
                    (new Blog)->forceFill(['id' => 1, 'title' => $typed('blog-title'), 'slug' => 'a-blog']),
                    (new BlogComment)->forceFill(['id' => 1, 'body' => $typed('comment')])->setRelation('user', (new User)->forceFill(['id' => 1, 'nickname' => $typed('commenter')])),
                ),
                ['greeting', 'blog-title', 'commenter', 'comment'],
            ],
            'a followed member posting' => [
                ForumFollowedMemberPosted::class,
                fn (self $test) => new ForumFollowedMemberPosted($test->thread($typed), (new ForumPost)->forceFill(['id' => 1, 'body' => $typed('post')]), (new User)->forceFill(['id' => 1, 'nickname' => $typed('poster')])),
                ['greeting', 'thread-title', 'poster', 'post'],
            ],
            'a mention' => [
                ForumPostMentioned::class,
                fn (self $test) => new ForumPostMentioned($test->thread($typed), (new ForumPost)->forceFill(['id' => 1, 'body' => $typed('post')])),
                ['greeting', 'post'],
            ],
            'a thread update' => [
                ForumThreadUpdated::class,
                fn (self $test) => new ForumThreadUpdated($test->thread($typed), (new ForumPost)->forceFill(['id' => 1, 'body' => $typed('post')])),
                ['greeting', 'thread-title', 'post'],
            ],
            'a new ticket, for its owner' => [
                TicketOpened::class,
                fn (self $test) => new TicketOpened($test->ticket(self::typed(...)), (new SupportTicketMessage)->forceFill(['id' => 3, 'body' => self::typed('ticket-message')])),
                ['greeting', 'ticket-subject', 'ticket-message'],
            ],
            'a new ticket, for the agents' => [
                TicketOpened::class,
                fn (self $test) => new TicketOpened($test->ticket($typed), (new SupportTicketMessage)->forceFill(['id' => 3, 'body' => $typed('ticket-message')]), 'agent'),
                ['greeting', 'ticket-subject', 'ticket-owner', 'ticket-message'],
            ],
            'a ticket reply' => [
                TicketReplied::class,
                fn (self $test) => new TicketReplied(
                    $test->ticket($typed),
                    (new SupportTicketMessage)->forceFill(['id' => 3, 'body' => $typed('ticket-reply')])->setRelation('author', (new User)->forceFill(['id' => 2, 'nickname' => $typed('replier')])),
                    'agent',
                ),
                ['greeting', 'replier', 'ticket-reply'],
            ],
            'a ticket status, for the agents' => [
                TicketStatusUpdated::class,
                fn (self $test) => new TicketStatusUpdated($test->ticket(self::typed(...)), 'open', 'agent'),
                ['greeting', 'ticket-subject'],
            ],
            'a ticket status, for its owner' => [
                TicketStatusUpdated::class,
                fn (self $test) => new TicketStatusUpdated($test->ticket($typed), 'open'),
                ['greeting', 'ticket-subject'],
            ],
            'an order confirmation' => [
                OrderConfirmation::class,
                fn (self $test) => new OrderConfirmation($test->order($typed)),
                ['customer-name', 'item', 'shipping-method', 'coupon', 'tax-name', 'address-name', 'address-line'],
            ],
            'an order that shipped' => [
                OrderShipped::class,
                fn (self $test) => new OrderShipped($test->order($typed)),
                ['customer-name', 'carrier', 'tracking-number'],
            ],
            'a refund' => [
                RefundIssued::class,
                fn (self $test) => new RefundIssued($test->order($typed), (new Refund)->forceFill(['amount' => '5.00', 'currency' => 'USD'])),
                ['customer-name'],
            ],
            'a payment that failed' => [
                SubscriptionPaymentFailed::class,
                fn (self $test) => new SubscriptionPaymentFailed($test->invoice($typed), 1, now()->addDays(3), 1200),
                ['greeting', 'plan'],
            ],
            'a payment that went through after all' => [
                SubscriptionPaymentRecovered::class,
                fn (self $test) => new SubscriptionPaymentRecovered($test->invoice($typed), 1200),
                ['greeting', 'plan'],
            ],
            'a trial that is ending' => [
                SubscriptionTrialEnding::class,
                fn (self $test) => new SubscriptionTrialEnding($typed('plan'), now()->addDays(3), 1200, 'usd', 'month'),
                ['greeting', 'plan'],
            ],
            'a subscription that was cancelled' => [
                SubscriptionCancelledForNonPayment::class,
                fn (self $test) => new SubscriptionCancelledForNonPayment($typed('plan')),
                ['greeting', 'plan'],
            ],
            'a daily digest' => [
                DailyDigest::class,
                fn (self $test) => new DailyDigest([['category' => 'forums', 'title' => $typed('digest-title'), 'excerpt' => $typed('digest-excerpt'), 'url' => 'https://acme.test/a']]),
                ['greeting', 'digest-title', 'digest-excerpt'],
            ],
            'a ban' => [
                AccountBanned::class,
                fn (self $test) => new AccountBanned($typed('ban-reason'), now()->addDays(3)),
                ['greeting', 'ban-reason'],
            ],
            'a ban that was lifted' => [
                BanLifted::class,
                fn (self $test) => new BanLifted(false, $typed('lifted-reason')),
                ['greeting', 'lifted-reason'],
            ],
            'a warning' => [
                WarningIssued::class,
                fn (self $test) => new WarningIssued($typed('warning-reason'), $typed('warning-about')),
                ['greeting', 'warning-reason', 'warning-about'],
            ],
            'an API key' => [
                ApiKeyCreated::class,
                fn (self $test) => new ApiKeyCreated($typed('key-name'), ApiKeyCreated::SETTINGS, ['Read your profile'], false, null, '203.0.113.9'),
                ['greeting', 'key-name'],
            ],
        ];
    }

    /**
     * @param  class-string<Notification>  $email
     * @param  Closure(self): Notification  $make
     * @param  list<string>  $fields
     */
    #[Test]
    #[DataProvider('emails')]
    public function typed_text_is_shown_as_the_words_it_is(string $email, Closure $make, array $fields): void
    {
        $recipient = User::factory()->create(['nickname' => self::typed('greeting')]);
        $notification = $make($this);
        $this->assertInstanceOf($email, $notification);
        $mail = $notification->toMail($recipient);

        // As a browser reads it: where do the links and the pictures lead?
        libxml_use_internal_errors(true);
        $page = new \DOMDocument;
        $page->loadHTML('<?xml encoding="utf-8" ?>'.$mail->render());

        foreach (['a' => 'href', 'img' => 'src'] as $tag => $attribute) {
            foreach ($page->getElementsByTagName($tag) as $element) {
                $this->assertStringNotContainsString('evil.example', $element->getAttribute($attribute), "a <$tag> leads off the site");
            }
        }

        // And every field is still in it, as what was typed.
        $shown = (string) preg_replace('/\s+/', ' ', $page->textContent);
        $plain = (string) preg_replace('/\s+/', ' ', (string) app(Markdown::class)->renderText($mail->markdown, $mail->data()));

        foreach ($fields as $field) {
            $this->assertStringContainsString(self::typed($field), $shown, "$field is not shown as it was typed");
            $this->assertStringContainsString(self::typed($field), $plain, "$field is not in the plain-text copy as it was typed");
        }

        $this->assertStringNotContainsString('\\', $plain, 'a backslash that made the text safe for the page shows in the plain-text copy');
    }

    #[Test]
    public function a_name_with_a_backslash_of_its_own_is_shown_the_same_in_both_copies(): void
    {
        // The name of a key is in a code span, with nothing added to it, so the plain-text copy must not take a backslash out of it.
        $name = 'backup\\_prod and C:\\new\\.dir';
        $mail = (new ApiKeyCreated($name, ApiKeyCreated::SETTINGS, ['Read your profile'], false, null, '203.0.113.9'))->toMail(User::factory()->create());

        $this->assertStringContainsString("<code>{$name}</code>", $mail->render());
        $this->assertStringContainsString("`{$name}`", html_entity_decode((string) app(Markdown::class)->renderText($mail->markdown, $mail->data())));
    }

    #[Test]
    public function every_email_the_site_sends_is_decided_on(): void
    {
        $all = collect(glob(app_path('Notifications/*.php')))
            ->map(fn (string $file): string => basename($file, '.php'))
            ->filter(fn (string $name): bool => method_exists('App\\Notifications\\'.$name, 'toMail'))
            ->sort()
            ->values()
            ->all();

        $decided = collect(self::emails())
            ->map(fn (array $case): string => class_basename($case[0]))
            ->merge(array_keys(self::NOTHING_TYPED))
            ->unique()
            ->sort()
            ->values()
            ->all();

        $this->assertSame($all, $decided, 'An email was added or removed. Add it to emails() with the typed text it holds, or to NOTHING_TYPED with the reason it holds none.');
    }

    // --- What the emails are made of -----------------------------------------------------------------------------------------

    public function thread(Closure $typed): ForumThread
    {
        return (new ForumThread)->forceFill(['id' => 1, 'title' => $typed('thread-title'), 'slug' => 'a-thread'])
            ->setRelation('board', (new ForumBoard)->forceFill(['id' => 1, 'slug' => 'a-board']));
    }

    public function ticket(Closure $typed): SupportTicket
    {
        return (new SupportTicket)->forceFill(['id' => 7, 'subject' => $typed('ticket-subject'), 'body' => $typed('ticket-body'), 'status' => 'open'])
            ->setRelation('user', (new User)->forceFill(['id' => 5, 'nickname' => $typed('ticket-owner')]));
    }

    public function invoice(Closure $typed): BillingInvoice
    {
        $plan = SubscriptionPlan::factory()->create(['name' => $typed('plan')]);

        return BillingInvoice::factory()->create(['subscription_plan_id' => $plan->id, 'currency' => 'USD'])->load('plan');
    }

    public function order(Closure $typed): Order
    {
        $order = Order::factory()->paid()->create(['grand_total' => '10.00']);

        $order->forceFill([
            'customer_name' => $typed('customer-name'),
            'shipping_method' => $typed('shipping-method'),
            'shipping_total' => '5.00',
            'coupon_code' => $typed('coupon'),
            'discount_total' => '1.00',
            'shipping_address' => ['name' => $typed('address-name'), 'line1' => $typed('address-line'), 'country' => 'US'],
            'metadata' => [
                'tax_lines' => [['name' => $typed('tax-name'), 'rate' => '5', 'amount' => '0.50']],
                'shipment' => ['carrier' => $typed('carrier'), 'tracking_number' => $typed('tracking-number')],
            ],
        ])->save();

        $order->items()->create([
            'quantity' => 1,
            'unit_price' => '10.00',
            'subtotal' => '10.00',
            'description' => $typed('item'),
            'requires_shipping' => true,
            'delivers_keys' => false,
        ]);

        return $order->load('items');
    }
}
