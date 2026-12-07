<?php

namespace Tests\Feature\Admin;

use App\Models\Poll;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * A form that is a list (the options of a poll, the features of a plan) is checked item by item, and an error comes back under the key of
 * the item that failed: `options.1.label`, `features.2`. The pages read those keys (docs/development.md, "Errors under a list"); these
 * tests are the other half, that the server names the item in words a person can act on, and not as the key with dots in it.
 */
class ListFieldErrorsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('admin'));
        $this->actingAs($admin);
    }

    /** @return array<string, mixed> */
    private function poll(array $options): array
    {
        return ['title' => 'Which colour?', 'status' => 'draft', 'options' => $options];
    }

    /** @return array<string, mixed> */
    private function plan(array $features): array
    {
        return [
            'name' => 'Pro',
            'slug' => 'pro',
            'stripe_price_id' => 'price_pro',
            'interval' => 'month',
            'price' => 2999,
            'currency' => 'usd',
            'features' => $features,
            'is_active' => true,
        ];
    }

    #[Test]
    public function a_poll_option_left_blank_is_named_by_its_place_in_the_list(): void
    {
        $this->post(route('acp.polls.store'), $this->poll([['label' => 'Red'], ['label' => ''], ['label' => 'Blue']]))
            ->assertSessionHasErrors(['options.1.label' => 'Option 2 needs a label. Fill it in or remove it.']);

        $this->assertSame(0, Poll::query()->count(), 'nothing is saved while an option is blank');
    }

    #[Test]
    public function a_poll_option_that_is_too_long_is_named_by_its_place_in_the_list(): void
    {
        $this->post(route('acp.polls.store'), $this->poll([['label' => 'Red'], ['label' => 'Blue'], ['label' => str_repeat('x', 256)]]))
            ->assertSessionHasErrors(['options.2.label' => 'Option 3 is longer than 255 characters.']);
    }

    #[Test]
    public function the_options_of_a_poll_that_is_changed_are_named_the_same_way(): void
    {
        $this->post(route('acp.polls.store'), $this->poll([['label' => 'Red'], ['label' => 'Blue']]))->assertSessionHasNoErrors();
        $poll = Poll::query()->firstOrFail();

        $options = $poll->options()->orderBy('id')->get(['id', 'label'])->toArray();
        $options[1]['label'] = '';

        $this->put(route('acp.polls.update', $poll), $this->poll($options))
            ->assertSessionHasErrors(['options.1.label' => 'Option 2 needs a label. Fill it in or remove it.']);

        $this->assertSame(['Red', 'Blue'], $poll->options()->orderBy('id')->pluck('label')->all(), 'the saved options are as they were');
    }

    #[Test]
    public function a_plan_feature_that_is_too_long_is_refused_in_words(): void
    {
        $this->post(route('acp.billing.plans.store'), $this->plan(['Unlimited projects', 'Priority support', str_repeat('y', 256)]))
            ->assertSessionHasErrors(['features.2' => 'Each feature can be 255 characters at most.']);

        $this->assertSame(0, SubscriptionPlan::query()->count());
    }
}
