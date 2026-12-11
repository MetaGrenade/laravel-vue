<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A request that is not for a page leaves what is waiting for the next one: a notice, a form's errors, a key that is shown once.
 *
 * Laravel keeps a flashed value for one more request, whatever that request is. One that a page makes by itself (what it loads as it opens, a
 * search as you type) can land between a redirect and the page it leads to, and would use the value up: the person is told nothing, and a form
 * that was refused reports that it saved. Laravel's own sign-in to live updates does the same as this, but in a read-only view
 * (ApplyImpersonation) that request is turned away before it gets there.
 *
 * Such a request asks for JSON, which a visit inside the app does not. It is done after the request has been answered, so that nothing takes an
 * earlier request's error for this one's: the audit log reads what is flashed to tell whether an action failed.
 */
class KeepFlashForNextPage
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($request->hasSession() && $request->expectsJson()) {
            $request->session()->reflash();
        }

        return $response;
    }
}
