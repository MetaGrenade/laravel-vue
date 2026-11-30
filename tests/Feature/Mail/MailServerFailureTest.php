<?php

namespace Tests\Feature\Mail;

use App\Models\SocialAccount;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Support\OAuth\Contracts\Provider;
use App\Support\OAuth\OAuthManager;
use App\Support\OAuth\OAuthUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use InvalidArgumentException;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Tests\TestCase;

/**
 * Two emails are sent while the request waits for them: the one asking a member to verify their address, and the password reset link.
 * A mail server that fails must not end the request: the account that was being made or changed already is, and an error on the reset
 * form would only ever be seen for an address that has an account. The failure is reported, and the pages say what they can.
 */
class MailServerFailureTest extends TestCase
{
    use RefreshDatabase;

    private function theMailServerIsDown(): void
    {
        Mail::extend('failing', fn (): AbstractTransport => new class extends AbstractTransport
        {
            protected function doSend(SentMessage $message): void
            {
                throw new TransportException('Connection could not be established');
            }

            public function __toString(): string
            {
                return 'failing://';
            }
        });

        config(['mail.default' => 'failing', 'mail.mailers.failing' => ['transport' => 'failing']]);
    }

    private function emailsSent(): int
    {
        return Mail::getSymfonyTransport()->messages()->count();
    }

    private function signInWithDiscord(): void
    {
        $driver = Mockery::mock(Provider::class);
        $driver->shouldReceive('user')->andReturn(new OAuthUser(
            id: 'discord-1',
            nickname: 'Gamer',
            name: 'Gamer',
            email: 'gamer@example.test',
            avatar: null,
            raw: [],
            emailVerified: false,
        ));

        $manager = Mockery::mock(OAuthManager::class);
        $manager->shouldReceive('driver')->with('discord')->andReturn($driver);
        $this->instance(OAuthManager::class, $manager);

        $this->get(route('oauth.callback', ['provider' => 'discord']))->assertRedirect(route('dashboard'));
    }

    #[Test]
    public function a_registration_goes_through(): void
    {
        $this->theMailServerIsDown();
        Exceptions::fake();

        $this->post('/register', [
            'nickname' => 'Ada',
            'email' => 'ada@example.test',
            'password' => 'password',
            'password_confirmation' => 'password',
        ])->assertRedirect(route('dashboard', absolute: false));

        $member = User::query()->sole();
        $this->assertAuthenticatedAs($member);
        $this->assertNull($member->email_verified_at);
        Exceptions::assertReported(TransportException::class);
    }

    #[Test]
    public function a_registration_goes_through_when_the_mailer_is_set_up_wrong(): void
    {
        config(['mail.default' => 'no-such-mailer']);
        Exceptions::fake();

        $this->post('/register', [
            'nickname' => 'Ada',
            'email' => 'ada@example.test',
            'password' => 'password',
            'password_confirmation' => 'password',
        ])->assertRedirect(route('dashboard', absolute: false));

        $this->assertAuthenticatedAs(User::query()->sole());
        Exceptions::assertReported(InvalidArgumentException::class);
    }

    #[Test]
    public function a_sign_up_with_a_provider_keeps_the_address_and_links_the_account(): void
    {
        $this->theMailServerIsDown();
        Exceptions::fake();

        $this->signInWithDiscord();

        $member = User::query()->sole();
        $this->assertSame('gamer@example.test', $member->email);
        $this->assertAuthenticatedAs($member);
        $this->assertSame($member->id, SocialAccount::query()->sole()->user_id);
        Exceptions::assertReported(TransportException::class);

        auth()->logout();
        $this->signInWithDiscord();

        $this->assertAuthenticatedAs($member);
        $this->assertSame(1, User::query()->count(), 'the same member the next time');
    }

    #[Test]
    public function a_visitor_choosing_a_plan_can_go_on_to_pay(): void
    {
        $this->theMailServerIsDown();
        Exceptions::fake();
        $plan = SubscriptionPlan::factory()->create();

        $this->postJson(route('pricing.intent'), ['plan_id' => $plan->id, 'email' => 'ada@example.test'])
            ->assertOk()
            ->assertJsonPath('user.email', 'ada@example.test')
            ->assertJsonStructure(['id', 'client_secret']);

        $this->assertAuthenticatedAs(User::query()->sole());
        Exceptions::assertReported(TransportException::class);
    }

    #[Test]
    public function a_changed_address_is_saved_and_the_member_is_told_no_email_went(): void
    {
        $member = User::factory()->create(['email' => 'old@example.test']);
        $this->theMailServerIsDown();
        Exceptions::fake();

        $this->actingAs($member)
            ->patch(route('profile.update'), ['nickname' => $member->nickname, 'email' => 'new@example.test', 'current_password' => 'password'])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('profile.edit'))
            ->assertSessionHas('status', 'verification-link-not-sent');

        $this->assertSame('new@example.test', $member->fresh()->email);
        Exceptions::assertReported(TransportException::class);
    }

    #[Test]
    public function asking_for_the_verification_email_again_says_it_was_not_sent(): void
    {
        $member = User::factory()->unverified()->create();
        $this->theMailServerIsDown();
        Exceptions::fake();

        $this->actingAs($member)
            ->from(route('verification.notice'))
            ->post(route('verification.send'))
            ->assertRedirect(route('verification.notice'))
            ->assertSessionHas('status', 'verification-link-not-sent');

        Exceptions::assertReported(TransportException::class);
    }

    #[Test]
    public function asking_for_a_reset_link_answers_the_same_whether_or_not_there_is_an_account(): void
    {
        User::factory()->create(['email' => 'ada@example.test']);
        $this->theMailServerIsDown();
        Exceptions::fake();

        foreach (['nobody@example.test', 'ada@example.test'] as $address) {
            $this->from(route('password.request'))
                ->post(route('password.email'), ['email' => $address])
                ->assertSessionHasNoErrors()
                ->assertRedirect(route('password.request'))
                ->assertSessionHas('status', __('auth.reset_link_sent'));
        }

        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(TransportException::class);
    }

    #[Test]
    public function a_mail_server_that_works_gets_the_emails_and_the_pages_say_so(): void
    {
        $member = User::factory()->unverified()->create(['email' => 'ada@example.test']);
        Exceptions::fake();

        $this->actingAs($member)->post(route('verification.send'))->assertSessionHas('status', 'verification-link-sent');
        $this->assertSame(1, $this->emailsSent());

        $this->patch(route('profile.update'), ['nickname' => $member->nickname, 'email' => 'new@example.test', 'current_password' => 'password'])
            ->assertSessionHas('status', 'verification-link-sent');
        // The verification email to the new address, and the notice to the old one.
        $this->assertSame(3, $this->emailsSent());

        auth()->logout();
        $this->assertSame(Password::RESET_LINK_SENT, Password::sendResetLink(['email' => 'new@example.test']));
        $this->assertSame(4, $this->emailsSent());

        Exceptions::assertNothingReported();
    }
}
