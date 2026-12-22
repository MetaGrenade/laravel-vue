<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Rules\SecondFactorCode;
use App\Support\Security\BrowserSessions;
use App\Support\Security\SignInMethods;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class SecuritySessionController extends Controller
{
    /**
     * Revoke an active session, named by the key the Security page gave it (`BrowserSessions::key`), never by its id.
     */
    public function destroy(Request $request, string $session): RedirectResponse
    {
        if (hash_equals(BrowserSessions::key($request->session()->getId()), $session)) {
            return back()->with('status', 'current-session-retained');
        }

        // The list is only shown when the driver can name sessions. A request for one anyway ends nothing, and says so.
        if (! BrowserSessions::canList()) {
            return back()->with('status', 'sessions-not-listed');
        }

        // A key that matches none of the account's sessions: it ended already (the page was old), or it was never theirs.
        if (! BrowserSessions::forget($request->user(), $session)) {
            return back()->with('status', 'session-not-found');
        }

        return back()->with('status', 'session-revoked');
    }

    /**
     * Sign out every browser but this one, with whatever session driver the site uses.
     *
     * The password is asked for because this is the lever a thief's session is pulled with, and the one who pulls it must be the owner.
     * It re-hashes the password: `AuthenticateSession` compares each session with the account's current hash, so every other browser is
     * signed out when it next asks for a page, and this one is given the new hash. No list of sessions is needed, so it works on Redis.
     *
     * A member whose password nobody has seen has none to give (`SignInMethods::signsOutOthersWith`): another unseen one takes its
     * place, after a code from their second factor if they have one.
     */
    public function destroyOthers(Request $request): RedirectResponse
    {
        $user = $request->user();
        $asksFor = SignInMethods::signsOutOthersWith($user);

        if ($asksFor === 'password') {
            $password = $request->validate([
                'password' => ['bail', 'required', 'string', 'current_password'],
            ])['password'];
        } else {
            if ($asksFor === 'code') {
                $request->validate(
                    ['code' => ['bail', 'required', 'string', new SecondFactorCode($user)]],
                    ['code.required' => __('auth.two_factor_code_required')],
                );
            }

            $password = Str::random(40);
            $user->forceFill(['password' => Hash::make($password)])->save();
        }

        Auth::logoutOtherDevices($password);

        // With the database driver the rows go now, so the list is true at once and not when each browser next asks for a page.
        BrowserSessions::forgetOthers($request->user(), $request->session()->getId());

        return back()->with('status', 'other-sessions-ended');
    }
}
