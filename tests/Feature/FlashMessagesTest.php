<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * What a page is told to say (`redirect()->with('success', ...)`, shared as `flash`) goes with every answer, one for a part of a page too.
 * The browser keeps what the page was last told: a message left out of such an answer is still there when the answer arrives, and is said
 * again. What the browser does with it is in tests/e2e/smoke.spec.ts.
 */
class FlashMessagesTest extends TestCase
{
    use RefreshDatabase;

    private const PART_OF_THE_DASHBOARD = ['X-Inertia-Partial-Component' => 'Dashboard', 'X-Inertia-Partial-Data' => 'notifications'];

    public function test_a_part_of_a_page_says_there_is_nothing_to_say(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('dashboard'), self::PART_OF_THE_DASHBOARD)
            ->assertInertia(fn (Assert $page) => $page
                ->has('notifications')
                // A part was asked for, and a part was sent.
                ->missing('name')
                ->has('flash', 5)
                ->where('flash.success', null)
                ->where('flash.error', null)
                ->where('flash.warning', null)
                ->where('flash.info', null)
                ->where('flash.plain_text_token', null));
    }

    public function test_a_message_waiting_when_a_part_of_a_page_is_asked_for_goes_with_it(): void
    {
        $this->actingAs(User::factory()->create())
            ->withSession(['success' => 'Saved.'])
            ->get(route('dashboard'), self::PART_OF_THE_DASHBOARD)
            ->assertInertia(fn (Assert $page) => $page->missing('name')->where('flash.success', 'Saved.'));
    }
}
