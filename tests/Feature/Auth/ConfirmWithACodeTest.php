<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Support\Security\TwoFactorAuthenticator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A member whose address the site made up (a Steam sign-up) is not asked for a password to turn two-factor on, having none to give,
 * but was asked for one to turn it off, to make new recovery codes and to see them, and had first to give the account a real
 * address and reset the password. They give a code from their authenticator app, or a recovery code, instead.
 */
class ConfirmWithACodeTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

    #[Test]
    public function the_confirm_page_asks_for_a_code_only_when_there_is_no_password_to_give(): void
    {
        foreach ([
            [$this->steamMember(), 'code'],
            [$this->steamMember(twoFactor: false), 'password'],
            [$this->member(), 'password'],
        ] as [$user, $asked]) {
            $this->actingAs($user)
                ->get(route('password.confirm'))
                ->assertInertia(fn (Assert $page) => $page->component('auth/ConfirmPassword')->where('confirmsWith', $asked));
        }
    }

    #[Test]
    public function a_code_confirms_and_two_factor_can_then_be_turned_off(): void
    {
        $user = $this->steamMember();

        $this->actingAs($user)
            ->from(route('security.edit'))
            ->delete(route('security.mfa.destroy'))
            ->assertRedirect(route('password.confirm'));

        $this->post(route('password.confirm'), ['code' => TwoFactorAuthenticator::code(self::SECRET)])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('auth.password_confirmed_at')
            ->assertRedirect(route('security.edit'));

        $this->from(route('security.edit'))->delete(route('security.mfa.destroy'))->assertRedirect(route('security.edit'));

        $this->assertNull($user->fresh()->two_factor_confirmed_at);
        $this->assertNull($user->fresh()->two_factor_secret);
    }

    #[Test]
    public function a_recovery_code_confirms_and_new_codes_can_then_be_made(): void
    {
        $user = $this->steamMember();

        // However it is typed: the codes are written in capitals.
        $this->actingAs($user)
            ->post(route('password.confirm'), ['code' => 'aaaa-bbbb-cccc'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('auth.password_confirmed_at');

        $this->post(route('security.recovery-codes.store'))->assertSessionHasNoErrors();

        $codes = TwoFactorAuthenticator::decryptRecoveryCodes($user->fresh()->two_factor_recovery_codes);
        $this->assertCount(TwoFactorAuthenticator::RECOVERY_SET_SIZE, $codes);
        $this->assertNotContains('AAAA-BBBB-CCCC', $codes);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function notACode(): array
    {
        return [
            'nothing' => [[]],
            'a password' => [['password' => 'password']],
            'a wrong code' => [['code' => '000000']],
            'a wrong recovery code' => [['code' => 'ZZZZ-ZZZZ-ZZZZ']],
            'a list' => [['code' => ['123456']]],
        ];
    }

    /**
     * @param  array<string, mixed>  $sent
     */
    #[Test]
    #[DataProvider('notACode')]
    public function without_a_code_nothing_is_confirmed(array $sent): void
    {
        // A secret whose codes around now are not 000000.
        $this->travelTo('2026-03-04 12:00:00');
        $user = $this->steamMember();

        $this->actingAs($user)
            ->post(route('password.confirm'), $sent)
            ->assertSessionHasErrors('code')
            ->assertSessionMissing('auth.password_confirmed_at');

        $this->delete(route('security.mfa.destroy'))->assertRedirect(route('password.confirm'));
        $this->assertNotNull($user->fresh()->two_factor_confirmed_at);
    }

    #[Test]
    public function a_code_that_was_used_is_refused(): void
    {
        $this->travelTo('2026-03-04 12:00:00');
        $user = $this->steamMember();
        $code = TwoFactorAuthenticator::code(self::SECRET);
        TwoFactorAuthenticator::claimStep($user, (int) TwoFactorAuthenticator::matchingStep(self::SECRET, $code));

        $this->actingAs($user)
            ->post(route('password.confirm'), ['code' => $code])
            ->assertSessionHasErrors(['code' => trans('auth.two_factor_code_used')])
            ->assertSessionMissing('auth.password_confirmed_at');
    }

    #[Test]
    public function wrong_codes_count_towards_the_limit_of_sign_in(): void
    {
        $user = $this->steamMember();

        foreach (range(1, TwoFactorAuthenticator::WRONG_CODES_AN_HOUR) as $try) {
            RateLimiter::hit(TwoFactorAuthenticator::wrongCodesKey($user), 3600);
        }

        $this->actingAs($user)
            ->post(route('password.confirm'), ['code' => TwoFactorAuthenticator::code(self::SECRET)])
            ->assertSessionHasErrors('code')
            ->assertSessionMissing('auth.password_confirmed_at');
    }

    #[Test]
    public function a_member_who_has_a_password_is_not_let_through_by_a_code(): void
    {
        foreach ([$this->member(), $this->steamMember(twoFactor: false)] as $user) {
            $this->actingAs($user)
                ->post(route('password.confirm'), ['code' => TwoFactorAuthenticator::code(self::SECRET)])
                ->assertSessionHasErrors('password')
                ->assertSessionMissing('auth.password_confirmed_at');
        }
    }

    private function steamMember(bool $twoFactor = true): User
    {
        static $number = 0;

        return $this->member(['email' => 'steam_'.(76561198000000000 + ++$number).'@oauth.local'], $twoFactor);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function member(array $attributes = [], bool $twoFactor = true): User
    {
        $user = User::factory()->create($attributes);

        if ($twoFactor) {
            $user->forceFill([
                'two_factor_secret' => TwoFactorAuthenticator::encryptSecret(self::SECRET),
                'two_factor_recovery_codes' => TwoFactorAuthenticator::encryptRecoveryCodes(['AAAA-BBBB-CCCC']),
                'two_factor_confirmed_at' => now(),
            ])->save();
        }

        return $user;
    }
}
