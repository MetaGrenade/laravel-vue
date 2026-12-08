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
use Illuminate\Support\Facades\Log;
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
     * Say in the log that the provider answered with an error, for whoever set the provider up. The member is told only that signing in
     * failed, and a wrong secret, a return address that is not the one registered and a key the provider does not accept all look the
     * same to them. What is written is the step, the status and the reason the provider gives (`invalid_client`, `redirect_uri_mismatch`),
     * never the body, which can hold a code or a token.
     */
    protected function noteFailure(string $step, Response $response): void
    {
        $reason = $this->reasonGiven($response);

        Log::warning(ucfirst($this->name).' answered '.$response->status().' when the site asked it to '.$step.'.', [
            'provider' => $this->name,
            'status' => $response->status(),
            ...($reason === null ? [] : ['reason' => $reason]),
        ]);
    }

    /**
     * What the provider calls the error: OAuth 2's `error` and `error_description`, or the object Google answers a refused token with.
     */
    private function reasonGiven(Response $response): ?string
    {
        $body = $response->json();

        if (! is_array($body)) {
            return null;
        }

        $error = $body['error'] ?? null;
        $description = $body['error_description'] ?? null;

        if (is_array($error)) {
            $description ??= $error['message'] ?? null;
            $error = $error['status'] ?? null;
        }

        $words = array_filter([$error, $description], fn (mixed $word) => is_string($word) && $word !== '');

        if ($words === []) {
            return null;
        }

        return Str::limit(Str::of(implode(': ', $words))->replaceMatches('/[[:cntrl:]]+/u', ' ')->squish()->toString(), 200);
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
