<?php

namespace Tests\Feature\Audit;

use App\Http\Middleware\AuditAdminActions;
use App\Models\AuditLog;
use App\Models\User;
use App\Support\Audit\Audit;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Route as RegisteredRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use MetaForge\Discord\Http\Controllers\Admin\RoleMappingController;
use MetaForge\Discord\Http\Controllers\Admin\SyncAdminController;
use MetaForge\Discord\Jobs\SyncUserDiscordRolesJob;
use MetaForge\Discord\Models\DiscordRoleMapping;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The Discord staff routes belong to the companion package and are not under `acp/`. What staff change there is in the audit log as
 * well: a role mapping decides who is given a site role (docs/audit-log.md).
 */
class DiscordAuditTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        Http::preventStrayRequests();
        Queue::fake();
        Role::findOrCreate('helper')->syncPermissions(['polls.acp.view']);
    }

    // --- Role mappings --------------------------------------------------------------------------------------------------------------

    #[Test]
    public function adding_a_mapping_is_recorded_with_what_it_was_made_with(): void
    {
        $admin = $this->admin();

        $id = $this->actingAs($admin)
            ->postJson('/discord/admin/role-mappings', ['spatie_role_name' => 'helper', 'discord_role_id' => '200', 'sync_from_discord' => true])
            ->assertCreated()
            ->json('data.id');

        $entry = $this->entry();
        $this->assertSame('discord.role-mappings.store', $entry->event);
        $this->assertSame('Added a Discord role mapping', Audit::describe($entry->event));
        $this->assertSame(AuditLog::SUCCEEDED, $entry->outcome);
        $this->assertSame($admin->id, $entry->actor_id);
        $this->assertSame('POST', $entry->meta['method']);
        $this->assertSame('/discord/admin/role-mappings', $entry->meta['path']);
        $this->assertCount(1, $entry->changes);

        $change = $entry->changes[0];
        $this->assertSame(['DiscordRoleMapping', $id, 'helper', 'created'], [$change['model'], $change['id'], $change['label'], $change['action']]);
        $this->assertSame('helper', $change['new']['spatie_role_name']);
        $this->assertSame('200', $change['new']['discord_role_id']);
        $this->assertTrue($change['new']['sync_to_discord']);
        $this->assertTrue($change['new']['sync_from_discord']);
    }

    #[Test]
    public function changing_a_mapping_is_recorded_as_it_was_and_as_it_became(): void
    {
        $mapping = $this->mapping('helper');

        $this->actingAs($this->admin())
            ->putJson("/discord/admin/role-mappings/{$mapping->id}", ['discord_role_id' => '300', 'sync_from_discord' => true])
            ->assertOk();

        $entry = $this->entry();
        $this->assertSame('discord.role-mappings.update', $entry->event);
        $this->assertSame('Changed a Discord role mapping', Audit::describe($entry->event));
        $this->assertSame(AuditLog::SUCCEEDED, $entry->outcome);
        $this->assertSame([DiscordRoleMapping::class, $mapping->id, 'helper'], [$entry->subject_type, $entry->subject_id, $entry->subject_label]);

        $change = $entry->changes[0];
        $this->assertSame('updated', $change['action']);
        $this->assertSame('100', $change['old']['discord_role_id']);
        $this->assertSame('300', $change['new']['discord_role_id']);
        $this->assertFalse($change['old']['sync_from_discord']);
        $this->assertTrue($change['new']['sync_from_discord']);
        $this->assertArrayNotHasKey('spatie_role_name', $change['new'], 'only what changed');
    }

    #[Test]
    public function deleting_a_mapping_is_recorded_as_it_was(): void
    {
        $mapping = $this->mapping('helper');

        $this->actingAs($this->admin())->deleteJson("/discord/admin/role-mappings/{$mapping->id}")->assertNoContent();

        $entry = $this->entry();
        $this->assertSame('discord.role-mappings.destroy', $entry->event);
        $this->assertSame('Deleted a Discord role mapping', Audit::describe($entry->event));
        $this->assertSame(AuditLog::SUCCEEDED, $entry->outcome);
        $this->assertSame('helper', $entry->subject_label);
        $this->assertSame('deleted', $entry->changes[0]['action']);
        $this->assertSame('100', $entry->changes[0]['old']['discord_role_id']);
    }

    #[Test]
    public function a_mapping_changed_by_something_other_than_staff_is_not_recorded(): void
    {
        $this->mapping('helper')->update(['discord_role_id' => '900']);

        $this->assertSame(0, AuditLog::query()->count());
    }

    // --- Refused and failed ---------------------------------------------------------------------------------------------------------

    /**
     * Staff who may only look (refused by the app's rules), staff who may not look (by the route's `can:`), and a member (by `role:`).
     */
    #[Test]
    #[TestWith(['viewer'])]
    #[TestWith(['staff without the permission'])]
    #[TestWith(['member'])]
    public function every_change_that_is_refused_is_recorded_as_denied(string $who): void
    {
        $actor = match ($who) {
            'viewer' => $this->staffWith('system.acp.view'),
            'staff without the permission' => $this->staffWith(),
            default => User::factory()->create(),
        };
        $mapping = $this->mapping('helper');

        foreach ($this->staffWrites($mapping, $actor) as [$method, $uri]) {
            $this->actingAs($actor)
                ->json($method, $uri, ['spatie_role_name' => 'helper', 'discord_role_id' => '1'])
                ->assertForbidden();
        }

        $entries = AuditLog::query()->orderBy('id')->get();

        $this->assertSame(
            ['discord.role-mappings.destroy', 'discord.role-mappings.store', 'discord.role-mappings.update', 'discord.sync.retry', 'discord.sync.user'],
            $entries->pluck('event')->sort()->values()->all(),
        );
        $this->assertSame([AuditLog::DENIED], $entries->pluck('outcome')->unique()->values()->all());
        $this->assertSame([$actor->id], $entries->pluck('actor_id')->unique()->values()->all());
        $this->assertSame([null], $entries->pluck('changes')->unique()->values()->all());
        $this->assertSame('100', $mapping->fresh()->discord_role_id);
        Queue::assertNothingPushed();
    }

    #[Test]
    public function mapping_a_staff_role_without_being_an_administrator_is_recorded_as_denied(): void
    {
        $this->actingAs($this->staffWith('system.acp.view', 'system.acp.edit'))
            ->postJson('/discord/admin/role-mappings', ['spatie_role_name' => 'admin', 'discord_role_id' => '1'])
            ->assertForbidden();

        $entry = $this->entry();
        $this->assertSame('discord.role-mappings.store', $entry->event);
        $this->assertSame(AuditLog::DENIED, $entry->outcome);
    }

    #[Test]
    public function a_change_that_does_not_validate_is_recorded_as_failed(): void
    {
        $this->actingAs($this->admin())->postJson('/discord/admin/role-mappings', ['spatie_role_name' => 'helper'])->assertUnprocessable();

        $entry = $this->entry();
        $this->assertSame(AuditLog::FAILED, $entry->outcome);
        $this->assertNull($entry->changes);
    }

    #[Test]
    public function a_mapping_that_is_not_there_is_recorded_as_failed(): void
    {
        $this->actingAs($this->admin())->deleteJson('/discord/admin/role-mappings/999999')->assertNotFound();

        $entry = $this->entry();
        $this->assertSame('discord.role-mappings.destroy', $entry->event);
        $this->assertSame(AuditLog::FAILED, $entry->outcome);
        $this->assertNull($entry->subject_type);
    }

    // --- Syncs ----------------------------------------------------------------------------------------------------------------------

    #[Test]
    #[TestWith([''])]
    #[TestWith(['00'])]
    public function asking_to_sync_a_member_is_in_that_members_history(string $zeros): void
    {
        $member = User::factory()->create(['nickname' => 'Mo Member']);

        $this->actingAs($this->admin())->postJson("/discord/admin/sync/users/{$zeros}{$member->id}")->assertOk();

        Queue::assertPushed(SyncUserDiscordRolesJob::class, fn (SyncUserDiscordRolesJob $job) => $job->userId === $member->id);

        $entry = $this->entry();
        $this->assertSame('discord.sync.user', $entry->event);
        $this->assertSame("Asked to sync a member's Discord roles", Audit::describe($entry->event));
        $this->assertSame(AuditLog::SUCCEEDED, $entry->outcome);
        $this->assertSame([User::class, $member->id, 'Mo Member'], [$entry->subject_type, $entry->subject_id, $entry->subject_label]);
        $this->assertSame(1, AuditLog::query()->concerning(User::class, $member->id)->count());
    }

    #[Test]
    #[TestWith(['999999'])]
    #[TestWith(['99999999999999999999'])]
    public function asking_to_sync_nobody_is_recorded_as_failed_with_nobody_named(string $id): void
    {
        $admin = $this->admin();
        $lookedUp = [];
        // A number too long to be one would be cast to the biggest there is, and must not be looked up as that.
        DB::listen(function (QueryExecuted $query) use (&$lookedUp) {
            if (in_array(PHP_INT_MAX, $query->bindings, true)) {
                $lookedUp[] = $query->sql;
            }
        });

        $this->actingAs($admin)->postJson("/discord/admin/sync/users/{$id}")->assertNotFound();

        $this->assertSame([], $lookedUp);
        $entry = $this->entry();
        $this->assertSame('discord.sync.user', $entry->event);
        $this->assertSame(AuditLog::FAILED, $entry->outcome);
        $this->assertNull($entry->subject_type);
        $this->assertSame(0, $entry->accounts()->count());
    }

    /**
     * The package's own address takes digits only, so this does not reach it: nothing answers, and there is no entry.
     */
    #[Test]
    public function the_packages_address_does_not_take_a_member_number_with_anything_else_in_it(): void
    {
        $member = User::factory()->create();

        $this->actingAs($this->admin())->postJson("/discord/admin/sync/users/{$member->id}abc")->assertNotFound();

        $this->assertSame(0, AuditLog::query()->count());
    }

    /**
     * An address that does take it, as a changed route of the package's, or one serving its controller somewhere else, could. The number
     * is refused after the log has seen the request, so the log has to read it as that check does.
     */
    #[Test]
    #[TestWith(['', 'abc'])]
    #[TestWith(['', '.5'])]
    #[TestWith(['', 'e0'])]
    #[TestWith(['%20', ''])]
    #[TestWith(['+', ''])]
    public function text_that_only_starts_like_a_member_number_names_nobody(string $before, string $after): void
    {
        Route::middleware(['web', 'auth'])->post('elsewhere/sync/{userId}', [SyncAdminController::class, 'syncUser']);
        $member = User::factory()->create();

        $this->actingAs($this->admin())->postJson("/elsewhere/sync/{$before}{$member->id}{$after}")->assertNotFound();

        $entry = $this->entry();
        $this->assertSame('discord.sync.user', $entry->event);
        $this->assertSame(AuditLog::FAILED, $entry->outcome);
        $this->assertNull($entry->subject_type);
        $this->assertSame(0, $entry->accounts()->count());
        Queue::assertNothingPushed();
    }

    #[Test]
    public function a_member_synced_from_another_address_is_named_with_leading_zeros_too(): void
    {
        Route::middleware(['web', 'auth'])->post('elsewhere/sync/{userId}', [SyncAdminController::class, 'syncUser']);
        $member = User::factory()->create();

        $this->actingAs($this->admin())->postJson("/elsewhere/sync/00{$member->id}")->assertOk();

        $this->assertSame([User::class, $member->id], [$this->entry()->subject_type, $this->entry()->subject_id]);
    }

    #[Test]
    public function retrying_failed_syncs_is_recorded(): void
    {
        $this->actingAs($this->admin())->postJson('/discord/admin/sync/failures/retry', ['limit' => 10])->assertOk();

        $entry = $this->entry();
        $this->assertSame('discord.sync.retry', $entry->event);
        $this->assertSame('Asked to retry failed Discord role syncs', Audit::describe($entry->event));
        $this->assertSame(AuditLog::SUCCEEDED, $entry->outcome);
        $this->assertSame(['limit'], $entry->meta['fields']);
    }

    // --- What is not recorded -------------------------------------------------------------------------------------------------------

    #[Test]
    public function looking_is_not_recorded(): void
    {
        $admin = $this->admin();

        foreach (['role-mappings', 'sync/status', 'sync/runs', 'sync/failures'] as $list) {
            $this->actingAs($admin)->getJson("/discord/admin/{$list}")->assertOk();
        }

        $this->assertSame(0, AuditLog::query()->count());
    }

    #[Test]
    public function nobody_signed_in_is_not_recorded(): void
    {
        $this->postJson('/discord/admin/sync/failures/retry')->assertUnauthorized();

        $this->assertSame(0, AuditLog::query()->count());
    }

    #[Test]
    public function a_members_own_discord_choices_are_not_recorded(): void
    {
        $this->actingAs($this->admin())
            ->putJson('/discord/user/notification-preferences', ['preferences' => ['order_shipped' => false]])
            ->assertOk();

        $this->assertSame(0, AuditLog::query()->count());
    }

    // --- Where they are -------------------------------------------------------------------------------------------------------------

    #[Test]
    public function every_change_the_package_offers_staff_has_a_name_and_is_seen_before_it_can_be_turned_away(): void
    {
        $router = app('router');
        $member = User::factory()->create();
        $writes = $this->staffWrites($this->mapping('helper'), $member);

        foreach ($writes as [$method, $uri, $route]) {
            $this->actingAs($member)->json($method, $uri)->assertForbidden();

            $event = AuditLog::query()->latest('id')->firstOrFail()->event;
            $this->assertArrayHasKey($event, config('audit.events'), "{$method} {$uri} has no name in config/audit.php");

            $order = array_map(fn ($middleware) => is_string($middleware) ? head(explode(':', $middleware)) : '', $router->gatherRouteMiddleware($route));
            $at = fn (string $class) => array_search($class, $order, true);

            $this->assertLessThan($at(AuditAdminActions::class), $at(Authenticate::class), $uri.': signed in first');
            $this->assertLessThan($at(SubstituteBindings::class), $at(AuditAdminActions::class), $uri.': before the lookup of what it names');
            $this->assertLessThan($at(Authorize::class), $at(AuditAdminActions::class), $uri.': before a `can:` that can refuse it');
        }

        $this->assertSame(count($writes), AuditLog::query()->distinct()->count('event'), 'each change its own name');
    }

    #[Test]
    public function a_change_the_package_adds_under_the_staff_address_is_recorded_too(): void
    {
        Route::middleware(['web', 'auth'])->post('discord/admin/something-new', fn () => response()->noContent());

        $this->actingAs($this->admin())->post('/discord/admin/something-new')->assertNoContent();

        $entry = $this->entry();
        $this->assertSame('post discord/admin/something-new', $entry->event);
        $this->assertSame(AuditLog::SUCCEEDED, $entry->outcome);
    }

    #[Test]
    #[TestWith(['staff/discord'])]
    #[TestWith(['/staff/discord/'])]
    public function a_staff_address_set_somewhere_else_is_recorded(string $prefix): void
    {
        config(['discord.admin_route_prefix' => $prefix]);
        Route::middleware(['web', 'auth'])->post('staff/discord/something-new', fn () => response()->noContent());
        Route::middleware(['web', 'auth'])->post('staff/discordant', fn () => response()->noContent());
        $admin = $this->admin();

        $this->actingAs($admin)->post('/staff/discord/something-new')->assertNoContent();
        $this->actingAs($admin)->post('/staff/discordant')->assertNoContent();

        $this->assertSame('post staff/discord/something-new', $this->entry()->event);
    }

    #[Test]
    public function the_packages_changes_are_recorded_wherever_they_are_served_from(): void
    {
        config(['discord.admin_route_prefix' => '']);
        Route::middleware(['web', 'auth'])->delete('mappings/{roleMapping}', [RoleMappingController::class, 'destroy']);
        Route::middleware(['web', 'auth'])->post('unrelated', fn () => response()->noContent());
        $mapping = $this->mapping('helper');
        $admin = $this->admin();

        $this->actingAs($admin)->deleteJson("/mappings/{$mapping->id}")->assertNoContent();
        $this->actingAs($admin)->post('/unrelated')->assertNoContent();

        $this->assertSame('discord.role-mappings.destroy', $this->entry()->event);
    }

    // --- Helpers --------------------------------------------------------------------------------------------------------------------

    private function admin(): User
    {
        $admin = User::factory()->create();
        $admin->syncRoles(['admin']);

        return $admin->fresh();
    }

    private function staffWith(string ...$permissions): User
    {
        // The seeded editor role has nothing to do with the system pages, so these are all that they have there.
        $staff = User::factory()->create();
        $staff->syncRoles(['editor']);
        $staff->givePermissionTo($permissions);

        return $staff->fresh();
    }

    private function mapping(string $role): DiscordRoleMapping
    {
        return DiscordRoleMapping::query()->create([
            'spatie_role_name' => $role,
            'discord_role_id' => '100',
            'sync_to_discord' => true,
            'sync_from_discord' => false,
        ]);
    }

    private function entry(): AuditLog
    {
        return AuditLog::query()->sole();
    }

    /**
     * Every change the staff routes offer, with the address that asks for it.
     *
     * @return list<array{string, string, RegisteredRoute}>
     */
    private function staffWrites(DiscordRoleMapping $mapping, User $member): array
    {
        $writes = [];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'discord/admin/')) {
                continue;
            }

            foreach (array_intersect($route->methods(), ['POST', 'PUT', 'PATCH', 'DELETE']) as $method) {
                $writes[] = [$method, '/'.strtr($route->uri(), ['{roleMapping}' => (string) $mapping->id, '{userId}' => (string) $member->id]), $route];
            }
        }

        // The three changes to a mapping, a member's sync and the retry of what failed, and whatever the package adds.
        $this->assertGreaterThanOrEqual(5, count($writes));

        return $writes;
    }
}
