<?php

namespace Tests\Feature\Api;

use App\Models\Poll;
use App\Models\PollOption;
use App\Models\PollVote;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PollApiTest extends TestCase
{
    use RefreshDatabase;

    private function tokenHeaders(User $user): array
    {
        $token = $user->createToken('API Client')->plainTextToken;

        return [
            'Authorization' => 'Bearer '.$token,
            'Accept' => 'application/json',
        ];
    }

    public function test_it_lists_published_and_closed_polls(): void
    {
        Poll::factory()->published()->create(['title' => 'Published poll']);
        Poll::factory()->closed()->create(['title' => 'Closed poll']);
        Poll::factory()->create(['title' => 'Draft poll']);

        $response = $this->getJson('/api/v1/polls');

        $response->assertOk()
            ->assertJsonCount(2, 'polls')
            ->assertJsonFragment(['title' => 'Published poll'])
            ->assertJsonFragment(['title' => 'Closed poll'])
            ->assertJsonMissing(['title' => 'Draft poll']);
    }

    public function test_it_shows_poll_details(): void
    {
        $poll = Poll::factory()->published()->create();
        PollOption::factory()->count(2)->create(['poll_id' => $poll->id]);

        $this->getJson('/api/v1/polls/'.$poll->slug)
            ->assertOk()
            ->assertJsonPath('poll.id', $poll->id)
            ->assertJsonCount(2, 'poll.options');
    }

    public function test_single_choice_poll_prevents_second_vote(): void
    {
        $user = User::factory()->create();
        $poll = Poll::factory()->published()->create(['allow_multiple' => false]);
        $options = PollOption::factory()->count(2)->create(['poll_id' => $poll->id]);
        $headers = $this->tokenHeaders($user);

        $this->withHeaders($headers)
            ->postJson('/api/v1/polls/'.$poll->slug.'/vote', ['option_id' => $options[0]->id])
            ->assertOk();

        $this->withHeaders($headers)
            ->postJson('/api/v1/polls/'.$poll->slug.'/vote', ['option_id' => $options[1]->id])
            ->assertStatus(409);

        $this->assertSame(1, PollVote::query()->count());
    }

    public function test_multi_choice_poll_allows_multiple_options(): void
    {
        $user = User::factory()->create();
        $poll = Poll::factory()->published()->create(['allow_multiple' => true]);
        $options = PollOption::factory()->count(2)->create(['poll_id' => $poll->id]);
        $headers = $this->tokenHeaders($user);

        $this->withHeaders($headers)
            ->postJson('/api/v1/polls/'.$poll->slug.'/vote', ['option_id' => $options[0]->id])
            ->assertOk();

        $this->withHeaders($headers)
            ->postJson('/api/v1/polls/'.$poll->slug.'/vote', ['option_id' => $options[1]->id])
            ->assertOk();

        $this->withHeaders($headers)
            ->postJson('/api/v1/polls/'.$poll->slug.'/vote', ['option_id' => $options[0]->id])
            ->assertStatus(409);

        $this->assertSame(2, PollVote::query()->count());
    }

    public function test_a_multi_choice_poll_can_be_voted_in_for_every_option_and_each_is_counted(): void
    {
        $user = User::factory()->create();
        $poll = Poll::factory()->published()->create(['allow_multiple' => true]);
        $options = PollOption::factory()->count(4)->create(['poll_id' => $poll->id]);
        $headers = $this->tokenHeaders($user);

        foreach ($options as $option) {
            $this->withHeaders($headers)
                ->postJson('/api/v1/polls/'.$poll->slug.'/vote', ['option_id' => (string) $option->id])
                ->assertOk();
        }

        $this->withHeaders($headers)
            ->getJson('/api/v1/polls/'.$poll->slug)
            ->assertOk()
            ->assertJsonPath('poll.total_votes', 4)
            ->assertJsonPath('poll.user_vote_option_ids', $options->pluck('id')->all())
            ->assertJsonPath('poll.options.0.votes_count', 1);
    }

    public function test_an_option_of_another_poll_is_refused(): void
    {
        $poll = Poll::factory()->published()->create(['allow_multiple' => true]);
        PollOption::factory()->count(2)->create(['poll_id' => $poll->id]);
        $other = PollOption::factory()->create(['poll_id' => Poll::factory()->published()->create()->id]);

        $this->withHeaders($this->tokenHeaders(User::factory()->create()))
            ->postJson('/api/v1/polls/'.$poll->slug.'/vote', ['option_id' => $other->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors('option_id');

        $this->assertSame(0, PollVote::query()->count());
    }

    public function test_a_poll_that_is_closed_ended_or_not_started_is_not_open_for_voting(): void
    {
        $headers = $this->tokenHeaders(User::factory()->create());

        $polls = [
            Poll::factory()->closed()->create(),
            Poll::factory()->published()->create(['starts_at' => now()->subDays(5), 'ends_at' => now()->subHour()]),
            Poll::factory()->scheduled()->create(),
        ];

        foreach ($polls as $poll) {
            $option = PollOption::factory()->create(['poll_id' => $poll->id]);

            $this->withHeaders($headers)
                ->postJson('/api/v1/polls/'.$poll->slug.'/vote', ['option_id' => $option->id])
                ->assertStatus(422)
                ->assertJsonPath('message', 'This poll is not open for voting.');
        }

        $this->assertSame(0, PollVote::query()->count());
    }

    public function test_a_draft_poll_is_not_there_to_vote_in_just_as_it_is_not_there_to_read(): void
    {
        $headers = $this->tokenHeaders(User::factory()->create());
        $draft = Poll::factory()->create(['status' => 'draft']);
        $option = PollOption::factory()->create(['poll_id' => $draft->id]);

        $this->getJson('/api/v1/polls/'.$draft->slug)->assertNotFound();

        // A refusal that said "not open" would tell a member that a poll of that name exists.
        $this->withHeaders($headers)
            ->postJson('/api/v1/polls/'.$draft->slug.'/vote', ['option_id' => $option->id])
            ->assertNotFound();

        $this->assertSame(0, PollVote::query()->count());
    }
}
