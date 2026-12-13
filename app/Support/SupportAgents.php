<?php

namespace App\Support;

use App\Models\User;
use App\Support\Security\Administrators;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who can be given a support ticket, or put on a support team: somebody who can open the tickets in the admin area. An administrator, or
 * whoever holds `support.acp.view`, through a role or on their own.
 *
 * The pages that choose an assignee used to list every member, with their address: on a site with 20,000 members that is a list of 1.4 MB
 * (as the member pickers measured it, StaffUserSearch) on each of five pages, and the address of every member in the page of anybody who
 * could assign a ticket. A ticket given to an ordinary member by a wrong pick from that list also told them about it, with an excerpt of
 * every reply from the member who wrote to the desk, as is done for the agent a ticket is given to (SupportTicketNotificationDispatcher).
 */
final class SupportAgents
{
    /** What opens the tickets in the admin area, and so what makes somebody an agent. */
    public const PERMISSION = 'support.acp.view';

    /**
     * @return Builder<User>
     */
    public static function query(): Builder
    {
        return User::query()->where(function (Builder $users): void {
            $users
                ->whereHas('roles', function (Builder $roles): void {
                    $roles
                        ->where('name', Administrators::ROLE)
                        ->orWhereHas('permissions', fn (Builder $permissions) => $permissions->where('name', self::PERMISSION));
                })
                ->orWhereHas('permissions', fn (Builder $permissions) => $permissions->where('name', self::PERMISSION));
        });
    }

    /**
     * The agents, by nickname, as the pickers on the support pages take them, and `$alsoId` (the one who has a ticket now, shown whatever
     * they can do today).
     *
     * @return list<array{id: int, nickname: string, email: string}>
     */
    public static function list(?int $alsoId = null): array
    {
        return self::query()
            ->when($alsoId !== null, fn (Builder $users) => $users->orWhereKey($alsoId))
            ->orderBy('nickname')
            ->get(['id', 'nickname', 'email'])
            ->map(fn (User $agent): array => ['id' => $agent->id, 'nickname' => $agent->nickname, 'email' => $agent->email])
            ->all();
    }

    public static function is(int $id): bool
    {
        return self::query()->whereKey($id)->exists();
    }

    /**
     * Which of these members are agents, in one query.
     *
     * @param  list<int>  $ids
     * @return list<int>
     */
    public static function among(array $ids): array
    {
        return self::query()->whereKey($ids)->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
    }
}
