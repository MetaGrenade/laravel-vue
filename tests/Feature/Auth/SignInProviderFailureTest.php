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
use Illuminate\Support\Facades\Log;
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
     * What a provider says when it turns the site down, as it says it: the member is told that signing in failed, and the log is where the
     * person who set the provider up can see why.
     *
     * @return iterable<string, array{string, string, int, mixed, array<string, mixed>}>
     */
    public static function refusals(): iterable
    {
        yield 'google, a client it does not know' => ['google', 'token', 401, ['error' => 'invalid_client', 'error_description' => 'The OAuth client was not found.'], ['reason' => 'invalid_client: The OAuth client was not found.']];
        yield 'discord, a return address that is not the registered one' => ['discord', 'token', 400, ['error' => 'invalid_grant', 'error_description' => 'Invalid "redirect_uri" in request.'], ['reason' => 'invalid_grant: Invalid "redirect_uri" in request.']];
        yield 'google, a token it does not accept (an object)' => ['google', 'profile', 401, ['error' => ['code' => 401, 'message' => 'Request had invalid authentication credentials.', 'status' => 'UNAUTHENTICATED']], ['reason' => 'UNAUTHENTICATED: Request had invalid authentication credentials.']];
        yield 'discord, a token it does not accept (no reason given)' => ['discord', 'profile', 401, '401: Unauthorized', []];
        yield 'google, down for a moment' => ['google', 'token', 503, '<html>Service Unavailable</html>', []];
    }

    #[Test]
    #[DataProvider('refusals')]
    public function a_provider_that_turns_the_site_down_says_why_in_the_log(string $provider, string $call, int $status, mixed $body, array $logged): void
    {
        $log = Log::spy();
        config(["services.{$provider}.client_secret" => 'the-secret-of-the-site']);
        $this->providerAnswers($provider, [$call => Http::response(is_array($body) ? $body + ['access_token' => 'a-token-in-the-answer'] : $body, $status)]);

        $this->comeBack($provider)->assertRedirect(route('login'))->assertSessionHasErrors('email');

        $this->assertGuest();
        $log->shouldHaveReceived('warning')->once()->withArgs(function (string $message, array $context) use ($provider, $status, $logged) {
            $this->assertStringStartsWith(ucfirst($provider)." answered {$status} when the site asked it to ", $message);
            $this->assertSame(['provider' => $provider, 'status' => $status] + $logged, $context);

            // What the site sent and what came back with the error is not written down: a code, a secret, a token.
            $written = $message.json_encode($context);
            $this->assertStringNotContainsString('the-code', $written);
            $this->assertStringNotContainsString('the-secret-of-the-site', $written);
            $this->assertStringNotContainsString('a-token', $written);

            return true;
        });
    }

    #[Test]
    public function the_reason_a_provider_gives_is_cut_short_and_kept_to_one_line(): void
    {
        $log = Log::spy();
        // Lines, a tab, an escape sequence and a NUL: whatever the provider sends, the log gets one line of plain text.
        $description = "Line one\n\tline two \e[31mred\0 ".str_repeat('x', 400);
        $this->providerAnswers('google', ['token' => Http::response(['error' => 'invalid_request', 'error_description' => $description], 400)]);

        $this->comeBack('google');

        $log->shouldHaveReceived('warning')->once()->withArgs(function (string $message, array $context) {
            // 200 characters of what the provider said, and three dots to show it was cut.
            $this->assertSame(203, mb_strlen($context['reason']));
            $this->assertStringEndsWith('xxx...', $context['reason']);
            $this->assertStringStartsWith('invalid_request: Line one line two [31mred xxx', $context['reason']);
            $this->assertDoesNotMatchRegularExpression('/[[:cntrl:]]/', $context['reason']);

            return true;
        });
    }

    #[Test]
    #[DataProvider('providers')]
    public function a_sign_in_that_works_and_one_that_is_cancelled_write_nothing(string $provider): void
    {
        $log = Log::spy();
        $this->providerAnswers($provider, []);

        $this->comeBack($provider)->assertRedirect(route('dashboard', absolute: false));
        $this->withSession(["oauth:state:{$provider}" => 'the-state'])
            ->get(route('oauth.callback', ['provider' => $provider, 'state' => 'the-state', 'error' => 'access_denied']))
            ->assertRedirect(route('login'));

        $log->shouldNotHaveReceived('warning');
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
