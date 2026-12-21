<?php

namespace Tests\Feature\Settings;

use App\Models\DataExport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Two settings forms took any number of requests. A copy of a member's data is a job that reads everything they have and writes a
 * zip that is kept until it runs out, and only one at a time was refused, so a script could ask again as soon as each one was done.
 * The address book took any number of new addresses.
 */
class SettingsWritesAreLimitedTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_member_can_ask_for_a_copy_of_their_data_three_times_an_hour(): void
    {
        Queue::fake();

        $member = User::factory()->create();

        for ($request = 1; $request <= 3; $request++) {
            $this->actingAs($member)->post(route('privacy.exports.store'))
                ->assertRedirect(route('privacy.index'))
                ->assertSessionHasNoErrors();

            // Each one done before the next, so the "one at a time" rule is not what stops the fourth.
            DataExport::query()->where('user_id', $member->id)->update(['status' => DataExport::STATUS_COMPLETED]);
        }

        $this->actingAs($member)->post(route('privacy.exports.store'))->assertStatus(429);
        $this->assertSame(3, DataExport::query()->where('user_id', $member->id)->count());

        // An hour later it can ask again.
        $this->travel(61)->minutes();

        $this->actingAs($member)->post(route('privacy.exports.store'))->assertRedirect(route('privacy.index'));
        $this->assertSame(4, DataExport::query()->where('user_id', $member->id)->count());
    }

    #[Test]
    public function the_limit_is_each_members_own(): void
    {
        Queue::fake();

        $first = User::factory()->create();
        $second = User::factory()->create();

        for ($request = 1; $request <= 3; $request++) {
            $this->actingAs($first)->post(route('privacy.exports.store'));
            DataExport::query()->where('user_id', $first->id)->update(['status' => DataExport::STATUS_COMPLETED]);
        }

        $this->actingAs($second)->post(route('privacy.exports.store'))->assertRedirect(route('privacy.index'));
    }

    #[Test]
    public function the_address_book_is_throttled(): void
    {
        foreach (['settings.addresses.store', 'settings.addresses.update', 'settings.addresses.default', 'settings.addresses.destroy'] as $name) {
            $this->assertContains('throttle:interactions', app('router')->getRoutes()->getByName($name)->gatherMiddleware(), "{$name} has no limit.");
        }
    }
}
