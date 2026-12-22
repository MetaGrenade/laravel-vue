<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Rules\NameThatShows;
use App\Rules\NotAMadeUpAddress;
use App\Rules\UniqueIgnoringCase;
use App\Support\Commerce\GuestCarryOver;
use App\Support\Localization\TimeZones;
use App\Support\OAuth\OAuthProviders;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class RegisteredUserController extends Controller
{
    /**
     * Show the registration page.
     */
    public function create(): Response
    {
        return Inertia::render('auth/Register', [
            'socialProviders' => OAuthProviders::availableOptions(),
        ]);
    }

    /**
     * Handle an incoming registration request.
     *
     * @throws ValidationException
     */
    public function store(Request $request): RedirectResponse
    {
        $request->validate([
            'nickname' => ['required', 'string', 'max:255', new NameThatShows, UniqueIgnoringCase::in('users', 'nickname')],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', new NotAMadeUpAddress, UniqueIgnoringCase::in('users', 'email')],
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
        ]);

        $user = User::create([
            'nickname' => $request->nickname,
            'email' => $request->email,
            'password' => Hash::make($request->password),
        ]);

        // The browser's zone (docs/i18n.md, "Time zones"). One that is not a zone is left out rather than refused: the account does not
        // depend on it, and the first signed-in page tries again.
        $zone = TimeZones::canonical($request->input('timezone'));

        if ($zone !== null) {
            $user->forceFill(['timezone' => $zone, 'timezone_source' => User::TIMEZONE_FROM_BROWSER])->save();
        }

        event(new Registered($user));

        // Logging in changes the browser's session, which would leave the cart it filled in behind.
        app(GuestCarryOver::class)->remember($request);

        Auth::login($user);

        app(GuestCarryOver::class)->afterSignIn($user, $request);

        return to_route('dashboard');
    }
}
