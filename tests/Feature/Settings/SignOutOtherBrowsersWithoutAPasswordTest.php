<?php

namespace Tests\Feature\Settings;

use App\Models\SocialAccount;
use App\Models\SystemSetting;
use App\Models\User;
use App\Support\OAuth\OAuthProviders;
use App\Support\Security\TwoFactorAuthenticator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * "Sign out other browsers" asked every member for their password, so one whose address the site made up (a Steam sign-up), who has
 * none to give, could not use it. Their password is one nobody has seen, so it is swapped for another such one, which is what ends
 * the other sessions. With two-factor on they give a code first. The other side of the button is SignOutOtherBrowsersTest.
 */
class SignOutOtherBrowsersWithoutAPasswordTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

    #[Test]
    public function the_page_says_what_the_button_asks_for(): void
    {
        foreach ([
            [$this->steamMember(), 'nothing'],
            [$this->steamMember(twoFactor: true), 'code'],
            [User::factory()->create(), 'password'],
            [$this->memberWhoTypedAMadeUpAddress(), 'password'],
        ] as [$user, $asked]) {
            $this->actingAs($user)
                ->get(route('security.edit'))
                ->assertInertia(fn (Assert $page) => $page->where('signOutOthersAsksFor', $asked));
        }
    }

    #[Test]
    public function without_two_factor_the_button_is_enough(): void
    {
        $user = $this->steamMember();
        $other = $this->signedInTwice($user);
        $before = $user->password;

        $this->post(route('security.sessions.destroy-others'))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'other-sessions-ended');

        $this->assertNotSame($before, $user->fresh()->password, 'the hash is what the sessions are checked against');
        $this->thisBrowser($user)->assertOk();
        $this->asOtherBrowser($user, $other)->assertRedirect(route('login'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function codes(): array
    {
        return [
            'the code the app shows' => ['app'],
            'a recovery code' => ['aaaa-bbbb-cccc'],
        ];
    }

    #[Test]
    #[DataProvider('codes')]
    public function with_two_factor_on_a_code_signs_the_others_out(string $code): void
    {
        $user = $this->steamMember(twoFactor: true);
        $other = $this->signedInTwice($user);

        $this->post(route('security.sessions.destroy-others'), ['code' => $code === 'app' ? TwoFactorAuthenticator::code(self::SECRET) : $code])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'other-sessions-ended');

        $this->thisBrowser($user)->assertOk();
        $this->asOtherBrowser($user, $other)->assertRedirect(route('login'));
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
    public function with_two_factor_on_nobody_is_signed_out_without_a_code(array $sent): void
    {
        // A secret whose codes around now are not 000000.
        $this->travelTo('2026-03-04 12:00:00');
        $user = $this->steamMember(twoFactor: true);
        $other = $this->signedInTwice($user);
        $before = $user->password;

        $this->post(route('security.sessions.destroy-others'), $sent)->assertSessionHasErrors('code');

        $this->assertSame($before, $user->fresh()->password, 'nothing was changed');
        $this->asOtherBrowser($user, $other)->assertOk();
    }

    #[Test]
    public function a_member_who_has_a_password_is_still_asked_for_it(): void
    {
        $user = User::factory()->create();
        SocialAccount::create(['user_id' => $user->id, 'provider' => 'discord', 'provider_id' => '1']);
        $other = $this->signedInTwice($user);
        $before = $user->password;

        foreach ([[], ['code' => '123456']] as $sent) {
            $this->post(route('security.sessions.destroy-others'), $sent)->assertSessionHasErrors('password');
        }

        $this->assertSame($before, $user->fresh()->password);
        $this->asOtherBrowser($user, $other)->assertOk();
    }

    /**
     * An account made before typed ones were refused can have an address on the made-up domain and a password of its own. With no
     * provider to sign in with, replacing that password would shut the member out for good.
     */
    #[Test]
    public function a_password_that_is_the_only_way_in_is_never_replaced(): void
    {
        $user = $this->memberWhoTypedAMadeUpAddress();

        $this->actingAs($user)->post(route('security.sessions.destroy-others'))->assertSessionHasErrors('password');
        $this->assertTrue(Hash::check('password', $user->fresh()->password));

        $this->post(route('security.sessions.destroy-others'), ['password' => 'password'])->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('password', $user->fresh()->password));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function providersThatCannotBeUsed(): array
    {
        return [
            'switched off' => ['switched off'],
            'not set up' => ['not set up'],
            'no longer on the site' => ['gone'],
        ];
    }

    /**
     * The linked account is still there, but its sign-in answers 404, so it lets nobody in.
     */
    #[Test]
    #[DataProvider('providersThatCannotBeUsed')]
    public function a_password_is_not_replaced_for_a_provider_that_cannot_be_used(string $why): void
    {
        $user = $this->memberWhoTypedAMadeUpAddress();
        SocialAccount::create(['user_id' => $user->id, 'provider' => $why === 'gone' ? 'github' : 'steam', 'provider_id' => '1']);

        if ($why === 'switched off') {
            $this->switchOff('steam');
        } elseif ($why === 'not set up') {
            config(['services.steam.api_key' => null]);
        }

        $this->actingAs($user)
            ->get(route('security.edit'))
            ->assertInertia(fn (Assert $page) => $page->where('signOutOthersAsksFor', 'password'));

        $this->post(route('security.sessions.destroy-others'))->assertSessionHasErrors('password');
        $this->assertTrue(Hash::check('password', $user->fresh()->password), 'their only way in is untouched');
    }

    #[Test]
    public function one_linked_provider_that_can_be_used_is_enough(): void
    {
        $user = $this->steamMember();
        SocialAccount::create(['user_id' => $user->id, 'provider' => 'discord', 'provider_id' => '2']);
        $this->switchOff('steam');

        $this->actingAs($user)->post(route('security.sessions.destroy-others'))->assertSessionHasNoErrors();
    }

    #[Test]
    public function it_stays_limited_to_five_tries_a_minute(): void
    {
        $user = $this->steamMember();

        foreach (range(1, 5) as $try) {
            $this->actingAs($user)->post(route('security.sessions.destroy-others'))->assertSessionHasNoErrors();
        }

        $this->post(route('security.sessions.destroy-others'))->assertStatus(429);
    }

    /**
     * Signs this client in, and answers what another browser that signed in at the same time holds in its session.
     *
     * @return array<string, string>
     */
    private function signedInTwice(User $user): array
    {
        $this->actingAs($user)->get(route('dashboard'))->assertOk();
        $guard = Auth::guard('web');
        $this->assertTrue(method_exists($guard, 'hashPasswordForCookie'));

        return ['password_hash_web' => $guard->hashPasswordForCookie($user->getAuthPassword())];
    }

    /**
     * A page asked for after the button, with the account read afresh, as the next request on the site does.
     */
    private function thisBrowser(User $user): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user->fresh())->get(route('dashboard'));
    }

    /**
     * @param  array<string, string>  $session
     */
    private function asOtherBrowser(User $user, array $session): TestResponse
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user->fresh())->withSession($session)->get(route('dashboard'));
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

    private function memberWhoTypedAMadeUpAddress(): User
    {
        return User::factory()->create(['email' => 'me@oauth.local']);
    }

    private function switchOff(string $provider): void
    {
        SystemSetting::set('oauth_providers', array_merge(OAuthProviders::defaults(), [$provider => false]));
    }
}
