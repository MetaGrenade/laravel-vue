<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Rules\SecondFactorCode;
use App\Support\Http\RequestText;
use App\Support\Security\SignInMethods;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ConfirmablePasswordController extends Controller
{
    /**
     * Show the confirm password page.
     */
    public function show(Request $request): Response
    {
        return Inertia::render('auth/ConfirmPassword', [
            'confirmsWith' => SignInMethods::confirmsWithSecondFactor($request->user()) ? 'code' : 'password',
        ]);
    }

    /**
     * Confirm the user's password, or, for a member who has none to give, a code from their second factor
     * (SignInMethods::confirmsWithSecondFactor). Only the two-factor actions ask for this confirmation.
     */
    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();

        if (SignInMethods::confirmsWithSecondFactor($user)) {
            $request->validate(
                ['code' => ['bail', 'required', 'string', new SecondFactorCode($user)]],
                ['code.required' => __('auth.two_factor_code_required')],
            );
        } elseif (! Auth::guard('web')->validate([
            'email' => $user->email,
            // A list is nothing: hashing one is an error.
            'password' => RequestText::input($request, 'password'),
        ])) {
            throw ValidationException::withMessages([
                'password' => __('auth.password'),
            ]);
        }

        $request->session()->put('auth.password_confirmed_at', time());

        return redirect()->intended(route('dashboard', absolute: false));
    }
}
