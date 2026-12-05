<?php

namespace Tests\Feature\Auth;

use App\Models\SocialAccount;
use App\Models\User;
use App\Support\OAuth\Contracts\Provider;
use App\Support\OAuth\OAuthManager;
use App\Support\OAuth\OAuthUser;
use App\Support\Security\TwoFactorAuthenticator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * "Remember me" for a member with two-factor on.
 *
 * The password (or the provider) is a first step that ends with the browser not signed in, until a code is given. Ending it with
 * `logout()` replaced the account's "remember me" token, so every other browser forgot the member: at each of their own sign-ins, and on
 * the password alone of somebody who had no code.
 */
class TwoFactorRememberedSignInTest extends TestCase
{
    use RefreshDatabase;

    private const CODES = ['AAAA-BBBB-CCCC', 'DDDD-EEEE-FFFF', 'GGGG-HHHH-IIII'];

    /**
     * @return array<string, array{string}>
     */
    public static function firstSteps(): array
    {
        return ['a password' => ['password'], 'a provider' => ['provider']];
    }

    #[DataProvider('firstSteps')]
    public function test_a_first_step_with_no_code_after_it_leaves_another_browser_remembered(string $step): void
    {
        $member = $this->member();
        $remembered = $this->rememberedBrowser($member);

        $this->anotherBrowser();
        $this->firstStep($member, $step);
        $this->assertGuest();

        $this->assertStillRemembered($member, $remembered);
    }

    #[DataProvider('firstSteps')]
    public function test_signing_in_somewhere_else_leaves_another_browser_remembered(string $step): void
    {
        $member = $this->member();
        $remembered = $this->rememberedBrowser($member);

        $this->anotherBrowser();
        $this->firstStep($member, $step);
        $this->post(route('two-factor.login'), ['recovery_code' => self::CODES[1]])->assertRedirect(route('dashboard', absolute: false));
        $this->assertAuthenticatedAs($member);

        $this->assertStillRemembered($member, $remembered);
    }

    public function test_two_browsers_can_both_be_remembered(): void
    {
        $member = $this->member();

        $first = $this->rememberedBrowser($member);
        $second = $this->rememberedBrowser($member, self::CODES[1]);

        $this->assertStillRemembered($member, $first);
        $this->assertStillRemembered($member, $second);
    }

    /**
     * Whatever a first step leaves with the browser must not be a way past the code.
     */
    #[DataProvider('firstSteps')]
    public function test_a_first_step_hands_out_nothing_that_gets_past_the_code(string $step): void
    {
        $member = $this->member();

        $this->firstStep($member, $step, remember: true)->assertCookieMissing($this->rememberCookie());
        $this->assertGuest();

        // The next request from the same browser, with the session the first step left it.
        $this->app['auth']->forgetGuards();
        $this->get(route('profile.edit'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_signing_out_still_ends_the_remembered_sign_ins_elsewhere(): void
    {
        $member = $this->member();
        $remembered = $this->rememberedBrowser($member);

        $this->rememberedBrowser($member, self::CODES[1]);
        $this->post('/logout')->assertRedirect('/');

        $this->anotherBrowser();
        $this->withCookie($this->rememberCookie(), $remembered)->get(route('profile.edit'))->assertRedirect(route('login'));
        $this->assertGuest();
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
    private function firstStep(User $member, string $step, bool $remember = false): TestResponse
    {
        if ($step === 'password') {
            $response = $this->post('/login', ['email' => $member->email, 'password' => 'password', 'remember' => $remember]);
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
     * Signs in with "remember me" ticked on a browser of its own, and returns what that browser was told to keep.
     */
    private function rememberedBrowser(User $member, string $code = self::CODES[0]): string
    {
        $this->anotherBrowser();
        $this->firstStep($member, 'password', remember: true);

        $cookie = $this->post(route('two-factor.login'), ['recovery_code' => $code])->getCookie($this->rememberCookie());
        $this->assertNotNull($cookie);

        return (string) $cookie->getValue();
    }

    /**
     * That browser, with its session long gone, is let in by what it kept.
     */
    private function assertStillRemembered(User $member, string $remembered): void
    {
        $this->anotherBrowser();
        $this->withCookie($this->rememberCookie(), $remembered)->get(route('profile.edit'))->assertOk();
        $this->assertAuthenticatedAs($member);
    }

    /**
     * Forgets everything the test's client holds: no cookies, no session and nobody signed in.
     */
    private function anotherBrowser(): void
    {
        $this->defaultCookies = [];
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->app['cookie']->flushQueuedCookies();
    }

    private function rememberCookie(): string
    {
        return Auth::guard('web')->getRecallerName();
    }
}
