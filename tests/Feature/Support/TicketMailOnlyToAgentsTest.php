<?php

namespace Tests\Feature\Support;

use App\Models\SupportTeam;
use App\Models\SupportTicket;
use App\Models\User;
use App\Models\UserNotificationSetting;
use App\Notifications\TicketReplied;
use App\Notifications\TicketStatusUpdated;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Who is told about a ticket: its owner, and the agent it is given to and the members of the teams (App\Support\SupportTicketNotificationDispatcher).
 *
 * The last two get an excerpt of every reply from the member who wrote to the desk, and a link into the admin area. Only agents can be
 * chosen now (SupportAgentsTest), but a ticket given to somebody before that, or to an agent who has since lost the permission, or a team
 * with a member who is neither, went on telling a person who can no longer open the ticket. An agent is who SupportAgents says: an
 * administrator, or whoever holds `support.acp.view`, through a role or on their own, today.
 */
class TicketMailOnlyToAgentsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('admin');
        Role::findOrCreate('editor')->givePermissionTo(Permission::findOrCreate('support.acp.view'));

        foreach (['view', 'status', 'edit'] as $ability) {
            Permission::findOrCreate('support.acp.'.$ability);
        }

        Notification::fake();
    }

    /** A member who would be told about everything (every channel on, team updates on): only what they can do decides. */
    private function member(): User
    {
        $member = User::factory()->create(['email_verified_at' => now()]);

        UserNotificationSetting::query()->create([
            'user_id' => $member->id,
            'category' => 'support',
            'channel_mail' => true,
            'channel_push' => true,
            'channel_database' => true,
            'team_notifications' => true,
        ]);

        return $member;
    }

    private function ticketFor(User $owner, array $attributes = []): SupportTicket
    {
        $ticket = SupportTicket::create([
            'user_id' => $owner->id,
            'subject' => 'The checkout fails',
            'body' => 'It fails on the last step.',
            'priority' => 'high',
            ...$attributes,
        ]);

        $ticket->messages()->create(['user_id' => $owner->id, 'body' => 'It fails on the last step.']);

        return $ticket;
    }

    /** The member who wrote to the desk writes again. */
    private function ownerReplies(User $owner, SupportTicket $ticket): void
    {
        $this->actingAs($owner)
            ->post(route('support.tickets.messages.store', $ticket), ['body' => 'Any news on this?'])
            ->assertRedirect(route('support.tickets.show', $ticket));
    }

    private function told(User $user, string $class = TicketReplied::class): bool
    {
        return Notification::sent($user, $class)->isNotEmpty();
    }

    #[Test]
    public function an_assignee_who_is_an_ordinary_member_is_not_told_about_a_reply(): void
    {
        $owner = $this->member();
        $assignee = $this->member();

        $this->ownerReplies($owner, $this->ticketFor($owner, ['assigned_to' => $assignee->id]));

        $this->assertTrue($this->told($owner), 'The member who wrote to the desk was not told.');
        $this->assertFalse($this->told($assignee), 'An ordinary member was mailed what the member wrote to the desk.');
    }

    #[Test]
    public function an_assignee_who_has_lost_the_permission_is_not_told_any_more(): void
    {
        $owner = $this->member();
        $assignee = $this->member()->givePermissionTo('support.acp.view');
        $ticket = $this->ticketFor($owner, ['assigned_to' => $assignee->id]);

        $this->ownerReplies($owner, $ticket);
        $this->assertTrue($this->told($assignee), 'The agent the ticket was given to was not told while they could open it.');

        Notification::fake();
        $assignee->revokePermissionTo('support.acp.view');

        $this->ownerReplies($owner, $ticket);
        $this->assertFalse($this->told($assignee), 'The member the ticket was given to went on being told after they lost the permission.');
    }

    /**
     * @return array<string, array{Closure(User): User}>
     */
    public static function waysToBeAnAgent(): array
    {
        return [
            'the admin role' => [fn (User $user) => $user->assignRole('admin')],
            'a role that carries the permission' => [fn (User $user) => $user->assignRole('editor')],
            'the permission on their own' => [fn (User $user) => $user->givePermissionTo('support.acp.view')],
        ];
    }

    #[Test]
    #[DataProvider('waysToBeAnAgent')]
    public function an_assignee_is_told_however_they_became_an_agent(Closure $makeAgent): void
    {
        $owner = $this->member();
        $assignee = $makeAgent($this->member());

        $this->ownerReplies($owner, $this->ticketFor($owner, ['assigned_to' => $assignee->id]));

        $this->assertTrue($this->told($assignee));
    }

    #[Test]
    public function the_members_of_a_tickets_team_are_told_only_if_they_are_agents(): void
    {
        $owner = $this->member();
        $agent = $this->member()->givePermissionTo('support.acp.view');
        $bystander = $this->member();
        $team = SupportTeam::create(['name' => 'Desk']);
        $team->members()->sync([$agent->id, $bystander->id]);

        $this->ownerReplies($owner, $this->ticketFor($owner, ['support_team_id' => $team->id]));

        $this->assertTrue($this->told($agent), 'An agent on the ticket\'s team was not told.');
        $this->assertFalse($this->told($bystander), 'A member of the ticket\'s team who cannot open tickets was mailed a reply.');
    }

    #[Test]
    public function the_teammates_of_the_assignee_are_told_only_if_they_are_agents(): void
    {
        $owner = $this->member();
        $assignee = $this->member()->givePermissionTo('support.acp.view');
        $agentMate = $this->member()->assignRole('editor');
        $memberMate = $this->member();
        $team = SupportTeam::create(['name' => 'Night shift']);
        $team->members()->sync([$assignee->id, $agentMate->id, $memberMate->id]);

        $this->ownerReplies($owner, $this->ticketFor($owner, ['assigned_to' => $assignee->id]));

        $this->assertTrue($this->told($assignee));
        $this->assertTrue($this->told($agentMate), 'A teammate of the assignee who is an agent was not told.');
        $this->assertFalse($this->told($memberMate), 'A teammate of the assignee who cannot open tickets was mailed a reply.');
    }

    #[Test]
    public function the_member_who_wrote_to_the_desk_is_told_even_when_the_ticket_is_given_to_themselves(): void
    {
        $owner = $this->member();
        $ticket = $this->ticketFor($owner, ['assigned_to' => $owner->id]);
        $team = SupportTeam::create(['name' => 'Desk']);
        $team->members()->sync([$owner->id]);
        $ticket->forceFill(['support_team_id' => $team->id])->save();
        $desk = $this->member()->assignRole('editor')->givePermissionTo(['support.acp.status', 'support.acp.edit']);

        $this->actingAs($desk)
            ->put(route('acp.support.tickets.status', $ticket), ['status' => 'open'])
            ->assertRedirect();

        $this->assertTrue($this->told($owner, TicketStatusUpdated::class), 'The member was not told about their own ticket.');
        $sent = Notification::sent($owner, TicketStatusUpdated::class);
        $this->assertSame('owner', $sent->first()->toArray($owner)['audience'], 'The member was told as a member of staff, not as the one who wrote to the desk.');
    }

    #[Test]
    public function a_status_change_from_the_admin_area_is_not_mailed_to_a_member_the_ticket_was_given_to(): void
    {
        $owner = $this->member();
        $assignee = $this->member();
        $desk = $this->member()->assignRole('editor')->givePermissionTo(['support.acp.status', 'support.acp.edit']);
        $ticket = $this->ticketFor($owner, ['assigned_to' => $assignee->id, 'status' => 'pending']);

        $this->actingAs($desk)
            ->put(route('acp.support.tickets.status', $ticket), ['status' => 'open'])
            ->assertRedirect();

        $this->assertTrue($this->told($owner, TicketStatusUpdated::class));
        $this->assertFalse($this->told($assignee, TicketStatusUpdated::class), 'A member who cannot open tickets was told a ticket changed status.');
    }

    #[Test]
    public function who_is_an_agent_is_asked_once_however_big_the_team(): void
    {
        $owner = $this->member();

        // One listener for the whole test (a second one would count into the same variable as the first).
        $asked = 0;
        DB::listen(function ($query) use (&$asked): void {
            if (str_contains($query->sql, 'model_has_roles') || str_contains($query->sql, 'model_has_permissions')) {
                $asked++;
            }
        });

        $counts = [];

        foreach ([2, 9] as $size) {
            $team = SupportTeam::create(['name' => "Team of {$size}"]);
            $team->members()->sync(collect(range(1, $size))->map(fn () => $this->member()->givePermissionTo('support.acp.view')->id)->all());
            $ticket = $this->ticketFor($owner, ['support_team_id' => $team->id]);

            // The first request fills the permission cache; the count that matters is the one after it.
            $this->ownerReplies($owner, $ticket);

            $before = $asked;
            $this->ownerReplies($owner, $ticket);
            $counts[$size] = $asked - $before;
        }

        $this->assertGreaterThan(0, $counts[2]);
        $this->assertSame($counts[2], $counts[9], 'Who is an agent was looked up once per member of the team.');
    }
}
