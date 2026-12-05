<?php

namespace Tests\Feature\Auth;

use App\Models\SocialAccount;
use App\Models\User;
use App\Support\OAuth\Contracts\Provider;
use App\Support\OAuth\OAuthManager;
use App\Support\OAuth\OAuthUser;
use App\Support\Security\TwoFactorAuthenticator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Testing\TestResponse;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A sign-in that has had its password (or its provider) and waits for the code, while the account's password is stored again.
 *
 * Whoever knew the old password could still give a code afterwards, for as long as that session lasted: nobody was signed in yet, so
 * nothing that ends signed-in browsers reached it.
 */
class TwoFactorPendingSignInTest extends TestCase
{
    use RefreshDatabase;

    private const CODES = ['AAAA-BBBB-CCCC', 'DDDD-EEEE-FFFF'];

    private const NEW_PASSWORD = 'another-long-password-9';

    /**
     * @return array<string, array{string, string}>
     */
    public static function whatEndsIt(): array
    {
        $cases = [];

        foreach (['a password' => 'password', 'a provider' => 'provider'] as $first => $step) {
            $cases["{$first}, then a new password from the settings"] = [$step, 'changed'];
            $cases["{$first}, then a password reset by email"] = [$step, 'reset'];
            $cases["{$first}, then sign out other browsers"] = [$step, 'others'];
        }

        return $cases;
    }

    #[DataProvider('whatEndsIt')]
    public function test_a_waiting_sign_in_ends_when_the_password_is_stored_again(string $step, string $how): void
    {
        $member = $this->member();
        $this->firstStep($member, $step);

        $this->inAnotherBrowser(fn () => $this->storeThePasswordAgain($member, $how));

        $this->post(route('two-factor.login'), ['recovery_code' => self::CODES[0]])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['email' => __('auth.two_factor_sign_in_ended')])
            ->assertSessionMissing('two_factor:id');

        $this->assertGuest();
        // Refused before the code was looked at, so the member still has it.
        $this->assertSame(self::CODES, TwoFactorAuthenticator::decryptRecoveryCodes($member->fresh()->two_factor_recovery_codes));
    }

    public function test_the_code_page_is_not_shown_to_a_sign_in_that_has_ended(): void
    {
        $member = $this->member();
        $this->firstStep($member, 'password');

        $this->get(route('two-factor.login'))->assertOk();

        $this->inAnotherBrowser(fn () => $this->storeThePasswordAgain($member, 'changed'));

        $this->get(route('two-factor.login'))
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['email' => __('auth.two_factor_sign_in_ended')])
            ->assertSessionMissing('two_factor:id');
    }

    public function test_signing_in_again_with_the_new_password_works(): void
    {
        $member = $this->member();
        $this->firstStep($member, 'password');
        $this->inAnotherBrowser(fn () => $this->storeThePasswordAgain($member, 'changed'));
        $this->post(route('two-factor.login'), ['recovery_code' => self::CODES[0]])->assertRedirect(route('login'));

        $this->post('/login', ['email' => $member->email, 'password' => self::NEW_PASSWORD])->assertRedirect(route('two-factor.login'));
        $this->post(route('two-factor.login'), ['recovery_code' => self::CODES[0]])->assertRedirect(route('dashboard', absolute: false));

        $this->assertAuthenticatedAs($member);
    }

    public function test_a_change_to_the_account_that_leaves_the_password_alone_does_not_end_it(): void
    {
        $member = $this->member();
        $this->firstStep($member, 'password');

        $this->inAnotherBrowser(fn () => $member->fresh()->forceFill(['nickname' => 'renamed-meanwhile'])->save());

        $this->post(route('two-factor.login'), ['recovery_code' => self::CODES[0]])->assertRedirect(route('dashboard', absolute: false));
        $this->assertAuthenticatedAs($member);
    }

    /**
     * Laravel stores the password again at sign-in when the hashing cost has changed. That happens before the code is asked for, and
     * must not end the sign-in that caused it.
     */
    public function test_a_password_hashed_again_by_the_sign_in_itself_does_not_end_it(): void
    {
        $member = $this->member();
        $old = Hash::driver('bcrypt')->make('password', ['rounds' => (int) config('hashing.bcrypt.rounds') + 1]);
        // Past the model's cast, which would hash it a second time or refuse the other cost.
        User::query()->toBase()->where('id', $member->id)->update(['password' => $old]);

        $this->firstStep($member, 'password');
        $this->assertNotSame($old, $member->fresh()->password, 'the sign-in did not hash the password again, so this proves nothing');

        $this->post(route('two-factor.login'), ['recovery_code' => self::CODES[0]])->assertRedirect(route('dashboard', absolute: false));
        $this->assertAuthenticatedAs($member);
    }

    /** One that was waiting when the site was updated has no note of the password it was started with. */
    public function test_a_waiting_sign_in_with_no_note_of_the_password_is_asked_to_start_again(): void
    {
        $member = $this->member();

        $this->withSession(['two_factor:id' => $member->id])
            ->post(route('two-factor.login'), ['recovery_code' => self::CODES[0]])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['email' => __('auth.two_factor_sign_in_ended')]);

        $this->assertGuest();
    }

    public function test_the_session_holds_no_copy_of_the_password_hash(): void
    {
        $member = $this->member();
        $this->firstStep($member, 'password');

        $this->assertStringNotContainsString($member->fresh()->password, serialize(session()->all()));
    }

    private function member(): User
    {
        $member = User::factory()->create();

        $member->forceFill([
            'two_factor_secret' => TwoFactorAuthenticator::encryptSecret(TwoFactorAuthenticator::generateSecret()),
            'two_factor_confirmed_at' => now(),
            'two_factor_recovery_codes' => TwoFactorAuthenticator::encryptRecoveryCodes(self::CODES),
        ])->save();

        return $member;
    }

    /**
     * Everything before the code: the password form, or the way back from a provider.
     */
    private function firstStep(User $member, string $step): TestResponse
    {
        if ($step === 'password') {
            $response = $this->post('/login', ['email' => $member->email, 'password' => 'password']);
        } else {
            SocialAccount::query()->firstOrCreate(['provider' => 'google', 'provider_id' => 'g-1'], ['user_id' => $member->id]);

            $provider = Mockery::mock(Provider::class);
            $provider->shouldReceive('user')->andReturn(new OAuthUser(id: 'g-1', nickname: 'Ada', name: 'Ada', email: null, avatar: null, raw: []));

            $manager = Mockery::mock(OAuthManager::class);
            $manager->shouldReceive('driver')->with('google')->andReturn($provider);
            $this->instance(OAuthManager::class, $manager);

            $response = $this->get(route('oauth.callback', ['provider' => 'google']));
        }

        return $response->assertRedirect(route('two-factor.login'));
    }

    /**
     * What the real controllers do, from a browser that is not the one waiting.
     */
    private function storeThePasswordAgain(User $member, string $how): void
    {
        $before = $member->fresh()->password;

        match ($how) {
            'changed' => $this->actingAs($member->fresh())->put(route('password.update'), [
                'current_password' => 'password',
                'password' => self::NEW_PASSWORD,
                'password_confirmation' => self::NEW_PASSWORD,
            ])->assertSessionHasNoErrors(),
            'reset' => $this->post(route('password.store'), [
                'token' => Password::createToken($member->fresh()),
                'email' => $member->email,
                'password' => self::NEW_PASSWORD,
                'password_confirmation' => self::NEW_PASSWORD,
            ])->assertSessionHasNoErrors(),
            'others' => $this->actingAs($member->fresh())->post(route('security.sessions.destroy-others'), [
                'password' => 'password',
            ])->assertSessionHasNoErrors(),
        };

        $this->assertNotSame($before, $member->fresh()->password, "'{$how}' did not store the password again");
    }

    /**
     * Does something with a client that holds none of the waiting browser's session or cookies, then gives that one back.
     */
    private function inAnotherBrowser(callable $do): void
    {
        $waiting = session()->all();
        $this->forgetThisBrowser();

        $do();

        $this->forgetThisBrowser();
        $this->withSession($waiting);
    }

    private function forgetThisBrowser(): void
    {
        $this->defaultCookies = [];
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->app['cookie']->flushQueuedCookies();
    }
}
