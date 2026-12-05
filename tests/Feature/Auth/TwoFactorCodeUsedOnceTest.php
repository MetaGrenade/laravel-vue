<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Support\Security\TwoFactorAuthenticator;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A two-factor code lets somebody in once: the 6-digit code for as long as it would otherwise be accepted (RFC 6238, section 5.2),
 * and a recovery code for good, even when two requests bring it at the same moment. docs/two-factor.md, "A code works once".
 */
class TwoFactorCodeUsedOnceTest extends TestCase
{
    use RefreshDatabase;

    private const FIRST = 'AAAA-BBBB-CCCC';

    private const SECOND = 'DDDD-EEEE-FFFF';

    /** The start of a half-minute step, so a test can say where in one it is. */
    private const START = 1_800_000_000;

    private string $secret;

    protected function setUp(): void
    {
        parent::setUp();

        $this->secret = TwoFactorAuthenticator::generateSecret();
        $this->travelTo(Carbon::createFromTimestamp(self::START));
    }

    #[Test]
    public function an_authenticator_code_that_signed_one_browser_in_does_not_sign_another_in(): void
    {
        $member = $this->member();
        $code = $this->codeFor($this->secret);

        $this->answer($member, ['code' => $code])->assertRedirect(route('dashboard', absolute: false));
        $this->assertAuthenticatedAs($member);

        $this->answer($member, ['code' => $code])
            ->assertSessionHasErrors(['code' => __('auth.two_factor_code_used')]);
        $this->assertGuest();
    }

    #[Test]
    public function the_code_an_app_shows_next_is_accepted(): void
    {
        $member = $this->member();

        $this->answer($member, ['code' => $this->codeFor($this->secret)]);
        $this->travel(30)->seconds();

        $this->answer($member, ['code' => $this->codeFor($this->secret)])->assertRedirect(route('dashboard', absolute: false));
        $this->assertAuthenticatedAs($member);
    }

    #[Test]
    public function a_used_code_is_remembered_for_as_long_as_it_would_be_accepted(): void
    {
        $member = $this->member();

        // The longest a code can be good for: used one step before its own, tried again in the last second of the step after it.
        $code = TwoFactorAuthenticator::code($this->secret, self::START + 30);
        $this->answer($member, ['code' => $code])->assertRedirect(route('dashboard', absolute: false));

        $this->travelTo(Carbon::createFromTimestamp(self::START + 89));
        $this->answer($member, ['code' => $code])->assertSessionHasErrors(['code' => __('auth.two_factor_code_used')]);
        $this->assertGuest();

        $this->travelTo(Carbon::createFromTimestamp(self::START + 90));
        $this->answer($member, ['code' => $code])->assertSessionHasErrors(['code' => __('auth.two_factor_code_invalid')]);
        $this->assertGuest();
    }

    #[Test]
    public function a_wrong_code_is_called_wrong_and_uses_nothing_up(): void
    {
        $member = $this->member();
        $code = $this->codeFor($this->secret);
        $wrong = $code === '000000' ? '111111' : '000000';

        $this->answer($member, ['code' => $wrong])->assertSessionHasErrors(['code' => __('auth.two_factor_code_invalid')]);

        $this->answer($member, ['code' => $code])->assertRedirect(route('dashboard', absolute: false));
    }

    #[Test]
    public function one_member_using_a_code_takes_nothing_from_another(): void
    {
        // The same stored secret on both, so the two codes are the same: only the member differs.
        $one = $this->member();
        $other = $this->member();
        $other->forceFill(['two_factor_secret' => $one->two_factor_secret])->save();
        $code = $this->codeFor($this->secret);

        $this->answer($one, ['code' => $code]);

        $this->answer($other, ['code' => $code])->assertRedirect(route('dashboard', absolute: false));
        $this->assertAuthenticatedAs($other);
    }

    #[Test]
    public function setting_two_factor_up_again_is_not_held_up_by_a_code_of_the_old_secret(): void
    {
        $member = $this->member();
        $this->answer($member, ['code' => $this->codeFor($this->secret)]);

        $new = TwoFactorAuthenticator::generateSecret();
        $member->forceFill(['two_factor_secret' => TwoFactorAuthenticator::encryptSecret($new)])->save();

        $this->answer($member, ['code' => $this->codeFor($new)])->assertRedirect(route('dashboard', absolute: false));
    }

    #[Test]
    public function the_code_that_finished_the_setup_does_not_then_sign_in(): void
    {
        $member = $this->member(confirmed: false);
        $code = $this->codeFor($this->secret);

        $this->confirm($member, $code)->assertSessionHasNoErrors();
        $this->assertNotNull($member->refresh()->two_factor_confirmed_at);

        $this->answer($member, ['code' => $code])->assertSessionHasErrors(['code' => __('auth.two_factor_code_used')]);
        $this->assertGuest();
    }

    #[Test]
    public function a_code_does_not_finish_a_setup_twice(): void
    {
        $member = $this->member(confirmed: false);
        $code = $this->codeFor($this->secret);

        $this->confirm($member, $code)->assertSessionHasNoErrors();
        $codes = $member->refresh()->two_factor_recovery_codes;

        $this->confirm($member, $code)
            ->assertSessionHasErrors(['code' => __('forms.two_factor.code_used')]);

        $this->assertSame($codes, $member->refresh()->two_factor_recovery_codes, 'the recovery codes that were shown are still the ones');
    }

    #[Test]
    public function a_recovery_code_signs_in_once(): void
    {
        $member = $this->member();

        $this->answer($member, ['recovery_code' => self::FIRST])->assertRedirect(route('dashboard', absolute: false));

        $this->answer($member, ['recovery_code' => self::FIRST])
            ->assertSessionHasErrors(['recovery_code' => __('auth.two_factor_recovery_code_invalid')]);
        $this->assertGuest();
        $this->assertSame([self::SECOND], $this->codesOf($member));
    }

    #[Test]
    public function a_recovery_code_another_request_has_used_since_the_member_was_read_is_refused(): void
    {
        $member = $this->member();

        $this->whileTheRequestRuns('select * from users', fn () => $this->leave($member, [self::SECOND]));

        $this->answer($member, ['recovery_code' => self::FIRST])
            ->assertSessionHasErrors(['recovery_code' => __('auth.two_factor_recovery_code_invalid')]);
        $this->assertGuest();
        $this->assertSame([self::SECOND], $this->codesOf($member));
    }

    #[Test]
    public function two_requests_with_one_recovery_code_do_not_both_get_in(): void
    {
        $member = $this->member();

        // The other request writes between this one reading the codes and writing them back.
        $this->whileTheRequestRuns('two_factor_recovery_codes', fn () => $this->leave($member, [self::SECOND]));

        $this->answer($member, ['recovery_code' => self::FIRST])
            ->assertSessionHasErrors(['recovery_code' => __('auth.two_factor_recovery_code_invalid')]);
        $this->assertGuest();
        $this->assertSame([self::SECOND], $this->codesOf($member));
    }

    #[Test]
    public function two_requests_with_different_recovery_codes_leave_neither_to_be_used_again(): void
    {
        $member = $this->member();

        $this->whileTheRequestRuns('two_factor_recovery_codes', fn () => $this->leave($member, [self::FIRST]));

        $this->answer($member, ['recovery_code' => self::FIRST])->assertRedirect(route('dashboard', absolute: false));
        $this->assertAuthenticatedAs($member);
        $this->assertSame([], $this->codesOf($member), 'the code the other request used has not come back');
    }

    private function member(bool $confirmed = true): User
    {
        $user = User::factory()->create();

        $user->forceFill([
            'two_factor_secret' => TwoFactorAuthenticator::encryptSecret($this->secret),
            'two_factor_confirmed_at' => $confirmed ? now() : null,
            'two_factor_recovery_codes' => $confirmed
                ? TwoFactorAuthenticator::encryptRecoveryCodes([self::FIRST, self::SECOND])
                : null,
        ])->save();

        return $user;
    }

    /** From a browser that has just been given the password, which finishing a setup asks for. */
    private function confirm(User $member, string $code): TestResponse
    {
        return $this->actingAs($member)
            ->withSession(['auth.password_confirmed_at' => now()->getTimestamp()])
            ->post(route('security.mfa.confirm'), ['code' => $code]);
    }

    private function codeFor(string $secret): string
    {
        return TwoFactorAuthenticator::code($secret, now()->getTimestamp());
    }

    /**
     * Signs in from a browser that has been nowhere: the password, then what is given for the second factor.
     *
     * @param  array<string, string>  $second
     */
    private function answer(User $member, array $second): TestResponse
    {
        $this->defaultCookies = [];
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->app['cookie']->flushQueuedCookies();

        $this->post('/login', ['email' => $member->email, 'password' => 'password'])->assertRedirect(route('two-factor.login'));

        return $this->post(route('two-factor.login'), $second);
    }

    /**
     * Runs `$other` once, straight after the first query of the answer to the challenge whose SQL holds `$marker`: what a second
     * request would do at that moment.
     */
    private function whileTheRequestRuns(string $marker, callable $other): void
    {
        $done = false;

        DB::listen(function (QueryExecuted $query) use ($marker, $other, &$done): void {
            $sql = str_replace(['"', '`'], '', $query->sql);

            if ($done || ! request()->is('two-factor-challenge') || ! str_starts_with($sql, 'select') || ! str_contains($sql, $marker)) {
                return;
            }

            $done = true;
            $other();
        });

        $this->beforeApplicationDestroyed(function () use (&$done): void {
            $this->assertTrue($done, 'the other request never ran, so the test proved nothing');
        });
    }

    /**
     * Leaves the member with these recovery codes, as another request using one up would.
     *
     * @param  list<string>  $codes
     */
    private function leave(User $member, array $codes): void
    {
        DB::table('users')->where('id', $member->id)->update([
            'two_factor_recovery_codes' => TwoFactorAuthenticator::encryptRecoveryCodes($codes),
        ]);
    }

    /**
     * @return list<string>
     */
    private function codesOf(User $member): array
    {
        return TwoFactorAuthenticator::decryptRecoveryCodes($member->refresh()->two_factor_recovery_codes);
    }
}
