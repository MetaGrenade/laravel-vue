<?php

namespace App\Support\Security;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The browsers that are signed in to an account, as far as the site can tell, and ending one (docs/two-factor.md, "Browser sessions").
 *
 * Only the `database` session driver keeps a row for each session that says whose it is. Redis, files and cookies keep the session
 * under its id and nothing else, so the site cannot list the sessions of one account or end one by id. For those drivers the panel does
 * not list anything, and "sign out the other browsers" works another way: it changes what the account's password hash is, which every
 * session is checked against (`AuthenticateSession`), so it needs no list.
 */
class BrowserSessions
{
    /**
     * Whether this site can say which sessions an account has (and end one of them by its id).
     */
    public static function canList(): bool
    {
        return config('session.driver') === 'database';
    }

    /**
     * The table the sessions are in, as `SESSION_CONNECTION` and `SESSION_TABLE` say.
     */
    public static function table(): Builder
    {
        $connection = config('session.connection');

        return DB::connection(is_string($connection) ? $connection : null)->table((string) config('session.table', 'sessions'));
    }

    /**
     * The name the Security page gives a session. The id itself is what a browser shows to be signed in, so it never goes into a page,
     * where any script could read it: the page gets an HMAC of it made with the app key, which says nothing about the id and cannot be
     * turned back into it.
     */
    public static function key(string $sessionId): string
    {
        $appKey = (string) config('app.key');

        if (str_starts_with($appKey, 'base64:')) {
            $appKey = (string) base64_decode(substr($appKey, 7), true);
        }

        return hash_hmac('sha256', 'browser-session|'.$sessionId, $appKey);
    }

    /**
     * End the account's session that has this key. False when the account has none with it (already ended, or not theirs). It does
     * nothing for a driver that cannot name sessions.
     */
    public static function forget(User $user, string $key): bool
    {
        if (! self::canList()) {
            return false;
        }

        $sessionId = self::table()
            ->where('user_id', $user->getKey())
            ->pluck('id')
            ->first(fn ($id) => hash_equals(self::key((string) $id), $key));

        if ($sessionId === null) {
            return false;
        }

        return self::table()->where('id', $sessionId)->where('user_id', $user->getKey())->delete() > 0;
    }

    /**
     * Delete the rows of every other session of the account, so the list is true at once and not when each browser next asks for a page.
     * The password hash is what signs them out; this only tidies the list.
     */
    public static function forgetOthers(User $user, string $currentSessionId): void
    {
        if (! self::canList()) {
            return;
        }

        self::table()->where('user_id', $user->getKey())->where('id', '!=', $currentSessionId)->delete();
    }
}
