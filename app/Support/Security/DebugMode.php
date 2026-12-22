<?php

namespace App\Support\Security;

use App\Models\User;
use App\Support\Routing\ZiggyRouteGroup;
use Illuminate\Foundation\Console\AboutCommand;

/**
 * `APP_DEBUG=true` on a live site (`APP_ENV=production`). Laravel's error page then shows anyone who makes a page fail the code, the
 * stack trace and the settings (database password, keys), and the API adds the trace to every error. The site still starts: refusing
 * to boot would take a live site down for a setting. Instead staff see a banner across the admin area, `metaforger:install` fails the
 * line, and `php artisan about` says FAIL (docs/deployment.md, docs/security.md).
 */
final class DebugMode
{
    public static function exposedOnLiveSite(): bool
    {
        return app()->environment('production') && (bool) config('app.debug');
    }

    /**
     * Whether this member gets the banner: staff only, so a visitor is never told the site is open.
     */
    public static function warns(?User $user): bool
    {
        return $user !== null && self::exposedOnLiveSite() && $user->hasAnyRole(ZiggyRouteGroup::STAFF_ROLES);
    }

    /**
     * A line in `php artisan about`, which docs/deployment.md has an operator run after each deploy.
     */
    public static function addToAbout(): void
    {
        AboutCommand::add('MetaForger', fn () => [
            'Debug mode on a live site' => AboutCommand::format(
                self::exposedOnLiveSite(),
                console: fn (bool $exposed) => $exposed ? '<fg=red;options=bold>FAIL: set APP_DEBUG=false</>' : '<fg=green>OK</>',
                json: fn (bool $exposed) => $exposed ? 'fail' : 'ok',
            ),
        ]);
    }
}
