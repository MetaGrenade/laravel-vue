<?php

namespace Tests\Feature\Auth;

use App\Models\SocialAccount;
use App\Models\User;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Tests\TestCase;

/**
 * Steam sends the person back with its answer in the address, and says on request whether the answer is genuine. A genuine answer
 * can have been given to any website, so the site has to see for itself that it is the one the answer was given to (OpenID 2.0,
 * section 11). Steam is faked here, with the field names and values it uses; nothing was run against the real one.
 */
class SteamSignInTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINT = 'https://steamcommunity.com/openid/login';

    private const STEAM_ID = '76561198000000001';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        config(['services.steam' => ['api_key' => 'a-key']]);
    }

    #[Test]
    public function steam_is_asked_about_its_answer_exactly_as_it_came_and_the_member_is_signed_in(): void
    {
        $member = $this->memberWithSteam();
        $this->steamSays(true);

        $returnTo = $this->pressTheButton();
        $answer = $this->answer($returnTo);

        $this->comeBack($returnTo, $answer)->assertRedirect(route('dashboard', absolute: false));

        $this->assertAuthenticatedAs($member);

        // Every field under the name Steam gave it (`openid.claimed_id`, not `openid.claimed.id`), and only the mode changed.
        Http::assertSent(fn (Request $request) => $request->url() === self::ENDPOINT
            && $request->data() == ['openid.mode' => 'check_authentication'] + $answer);
    }

    #[Test]
    public function an_answer_steam_does_not_stand_by_signs_nobody_in(): void
    {
        $this->memberWithSteam();
        $this->steamSays(false);

        $returnTo = $this->pressTheButton();

        $this->comeBack($returnTo, $this->answer($returnTo))->assertRedirect(route('login'))->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    /**
     * Each changes one thing in a good answer. Steam is faked to stand by all of them.
     *
     * @return iterable<string, array{Closure(array<string, mixed>, string): array<string, mixed>}>
     */
    public static function answersToRefuse(): iterable
    {
        $with = fn (string $field, mixed $value) => [fn (array $answer) => [$field => $value] + $answer];

        yield 'given to another website' => $with('openid.return_to', 'https://another.example/auth/oauth/steam/callback?state=theirs');
        yield 'given to another page of this site' => [fn (array $answer, string $returnTo) => ['openid.return_to' => str_replace('/callback', '/elsewhere', $returnTo)] + $answer];
        yield 'given to another visit to this site' => [fn (array $answer, string $returnTo) => ['openid.return_to' => preg_replace('/state=.*/', 'state=another', $returnTo)] + $answer];
        yield 'no return address' => [fn (array $answer) => array_diff_key($answer, ['openid.return_to' => null])];
        yield 'from somewhere other than Steam' => $with('openid.op_endpoint', 'https://another.example/openid/login');
        yield 'not an answer that somebody signed in' => $with('openid.mode', 'setup_needed');

        foreach (['op_endpoint', 'claimed_id', 'identity', 'return_to', 'response_nonce', 'assoc_handle'] as $field) {
            $others = array_diff(['signed', 'op_endpoint', 'claimed_id', 'identity', 'return_to', 'response_nonce', 'assoc_handle'], [$field]);

            yield "{$field} left out of the signature" => $with('openid.signed', implode(',', $others));
        }

        yield 'a list where the signed fields are named' => $with('openid.signed', ['claimed_id']);
        yield 'no identifier' => [fn (array $answer) => array_diff_key($answer, ['openid.claimed_id' => null])];
        yield 'an identifier at another host' => $with('openid.claimed_id', 'https://another.example/openid/id/'.self::STEAM_ID);
        yield 'an identifier at a host that ends like Steam' => $with('openid.claimed_id', 'https://notsteamcommunity.com/openid/id/'.self::STEAM_ID);
        yield 'an address that only ends like an identifier' => $with('openid.claimed_id', 'https://another.example/https://steamcommunity.com/openid/id/'.self::STEAM_ID);
        yield 'an identifier that is not a number' => $with('openid.claimed_id', 'https://steamcommunity.com/openid/id/someone');
        yield 'something after the number' => $with('openid.claimed_id', 'https://steamcommunity.com/openid/id/'.self::STEAM_ID.'/x');
        yield 'a line break after the number' => $with('openid.claimed_id', 'https://steamcommunity.com/openid/id/'.self::STEAM_ID."\n");
    }

    /**
     * @param  Closure(array<string, mixed>, string): array<string, mixed>  $change
     */
    #[Test]
    #[DataProvider('answersToRefuse')]
    public function an_answer_that_is_not_for_us_or_not_whole_signs_nobody_in(Closure $change): void
    {
        $this->memberWithSteam();
        $this->steamSays(true);

        $returnTo = $this->pressTheButton();

        $this->comeBack($returnTo, $change($this->answer($returnTo), $returnTo))
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('email');

        $this->assertGuest();
        Http::assertNothingSent();
    }

    #[Test]
    public function only_the_identifier_steam_was_asked_about_counts(): void
    {
        $asked = $this->memberWithSteam();
        $this->memberWithSteam('76561198000000002');
        $this->steamSays(true);

        $returnTo = $this->pressTheButton();
        // PHP gives both of these the name `openid_claimed_id`, and the later one wins there. Steam is only asked about the first.
        $answer = $this->answer($returnTo) + ['openid_claimed_id' => 'https://steamcommunity.com/openid/id/76561198000000002'];

        $this->comeBack($returnTo, $answer)->assertRedirect(route('dashboard', absolute: false));

        $this->assertAuthenticatedAs($asked);
    }

    #[Test]
    public function a_member_links_their_steam_account(): void
    {
        $member = User::factory()->create();
        $this->actingAs($member);
        $this->steamSays(true);

        $returnTo = $this->pressTheButton();

        $this->comeBack($returnTo, $this->answer($returnTo))->assertSessionHas('status', 'social-account-linked');

        $this->assertSame(self::STEAM_ID, $member->socialAccounts()->sole()->provider_id);
    }

    #[Test]
    public function an_answer_given_to_another_website_links_nothing(): void
    {
        $this->actingAs(User::factory()->create());
        $this->steamSays(true);

        $returnTo = $this->pressTheButton();
        $answer = ['openid.return_to' => 'https://another.example/?state=theirs'] + $this->answer($returnTo);

        $this->comeBack($returnTo, $answer)->assertSessionHas('status', 'social-account-error');

        $this->assertSame(0, SocialAccount::count());
    }

    #[Test]
    public function somebody_who_cancels_at_steam_is_told_so(): void
    {
        $returnTo = $this->pressTheButton();

        $this->comeBack($returnTo, ['openid.ns' => 'http://specs.openid.net/auth/2.0', 'openid.mode' => 'cancel'])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['email' => 'Steam authentication was cancelled.']);
    }

    #[Test]
    public function when_steam_cannot_be_asked_about_its_answer_nobody_is_signed_in(): void
    {
        Exceptions::fake();
        $this->memberWithSteam();
        Http::fake([self::ENDPOINT => Http::failedConnection()]);

        $returnTo = $this->pressTheButton();

        $this->comeBack($returnTo, $this->answer($returnTo))
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['email' => 'Steam could not be reached. Please try again in a moment.']);

        $this->assertGuest();
        Exceptions::assertReported(ConnectionException::class);
    }

    /**
     * The name and picture are asked of another address, with the site's key. By then Steam has said who the person is.
     *
     * @return iterable<string, array{Closure(): mixed}>
     */
    public static function profileLookupsThatTellNothing(): iterable
    {
        yield 'no connection' => [fn () => Http::failedConnection()];
        yield 'a key Steam does not accept' => [fn () => Http::response('Forbidden', 403)];
        yield 'an answer with nobody in it' => [fn () => Http::response(['response' => ['players' => []]])];
    }

    #[Test]
    #[DataProvider('profileLookupsThatTellNothing')]
    public function without_a_name_from_steam_a_new_member_is_still_signed_in(Closure $lookup): void
    {
        $this->steamSays(true, $lookup());

        $returnTo = $this->pressTheButton();

        $this->comeBack($returnTo, $this->answer($returnTo))->assertRedirect(route('dashboard', absolute: false));

        $this->assertAuthenticated();
        $this->assertSame('player', auth()->user()->nickname);
        $this->assertSame(self::STEAM_ID, auth()->user()->socialAccounts()->sole()->provider_id);
    }

    #[Test]
    #[DataProvider('profileLookupsThatTellNothing')]
    public function without_a_name_from_steam_the_one_already_kept_stays(Closure $lookup): void
    {
        $account = $this->memberWithSteam()->socialAccounts()->sole();
        $account->update(['name' => 'Ada Lovelace', 'nickname' => 'Ada', 'avatar' => 'https://example.test/ada.png']);
        $this->steamSays(true, $lookup());

        $returnTo = $this->pressTheButton();

        $this->comeBack($returnTo, $this->answer($returnTo))->assertRedirect(route('dashboard', absolute: false));

        $this->assertSame(
            ['name' => 'Ada Lovelace', 'nickname' => 'Ada', 'avatar' => 'https://example.test/ada.png'],
            $account->refresh()->only(['name', 'nickname', 'avatar']),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function newNames(): iterable
    {
        yield 'a name' => ['Countess'];
        yield 'a name that reads as nothing' => ['0'];
    }

    #[Test]
    #[DataProvider('newNames')]
    public function what_steam_does_say_replaces_what_was_kept(string $name): void
    {
        $account = $this->memberWithSteam()->socialAccounts()->sole();
        $account->update(['name' => 'Ada Lovelace', 'nickname' => 'Ada', 'avatar' => 'https://example.test/ada.png']);
        // A new name, and no real name or picture any more: what Steam no longer says goes.
        $this->steamSays(true, Http::response(['response' => ['players' => [['personaname' => $name]]]]));

        $returnTo = $this->pressTheButton();

        $this->comeBack($returnTo, $this->answer($returnTo))->assertRedirect(route('dashboard', absolute: false));

        $this->assertSame(['name' => null, 'nickname' => $name, 'avatar' => null], $account->refresh()->only(['name', 'nickname', 'avatar']));
    }

    #[Test]
    public function a_lookup_that_cannot_be_made_is_reported(): void
    {
        Exceptions::fake();
        $this->steamSays(true, Http::failedConnection());

        $returnTo = $this->pressTheButton();
        $this->comeBack($returnTo, $this->answer($returnTo));

        Exceptions::assertReported(ConnectionException::class);
    }

    #[Test]
    public function a_key_steam_does_not_accept_is_said_in_the_log_and_the_key_is_not(): void
    {
        $log = Log::spy();
        $this->steamSays(true, Http::response('Forbidden', 403));

        $returnTo = $this->pressTheButton();
        $this->comeBack($returnTo, $this->answer($returnTo))->assertRedirect(route('dashboard', absolute: false));

        // The member is signed in with the name `player`, and the log is where the one who set the site up finds out why.
        $log->shouldHaveReceived('warning')->once()->withArgs(function (string $message, array $context) {
            $this->assertStringStartsWith('Steam answered 403 when the site asked it to give the name and picture of a player', $message);
            $this->assertStringContainsString('STEAM_API_KEY', $message);
            $this->assertSame(['provider' => 'steam', 'status' => 403], $context);
            $this->assertStringNotContainsString('a-key', $message.json_encode($context));

            return true;
        });
    }

    #[Test]
    public function a_steam_that_cannot_confirm_a_sign_in_is_said_in_the_log(): void
    {
        $log = Log::spy();
        Http::fake([self::ENDPOINT => Http::response('', 503)]);

        $returnTo = $this->pressTheButton();
        $this->comeBack($returnTo, $this->answer($returnTo))->assertRedirect(route('login'))->assertSessionHasErrors('email');

        $this->assertGuest();
        $log->shouldHaveReceived('warning')->once()->withArgs(function (string $message, array $context) {
            $this->assertSame('Steam answered 503 when the site asked it to confirm a sign-in.', $message);
            $this->assertSame(['provider' => 'steam', 'status' => 503], $context);

            return true;
        });
    }

    #[Test]
    public function an_answer_steam_does_not_stand_by_is_not_written_down_for_it_is_what_a_refreshed_page_sends(): void
    {
        $log = Log::spy();
        $this->memberWithSteam();
        $this->steamSays(false);

        $returnTo = $this->pressTheButton();
        $this->comeBack($returnTo, $this->answer($returnTo))->assertRedirect(route('login'));

        $log->shouldNotHaveReceived('warning');
    }

    #[Test]
    public function a_lookup_that_cannot_be_made_is_reported_and_not_logged_a_second_time(): void
    {
        $log = Log::spy();
        Exceptions::fake();
        $this->steamSays(true, Http::failedConnection());

        $returnTo = $this->pressTheButton();
        $this->comeBack($returnTo, $this->answer($returnTo));

        Exceptions::assertReported(ConnectionException::class);
        $log->shouldNotHaveReceived('warning');
    }

    #[Test]
    public function steam_is_given_five_seconds_to_connect_and_ten_to_answer(): void
    {
        $limits = [];

        Http::fake(function (Request $request, array $options) use (&$limits) {
            $limits[] = [$options['connect_timeout'], $options['timeout']];

            return Http::response("is_valid:true\n");
        });

        $returnTo = $this->pressTheButton();
        $this->comeBack($returnTo, $this->answer($returnTo))->assertRedirect(route('dashboard', absolute: false));

        $this->assertSame([[5, 10], [5, 10]], $limits);
    }

    private function memberWithSteam(string $steamId = self::STEAM_ID): User
    {
        $member = User::factory()->create();

        $account = new SocialAccount(['provider' => 'steam']);
        $account->provider_id = $steamId;
        $account->user()->associate($member);
        $account->save();

        return $member;
    }

    private function steamSays(bool $genuine, mixed $lookup = null): void
    {
        Http::fake([
            self::ENDPOINT => Http::response("ns:http://specs.openid.net/auth/2.0\nis_valid:".($genuine ? 'true' : 'false')."\n"),
            'https://api.steampowered.com/*' => $lookup ?? Http::response(['response' => ['players' => [['personaname' => 'Ada']]]]),
        ]);
    }

    /** Press "Sign in with Steam", and give back the address Steam is told to send the person back to. */
    private function pressTheButton(): string
    {
        $location = (string) $this->get(route('oauth.redirect', ['provider' => 'steam']))->assertRedirect()->headers->get('Location');

        return HeaderUtils::parseQuery((string) parse_url($location, PHP_URL_QUERY))['openid.return_to'];
    }

    /**
     * What Steam adds to that address when somebody has signed in.
     *
     * @return array<string, string>
     */
    private function answer(string $returnTo): array
    {
        $identifier = 'https://steamcommunity.com/openid/id/'.self::STEAM_ID;

        return [
            'openid.ns' => 'http://specs.openid.net/auth/2.0',
            'openid.mode' => 'id_res',
            'openid.op_endpoint' => self::ENDPOINT,
            'openid.claimed_id' => $identifier,
            'openid.identity' => $identifier,
            'openid.return_to' => $returnTo,
            'openid.response_nonce' => '2026-12-03T10:00:00ZmFjk3cvQ8s=',
            'openid.assoc_handle' => '1234567890',
            'openid.signed' => 'signed,op_endpoint,claimed_id,identity,return_to,response_nonce,assoc_handle',
            'openid.sig' => 'W0u5DRbtHE1GG0+ZKXj/erUZDUg=',
        ];
    }

    /**
     * @param  array<string, mixed>  $answer
     */
    private function comeBack(string $returnTo, array $answer): TestResponse
    {
        return $this->get($returnTo.'&'.http_build_query($answer, '', '&', PHP_QUERY_RFC3986));
    }
}
