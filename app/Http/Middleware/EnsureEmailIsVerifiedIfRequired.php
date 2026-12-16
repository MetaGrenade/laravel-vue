<?php

namespace App\Http\Middleware;

use App\Support\EmailVerification;
use Closure;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified as BaseMiddleware;

class EnsureEmailIsVerifiedIfRequired extends BaseMiddleware
{
    /**
     * Handle an incoming request.
     */
    public function handle($request, Closure $next, $redirectToRoute = null)
    {
        if (! EmailVerification::isRequired()) {
            return $next($request);
        }

        // An API client is answered in words whether or not it asked for JSON: the page the base class sends a browser to means nothing
        // to it.
        if ($request->is('api/*') && EmailVerification::blocks($request->user())) {
            return response(['message' => 'Your email address is not verified.'], 403);
        }

        return parent::handle($request, $next, $redirectToRoute);
    }
}
