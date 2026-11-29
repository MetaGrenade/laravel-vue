<?php

namespace App\Support\Audit;

use App\Http\Middleware\RefuseImpossibleIds;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use MetaForge\Discord\Http\Controllers\Admin\RoleMappingController;
use MetaForge\Discord\Http\Controllers\Admin\SyncAdminController;

/**
 * What staff change on the Discord companion package's routes, as the audit log sees it. Those routes are not under `acp/` and have
 * no names, but they are the admin area all the same: a role mapping can decide who is given a site role (see docs/audit-log.md).
 */
class DiscordStaffChanges
{
    /** What each change is called in the log, by what answers it. Plain names for these are in `config/audit.php`. */
    private const EVENTS = [
        RoleMappingController::class.'@store' => 'discord.role-mappings.store',
        RoleMappingController::class.'@update' => 'discord.role-mappings.update',
        RoleMappingController::class.'@destroy' => 'discord.role-mappings.destroy',
        SyncAdminController::class.'@retryFailures' => 'discord.sync.retry',
        SyncAdminController::class.'@syncUser' => 'discord.sync.user',
    ];

    /**
     * Whether the request, if it is a change, is one of these: one of those above wherever it is served from, or anything under the
     * staff address, so that a change the package adds later is covered too.
     */
    public static function covers(Request $request): bool
    {
        $prefix = trim((string) config('discord.admin_route_prefix', 'discord/admin'), '/');

        return self::eventFor($request) !== null || $request->is($prefix.'/*');
    }

    /**
     * Name the change in the entry that is open, and for a member's sync say who the member is, so it is in their history. A request
     * for anything else is left as it was.
     */
    public static function describe(Audit $audit, Request $request): void
    {
        $event = self::eventFor($request);

        if ($event === null) {
            return;
        }

        $audit->event($event);

        // The controller takes the member as a number, so nothing has looked them up. What is no number names nobody, as the check
        // that refuses it (it runs after this) reads it: `1abc` cast to a number would be member 1. `007` is member 7.
        $id = $request->route()?->parameter('userId');

        if (is_string($id) && RefuseImpossibleIds::couldBeAnId($id)) {
            /** @var class-string<Model> $users */
            $users = config('discord.user_model');
            $member = $users::query()->find((int) $id);

            if ($member !== null) {
                $audit->subject($member);
            }
        }
    }

    private static function eventFor(Request $request): ?string
    {
        // With or without a leading backslash, as the way the route was written decides.
        return self::EVENTS[ltrim((string) $request->route()?->getActionName(), '\\')] ?? null;
    }
}
