<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Support\Members\Avatars;
use App\Support\OAuth\Contracts\Provider;
use App\Support\OAuth\OAuthManager;
use App\Support\OAuth\OAuthUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Settings\AvatarUploadTest;
use Tests\TestCase;

/**
 * The picture a provider gives at sign-in is copied to the site once, by the server, from that provider's own hosts only, with a time
 * and a size limit; a member is never shown a picture from the provider's address, and anything that goes wrong leaves initials
 * (docs/members.md#pictures, docs/social-login.md).
 */
class ProviderAvatarCopyTest extends TestCase
{
    use RefreshDatabase;

    private const GOOGLE_PICTURE = 'https://lh3.googleusercontent.com/a/ACg8ocK-made-up=s96-c';

    private const DISCORD_PICTURE = 'https://cdn.discordapp.com/avatars/42/abcdef.png?size=256';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Http::preventStrayRequests();
    }

    #[Test]
    public function a_new_member_gets_a_copy_of_the_providers_picture(): void
    {
        Http::fake([self::GOOGLE_PICTURE => Http::response(AvatarUploadTest::png(400, 300), 200, ['Content-Type' => 'image/png'])]);

        $this->signInWith('google', self::GOOGLE_PICTURE)->assertRedirect(route('dashboard', absolute: false));

        $member = User::query()->sole();
        $path = (string) $member->avatar_path;

        $this->assertMatchesRegularExpression('#^avatars/[A-Za-z0-9]{40}\.webp$#', $path);
        Storage::disk('public')->assertExists($path);
        $this->assertSame(Storage::disk('public')->url($path), $member->avatar_url);
        $this->assertStringNotContainsString('googleusercontent', (string) $member->avatar_url);

        $size = getimagesizefromstring((string) Storage::disk('public')->get($path));
        $this->assertIsArray($size);
        $this->assertSame([256, 256, IMAGETYPE_WEBP], [$size[0], $size[1], $size[2]]);

        Http::assertSentCount(1);
        Http::assertSent(fn (ClientRequest $request) => $request->url() === self::GOOGLE_PICTURE && $request->method() === 'GET');
    }

    #[Test]
    public function a_picture_anywhere_else_is_never_asked_for(): void
    {
        Http::fake();

        $addresses = [
            'another host' => 'https://tracker.example/pixel.png',
            'a host that only ends like the provider\'s' => 'https://evil-lh3.googleusercontent.com.example/a.png',
            'an address inside the network' => 'https://127.0.0.1/a.png',
            'the metadata service' => 'http://169.254.169.254/latest/meta-data/',
            'plain http' => 'http://lh3.googleusercontent.com/a/x',
            'another port' => 'https://lh3.googleusercontent.com:8443/a/x',
            'a name and password' => 'https://user:secret@lh3.googleusercontent.com/a/x',
            'not an address' => 'javascript:alert(1)',
        ];

        foreach ($addresses as $what => $address) {
            $this->app['auth']->forgetGuards();
            User::query()->delete();

            $this->signInWith('google', $address)->assertRedirect(route('dashboard', absolute: false));

            $this->assertNull(User::query()->sole()->avatar_path, $what);
        }

        Http::assertNothingSent();
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    #[Test]
    public function the_hosts_are_the_providers_own(): void
    {
        $avatars = app(Avatars::class);

        $this->assertTrue($avatars->isProviderPicture('discord', self::DISCORD_PICTURE));
        $this->assertTrue($avatars->isProviderPicture('steam', 'https://avatars.steamstatic.com/abc_full.jpg'));
        $this->assertTrue($avatars->isProviderPicture('google', 'https://LH3.googleusercontent.com/a/x'));
        $this->assertTrue($avatars->isProviderPicture('google', 'https://lh3.googleusercontent.com:443/a/x'));

        $this->assertFalse($avatars->isProviderPicture('google', self::DISCORD_PICTURE), 'one provider\'s host is not another\'s');
        $this->assertFalse($avatars->isProviderPicture('github', 'https://lh3.googleusercontent.com/a/x'), 'a provider with no hosts has none');
        $this->assertFalse($avatars->isProviderPicture('discord', 'https://cdn.discordapp.com.evil.example/a.png'));
        $this->assertFalse($avatars->isProviderPicture('discord', '//cdn.discordapp.com/a.png'));
    }

    #[Test]
    public function a_picture_that_cannot_be_had_leaves_initials_and_the_sign_in_goes_on(): void
    {
        $answers = [
            'an error' => Http::response('', 500),
            'a redirect, which is not followed' => Http::response('', 302, ['Location' => 'https://tracker.example/pixel.png']),
            'not a picture' => Http::response('<html>hello</html>', 200, ['Content-Type' => 'image/png']),
            'nothing' => Http::response('', 200),
            'too large' => Http::response(str_repeat('a', 2048 * 1024 + 1), 200, ['Content-Type' => 'image/png']),
            'no answer' => fn () => throw new ConnectionException('timed out'),
        ];

        foreach ($answers as $what => $answer) {
            Http::swap(new Factory);
            Http::preventStrayRequests();
            Http::fake([self::DISCORD_PICTURE => $answer]);
            $this->app['auth']->forgetGuards();
            User::query()->delete();

            $this->signInWith('discord', self::DISCORD_PICTURE)->assertRedirect(route('dashboard', absolute: false));

            $member = User::query()->sole();
            $this->assertNull($member->avatar_path, $what);
            $this->assertNull($member->avatar_url, $what);
        }

        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    #[Test]
    public function the_copy_has_a_time_limit_and_follows_no_redirect(): void
    {
        Http::fake([self::DISCORD_PICTURE => Http::response(AvatarUploadTest::png(10, 10))]);

        $this->signInWith('discord', self::DISCORD_PICTURE);

        Http::assertSent(function (ClientRequest $request) {
            return $request->url() === self::DISCORD_PICTURE;
        });

        $options = null;
        Http::swap(new Factory);
        Http::fake(function (ClientRequest $request, array $sent) use (&$options) {
            $options = $sent;

            return Http::response(AvatarUploadTest::png(10, 10));
        });

        $member = User::factory()->create();
        app(Avatars::class)->copyFromProvider($member, 'discord', self::DISCORD_PICTURE);

        $this->assertIsArray($options);
        $this->assertSame(5, $options['timeout']);
        $this->assertSame(3, $options['connect_timeout']);
        $this->assertFalse($options['allow_redirects']);
        $this->assertIsCallable($options['on_headers']);
        $this->assertIsCallable($options['progress']);
    }

    #[Test]
    public function linking_a_provider_gives_a_member_with_no_picture_the_providers_and_leaves_one_they_uploaded(): void
    {
        Http::fake([self::DISCORD_PICTURE => Http::response(AvatarUploadTest::png(64, 64))]);

        $without = User::factory()->create();
        $this->linkWith($without, 'discord', self::DISCORD_PICTURE)->assertSessionHas('status', 'social-account-linked');
        $this->assertNotNull($without->refresh()->avatar_path);

        $with = User::factory()->create();
        $own = app(Avatars::class)->store(AvatarUploadTest::png(32, 32));
        app(Avatars::class)->give($with, $own);

        $this->app['auth']->forgetGuards();
        $this->linkWith($with, 'discord', self::DISCORD_PICTURE)->assertSessionHas('status', 'social-account-linked');

        $this->assertSame($own, $with->refresh()->avatar_path);
        Http::assertSentCount(1);
    }

    #[Test]
    public function signing_in_again_does_not_bring_back_a_picture_the_member_removed(): void
    {
        Http::fake([self::DISCORD_PICTURE => Http::response(AvatarUploadTest::png(64, 64))]);

        $this->signInWith('discord', self::DISCORD_PICTURE);
        $member = User::query()->sole();
        $this->actingAs($member)->delete(route('profile.avatar.destroy'));
        $this->assertNull($member->refresh()->avatar_path);

        $this->app['auth']->forgetGuards();
        $this->signInWith('discord', self::DISCORD_PICTURE)->assertRedirect(route('dashboard', absolute: false));

        $this->assertNull($member->refresh()->avatar_path);
        Http::assertSentCount(1);
    }

    private function signInWith(string $provider, ?string $picture): TestResponse
    {
        $this->fakeProvider($provider, $picture);

        return $this->get(route('oauth.callback', ['provider' => $provider]));
    }

    private function linkWith(User $user, string $provider, ?string $picture): TestResponse
    {
        $this->fakeProvider($provider, $picture, 'member-'.$user->id);

        return $this->actingAs($user)
            ->withSession(['oauth:link_user_id' => $user->id, 'oauth:link_redirect' => route('security.edit')])
            ->get(route('oauth.callback', ['provider' => $provider]));
    }

    /**
     * The route keeps the controller it made, and with it the OAuth manager, from one request to the next: so there is one manager for
     * the whole test, and it answers with whoever is set here.
     */
    private ?OAuthUser $next = null;

    private bool $managerFaked = false;

    private function fakeProvider(string $provider, ?string $picture, string $id = 'one'): void
    {
        $this->next = new OAuthUser(id: $provider.'-'.$id, nickname: 'Ada', name: 'Ada Lovelace', email: 'ada@example.com', avatar: $picture, raw: [], emailVerified: true);

        if ($this->managerFaked) {
            return;
        }

        $this->managerFaked = true;

        $driver = Mockery::mock(Provider::class);
        $driver->shouldReceive('user')->andReturnUsing(fn () => $this->next);

        $manager = Mockery::mock(OAuthManager::class);
        $manager->shouldReceive('driver')->andReturn($driver);

        $this->instance(OAuthManager::class, $manager);
    }
}
