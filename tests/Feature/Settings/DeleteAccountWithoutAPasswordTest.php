<?php

namespace Tests\Feature\Settings;

use App\Models\SocialAccount;
use App\Models\User;
use App\Support\Impersonation\Impersonation;
use App\Support\Security\TwoFactorAuthenticator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * An account made through a provider has a random password that nobody has seen, and one whose provider gave no address (Steam) has
 * a made-up one, which no reset email reaches. Settings → Profile → Delete account asked every member for their password, so those
 * first had to give the account a real address and reset the password. They type DELETE instead, or give a code when two-factor is on; everybody else is
 * asked for the password, as before.
 */
class DeleteAccountWithoutAPasswordTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

    #[Test]
    public function a_member_with_a_made_up_address_deletes_their_account_by_saying_so(): void
    {
        $user = $this->steamMember();

        $this->actingAs($user)
            ->delete(route('profile.destroy'), ['confirmation' => 'DELETE'])
            ->assertSessionHasNoErrors()
            ->assertRedirect('/');

        $this->assertGuest();
        $this->assertModelMissing($user);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function notSaid(): array
    {
        return [
            'nothing' => [[]],
            'an empty box' => [['confirmation' => '']],
            'another word' => [['confirmation' => 'REMOVE']],
            'in small letters' => [['confirmation' => 'delete']],
            'a list' => [['confirmation' => ['DELETE']]],
            'a password instead' => [['password' => 'password']],
        ];
    }

    /**
     * @param  array<string, mixed>  $sent
     */
    #[Test]
    #[DataProvider('notSaid')]
    public function without_the_word_the_account_stays(array $sent): void
    {
        $user = $this->steamMember();

        $this->actingAs($user)
            ->from(route('profile.edit'))
            ->delete(route('profile.destroy'), $sent)
            ->assertRedirect(route('profile.edit'))
            ->assertSessionHasErrors('confirmation');

        $this->assertModelExists($user);
        $this->assertAuthenticatedAs($user);
    }

    #[Test]
    public function a_member_with_a_real_address_is_still_asked_for_their_password(): void
    {
        // Signed up with Discord: a password nobody has seen, and an address a reset email reaches.
        $user = User::factory()->create(['email' => 'ada@example.com']);
        SocialAccount::create(['user_id' => $user->id, 'provider' => 'discord', 'provider_id' => '1001']);

        $this->actingAs($user)
            ->delete(route('profile.destroy'), ['confirmation' => 'DELETE'])
            ->assertSessionHasErrors('password');

        $this->assertModelExists($user);
    }

    #[Test]
    public function saying_the_word_is_not_counted_as_a_guess_at_a_password(): void
    {
        $user = $this->steamMember();

        foreach (range(1, 8) as $try) {
            $this->actingAs($user)->delete(route('profile.destroy'), ['confirmation' => 'no'])->assertSessionHasErrors('confirmation');
        }

        $this->actingAs($user)->delete(route('profile.destroy'), ['confirmation' => 'DELETE'])->assertRedirect('/');
        $this->assertModelMissing($user);
    }

    #[Test]
    public function the_settings_page_says_what_to_ask_for(): void
    {
        foreach ([[$this->steamMember(), 'word'], [$this->steamMember(twoFactor: true), 'code'], [User::factory()->create(), 'password']] as [$user, $asked]) {
            $this->actingAs($user)
                ->get(route('profile.edit'))
                ->assertInertia(fn (Assert $page) => $page->where('deletionConfirmedWith', $asked));
        }
    }

    // --- With two-factor on, the word is not enough ---------------------------------------------------------

    /**
     * After a password reset such an account is signed in to with a code, so a session that was taken must not be able to delete it
     * with less.
     *
     * @return array<string, array{array<string, mixed>}>
     */
    public static function notACode(): array
    {
        return [
            'nothing' => [[]],
            'the word' => [['confirmation' => 'DELETE']],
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
    public function with_two_factor_on_it_takes_a_code(array $sent): void
    {
        // A secret whose codes around now are not 000000.
        $this->travelTo('2026-03-04 12:00:00');
        $user = $this->steamMember(twoFactor: true);

        $this->actingAs($user)->delete(route('profile.destroy'), $sent)->assertSessionHasErrors('code');

        $this->assertModelExists($user);
    }

    #[Test]
    public function the_code_the_app_shows_deletes_the_account(): void
    {
        $user = $this->steamMember(twoFactor: true);

        $this->actingAs($user)
            ->delete(route('profile.destroy'), ['code' => TwoFactorAuthenticator::code(self::SECRET)])
            ->assertSessionHasNoErrors()
            ->assertRedirect('/');

        $this->assertModelMissing($user);
    }

    #[Test]
    public function a_recovery_code_deletes_the_account_however_it_is_typed(): void
    {
        $user = $this->steamMember(twoFactor: true);

        $this->actingAs($user)->delete(route('profile.destroy'), ['code' => 'aaaa-bbbb-cccc'])->assertRedirect('/');

        $this->assertModelMissing($user);
    }

    #[Test]
    public function a_code_that_was_used_is_refused(): void
    {
        $this->travelTo('2026-03-04 12:00:00');
        $user = $this->steamMember(twoFactor: true);
        $code = TwoFactorAuthenticator::code(self::SECRET);
        TwoFactorAuthenticator::claimStep($user, (int) TwoFactorAuthenticator::matchingStep(self::SECRET, $code));

        $this->actingAs($user)
            ->delete(route('profile.destroy'), ['code' => $code])
            ->assertSessionHasErrors(['code' => trans('auth.two_factor_code_used')]);

        $this->assertModelExists($user);
    }

    #[Test]
    public function wrong_codes_count_towards_the_limit_of_sign_in(): void
    {
        $user = $this->steamMember(twoFactor: true);

        foreach (range(1, TwoFactorAuthenticator::WRONG_CODES_AN_HOUR) as $try) {
            RateLimiter::hit(TwoFactorAuthenticator::wrongCodesKey($user), 3600);
        }

        $this->actingAs($user)
            ->delete(route('profile.destroy'), ['code' => TwoFactorAuthenticator::code(self::SECRET)])
            ->assertSessionHasErrors('code');

        $this->assertModelExists($user);
    }

    #[Test]
    public function staff_viewing_as_such_a_member_cannot_delete_the_account(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('admin'));
        $user = $this->steamMember();

        $this->actingAs($admin)
            ->withSession([Impersonation::SESSION_KEY => [
                'admin_id' => $admin->id,
                'user_id' => $user->id,
                'reason' => 'Ticket 4411: cannot see their invoice',
                'started_at' => now()->getTimestamp(),
                'expires_at' => now()->addMinutes(30)->getTimestamp(),
                'views' => 0,
            ]])
            ->delete(route('profile.destroy'), ['confirmation' => 'DELETE'])
            ->assertStatus(303);

        $this->assertModelExists($user);
        $this->assertModelExists($admin);
    }

    private function steamMember(bool $twoFactor = false): User
    {
        static $number = 0;
        $steamId = (string) (76561198000000000 + ++$number);

        $user = User::factory()->create(['email' => "steam_{$steamId}@oauth.local"]);
        SocialAccount::create(['user_id' => $user->id, 'provider' => 'steam', 'provider_id' => $steamId]);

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
