<?php

namespace Tests\Feature\Settings;

use App\Models\SystemSetting;
use App\Models\User;
use App\Support\OAuth\OAuthProviders;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The password prompts (Security, Profile, API keys, Delete account, Confirm password) tell a member who "signed up with Google, Discord
 * or Steam" how to set a password. On a site where none of them can be used that was nonsense, and it named providers the site does not
 * offer. Every page now gets the names of the providers that can be used (switched on AND set up, `OAuthProviders::isAvailable`) and the
 * hint names only those, or is not shown. docs/social-login.md.
 */
class SignInProviderHintsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // `phpunit.xml` sets every provider up; a fresh install has none.
        foreach (['google.client_id', 'google.client_secret', 'discord.client_id', 'discord.client_secret', 'steam.api_key'] as $key) {
            config(["services.{$key}" => null]);
        }
    }

    /**
     * @return list<string>
     */
    private function namedOn(string $route): array
    {
        $names = [];

        $this->actingAs(User::factory()->create())->get(route($route))->assertOk()
            ->assertInertia(function (Assert $page) use (&$names): void {
                $page->where('settings.sign_in_providers', function ($value) use (&$names): bool {
                    $names = collect($value)->values()->all();

                    return true;
                });
            });

        return $names;
    }

    #[Test]
    public function no_provider_is_named_when_none_can_be_used(): void
    {
        foreach (['security.edit', 'profile.edit', 'password.confirm'] as $route) {
            $this->assertSame([], $this->namedOn($route), $route);
        }
    }

    #[Test]
    public function only_the_providers_that_can_be_used_are_named(): void
    {
        config(['services.google.client_id' => 'id', 'services.google.client_secret' => 'secret', 'services.steam.api_key' => 'key']);

        $this->assertSame(['Google', 'Steam'], $this->namedOn('security.edit'));
    }

    #[Test]
    public function a_provider_that_is_set_up_but_switched_off_is_not_named(): void
    {
        config(['services.google.client_id' => 'id', 'services.google.client_secret' => 'secret']);
        SystemSetting::set('oauth_providers', array_merge(OAuthProviders::defaults(), ['google' => false]));

        $this->assertSame([], $this->namedOn('security.edit'));
    }

    #[Test]
    public function a_provider_that_is_switched_on_but_not_set_up_is_not_named(): void
    {
        config(['services.discord.client_id' => 'id']);

        $this->assertSame([], $this->namedOn('security.edit'));
    }

    #[Test]
    public function the_confirm_password_hint_takes_the_names_from_the_page(): void
    {
        $this->assertStringContainsString(':providers', (string) __('auth.confirm_password.no_password'));
        $this->assertStringNotContainsString('Google', (string) __('auth.confirm_password.no_password'));
    }
}
