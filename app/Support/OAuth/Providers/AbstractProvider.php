<?php

namespace App\Support\OAuth\Providers;

use App\Support\Http\RequestText;
use App\Support\OAuth\Contracts\Provider as ProviderContract;
use App\Support\OAuth\Exceptions\OAuthException;
use App\Support\OAuth\OAuthUser;
use Closure;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

abstract class AbstractProvider implements ProviderContract
{
    /** Seconds a provider has to take the connection, and then to give its whole answer. Somebody is waiting on a blank page. */
    private const CONNECT_TIMEOUT = 5;

    private const TIMEOUT = 10;

    public function __construct(
        protected string $name,
        protected array $config,
        protected Session $session,
        protected UrlGenerator $url,
    ) {}

    /**
     * {@inheritdoc}
     */
    abstract public function redirect(): RedirectResponse;

    /**
     * {@inheritdoc}
     */
    abstract public function user(Request $request): OAuthUser;

    /**
     * Call the provider. One that cannot be reached, or does not answer in time, is a sign-in that fails with a message, like one the
     * provider says no to. It is still reported: it may be this server that cannot get out.
     *
     * @param  Closure(PendingRequest): Response  $call
     */
    protected function ask(Closure $call): Response
    {
        try {
            return $call(Http::connectTimeout(self::CONNECT_TIMEOUT)->timeout(self::TIMEOUT));
        } catch (HttpClientException $exception) {
            report($exception);

            throw new OAuthException(ucfirst($this->name).' could not be reached. Please try again in a moment.');
        }
    }

    /**
     * Generate and store a state parameter for the current provider.
     */
    protected function generateState(): string
    {
        $state = Str::random(40);

        $this->session->put($this->stateSessionKey(), $state);

        return $state;
    }

    /**
     * Ensure that the incoming request has a valid state parameter.
     */
    protected function validateState(Request $request): void
    {
        $expected = $this->session->pull($this->stateSessionKey());

        if ($expected === null) {
            throw new OAuthException('Missing OAuth state. Please try again.');
        }

        if (RequestText::query($request, 'state') !== $expected) {
            throw new OAuthException('Invalid OAuth state received.');
        }
    }

    /**
     * Build the session key used for storing state.
     */
    protected function stateSessionKey(): string
    {
        return 'oauth:state:'.$this->name;
    }
}
