<?php

namespace Tests\Feature\Mail;

use App\Models\Blog;
use App\Models\BlogComment;
use App\Models\DataExport;
use App\Models\DirectMessage;
use App\Models\ForumBoard;
use App\Models\ForumPost;
use App\Models\ForumThread;
use App\Models\SupportTicket;
use App\Models\SupportTicketMessage;
use App\Models\User;
use App\Notifications\ApiKeyCreated;
use App\Notifications\BlogCommentPosted;
use App\Notifications\DailyDigest;
use App\Notifications\DirectMessageReceived;
use App\Notifications\ForumFollowedMemberPosted;
use App\Notifications\ForumPostMentioned;
use App\Notifications\ForumThreadUpdated;
use App\Notifications\TicketOpened;
use App\Notifications\TicketReplied;
use App\Notifications\TicketStatusUpdated;
use App\Notifications\TwoFactorWasReset;
use App\Notifications\UserDataExportReady;
use App\Notifications\WarningIssued;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Channels\MailChannel;
use Illuminate\Notifications\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

/**
 * An email that a member can switch off in their notification settings says so, and says where (docs/email.md, "How to stop an email"):
 * the mailbox shows its own "Unsubscribe" for a List-Unsubscribe header, and a member who cannot find the way out of an email they asked
 * for in the first place presses "Report spam". Until now each said why it was sent ("You are receiving this email because you opted to
 * follow this thread.") and nothing about how to stop it. The notices that cannot be switched off (security, a warning, what was bought
 * or billed) do not say it, because it would not be true.
 */
class EmailsSayHowToStopTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Emails that are sent whatever the notification settings say, and why. A new email is decided on here or in emailsThatCanBeSwitchedOff().
     */
    private const SENT_WHATEVER_THE_SETTINGS_SAY = [
        'AccountBanned' => 'A moderator acted on the account.',
        'ApiKeyCreated' => 'A security notice.',
        'BanLifted' => 'A moderator acted on the account.',
        'EmailAddressChanged' => 'A security notice.',
        'OrderConfirmation' => 'What was bought.',
        'OrderShipped' => 'What was bought.',
        'RefundIssued' => 'What was bought.',
        'SubscriptionCancelledForNonPayment' => 'What is billed.',
        'SubscriptionPaymentFailed' => 'What is billed.',
        'SubscriptionPaymentRecovered' => 'What is billed.',
        'SubscriptionTrialEnding' => 'What is billed.',
        'TwoFactorWasReset' => 'A security notice.',
        'WarningIssued' => 'A moderator acted on the account.',
    ];

    private function settingsUrl(): string
    {
        return route('settings.notifications.edit');
    }

    private static function ticket(): SupportTicket
    {
        return (new SupportTicket)->forceFill(['id' => 7, 'subject' => 'A ticket', 'body' => 'Help', 'status' => 'open'])
            ->setRelation('user', (new User)->forceFill(['id' => 5, 'nickname' => 'Owner']));
    }

    /**
     * @return array<string, array{class-string<Notification>, Closure(): Notification}>
     */
    public static function emailsThatCanBeSwitchedOff(): array
    {
        $thread = fn (): ForumThread => (new ForumThread)->forceFill(['id' => 1, 'title' => 'A thread', 'slug' => 'a-thread'])
            ->setRelation('board', (new ForumBoard)->forceFill(['id' => 1, 'slug' => 'a-board']));
        $post = fn (): ForumPost => (new ForumPost)->forceFill(['id' => 1, 'body' => 'A reply']);
        $message = fn (): SupportTicketMessage => (new SupportTicketMessage)->forceFill(['id' => 3, 'body' => 'A message'])
            ->setRelation('author', (new User)->forceFill(['id' => 2, 'nickname' => 'Replier']));

        return [
            'a direct message' => [DirectMessageReceived::class, fn () => new DirectMessageReceived(
                (new User)->forceFill(['id' => 1, 'nickname' => 'Sender']),
                (new DirectMessage)->forceFill(['id' => 1, 'body' => 'Hello']),
            )],
            'a blog comment' => [BlogCommentPosted::class, fn () => new BlogCommentPosted(
                (new Blog)->forceFill(['id' => 1, 'title' => 'A blog', 'slug' => 'a-blog']),
                (new BlogComment)->forceFill(['id' => 1, 'body' => 'A comment'])->setRelation('user', (new User)->forceFill(['id' => 1, 'nickname' => 'Commenter'])),
            )],
            'a followed member posting' => [ForumFollowedMemberPosted::class, fn () => new ForumFollowedMemberPosted($thread(), $post(), (new User)->forceFill(['id' => 1, 'nickname' => 'Poster']))],
            'a mention' => [ForumPostMentioned::class, fn () => new ForumPostMentioned($thread(), $post())],
            'a thread update' => [ForumThreadUpdated::class, fn () => new ForumThreadUpdated($thread(), $post())],
            'a daily digest' => [DailyDigest::class, fn () => new DailyDigest([['category' => 'forums', 'title' => 'A thread', 'excerpt' => 'A reply', 'url' => 'https://acme.test/a']])],
            'a new ticket' => [TicketOpened::class, fn () => new TicketOpened(self::ticket(), $message())],
            'a ticket reply' => [TicketReplied::class, fn () => new TicketReplied(self::ticket(), $message(), 'agent')],
            'a ticket status' => [TicketStatusUpdated::class, fn () => new TicketStatusUpdated(self::ticket(), 'open')],
            'a data export' => [UserDataExportReady::class, fn () => new UserDataExportReady(DataExport::factory()->create())],
        ];
    }

    /**
     * @return array<string, array{Closure(): Notification}>
     */
    public static function noticesThatCannotBeSwitchedOff(): array
    {
        return [
            'a warning' => [fn () => new WarningIssued('Please keep to the rules.')],
            'a new API key' => [fn () => new ApiKeyCreated('a key', ApiKeyCreated::SETTINGS, ['Read your profile'], false, null, '203.0.113.9')],
            'a two-factor reset' => [fn () => new TwoFactorWasReset(now())],
        ];
    }

    /**
     * What the mailer was actually asked to send, as the mailbox would get it (headers and both bodies).
     *
     * @param  Closure(): Notification  $make
     */
    private function sent(Closure $make): Email
    {
        config(['mail.default' => 'array']);

        $recipient = User::factory()->create();

        app(MailChannel::class)->send($recipient, $make());

        $messages = app('mail.manager')->mailer('array')->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);

        $sent = $messages[0];
        $this->assertInstanceOf(SentMessage::class, $sent);

        $email = $sent->getOriginalMessage();
        $this->assertInstanceOf(Email::class, $email);

        return $email;
    }

    #[Test]
    #[DataProvider('emailsThatCanBeSwitchedOff')]
    public function the_mailbox_is_told_where_to_unsubscribe(string $class, Closure $make): void
    {
        $email = $this->sent($make);

        $this->assertSame('<'.$this->settingsUrl().'>', $email->getHeaders()->get('List-Unsubscribe')?->getBodyAsString());
    }

    #[Test]
    #[DataProvider('emailsThatCanBeSwitchedOff')]
    public function the_member_is_told_where_to_change_which_emails_they_get_in_both_copies(string $class, Closure $make): void
    {
        $email = $this->sent($make);

        $this->assertStringContainsString('href="'.$this->settingsUrl().'"', (string) $email->getHtmlBody());
        $this->assertStringContainsString($this->settingsUrl(), (string) $email->getTextBody());
    }

    #[Test]
    #[DataProvider('noticesThatCannotBeSwitchedOff')]
    public function a_notice_that_cannot_be_switched_off_does_not_say_it_can(Closure $make): void
    {
        $email = $this->sent($make);

        $this->assertNull($email->getHeaders()->get('List-Unsubscribe'));
        $this->assertStringNotContainsString($this->settingsUrl(), (string) $email->getHtmlBody());
        $this->assertStringNotContainsString($this->settingsUrl(), (string) $email->getTextBody());
    }

    #[Test]
    public function the_digest_keeps_the_button_it_had_and_is_not_given_a_second_sentence(): void
    {
        $email = $this->sent(fn () => new DailyDigest([['category' => 'forums', 'title' => 'A thread', 'excerpt' => 'A reply', 'url' => 'https://acme.test/a']]));

        $html = (string) $email->getHtmlBody();

        $this->assertStringContainsString('Notification settings', $html);
        $this->assertStringNotContainsString('You can change which emails you get', $html, 'The digest has a button to the settings already.');
    }

    #[Test]
    public function every_email_the_site_sends_is_decided_on(): void
    {
        $all = $this->notificationsWithMail();

        $switchable = collect(self::emailsThatCanBeSwitchedOff())->map(fn (array $case): string => class_basename($case[0]))->all();

        $decided = collect($switchable)->merge(array_keys(self::SENT_WHATEVER_THE_SETTINGS_SAY))->unique()->sort()->values()->all();

        $this->assertSame($all, $decided, 'An email was added or removed. Add it to emailsThatCanBeSwitchedOff() (and mark it with SwitchableMail), or to SENT_WHATEVER_THE_SETTINGS_SAY with the reason.');
    }

    #[Test]
    public function exactly_the_emails_that_can_be_switched_off_are_marked(): void
    {
        $switchable = collect(self::emailsThatCanBeSwitchedOff())->map(fn (array $case): string => class_basename($case[0]))->sort()->values()->all();

        $marked = collect($this->notificationsWithMail())
            ->filter(fn (string $name): bool => str_contains((string) file_get_contents(app_path('Notifications/'.$name.'.php')), 'SwitchableMail::mark('))
            ->values()
            ->all();

        $this->assertSame($switchable, $marked, 'The emails that say how to stop are not the emails the settings can stop.');
    }

    /**
     * @return list<string>
     */
    private function notificationsWithMail(): array
    {
        return collect(glob(app_path('Notifications/*.php')))
            ->map(fn (string $file): string => basename($file, '.php'))
            ->filter(fn (string $name): bool => method_exists('App\\Notifications\\'.$name, 'toMail'))
            ->sort()
            ->values()
            ->all();
    }
}
