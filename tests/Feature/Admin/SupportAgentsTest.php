<?php

namespace Tests\Feature\Admin;

use App\Models\SupportAssignmentRule;
use App\Models\SupportTeam;
use App\Models\SupportTicket;
use App\Models\SupportTicketCategory;
use App\Models\User;
use App\Support\SupportAgents;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Who a ticket can be given to, and who can be put on a support team (`App\Support\SupportAgents`): an administrator, or somebody who can open
 * the tickets in the admin area.
 *
 * The five support pages that choose somebody listed every member, with their address, to everybody who could open them (a list of 1.4 MB at
 * 20,000 members, as the member pickers measured it), and the ticket could be given to any of them: a wrong pick of an ordinary member told them about it, with an excerpt of
 * every reply of the member who had written to the desk.
 */
class SupportAgentsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    /** Somebody who is an agent through the admin role, through a role that carries the permission, and on their own. */
    private User $adminAgent;

    private User $roleAgent;

    private User $directAgent;

    /** Somebody with other support permissions or other staff permissions, and an ordinary member: none of them can open tickets. */
    private User $replier;

    private User $blogger;

    private User $member;

    /** A member who has written to nobody and been written to by nobody: nothing on a support page has a reason to show them. */
    private User $bystander;

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('admin');
        Role::findOrCreate('editor')->givePermissionTo(Permission::findOrCreate('support.acp.view'));

        foreach (['assign', 'edit', 'reply'] as $ability) {
            Permission::findOrCreate('support.acp.'.$ability);
        }

        foreach (['support_teams', 'support_assignment_rules'] as $area) {
            foreach (['view', 'create', 'edit'] as $ability) {
                Permission::findOrCreate($area.'.acp.'.$ability);
            }
        }

        Permission::findOrCreate('blogs.acp.view');

        $this->admin = User::factory()->create(['nickname' => 'Ada Admin'])->assignRole('admin');
        $this->adminAgent = User::factory()->create(['nickname' => 'Agent Admin'])->assignRole('admin');
        $this->roleAgent = User::factory()->create(['nickname' => 'Agent Role'])->assignRole('editor');
        $this->directAgent = User::factory()->create(['nickname' => 'Agent Direct'])->givePermissionTo('support.acp.view');
        $this->replier = User::factory()->create(['nickname' => 'Replier Only'])->givePermissionTo('support.acp.reply');
        $this->blogger = User::factory()->create(['nickname' => 'Blog Editor'])->givePermissionTo('blogs.acp.view');
        $this->member = User::factory()->create(['nickname' => 'Plain Member']);
        $this->bystander = User::factory()->create(['nickname' => 'By Stander', 'email' => 'by.stander@example.test']);
    }

    private function ticket(array $attributes = []): SupportTicket
    {
        return SupportTicket::create($attributes + [
            'user_id' => $this->member->id,
            'subject' => 'Cannot log in',
            'body' => 'It says my password is wrong.',
            'status' => 'open',
            'priority' => 'medium',
        ]);
    }

    /**
     * @return list<int>
     */
    private function agentIds(): array
    {
        return [$this->admin->id, $this->adminAgent->id, $this->roleAgent->id, $this->directAgent->id];
    }

    /**
     * What a page was given for one of its props, as ids in order.
     *
     * @return list<int>
     */
    private function idsOf(TestResponse $response, string $prop): array
    {
        $response->assertOk();

        return array_column(AssertableInertia::fromTestResponse($response)->toArray()['props'][$prop], 'id');
    }

    #[Test]
    public function the_agents_are_administrators_and_those_who_can_open_tickets_by_role_or_on_their_own(): void
    {
        $this->assertEqualsCanonicalizing($this->agentIds(), array_column(SupportAgents::list(), 'id'));

        foreach ([$this->replier, $this->blogger, $this->member] as $notAnAgent) {
            $this->assertFalse(SupportAgents::is($notAnAgent->id), $notAnAgent->nickname.' is no agent');
        }

        foreach ($this->agentIds() as $id) {
            $this->assertTrue(SupportAgents::is($id));
        }
    }

    #[Test]
    public function a_ticket_is_given_to_an_agent_and_to_nobody_else(): void
    {
        $ticket = $this->ticket();

        foreach ([$this->adminAgent, $this->roleAgent, $this->directAgent] as $agent) {
            $this->actingAs($this->admin)->put(route('acp.support.tickets.assign', $ticket), ['assigned_to' => $agent->id])
                ->assertSessionHasNoErrors();
            $this->assertSame($agent->id, $ticket->fresh()->assigned_to);
        }

        $ticket->forceFill(['assigned_to' => null])->save();

        foreach ([$this->replier, $this->blogger, $this->member] as $notAnAgent) {
            $this->actingAs($this->admin)->put(route('acp.support.tickets.assign', $ticket), ['assigned_to' => $notAnAgent->id])
                ->assertSessionHasErrors('assigned_to');
            $this->assertNull($ticket->fresh()->assigned_to, $notAnAgent->nickname.' was given the ticket');
        }

        // Something that is not an id is for the other rules to refuse: it is not said to be somebody who cannot have a ticket.
        $this->actingAs($this->admin)->put(route('acp.support.tickets.assign', $ticket), ['assigned_to' => 'not an id'])->assertSessionHasErrors('assigned_to');
        $this->assertNotContains(__('forms.support.not_an_agent'), session('errors')->get('assigned_to'));

        // Taking it back is for anybody who may assign.
        $this->actingAs($this->admin)->put(route('acp.support.tickets.assign', $ticket), ['assigned_to' => null])->assertSessionHasNoErrors();
    }

    #[Test]
    public function a_ticket_saved_from_its_edit_page_keeps_an_assignee_who_is_no_longer_an_agent_but_is_not_given_to_one(): void
    {
        // Somebody who had the ticket and has since lost the permission: the edit page sends them back with every save.
        $former = User::factory()->create(['nickname' => 'Former Agent']);
        $ticket = $this->ticket(['assigned_to' => $former->id]);

        $this->actingAs($this->admin)->put(route('acp.support.tickets.update', $ticket), ['subject' => 'Renamed', 'assigned_to' => $former->id])
            ->assertSessionHasNoErrors();
        $this->assertSame('Renamed', $ticket->fresh()->subject);

        $this->actingAs($this->admin)->put(route('acp.support.tickets.update', $ticket), ['assigned_to' => $this->member->id])
            ->assertSessionHasErrors('assigned_to');
        $this->assertSame($former->id, $ticket->fresh()->assigned_to);

        // The same when the box on the ticket's page is saved: the current one stays, and another who is not an agent is refused.
        $this->actingAs($this->admin)->put(route('acp.support.tickets.assign', $ticket), ['assigned_to' => $former->id])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->put(route('acp.support.tickets.assign', $ticket), ['assigned_to' => $this->blogger->id])->assertSessionHasErrors('assigned_to');
        $this->assertSame($former->id, $ticket->fresh()->assigned_to);

        $this->actingAs($this->admin)->put(route('acp.support.tickets.update', $ticket), ['assigned_to' => $this->roleAgent->id])->assertSessionHasNoErrors();
        $this->assertSame($this->roleAgent->id, $ticket->fresh()->assigned_to);
    }

    #[Test]
    public function an_assignment_rule_hands_tickets_to_an_agent_and_to_nobody_else(): void
    {
        $category = SupportTicketCategory::factory()->create();
        $rule = fn (User $assignee) => [
            'support_ticket_category_id' => $category->id,
            'priority' => 'medium',
            'assignee_type' => 'user',
            'assigned_to' => $assignee->id,
            'active' => true,
        ];

        $this->actingAs($this->admin)->post(route('acp.support.assignment-rules.store'), $rule($this->member))->assertSessionHasErrors('assigned_to');
        $this->assertSame(0, SupportAssignmentRule::query()->count());

        $this->actingAs($this->admin)->post(route('acp.support.assignment-rules.store'), $rule($this->directAgent))->assertSessionHasNoErrors();
        $stored = SupportAssignmentRule::query()->sole();
        $this->assertSame($this->directAgent->id, $stored->assigned_to);

        // Changed to somebody who is not one: no. Saved again as it is, after the agent has gone: yes.
        $this->actingAs($this->admin)->put(route('acp.support.assignment-rules.update', $stored), $rule($this->replier))->assertSessionHasErrors('assigned_to');
        $this->assertSame($this->directAgent->id, $stored->fresh()->assigned_to);

        $this->directAgent->revokePermissionTo('support.acp.view');
        $this->actingAs($this->admin)->put(route('acp.support.assignment-rules.update', $stored), $rule($this->directAgent))->assertSessionHasNoErrors();
        $this->assertSame($this->directAgent->id, $stored->fresh()->assigned_to);
    }

    #[Test]
    public function only_an_agent_is_put_on_a_team_and_anybody_can_be_taken_off_one(): void
    {
        $alpha = SupportTeam::create(['name' => 'Alpha']);
        $beta = SupportTeam::create(['name' => 'Beta']);

        $this->actingAs($this->admin)->put(route('acp.support.teams.memberships.update', $this->member), ['team_ids' => [$alpha->id]])
            ->assertSessionHasErrors('team_ids');
        $this->assertSame(0, $this->member->supportTeams()->count());

        $this->actingAs($this->admin)->put(route('acp.support.teams.memberships.update', $this->roleAgent), ['team_ids' => [$alpha->id, $beta->id]])
            ->assertSessionHasNoErrors();
        $this->assertSame(2, $this->roleAgent->supportTeams()->count());

        // Somebody who has since stopped being one stays where they are, can leave one, and cannot be put on another.
        $this->roleAgent->removeRole('editor');
        $this->actingAs($this->admin)->put(route('acp.support.teams.memberships.update', $this->roleAgent), ['team_ids' => [$alpha->id, $beta->id]])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->put(route('acp.support.teams.memberships.update', $this->roleAgent), ['team_ids' => [$alpha->id]])->assertSessionHasNoErrors();
        $this->assertSame([$alpha->id], $this->roleAgent->supportTeams()->pluck('support_teams.id')->all());

        $this->actingAs($this->admin)->put(route('acp.support.teams.memberships.update', $this->roleAgent), ['team_ids' => [$alpha->id, $beta->id]])->assertSessionHasErrors('team_ids');
        $this->assertSame([$alpha->id], $this->roleAgent->supportTeams()->pluck('support_teams.id')->all());

        $this->actingAs($this->admin)->put(route('acp.support.teams.memberships.update', $this->roleAgent), ['team_ids' => []])->assertSessionHasNoErrors();
        $this->assertSame(0, $this->roleAgent->supportTeams()->count());
    }

    #[Test]
    public function the_pages_that_choose_somebody_list_the_agents_and_not_every_member(): void
    {
        $ticket = $this->ticket();

        $index = $this->actingAs($this->admin)->get(route('acp.support.index'));
        $this->assertEqualsCanonicalizing($this->agentIds(), $this->idsOf($index, 'assignableAgents'));
        $this->assertStringNotContainsString('by.stander@example.test', (string) $index->getContent());

        $view = $this->actingAs($this->admin)->get(route('acp.support.tickets.show', $ticket));
        $this->assertEqualsCanonicalizing($this->agentIds(), $this->idsOf($view, 'assignableAgents'));
        $this->assertStringNotContainsString('by.stander@example.test', (string) $view->getContent());

        $edit = $this->actingAs($this->admin)->get(route('acp.support.tickets.edit', $ticket));
        $this->assertEqualsCanonicalizing($this->agentIds(), $this->idsOf($edit, 'agents'));

        $rules = $this->actingAs($this->admin)->get(route('acp.support.assignment-rules.index'));
        $this->assertEqualsCanonicalizing($this->agentIds(), $this->idsOf($rules, 'agents'));

        $teams = $this->actingAs($this->admin)->get(route('acp.support.teams.index'));
        $this->assertEqualsCanonicalizing($this->agentIds(), $this->idsOf($teams, 'agents'));
        $this->assertEqualsCanonicalizing($this->agentIds(), $this->idsOf($teams, 'memberships'));
        $this->assertStringNotContainsString('by.stander@example.test', (string) $teams->getContent());
    }

    #[Test]
    public function the_box_on_a_ticket_still_shows_who_has_it_when_they_are_no_longer_an_agent_and_a_team_shows_who_is_still_on_it(): void
    {
        $former = User::factory()->create(['nickname' => 'Former Agent']);
        $ticket = $this->ticket(['assigned_to' => $former->id]);
        $team = SupportTeam::create(['name' => 'Alpha']);
        $former->supportTeams()->attach($team->id);

        $view = $this->actingAs($this->admin)->get(route('acp.support.tickets.show', $ticket));
        $this->assertEqualsCanonicalizing([...$this->agentIds(), $former->id], $this->idsOf($view, 'assignableAgents'));

        $edit = $this->actingAs($this->admin)->get(route('acp.support.tickets.edit', $ticket));
        $this->assertEqualsCanonicalizing([...$this->agentIds(), $former->id], $this->idsOf($edit, 'agents'));

        // To be taken off the team, they have to be on the page; they are not among those who can be put on one.
        $teams = $this->actingAs($this->admin)->get(route('acp.support.teams.index'));
        $this->assertEqualsCanonicalizing([...$this->agentIds(), $former->id], $this->idsOf($teams, 'memberships'));
        $this->assertEqualsCanonicalizing($this->agentIds(), $this->idsOf($teams, 'agents'));

        // Another ticket is not about them.
        $other = $this->actingAs($this->admin)->get(route('acp.support.tickets.show', $this->ticket()));
        $this->assertEqualsCanonicalizing($this->agentIds(), $this->idsOf($other, 'assignableAgents'));
    }

    /**
     * Every way of writing a member's number that the `integer` rule takes and the database reads as that member, as the JSON literal that is
     * sent (a float cannot be sent any other way: `json_encode(12.0)` is `12`).
     *
     * @return array<string, array{Closure(int): string}>
     */
    public static function waysOfWritingAMembersNumber(): array
    {
        return [
            'a plus sign' => [fn (int $id) => '"+'.$id.'"'],
            'a number with a point' => [fn (int $id) => $id.'.0'],
            'a number with a space before it' => [fn (int $id) => '" '.$id.'"'],
            'a number with a space after it' => [fn (int $id) => '"'.$id.' "'],
            'a number with a line after it' => [fn (int $id) => '"'.$id.'\n"'],
        ];
    }

    private function putAssignee(string $route, SupportTicket $ticket, string $jsonLiteral): TestResponse
    {
        return $this->call('PUT', route($route, $ticket), [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], '{"assigned_to":'.$jsonLiteral.'}');
    }

    #[Test]
    #[DataProvider('waysOfWritingAMembersNumber')]
    public function a_member_is_not_given_a_ticket_by_writing_their_number_another_way(Closure $written): void
    {
        $ticket = $this->ticket();

        foreach (['acp.support.tickets.assign', 'acp.support.tickets.update'] as $route) {
            $this->actingAs($this->admin);

            foreach ([$this->member, $this->replier, $this->blogger] as $notAnAgent) {
                $this->putAssignee($route, $ticket, $written($notAnAgent->id))->assertStatus(422)->assertJsonValidationErrors('assigned_to');
                $this->assertNull($ticket->fresh()->assigned_to, $route);
            }

            // An agent is the one they are whichever way their number is written, and is kept as that number.
            foreach ([$this->adminAgent, $this->roleAgent, $this->directAgent] as $agent) {
                $this->putAssignee($route, $ticket, $written($agent->id))->assertRedirect();
                $this->assertSame($agent->id, $ticket->fresh()->assigned_to, $route);
            }

            $ticket->forceFill(['assigned_to' => null])->save();
        }
    }

    #[Test]
    public function true_is_the_member_with_the_number_one_to_the_integer_rule_and_is_checked_as_that_member(): void
    {
        // The member with the number 1 is nobody who can open tickets, and the one who gives the ticket is somebody else. (Not "the first member
        // made": SQLite starts every test at 1, but MySQL and PostgreSQL go on counting from the tests before.)
        $one = User::query()->find(1) ?? User::factory()->create(['id' => 1]);
        $one->syncRoles([]);
        $one->syncPermissions([]);
        $this->assertFalse(SupportAgents::is(1));

        $actor = User::factory()->create();
        $actor->assignRole('admin');
        $ticket = $this->ticket();
        $this->actingAs($actor);

        foreach (['acp.support.tickets.assign', 'acp.support.tickets.update'] as $route) {
            $this->putAssignee($route, $ticket, 'true')->assertStatus(422)->assertJsonValidationErrors('assigned_to');
            $this->assertNull($ticket->fresh()->assigned_to, $route);
        }

        // Written as the number, they are refused the same.
        $this->putAssignee('acp.support.tickets.assign', $ticket, '1')->assertStatus(422)->assertJsonValidationErrors('assigned_to');

        // And as an agent they are whom they are.
        $one->assignRole('admin');
        $this->putAssignee('acp.support.tickets.assign', $ticket, 'true')->assertRedirect();
        $this->assertSame(1, $ticket->fresh()->assigned_to);
    }

    #[Test]
    public function a_team_is_made_of_agents_and_nobody_else_and_keeps_those_it_has(): void
    {
        $refused = __('forms.support.not_an_agent');
        $this->actingAs($this->admin);

        // A new team: every one of them has to be an agent, and the whole list is refused if one is not, under the name of the field.
        foreach ([[$this->member->id], [$this->roleAgent->id, $this->member->id], ['+'.$this->member->id], [$this->replier->id]] as $memberIds) {
            $this->post(route('acp.support.teams.store'), ['name' => 'Alpha', 'member_ids' => $memberIds])->assertSessionHasErrors(['member_ids' => $refused]);
            $this->assertSame(0, SupportTeam::query()->count());
        }

        $this->post(route('acp.support.teams.store'), ['name' => 'Alpha', 'member_ids' => [$this->roleAgent->id, $this->directAgent->id]])->assertSessionHasNoErrors();
        $team = SupportTeam::query()->sole();
        $this->assertEqualsCanonicalizing([$this->roleAgent->id, $this->directAgent->id], $team->members()->pluck('users.id')->all());

        // Nor can somebody who is not one be added by editing it.
        foreach ([$this->member->id, '+'.$this->member->id, $this->replier->id] as $notAnAgent) {
            $this->put(route('acp.support.teams.update', $team), ['name' => 'Alpha', 'member_ids' => [$this->roleAgent->id, $this->directAgent->id, $notAnAgent]])
                ->assertSessionHasErrors(['member_ids' => $refused]);
            $this->assertEqualsCanonicalizing([$this->roleAgent->id, $this->directAgent->id], $team->members()->pluck('users.id')->all());
        }

        // One of them stops being an agent. The edit page sends the members back with every save, so the team keeps them...
        $this->roleAgent->removeRole('editor');
        $this->put(route('acp.support.teams.update', $team), ['name' => 'Alpha again', 'member_ids' => [$this->roleAgent->id, $this->directAgent->id, $this->adminAgent->id]])
            ->assertSessionHasNoErrors();
        $this->assertSame('Alpha again', $team->fresh()->name);
        $this->assertEqualsCanonicalizing([$this->roleAgent->id, $this->directAgent->id, $this->adminAgent->id], $team->members()->pluck('users.id')->all());

        // ...and they can be taken off.
        $this->put(route('acp.support.teams.update', $team), ['name' => 'Alpha again', 'member_ids' => [$this->directAgent->id, $this->adminAgent->id]])->assertSessionHasNoErrors();
        $this->assertEqualsCanonicalizing([$this->directAgent->id, $this->adminAgent->id], $team->members()->pluck('users.id')->all());

        // Somebody who has been taken off is not one to put back. Another team that never had them is not one they can be put on either.
        $this->put(route('acp.support.teams.update', $team), ['name' => 'Alpha again', 'member_ids' => [$this->directAgent->id, $this->roleAgent->id]])
            ->assertSessionHasErrors(['member_ids' => $refused]);
        $this->assertEqualsCanonicalizing([$this->directAgent->id, $this->adminAgent->id], $team->members()->pluck('users.id')->all());

        $other = SupportTeam::query()->create(['name' => 'Beta']);
        $this->put(route('acp.support.teams.update', $other), ['name' => 'Beta', 'member_ids' => [$this->roleAgent->id]])->assertSessionHasErrors(['member_ids' => $refused]);
        $this->assertSame(0, $other->members()->count());
    }
}
