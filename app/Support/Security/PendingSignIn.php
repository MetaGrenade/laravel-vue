<?php

namespace App\Support\Security;

use App\Models\User;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * A sign-in that has had its password, or its provider, and waits for a two-factor code. It is kept in the session.
 *
 * With it is a mark of the password the account had then. Whatever signs the account's browsers out (a password changed or reset, "Sign
 * out other browsers") does it by storing the password again, which `AuthenticateSession` notices for a browser that is signed in. This
 * one is not signed in yet, so it is checked here.
 */
class PendingSignIn
{
    private const MEMBER = 'two_factor:id';

    private const PASSWORD = 'two_factor:password';

    private const REMEMBER = 'two_factor:remember';

    public static function start(Request $request, User $member, bool $remember): void
    {
        $request->session()->put([
            self::MEMBER => $member->getKey(),
            self::PASSWORD => self::mark($member),
            self::REMEMBER => $remember,
        ]);
    }

    public static function member(Request $request): ?User
    {
        $id = $request->session()->get(self::MEMBER);

        return $id ? User::find($id) : null;
    }

    /**
     * Whether the password has stayed as it was when this sign-in started. A session with no mark counts as changed.
     */
    public static function passwordUnchanged(Request $request, User $member): bool
    {
        $mark = $request->session()->get(self::PASSWORD);

        return is_string($mark) && hash_equals(self::mark($member), $mark);
    }

    public static function wantsRemembering(Request $request): bool
    {
        return (bool) $request->session()->get(self::REMEMBER, false);
    }

    public static function forget(Request $request): void
    {
        $request->session()->forget([self::MEMBER, self::PASSWORD, self::REMEMBER]);
    }

    /**
     * Made from the stored hash, as the mark `AuthenticateSession` keeps is, so that the session holds no copy of it.
     */
    private static function mark(User $member): string
    {
        /** @var SessionGuard $guard */
        $guard = Auth::guard('web');

        return $guard->hashPasswordForCookie($member->getAuthPassword());
    }
}
