<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\InteractsWithInertiaPagination;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreUserRequest;
use App\Http\Requests\Admin\UpdateUserRequest;
use App\Models\SocialAccount;
use App\Models\User;
use App\Support\Audit\Audit;
use App\Support\Billing\SubscriptionCancellationFailed;
use App\Support\Billing\SubscriptionManager;
use App\Support\Http\RequestText;
use App\Support\Impersonation\Impersonation;
use App\Support\Localization\DateFormatter;
use App\Support\Members\Avatars;
use App\Support\Moderation\ContentTakenDown;
use App\Support\Moderation\MemberContent;
use App\Support\Moderation\Moderation;
use App\Support\Moderation\ModerationRefused;
use App\Support\OAuth\OAuthProviders;
use App\Support\Search\LikePattern;
use App\Support\Security\Administrators;
use App\Support\Security\SignInMethods;
use App\Support\Security\TwoFactorReset;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Auth\Events\Verified;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\Permission\Models\Role;

class UsersController extends Controller
{
    use InteractsWithInertiaPagination;

    /**
     * Display a listing of users, plus some stats.
     */
    public function index(Request $request): Response
    {
        $perPage = $this->requestedPerPage($request, 15);
        $search = trim(RequestText::query($request, 'search', ''));
        $role = trim(RequestText::query($request, 'role', '')) ?: null;
        $verification = $request->query('verification');
        $banned = $request->query('banned');
        $activityWindow = $request->query('activity_window');

        $baseQuery = User::query();

        $filteredQuery = (clone $baseQuery);

        if ($search !== '') {
            $filteredQuery->where(function ($query) use ($search) {
                $like = LikePattern::contains($search);

                $query
                    ->whereRaw(LikePattern::clause('nickname'), [$like])
                    ->orWhereRaw(LikePattern::clause('email'), [$like])
                    ->orWhereHas('roles', function ($roleQuery) use ($like) {
                        $roleQuery->whereRaw(LikePattern::clause('name'), [$like]);
                    });
            });
        }

        if ($role !== null) {
            $filteredQuery->whereHas('roles', function ($roleQuery) use ($role) {
                $roleQuery->where('name', $role);
            });
        }

        if (in_array($verification, ['verified', 'unverified'], true)) {
            $filteredQuery->when($verification === 'verified', function ($query) {
                $query->whereNotNull('email_verified_at');
            }, function ($query) {
                $query->whereNull('email_verified_at');
            });
        } else {
            $verification = null;
        }

        if (in_array($banned, ['banned', 'not_banned'], true)) {
            $filteredQuery->where('is_banned', $banned === 'banned');
        } else {
            $banned = null;
        }

        if ($activityWindow !== null) {
            $activityWindow = (int) $activityWindow;

            if ($activityWindow > 0) {
                $filteredQuery->where('last_activity_at', '>=', now()->subMinutes($activityWindow));
            } else {
                $activityWindow = null;
            }
        }

        $formatter = DateFormatter::for($request->user());

        $users = (clone $filteredQuery)
            ->with(['roles:id,name', 'bannedBy:id,nickname'])
            // `created_at` is to the second, so accounts made together tie: the id settles them, or a page could repeat or skip one.
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();

        $viewer = $request->user();

        // What says whether each is staff, whose account somebody who is not an administrator cannot change.
        if (! Administrators::is($viewer)) {
            EloquentCollection::make($users->items())->loadMissing(['roles.permissions', 'permissions']);
        }

        $userItems = $users->getCollection()
            ->map(function (User $user) use ($formatter, $viewer) {
                return [
                    'id' => $user->id,
                    'nickname' => $user->nickname,
                    'email' => $user->email,
                    'email_verified_at' => $formatter->iso($user->email_verified_at),
                    'last_activity_at' => $formatter->iso($user->last_activity_at),
                    'is_banned' => $user->is_banned,
                    'banned_at' => $formatter->iso($user->banned_at),
                    'banned_until' => $formatter->iso($user->banned_until),
                    'banned_by' => $user->bannedBy?->only(['id', 'nickname']),
                    'created_at' => $formatter->iso($user->created_at),
                    'roles' => $user->roles
                        ->map(fn ($role) => ['name' => $role->name])
                        ->values()
                        ->all(),
                    'locked' => ! Administrators::mayChange($viewer, $user),
                ];
            })
            ->values()
            ->all();

        $userStats = [
            'total' => (clone $baseQuery)->count(),
            'unverified' => (clone $baseQuery)->whereNull('email_verified_at')->count(),
            'banned' => (clone $baseQuery)->where('is_banned', true)->count(),
            'online' => (clone $baseQuery)->where('last_activity_at', '>=', now()->subMinutes(5))->count(),
        ];

        return inertia('acp/Users', [
            'users' => array_merge([
                'data' => $userItems,
            ], $this->inertiaPagination($users)),
            'userStats' => $userStats,
            'filters' => [
                'search' => $search !== '' ? $search : null,
                'role' => $role,
                'verification' => $verification,
                'banned' => $banned,
                'activity_window' => $activityWindow,
            ],
            'availableRoles' => Role::query()->orderBy('name')->pluck('name')->values()->all(),
        ]);
    }

    /**
     * Show the form for editing the specified user.
     */
    public function edit(Request $request, User $user, Impersonation $impersonation, TwoFactorReset $twoFactorReset)
    {
        $formatter = DateFormatter::for($request->user());
        $admin = $request->user();

        $user->loadMissing(['roles', 'socialAccounts']);

        $socialAccounts = $user->socialAccounts
            ->sortBy('provider')
            ->values()
            ->map(function (SocialAccount $account) use ($formatter) {
                return [
                    'id' => $account->id,
                    'provider' => $account->provider,
                    'provider_id' => $account->provider_id,
                    'name' => $account->name,
                    'nickname' => $account->nickname,
                    'email' => $account->email,
                    'avatar' => $account->avatar,
                    'created_at' => $formatter->iso($account->created_at),
                    'updated_at' => $formatter->iso($account->updated_at),
                ];
            })
            ->all();

        $userData = [
            'id' => $user->id,
            'nickname' => $user->nickname,
            'email' => $user->email,
            'email_verified_at' => $formatter->iso($user->email_verified_at),
            'created_at' => $formatter->iso($user->created_at),
            'updated_at' => $formatter->iso($user->updated_at),
            'last_activity_at' => $formatter->iso($user->last_activity_at),
            'avatar_url' => $user->avatar_url,
            'profile_bio' => $user->profile_bio,
            'social_links' => $user->social_links,
            'roles' => $user->roles->map(fn ($role) => $role->only(['id', 'name']))->values()->all(),
            'social_accounts' => $socialAccounts,
        ];

        $providers = collect(OAuthProviders::enabledOptions())
            ->map(fn ($meta) => [
                'key' => $meta['key'],
                'label' => $meta['label'] ?? ucfirst($meta['key']),
                'description' => $meta['description'] ?? null,
            ])
            ->values()
            ->all();

        return Inertia::render('acp/UsersEdit', [
            'user' => $userData,
            'allRoles' => Role::all(),
            // Why this account cannot be changed by the person looking at it, and the roles they cannot give it (those it has stay
            // theirs to leave as they are).
            'locked' => Administrators::mayChange($admin, $user) ? null : Administrators::ACCOUNT,
            'lockedRoles' => array_values(array_diff(Administrators::rolesNotGivenBy($admin), $user->roles->pluck('name')->all())),
            'availableSocialProviders' => $providers,
            // The "view as this user" card (docs/impersonation.md): whether the staff member may, and if this person cannot be viewed
            // as, why. Not called `impersonation`: that is the shared prop the bar at the top of a view reads, which a page prop of the
            // same name replaces.
            'viewAs' => [
                'can' => $admin instanceof User && $admin->can('users.acp.impersonate'),
                'refusal' => $admin instanceof User ? $impersonation->refusal($admin, $user) : null,
                'minutes' => (int) config('impersonation.minutes', 30),
            ],
            // The "two-factor" card (docs/two-factor.md, "When a member is locked out"): what the account has, whether the staff member may
            // switch it off, why not when they may not, and whether the member can be told by email (not with an address the site made up).
            'twoFactor' => [
                'can' => $admin instanceof User && $admin->can('users.acp.reset-two-factor'),
                'state' => $user->two_factor_confirmed_at !== null ? 'on' : ($user->two_factor_secret !== null ? 'pending' : 'off'),
                'refusal' => $admin instanceof User ? $twoFactorReset->refusal($admin, $user) : null,
                'canEmail' => ! SignInMethods::isPlaceholderEmail($user->email) && filled($user->email),
            ],
        ]);
    }

    /**
     * Store a new user record.
     */
    public function store(StoreUserRequest $request)
    {
        $user = User::create($request->validated());
        app(Audit::class)->tracking($user, 'roles', fn () => $user->syncRoles($this->rolesNamed($request->roles ?? [])));

        return redirect()->route('acp.users.index')
            ->with('success', 'User created.');
    }

    /**
     * Update the specified user.
     */
    public function update(UpdateUserRequest $request, User $user)
    {
        Administrators::authorizeAccount($request->user(), $user);
        Administrators::authorizeGrant($request->user(), $user, $request->roles ?? []);

        $user->update($request->safe()->except('remove_avatar'));
        app(Audit::class)->tracking($user, 'roles', fn () => $user->syncRoles($this->rolesNamed($request->roles ?? [])));

        if ($request->boolean('remove_avatar')) {
            app(Avatars::class)->remove($user);
        }

        return redirect()->route('acp.users.index')
            ->with('success', 'User updated.');
    }

    /**
     * Delete a user, after ending any subscription they have so that it cannot go on charging them.
     */
    public function destroy(User $user, SubscriptionManager $subscriptions)
    {
        Gate::authorize('users.acp.delete');
        Administrators::authorizeAccount(request()->user(), $user);

        if (! $this->deleteEndingSubscriptions($user, $subscriptions)) {
            return back()->with('error', "{$user->nickname} was not deleted: their subscription could not be cancelled at Stripe, so it may still be charging them. Nothing was changed; try again in a few minutes.");
        }

        return redirect()->route('acp.users.index')
            ->with('success', 'User deleted.');
    }

    /**
     * Manually mark a user’s email as verified.
     */
    public function verify(User $user)
    {
        Administrators::authorizeAccount(request()->user(), $user);

        $this->markVerified($user, now());

        return redirect()->route('acp.users.index')
            ->with('success', 'User verified.');
    }

    public function bulkUpdate(Request $request, SubscriptionManager $subscriptions, Moderation $moderation, MemberContent $content): RedirectResponse
    {
        $validated = $request->validate([
            'action' => ['required', Rule::in(['verify', 'ban', 'unban', 'cleanup', 'delete'])],
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer', 'distinct', 'exists:users,id'],
            // A ban says why, as a single one does (docs/moderation.md), and so does taking down what they posted; lifting a ban may.
            'reason' => [Rule::requiredIf(in_array($request->input('action'), ['ban', 'cleanup'], true)), 'nullable', 'string', 'min:5', 'max:1000'],
            'until' => ['nullable', 'date_format:Y-m-d', 'before:9999-12-31'],
            'notify' => ['sometimes', 'boolean'],
            // With a ban: take down what they posted as well.
            'cleanup' => ['sometimes', 'boolean'],
        ], [
            'until.before' => Moderation::TOO_FAR_OFF,
        ]);

        $action = $validated['action'];
        $takeDown = $action === 'cleanup' || ($action === 'ban' && $request->boolean('cleanup'));

        match ($action) {
            'verify' => Gate::authorize('users.acp.verify'),
            'ban', 'unban' => Gate::authorize('users.acp.ban'),
            'cleanup' => null,
            'delete' => Gate::authorize('users.acp.delete'),
        };

        // Whether it is asked for alone or with a ban, before anything is done.
        if ($takeDown) {
            Gate::authorize('users.acp.cleanup');
        }

        $ids = array_values(array_unique(array_map('intval', $validated['ids'])));

        // The order the ids were sent in. A database may return a where-in list in any order, and the
        // message that names the first few people who were not deleted depends on this order.
        $users = User::query()
            // What says whether each is staff (Staff).
            ->with(['roles.permissions', 'permissions'])
            ->whereIn('id', $ids)
            ->get()
            ->sortBy(function (User $user) use ($ids): int {
                $position = array_search((int) $user->id, $ids, true);

                return $position === false ? PHP_INT_MAX : $position;
            })
            ->values();

        if ($users->isEmpty()) {
            return back()->with('success', 'No users required updates.');
        }

        $now = now();
        $updatedCount = 0;
        $notDeleted = [];
        // Members who may not be banned, unbanned or cleared out (oneself, staff, an administrator), or verified or deleted (staff,
        // by somebody who is not an administrator), with why.
        $refused = [];
        // What came down, for all of them.
        $taken = new ContentTakenDown;
        $until = isset($validated['until'])
            ? Carbon::createFromFormat('Y-m-d', $validated['until'], DateFormatter::for($request->user())->timezone())->endOfDay()
            : null;

        foreach ($users as $user) {
            $changed = false;

            // Banning and clearing out have a rule of their own (Moderation), which covers all staff.
            if (in_array($action, ['verify', 'delete'], true) && ! Administrators::mayChange($request->user(), $user)) {
                $refused[] = "{$user->nickname} (".Administrators::ACCOUNT.')';

                continue;
            }

            switch ($action) {
                case 'verify':
                    if ($user->email_verified_at === null) {
                        $this->markVerified($user, $now);
                        $changed = true;
                    }

                    break;

                case 'ban':
                    if (! $user->is_banned) {
                        try {
                            $moderation->ban($user, $request->user(), $validated['reason'], $until, null, null, $request->boolean('notify', true));
                            $changed = true;
                        } catch (ModerationRefused $exception) {
                            $refused[] = "{$user->nickname} ({$exception->getMessage()})";
                        }
                    }

                    // A ban and a clear-out in one go; for somebody who was banned already, the clear-out alone.
                    if ($takeDown && $user->is_banned) {
                        try {
                            $removed = $content->takeDown($user, $request->user(), $validated['reason'], null);
                            $taken = $taken->plus($removed);
                        } catch (ModerationRefused $exception) {
                            $refused[] = "{$user->nickname} ({$exception->getMessage()})";
                        }
                    }

                    break;

                case 'cleanup':
                    try {
                        $removed = $content->takeDown($user, $request->user(), $validated['reason'], null);
                        $taken = $taken->plus($removed);
                        $changed = ! $removed->isEmpty();
                    } catch (ModerationRefused $exception) {
                        $refused[] = "{$user->nickname} ({$exception->getMessage()})";
                    }

                    break;

                case 'unban':
                    if ($user->is_banned) {
                        try {
                            $moderation->unban($user, $request->user(), $validated['reason'] ?? null, $request->boolean('notify', true));
                            $changed = true;
                        } catch (ModerationRefused $exception) {
                            $refused[] = "{$user->nickname} ({$exception->getMessage()})";
                        }
                    }

                    break;

                case 'delete':
                    // One user whose subscription cannot be cancelled is left alone; it does not stop the others.
                    if ($this->deleteEndingSubscriptions($user, $subscriptions)) {
                        $changed = true;
                    } else {
                        $notDeleted[] = $user->nickname;
                    }

                    break;
            }

            if ($changed) {
                $updatedCount++;
            }
        }

        $message = match ($action) {
            'verify' => match ($updatedCount) {
                0 => 'No users required verification updates.',
                1 => 'Verified 1 user.',
                default => "Verified {$updatedCount} users.",
            },
            'ban' => match ($updatedCount) {
                0 => 'No users required ban updates.',
                1 => 'Banned 1 user.',
                default => "Banned {$updatedCount} users.",
            },
            'unban' => match ($updatedCount) {
                0 => 'No users required unban updates.',
                1 => 'Unbanned 1 user.',
                default => "Unbanned {$updatedCount} users.",
            },
            'cleanup' => match ($updatedCount) {
                0 => 'Nothing of theirs was showing, so nothing was taken down.',
                1 => "Took down what 1 user posted: {$taken->summary()}.",
                default => "Took down what {$updatedCount} users posted: {$taken->summary()}.",
            },
            'delete' => match ($updatedCount) {
                0 => 'No users were deleted.',
                1 => 'Deleted 1 user.',
                default => "Deleted {$updatedCount} users.",
            },
        };

        if ($action === 'ban' && ! $taken->isEmpty()) {
            $message .= " What they posted is down: {$taken->summary()}.";
        }

        $response = back()->with('success', $message);
        $problems = [];

        if ($notDeleted !== []) {
            $names = collect($notDeleted)->take(5)->implode(', ');
            $more = count($notDeleted) > 5 ? ' and '.(count($notDeleted) - 5).' more' : '';

            $problems[] = 'Not deleted, because their subscription could not be cancelled at Stripe and may still be charging them: '.$names.$more.'. Nothing was changed for them; try again in a few minutes.';
        }

        if ($refused !== []) {
            $more = count($refused) > 5 ? ' and '.(count($refused) - 5).' more' : '';

            $what = match ($action) {
                'ban' => $takeDown ? 'banned or cleared out' : 'banned',
                'cleanup' => 'cleared out',
                'verify' => 'verified',
                'delete' => 'deleted',
                default => 'unbanned',
            };

            $problems[] = "Not {$what}: ".collect($refused)->take(5)->implode(', ').$more.'.';
        }

        if ($problems !== []) {
            $response->with('error', implode(' ', $problems));
        }

        return $response;
    }

    /**
     * Delete a user once any subscription they have is ended at Stripe. False means it could not be ended, and then
     * the user is left exactly as they were: deleting them would leave the subscription renewing with nobody to ask.
     */
    private function deleteEndingSubscriptions(User $user, SubscriptionManager $subscriptions): bool
    {
        try {
            $subscriptions->deleteUser($user);
        } catch (SubscriptionCancellationFailed) {
            return false;
        }

        return true;
    }

    /**
     * Mark a user's email as verified, announcing it the way the verification link does, so that whatever
     * waits on a verified address (a guest's earlier orders being linked to the account) is not skipped.
     */
    private function markVerified(User $user, CarbonInterface $at): void
    {
        $wasVerified = $user->hasVerifiedEmail();

        $user->forceFill(['email_verified_at' => $at])->save();

        if (! $wasVerified) {
            event(new Verified($user));
        }
    }

    /**
     * The roles with these names. Spatie is handed the roles, not the names: it takes a name shaped like a UUID or a ULID for a
     * role's number (App\Rules\NotShapedLikeAnId).
     *
     * @param  array<int, string>  $names
     * @return array<int, \Spatie\Permission\Contracts\Role>
     */
    private function rolesNamed(array $names): array
    {
        return array_map(fn (string $name) => Role::findByName($name), $names);
    }
}
