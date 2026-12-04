<?php

namespace Tests\Feature\Auth;

use App\Models\SocialAccount;
use App\Models\User;
use GuzzleHttp\Exception\ResponseException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Google and Discord are asked twice in a sign-in: for a token, and then whose it is. The site cannot answer for either call, so one
 * that gets no answer, or an answer that names nobody, ends the sign-in with a message and not with an error page. Steam's two calls
 * are in SteamSignInTest.
 */
class SignInProviderFailureTest extends TestCase
{
    use RefreshDatabase;

    private const ADDRESSES = [
        'google' => ['token' => 'https://oauth2.googleapis.com/token', 'profile' => 'https://openidconnect.googleapis.com/v1/userinfo'],
        'discord' => ['token' => 'https://discord.com/api/oauth2/token', 'profile' => 'https://discord.com/api/users/@me'],
    ];

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function calls(): iterable
    {
        foreach (array_keys(self::ADDRESSES) as $provider) {
            yield "{$provider}, asked for a token" => [$provider, 'token'];
            yield "{$provider}, asked whose it is" => [$provider, 'profile'];
        }
    }

    #[Test]
    #[DataProvider('calls')]
    public function a_provider_that_cannot_be_reached_signs_nobody_in_and_says_so(string $provider, string $call): void
    {
        Exceptions::fake();
        $this->providerAnswers($provider, [$call => Http::failedConnection()]);

        $this->comeBack($provider)
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['email' => ucfirst($provider).' could not be reached. Please try again in a moment.']);

        $this->assertGuest();
        $this->assertSame(0, User::count());
        // Whoever runs the site hears of it: it may be their server that cannot get out.
        Exceptions::assertReported(ConnectionException::class);
    }

    #[Test]
    #[DataProvider('calls')]
    public function a_member_who_was_linking_is_sent_back_to_the_settings(string $provider, string $call): void
    {
        $this->actingAs(User::factory()->create());
        $this->providerAnswers($provider, [$call => Http::failedConnection()]);

        $this->get(route('oauth.redirect', ['provider' => $provider]));

        $this->get(route('oauth.callback', ['provider' => $provider, 'state' => session("oauth:state:{$provider}"), 'code' => 'the-code']))
            ->assertRedirect(route('security.edit'))
            ->assertSessionHas('status', 'social-account-error');

        $this->assertSame(0, SocialAccount::count());
    }

    #[Test]
    public function an_error_answer_that_breaks_off_is_the_same(): void
    {
        Exceptions::fake();
        $this->providerAnswers('google', ['profile' => fn (Request $request) => Create::rejectionFor(
            new ResponseException('cURL error 56: Connection reset by peer', $request->toPsrRequest(), new PsrResponse(502)),
        )]);

        $this->comeBack('google')->assertRedirect(route('login'))->assertSessionHasErrors('email');

        $this->assertGuest();
        Exceptions::assertReported(RequestException::class);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function providers(): iterable
    {
        foreach (array_keys(self::ADDRESSES) as $provider) {
            yield $provider => [$provider];
        }
    }

    #[Test]
    #[DataProvider('providers')]
    public function a_provider_is_given_five_seconds_to_connect_and_ten_to_answer(string $provider): void
    {
        $limits = [];

        Http::fake(function (Request $request, array $options) use (&$limits) {
            $limits[] = [$options['connect_timeout'], $options['timeout']];

            return Http::response(['access_token' => 'a-token', 'sub' => '1', 'id' => '1']);
        });

        $this->comeBack($provider)->assertRedirect(route('dashboard', absolute: false));

        $this->assertSame([[5, 10], [5, 10]], $limits);
    }

    /**
     * @return iterable<string, array{string, mixed}>
     */
    public static function repliesThatNameNobody(): iterable
    {
        foreach (array_keys(self::ADDRESSES) as $provider) {
            yield "{$provider}: a web page" => [$provider, '<html><body>Please sign in to the network</body></html>'];
            yield "{$provider}: a bare word" => [$provider, '"ok"'];
            yield "{$provider}: a person without an identifier" => [$provider, ['username' => 'ada', 'name' => 'Ada']];
            yield "{$provider}: an empty identifier" => [$provider, ['sub' => '', 'id' => '', 'username' => 'ada']];
        }
    }

    #[Test]
    #[DataProvider('repliesThatNameNobody')]
    public function a_reply_that_names_nobody_signs_nobody_in(string $provider, mixed $reply): void
    {
        $this->providerAnswers($provider, ['profile' => Http::response($reply)]);

        $this->comeBack($provider)
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['email' => 'Unable to fetch user details from provider.']);

        $this->assertGuest();
        $this->assertSame(0, User::count());
        $this->assertSame(0, SocialAccount::count());
    }

    #[Test]
    #[DataProvider('providers')]
    public function a_token_reply_that_is_not_a_list_of_fields_is_refused(string $provider): void
    {
        $this->providerAnswers($provider, ['token' => Http::response('"ok"')]);

        $this->comeBack($provider)
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['email' => 'Failed to retrieve an access token from provider.']);
    }

    /**
     * Fake both of a provider's calls with good answers, except the ones given.
     *
     * @param  array<string, mixed>  $instead  by call, `token` or `profile`
     */
    private function providerAnswers(string $provider, array $instead): void
    {
        $answers = $instead + [
            'token' => Http::response(['access_token' => 'a-token']),
            'profile' => Http::response(['sub' => '1', 'id' => '1', 'username' => 'ada']),
        ];

        Http::fake([
            self::ADDRESSES[$provider]['token'] => $answers['token'],
            self::ADDRESSES[$provider]['profile'] => $answers['profile'],
        ]);
    }

    private function comeBack(string $provider): TestResponse
    {
        return $this->withSession(["oauth:state:{$provider}" => 'the-state'])
            ->get(route('oauth.callback', ['provider' => $provider, 'state' => 'the-state', 'code' => 'the-code']));
    }
}
