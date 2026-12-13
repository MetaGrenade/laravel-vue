<?php

namespace Tests\Feature\Support;

use App\Models\SupportTicket;
use App\Models\SupportTicketMessage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A closed ticket has no reply form on its page. The server used to take a reply anyway, from the API or from a page left open in another
 * tab: a message on a ticket that stayed closed, which the people on it were mailed about.
 */
class ReplyToClosedTicketTest extends TestCase
{
    use RefreshDatabase;

    private function ticket(string $status, ?User $owner = null): SupportTicket
    {
        return SupportTicket::factory()->create([
            'user_id' => ($owner ?? User::factory()->create())->id,
            'status' => $status,
        ]);
    }

    #[Test]
    public function the_api_refuses_a_reply_to_a_closed_ticket_and_says_how_to_go_on(): void
    {
        $owner = User::factory()->create();
        $ticket = $this->ticket('closed', $owner);
        Sanctum::actingAs($owner, ['*']);

        $this->postJson("/api/v1/support/tickets/{$ticket->id}/messages", ['body' => 'Are you still there?'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['body' => 'This ticket is closed. Reopen it to reply.']);

        $this->assertSame(0, SupportTicketMessage::count());
        $this->assertSame('closed', $ticket->fresh()->status);
    }

    #[Test]
    public function the_page_refuses_it_too_and_keeps_what_was_typed(): void
    {
        $owner = User::factory()->create();
        $ticket = $this->ticket('closed', $owner);

        $this->actingAs($owner)
            ->from(route('support.tickets.show', $ticket))
            ->post(route('support.tickets.messages.store', $ticket), ['body' => 'Are you still there?'])
            ->assertRedirect(route('support.tickets.show', $ticket))
            ->assertSessionHasErrors(['body' => 'This ticket is closed. Reopen it to reply.']);

        $this->assertSame(0, SupportTicketMessage::count());
    }

    #[Test]
    #[DataProvider('statusesThatTakeAReply')]
    public function a_ticket_that_is_not_closed_takes_a_reply(string $status): void
    {
        $owner = User::factory()->create();
        $ticket = $this->ticket($status, $owner);
        Sanctum::actingAs($owner, ['*']);

        $this->postJson("/api/v1/support/tickets/{$ticket->id}/messages", ['body' => 'Here is more.'])->assertCreated();

        $this->assertSame(1, SupportTicketMessage::count());
        $this->assertSame($status, $ticket->fresh()->status);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function statusesThatTakeAReply(): array
    {
        return ['open' => ['open'], 'pending' => ['pending']];
    }

    #[Test]
    public function reopening_the_ticket_lets_the_member_reply_again(): void
    {
        $owner = User::factory()->create();
        $ticket = $this->ticket('closed', $owner);
        Sanctum::actingAs($owner, ['*']);

        $this->postJson("/api/v1/support/tickets/{$ticket->id}/messages", ['body' => 'Too soon.'])->assertUnprocessable();
        $this->patchJson("/api/v1/support/tickets/{$ticket->id}/reopen")->assertOk();
        $this->postJson("/api/v1/support/tickets/{$ticket->id}/messages", ['body' => 'Now it is open.'])->assertCreated();

        $this->assertSame(1, SupportTicketMessage::count());
    }

    #[Test]
    public function somebody_who_may_not_reply_is_still_told_so_before_anything_about_the_status(): void
    {
        $ticket = $this->ticket('closed');
        Sanctum::actingAs(User::factory()->create(), ['*']);

        $this->postJson("/api/v1/support/tickets/{$ticket->id}/messages", ['body' => 'Not my ticket.'])->assertForbidden();
    }
}
