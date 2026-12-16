<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Support\Security\SignInMethods;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class EmailVerificationPromptController extends Controller
{
    /**
     * Show the email verification prompt page.
     */
    public function __invoke(Request $request): RedirectResponse|Response
    {
        return $request->user()->hasVerifiedEmail()
                    ? redirect()->intended(route('dashboard', absolute: false))
                    : Inertia::render('auth/VerifyEmail', [
                        'status' => $request->session()->get('status'),
                        // Nothing can be sent to an address the site made up, so the page asks for a real one instead.
                        'madeUpAddress' => SignInMethods::isPlaceholderEmail($request->user()->email),
                    ]);
    }
}
