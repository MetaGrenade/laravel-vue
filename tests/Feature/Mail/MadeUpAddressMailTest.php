<?php

namespace Tests\Feature\Mail;

use App\Events\OrderPaid;
use App\Models\Order;
use App\Models\SocialAccount;
use App\Models\User;
use App\Notifications\AccountBanned;
use App\Support\OAuth\Contracts\Provider;
use App\Support\OAuth\OAuthManager;
use App\Support\OAuth\OAuthUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Address;
use Tests\TestCase;

/**
 * A member whose provider gave no address is given one that only looks like one (`steam_123@oauth.local`). Nothing is sent to it: a
 * mail server that refused it failed whatever was sending, the sign-up itself among them.
 */
class MadeUpAddressMailTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Who each email that left was addressed to, in the order they left.
     *
     * @return list<list<string>>
     */
    private function sentTo(): array
    {
        return collect(Mail::getSymfonyTransport()->messages())
            ->map(fn (SentMessage $sent): array => array_map(
                fn (Address $address): string => $address->getAddress(),
                $sent->getEnvelope()->getRecipients(),
            ))
            ->values()
            ->all();
    }

    /** A mail server that takes nothing, as one that looks the recipient's domain up refuses a made-up one. */
    private function aServerThatRefusesEverything(): void
    {
        Mail::extend('refusing', fn (): AbstractTransport => new class extends AbstractTransport
        {
            protected function doSend(SentMessage $message): void
            {
                throw new TransportException('Recipient address rejected: Domain not found');
            }

            public function __toString(): string
            {
                return 'refusing://';
            }
        });

        config(['mail.default' => 'refusing', 'mail.mailers.refusing' => ['transport' => 'refusing']]);
    }

    private function signInWithSteam(string $id = '76561198000000001'): void
    {
        $driver = Mockery::mock(Provider::class);
        $driver->shouldReceive('user')->andReturn(new OAuthUser(
            id: $id,
            nickname: 'Gamer',
            name: 'Gamer',
            email: null,
            avatar: null,
            raw: [],
            emailVerified: false,
        ));

        $manager = Mockery::mock(OAuthManager::class);
        $manager->shouldReceive('driver')->with('steam')->andReturn($driver);
        $this->instance(OAuthManager::class, $manager);

        $this->get(route('oauth.callback', ['provider' => 'steam']))->assertRedirect(route('dashboard'));
    }

    #[Test]
    public function signing_up_with_a_provider_that_gives_no_address_sends_nothing(): void
    {
        $this->signInWithSteam();

        $member = User::query()->sole();
        $this->assertSame('steam_76561198000000001@oauth.local', $member->email);
        $this->assertAuthenticatedAs($member);
        $this->assertSame([], $this->sentTo(), 'not even the email asking them to verify it');
    }

    #[Test]
    public function a_mail_server_that_refuses_the_address_does_not_stop_the_sign_up(): void
    {
        $this->aServerThatRefusesEverything();

        $this->signInWithSteam();

        $member = User::query()->sole();
        $this->assertAuthenticatedAs($member);
        $this->assertSame($member->id, SocialAccount::query()->sole()->user_id, 'the Steam account is linked');

        auth()->logout();
        $this->signInWithSteam();

        $this->assertAuthenticatedAs($member);
        $this->assertSame(1, User::query()->count(), 'the same member the next time');
    }

    #[Test]
    public function no_email_of_the_account_goes_to_a_made_up_address(): void
    {
        $member = User::factory()->unverified()->create(['email' => 'discord_1@oauth.local']);

        $this->assertSame(Password::RESET_LINK_SENT, Password::sendResetLink(['email' => $member->email]));
        $this->actingAs($member)->post(route('verification.send'))->assertSessionHasNoErrors();
        $member->notify(new AccountBanned('Spam', null));

        $this->assertSame([], $this->sentTo());
    }

    #[Test]
    public function an_order_email_for_a_made_up_address_is_not_sent(): void
    {
        $order = Order::factory()->paid()->create(['customer_email' => 'steam_1@oauth.local']);

        OrderPaid::dispatch($order);

        $this->assertSame([], $this->sentTo());
    }

    #[Test]
    public function a_real_address_still_gets_its_email(): void
    {
        $member = User::factory()->create(['email' => 'ada@example.test']);
        $order = Order::factory()->paid()->create(['customer_email' => 'guest@example.test']);

        $member->notify(new AccountBanned('Spam', null));
        OrderPaid::dispatch($order);

        $this->assertSame([['ada@example.test'], ['guest@example.test']], $this->sentTo());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function realAddresses(): array
    {
        return [
            'the domain further to the left' => ['someone@oauth.local.example.com'],
            'the domain as the name' => ['oauth.local@example.com'],
            'a longer domain that ends the same way' => ['someone@myoauth.local'],
        ];
    }

    #[Test]
    #[DataProvider('realAddresses')]
    public function only_the_made_up_domain_is_held_back(string $address): void
    {
        Notification::route('mail', $address)->notify(new AccountBanned('Spam', null));

        $this->assertSame([[$address]], $this->sentTo());
    }

    #[Test]
    public function the_domain_is_recognised_however_it_is_written(): void
    {
        Notification::route('mail', 'Steam_1@OAuth.Local')->notify(new AccountBanned('Spam', null));

        $this->assertSame([], $this->sentTo());
    }

    #[Test]
    public function the_others_on_a_message_still_get_it(): void
    {
        Mail::raw('Hello', function (Message $message): void {
            $message->to(['steam_1@oauth.local', 'to@example.test'])
                ->cc(['cc@example.test', 'steam_2@oauth.local'])
                ->bcc(['steam_3@oauth.local'])
                ->subject('Hello');
        });

        $this->assertSame([['to@example.test', 'cc@example.test']], $this->sentTo());

        $email = Mail::getSymfonyTransport()->messages()->sole()->getOriginalMessage()->toString();
        $this->assertStringNotContainsString('oauth.local', $email, 'nor are the made-up ones named on it');
    }

    #[Test]
    public function a_message_with_one_real_blind_copy_is_sent_to_that_address(): void
    {
        Mail::raw('Hello', function (Message $message): void {
            $message->to('steam_1@oauth.local')->bcc('bcc@example.test')->subject('Hello');
        });

        $this->assertSame([['bcc@example.test']], $this->sentTo());
    }

    #[Test]
    public function a_message_written_to_nobody_is_still_an_error(): void
    {
        // A mistake in the code, which the mailer reports: only a message these addresses emptied is dropped quietly.
        $this->expectExceptionMessage('must have a "To", "Cc", or "Bcc" header');

        Mail::raw('Hello', fn (Message $message) => $message->subject('Hello'));
    }
}
