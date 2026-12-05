<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Support\Security\TwoFactorAuthenticator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * An account takes twenty wrong two-factor codes an hour. The limit of five a minute alone would let somebody who has the password
 * try 7,200 six-digit codes a day. docs/two-factor.md, "Guessing".
 */
class TwoFactorWrongCodeCapTest extends TestCase
{
    use RefreshDatabase;

    private const RECOVERY = 'AAAA-BBBB-CCCC';

    private const START = 1_800_000_000;

    private string $secret;

    /** How many answers have been sent, so that the limit of five a minute is waited out and is not what refuses one. */
    private int $sent = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->secret = TwoFactorAuthenticator::generateSecret();
        $this->travelTo(Carbon::createFromTimestamp(self::START));
    }

    #[Test]
    public function nineteen_wrong_codes_leave_room_for_the_right_one(): void
    {
        $member = $this->member();
        $this->passwordStep($member);
        $this->wrong(19);

        $this->right()->assertRedirect(route('dashboard', absolute: false));
        $this->assertAuthenticatedAs($member);
    }

    #[Test]
    public function after_twenty_wrong_codes_the_right_one_is_refused_too(): void
    {
        $member = $this->member();
        $this->passwordStep($member);
        $this->wrong(20);

        // The twentieth went out three minutes after the first (five a minute), and this one a minute after that.
        $this->right()->assertSessionHasErrors(['code' => trans_choice('auth.two_factor_too_many_wrong', 56)]);
        $this->assertGuest();
    }

    #[Test]
    public function the_hour_runs_from_the_first_wrong_code(): void
    {
        $member = $this->member();
        $this->passwordStep($member);
        $this->wrong(20);

        $this->travelTo(Carbon::createFromTimestamp(self::START + 3599));
        $this->rightNow()->assertSessionHasErrors(['code' => trans_choice('auth.two_factor_too_many_wrong', 1)]);
        $this->assertGuest();

        $this->travelTo(Carbon::createFromTimestamp(self::START + 3600));
        $this->rightNow()->assertRedirect(route('dashboard', absolute: false));
        $this->assertAuthenticatedAs($member);
    }

    #[Test]
    public function wrong_recovery_codes_are_counted_with_the_others_and_a_right_one_is_not_used_up_meanwhile(): void
    {
        $member = $this->member();
        $this->passwordStep($member);
        $this->wrong(10);
        $this->wrong(10, 'recovery_code');

        $this->answer(['recovery_code' => self::RECOVERY])
            ->assertSessionHasErrors(['recovery_code' => trans_choice('auth.two_factor_too_many_wrong', 56)]);
        $this->assertGuest();
        $this->assertSame(
            [self::RECOVERY],
            TwoFactorAuthenticator::decryptRecoveryCodes($member->refresh()->two_factor_recovery_codes),
        );
    }

    #[Test]
    public function the_count_belongs_to_the_account_and_not_to_a_session_or_an_address(): void
    {
        $member = $this->member();
        $this->passwordStep($member);
        $this->wrong(20);

        $this->anotherBrowser();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9']);
        $this->passwordStep($member);

        $this->right()->assertSessionHasErrors('code');
        $this->assertGuest();
    }

    #[Test]
    public function one_account_being_guessed_at_does_not_stop_another(): void
    {
        $this->passwordStep($this->member());
        $this->wrong(20);

        $other = $this->member();
        $this->anotherBrowser();
        $this->passwordStep($other);

        $this->right()->assertRedirect(route('dashboard', absolute: false));
        $this->assertAuthenticatedAs($other);
    }

    #[Test]
    public function an_empty_answer_a_code_already_used_and_a_sign_in_are_not_counted(): void
    {
        $member = $this->member();
        $this->passwordStep($member);
        $this->wrong(19);

        $this->travel(61)->seconds();
        $this->post(route('two-factor.login'), ['code' => ''])
            ->assertSessionHasErrors(['code' => __('auth.two_factor_code_required')]);

        $code = $this->codeNow();
        $this->post(route('two-factor.login'), ['code' => $code])->assertRedirect(route('dashboard', absolute: false));

        $this->anotherBrowser();
        $this->passwordStep($member);
        $this->post(route('two-factor.login'), ['code' => $code])
            ->assertSessionHasErrors(['code' => __('auth.two_factor_code_used')]);

        $this->travel(30)->seconds();
        $this->rightNow()->assertRedirect(route('dashboard', absolute: false));
    }

    #[Test]
    public function signing_in_does_not_start_the_count_again(): void
    {
        // Otherwise every sign-in by the member would hand whoever is guessing another twenty.
        $member = $this->member();
        $this->passwordStep($member);
        $this->wrong(19);
        $this->travel(61)->seconds();
        $this->rightNow()->assertRedirect(route('dashboard', absolute: false));

        $this->anotherBrowser();
        $this->passwordStep($member);
        $this->wrong(1);

        $this->travel(30)->seconds();
        $this->rightNow()->assertSessionHasErrors(['code' => trans_choice('auth.two_factor_too_many_wrong', 56)]);
        $this->assertGuest();
    }

    private function member(): User
    {
        $user = User::factory()->create();

        $user->forceFill([
            'two_factor_secret' => TwoFactorAuthenticator::encryptSecret($this->secret),
            'two_factor_confirmed_at' => now(),
            'two_factor_recovery_codes' => TwoFactorAuthenticator::encryptRecoveryCodes([self::RECOVERY]),
        ])->save();

        return $user;
    }

    private function passwordStep(User $member): void
    {
        $this->post('/login', ['email' => $member->email, 'password' => 'password'])->assertRedirect(route('two-factor.login'));
    }

    private function anotherBrowser(): void
    {
        $this->defaultCookies = [];
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->app['cookie']->flushQueuedCookies();
    }

    private function codeNow(): string
    {
        return TwoFactorAuthenticator::code($this->secret, now()->getTimestamp());
    }

    /**
     * @param  array<string, string>  $answer
     */
    private function answer(array $answer): TestResponse
    {
        $this->pace();

        return $this->post(route('two-factor.login'), $answer);
    }

    private function right(): TestResponse
    {
        // The wait comes first: a code read before it would be out of date by the time it was sent.
        $this->pace();

        return $this->rightNow();
    }

    /** Without waiting, for a test that says itself what time it is. */
    private function rightNow(): TestResponse
    {
        return $this->post(route('two-factor.login'), ['code' => $this->codeNow()]);
    }

    private function pace(): void
    {
        if ($this->sent > 0 && $this->sent % 5 === 0) {
            $this->travel(61)->seconds();
        }

        $this->sent++;
    }

    /**
     * Sends that many wrong answers, and checks that each was looked at and found wrong.
     */
    private function wrong(int $times, string $field = 'code'): void
    {
        $message = $field === 'code' ? 'auth.two_factor_code_invalid' : 'auth.two_factor_recovery_code_invalid';

        for ($i = 0; $i < $times; $i++) {
            // Not six digits for a code, so it cannot happen to be the right one.
            $this->answer([$field => $field === 'code' ? 'wrong' : 'NOPE-NOPE-NOPE'])
                ->assertSessionHasErrors([$field => __($message)]);
        }
    }
}
