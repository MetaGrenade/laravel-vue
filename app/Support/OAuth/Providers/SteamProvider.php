<?php

namespace App\Support\OAuth\Providers;

use App\Support\Http\RequestText;
use App\Support\OAuth\Exceptions\OAuthException;
use App\Support\OAuth\OAuthUser;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\HeaderUtils;

class SteamProvider extends AbstractProvider
{
    private const ENDPOINT = 'https://steamcommunity.com/openid/login';

    /** What Steam's signature has to cover (OpenID 2.0, section 10.1): a field outside it is only what the visitor wrote. */
    private const SIGNED = ['op_endpoint', 'claimed_id', 'identity', 'return_to', 'response_nonce', 'assoc_handle'];

    public function redirect(): RedirectResponse
    {
        $returnTo = $this->returnTo($this->generateState());

        $realm = rtrim((string) ($this->config['realm'] ?? config('app.url')), '/');

        $params = [
            'openid.ns' => 'http://specs.openid.net/auth/2.0',
            'openid.mode' => 'checkid_setup',
            'openid.return_to' => $returnTo,
            'openid.realm' => $realm,
            'openid.identity' => 'http://specs.openid.net/auth/2.0/identifier_select',
            'openid.claimed_id' => 'http://specs.openid.net/auth/2.0/identifier_select',
        ];

        $uri = self::ENDPOINT.'?'.http_build_query($params, '', '&', PHP_QUERY_RFC3986);

        return new RedirectResponse($uri);
    }

    public function user(Request $request): OAuthUser
    {
        $this->validateState($request);

        $answer = $this->answer($request);

        if (($answer['openid.mode'] ?? '') === 'cancel') {
            throw new OAuthException('Steam authentication was cancelled.');
        }

        $claimedId = $answer['openid.claimed_id'] ?? '';

        if (preg_match('#\Ahttps?://steamcommunity\.com/openid/id/([0-9]+)\z#', $claimedId, $matches) !== 1) {
            throw new OAuthException('Steam did not return a valid identifier.');
        }

        if (! $this->isForThisVisit($answer, RequestText::query($request, 'state')) || ! $this->isGenuine($answer)) {
            throw new OAuthException('Unable to verify Steam login response.');
        }

        $steamId = $matches[1];
        $profile = $this->fetchSteamProfile($steamId);

        return new OAuthUser(
            id: $steamId,
            nickname: $profile['nickname'],
            name: $profile['name'],
            email: null,
            avatar: $profile['avatar'],
            raw: [
                'claimed_id' => $claimedId,
                'profile' => $profile['raw'],
            ],
        );
    }

    /**
     * The address Steam is told to send the person back to.
     */
    private function returnTo(string $state): string
    {
        $address = $this->url->route('oauth.callback', ['provider' => 'steam'], true);

        return $address.(str_contains($address, '?') ? '&' : '?').'state='.$state;
    }

    /**
     * Steam's answer, each field under the name Steam gave it. PHP writes a dot in a name as an underscore (`openid.claimed_id` arrives
     * as `openid_claimed_id`) and which underscore was the dot cannot be told afterwards, so the query string is read itself.
     *
     * @return array<string, string>
     */
    private function answer(Request $request): array
    {
        $answer = [];

        foreach (HeaderUtils::parseQuery((string) $request->server('QUERY_STRING')) as $name => $value) {
            if (str_starts_with((string) $name, 'openid.') && is_string($value)) {
                $answer[(string) $name] = $value;
            }
        }

        return $answer;
    }

    /**
     * Whether the answer was given to this site, for this visit. Steam can only say that it gave an answer, and one it gave to any
     * other website is just as genuine: whoever runs that website could bring it here and be signed in as the person who signed in
     * there. The address Steam was told to send the person back to is under its signature, so it has to be the one this visit asked
     * for, with its state (OpenID 2.0, section 11).
     *
     * @param  array<string, string>  $answer
     */
    private function isForThisVisit(array $answer, string $state): bool
    {
        return ($answer['openid.mode'] ?? '') === 'id_res'
            && ($answer['openid.op_endpoint'] ?? '') === self::ENDPOINT
            && ($answer['openid.return_to'] ?? '') === $this->returnTo($state)
            && array_diff(self::SIGNED, explode(',', $answer['openid.signed'] ?? '')) === [];
    }

    /**
     * Ask Steam whether it gave this answer, sending back every field as it came but for the mode.
     *
     * @param  array<string, string>  $answer
     */
    private function isGenuine(array $answer): bool
    {
        $response = $this->ask(fn (PendingRequest $http) => $http->asForm()->post(self::ENDPOINT, ['openid.mode' => 'check_authentication'] + $answer));

        if ($response->failed()) {
            $this->noteFailure('confirm a sign-in', $response);

            return false;
        }

        return Str::contains($response->body(), 'is_valid:true');
    }

    /**
     * Fetch additional profile information from the Steam Web API when available. Steam has already said who the person is by now, so a
     * lookup that is refused, or cannot be made, does not stop the sign-in.
     *
     * @return array{nickname: ?string, name: ?string, avatar: ?string, raw: array|null}
     */
    protected function fetchSteamProfile(string $steamId): array
    {
        $nothing = ['nickname' => null, 'name' => null, 'avatar' => null, 'raw' => null];

        $apiKey = $this->config['api_key'] ?? null;

        if (! $apiKey) {
            return $nothing;
        }

        try {
            $response = $this->ask(fn (PendingRequest $http) => $http->acceptJson()->get('https://api.steampowered.com/ISteamUser/GetPlayerSummaries/v0002/', [
                'key' => $apiKey,
                'steamids' => $steamId,
            ]));
        } catch (OAuthException) {
            return $nothing;
        }

        if ($response->failed()) {
            $this->noteFailure('give the name and picture of a player (check STEAM_API_KEY)', $response);

            return $nothing;
        }

        $player = Arr::get($response->json(), 'response.players.0', []);

        return [
            'nickname' => Arr::get($player, 'personaname'),
            'name' => Arr::get($player, 'realname'),
            'avatar' => Arr::get($player, 'avatarfull') ?: Arr::get($player, 'avatar'),
            'raw' => $player,
        ];
    }
}
