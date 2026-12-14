<?php

namespace App\Support\Errors;

use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Exceptions\InvalidSignatureException;
use Illuminate\Support\Facades\Lang;
use Inertia\Inertia;
use Inertia\Support\Header;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * What a visit inside the app sees when the server refuses it (docs/error-pages.md).
 *
 * A link or button that fails used to answer with the standalone page (resources/views/errors), which the Inertia client cannot show as
 * a page: it puts it in a dialog over the page it was on, with an iframe. Now, for the statuses this app has words for:
 *
 *  - a visit that asks for a page (GET) is answered with the `Error` page, in the app's own layout, with the status in its response;
 *  - a visit that does something (a form, a button) goes back to the page it was on with a notice, so what somebody typed stays where
 *    it was and they are told what happened;
 *  - when the Error page cannot be given (no session was started, so the shared data the layout needs does not exist, or building it
 *    failed) the browser is sent to the address for a full page load, which gets the standalone page.
 *
 * A full page load, an API client and a request for JSON are not touched: they never send the Inertia header.
 */
final class ErrorPages
{
    /** The statuses that have words of their own in lang/<locale>/errors.php; any other answer is left as it is. */
    public const STATUSES = [401, 402, 403, 404, 419, 429, 500, 503];

    /** Statuses where trying again may work, so the page offers it. */
    private const RETRYABLE = [429, 500, 503];

    /** The key the message of a refused action is given under in the page's `errors`: see notice(). */
    public const REFUSED = 'refused';

    /** The request attribute that keeps the status a refused action was answered with, for what looks at the answer after it. */
    private const STATUS_ATTRIBUTE = 'error_pages.status';

    /** What the refusal says about when to ask again, which the answer in its place keeps. */
    private const KEPT_HEADERS = ['Retry-After', 'X-RateLimit-Limit', 'X-RateLimit-Remaining', 'X-RateLimit-Reset'];

    /**
     * Registered with `$exceptions->respond()` in bootstrap/app.php.
     */
    public static function respond(Response $response, Throwable $e, Request $request): Response
    {
        $status = $response->getStatusCode();

        if (! $request->header(Header::INERTIA) || ! in_array($status, self::STATUSES, true)) {
            return $response;
        }

        // With debugging on, a server error is Laravel's own page with the exception on it, which is what a developer came for.
        if ($status === 500 && config('app.debug')) {
            return $response;
        }

        return $request->isMethod('GET')
            ? self::page($status, $response, $e, $request)
            : self::notice($status, $response, $e, $request);
    }

    /**
     * A link that was signed for somebody (to confirm an email address, to a data export, to a download) and has expired or been changed.
     * The framework answers it with a 403 and "Invalid signature.", which the page for a 403 puts under "Your account cannot open this page.":
     * nothing is wrong with the account, and the person has to be told the link is what to replace.
     */
    public static function isBrokenLink(?Throwable $e): bool
    {
        return $e instanceof InvalidSignatureException;
    }

    /**
     * The key of the words that head the page for a status: its own, the one for a link that no longer works, or the general one.
     * Read by the Error page and by the standalone page (resources/views/errors/minimal.blade.php).
     */
    public static function hintKey(int|string $status, ?Throwable $e = null): string
    {
        if (self::isBrokenLink($e)) {
            return 'errors.hints.link';
        }

        return Lang::has("errors.hints.{$status}") ? "errors.hints.{$status}" : 'errors.hints.default';
    }

    /**
     * The emailed link that confirms an address, when it has expired or been changed: the page that sends a new one, with a line that says
     * why the address was not confirmed. A member who is confirmed already has nothing to be told and is sent on from there. Registered with
     * `$exceptions->render()` in bootstrap/app.php, for the one route; any other broken link gets the page for a 403.
     */
    public static function expiredVerificationLink(Request $request): ?RedirectResponse
    {
        if (! $request->routeIs('verification.verify') || ! $request->user() || $request->expectsJson()) {
            return null;
        }

        return redirect()->route('verification.notice')->with('status', $request->user()->hasVerifiedEmail() ? null : 'verification-link-expired');
    }

    /**
     * The Error page, or the address to load in full when it cannot be given.
     */
    private static function page(int $status, Response $response, Throwable $e, Request $request): Response
    {
        // A request the web middleware never saw (an address no route has, the site in maintenance) has no session, and the shared data
        // the layout needs is not there: a page without it would be a broken page, so let the browser load the address itself.
        if (! $request->hasSession()) {
            return Inertia::location($request->fullUrl());
        }

        try {
            // Through the Inertia middleware, so the shared data, the asset version and the root view are the ones every page has,
            // whether or not the request got as far as that middleware before it failed.
            $page = app(HandleInertiaRequests::class)->handle(
                $request,
                fn (Request $request) => Inertia::render('Error', self::props($status, $response, $e))->toResponse($request)->setStatusCode($status),
            );
        } catch (Throwable $failure) {
            // The page that tells somebody something went wrong must not be a second thing that went wrong.
            report($failure);

            return Inertia::location($request->fullUrl());
        }

        foreach (self::KEPT_HEADERS as $name) {
            if ($response->headers->has($name) && ! $page->headers->has($name)) {
                $page->headers->set($name, $response->headers->get($name));
            }
        }

        return $page;
    }

    /**
     * The page somebody was on, with what happened as a notice.
     */
    private static function notice(int $status, Response $response, Throwable $e, Request $request): Response
    {
        // Nowhere to leave a notice: the answer stays what it was.
        if (! $request->hasSession()) {
            return $response;
        }

        $message = self::message($status, $e);

        // What the audit log and the like read from the answer is the status it had, and this one is a redirect.
        $request->attributes->set(self::STATUS_ATTRIBUTE, $status);

        // 303 whatever the method: the client must ask for the page again with GET, not repeat a DELETE at it.
        //
        // The message goes in the page's errors, and resources/js/lib/flashToast.ts shows it as a toast. As a flash message it would be
        // a success to the Inertia client, which calls the visit's onSuccess when the page has no errors, and the callers that clear
        // what was typed, delete a draft or close a dialog there would do so for something that did not happen. As an error it is what
        // a form with mistakes is: onError runs, onSuccess does not, and the form keeps what it had.
        return redirect()->back(303)->withErrors([self::REFUSED => $message]);
    }

    /**
     * The status a request was answered with, as the code that refused it chose it: a refused action is answered with a redirect, which is
     * not what a log of who was turned away from what should say.
     */
    public static function statusOf(Request $request, Response $response): int
    {
        return (int) $request->attributes->get(self::STATUS_ATTRIBUTE, $response->getStatusCode());
    }

    /**
     * @return array<string, mixed>
     */
    private static function props(int $status, Response $response, Throwable $e): array
    {
        return [
            'status' => $status,
            'hint' => __(self::hintKey($status, $e)),
            'detail' => self::detail($status, $response, $e),
            'retryable' => in_array($status, self::RETRYABLE, true),
            'labels' => [
                'home' => __('errors.home'),
                'back' => __('errors.back'),
                'retry' => __('errors.retry'),
            ],
        ];
    }

    /**
     * What the notice says for a refused action: what was given to abort() when there was something to say, else the words for the status.
     */
    private static function message(int $status, Throwable $e): string
    {
        return self::reason($status, $e) ?? __("errors.actions.{$status}");
    }

    /**
     * A line under the one about the page: when to try again, or why an action was refused.
     */
    private static function detail(int $status, Response $response, Throwable $e): ?string
    {
        if (self::isBrokenLink($e)) {
            return __('errors.details.link');
        }

        if (in_array($status, [429, 503], true)) {
            return self::retryIn((int) $response->headers->get('Retry-After'));
        }

        return self::reason($status, $e);
    }

    /**
     * The message somebody wrote for the person who is refused: abort(403, '...'), a ban's reason, what a plan does not include.
     * Only a 403 has one that is meant to be read; an exception that was turned into a 500 says what broke, and is kept to the log.
     */
    private static function reason(int $status, Throwable $e): ?string
    {
        if ($status !== 403 || ! $e instanceof HttpExceptionInterface || $e->getPrevious() !== null) {
            return null;
        }

        $message = trim($e->getMessage());

        return $message === '' ? null : $message;
    }

    private static function retryIn(int $seconds): ?string
    {
        return match (true) {
            $seconds < 1 => null,
            $seconds <= 120 => trans_choice('errors.retry_in_seconds', $seconds, ['seconds' => $seconds]),
            default => trans_choice('errors.retry_in_minutes', $minutes = (int) ceil($seconds / 60), ['minutes' => $minutes]),
        };
    }
}
