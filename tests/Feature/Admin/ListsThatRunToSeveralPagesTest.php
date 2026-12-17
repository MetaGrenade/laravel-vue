<?php

namespace Tests\Feature\Admin;

use App\Models\BillingInvoice;
use App\Models\BillingWebhookCall;
use App\Models\DataErasureRequest;
use App\Models\DataExport;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * The invoices, webhook calls and trust and safety lists were handed to their page as Laravel's own paginator, with
 * `current_page` and `total` at the top. Each page works out its pager from a `meta` object (the one every other list
 * sends), found none, and took the page it was given for the whole list: a staff member never saw a second page.
 */
class ListsThatRunToSeveralPagesTest extends TestCase
{
    use RefreshDatabase;

    private function staff(string ...$permissions): User
    {
        $this->seed(RolePermissionSeeder::class);

        $user = User::factory()->create();
        $user->assignRole('moderator');
        $user->givePermissionTo($permissions);

        return $user;
    }

    public function test_the_invoice_list_says_how_many_pages_it_has(): void
    {
        $staff = $this->staff('billing.acp.view');
        BillingInvoice::factory()->count(27)->create();

        $this->actingAs($staff)->get(route('acp.billing.invoices.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('acp/BillingInvoices')
                ->has('invoices.data', 25)
                ->where('invoices.meta.total', 27)
                ->where('invoices.meta.per_page', 25)
                ->where('invoices.meta.current_page', 1)
                ->where('invoices.meta.last_page', 2)
                ->where('invoices.meta.from', 1)
                ->where('invoices.meta.to', 25)
                ->where('invoices.links.prev', null)
                ->whereNot('invoices.links.next', null)
            );
    }

    public function test_the_second_page_of_invoices_holds_the_rest(): void
    {
        $staff = $this->staff('billing.acp.view');
        BillingInvoice::factory()->count(27)->create();

        $this->actingAs($staff)->get(route('acp.billing.invoices.index', ['page' => 2]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('invoices.data', 2)
                ->where('invoices.meta.current_page', 2)
                ->where('invoices.meta.from', 26)
                ->where('invoices.meta.to', 27)
                ->where('invoices.links.next', null)
                ->whereNot('invoices.links.prev', null)
            );
    }

    public function test_the_links_between_invoice_pages_keep_the_filters(): void
    {
        $staff = $this->staff('billing.acp.view');
        BillingInvoice::factory()->count(27)->create(['status' => 'paid']);

        $this->actingAs($staff)->get(route('acp.billing.invoices.index', ['status' => 'paid']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('invoices.meta.total', 27)
                ->where('invoices.links.next', fn ($url) => str_contains((string) $url, 'status=paid') && str_contains((string) $url, 'page=2'))
            );
    }

    public function test_the_webhook_call_list_says_how_many_pages_it_has(): void
    {
        $staff = $this->staff('billing.acp.view');
        BillingWebhookCall::factory()->count(12)->create();

        $this->actingAs($staff)->get(route('acp.billing.webhooks.index', ['per_page' => 5, 'page' => 3]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('acp/BillingWebhookCalls')
                ->has('calls.data', 2)
                ->where('calls.meta.total', 12)
                ->where('calls.meta.per_page', 5)
                ->where('calls.meta.current_page', 3)
                ->where('calls.meta.last_page', 3)
                ->where('calls.links.next', null)
                ->whereNot('calls.links.prev', null)
                ->where('filters.per_page', 5)
            );
    }

    public function test_the_links_between_webhook_call_pages_keep_the_page_size(): void
    {
        $staff = $this->staff('billing.acp.view');
        BillingWebhookCall::factory()->count(12)->create();

        $this->actingAs($staff)->get(route('acp.billing.webhooks.index', ['per_page' => 5]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('calls.links.next', fn ($url) => str_contains((string) $url, 'per_page=5') && str_contains((string) $url, 'page=2'))
            );
    }

    public function test_the_trust_and_safety_lists_each_say_how_many_pages_they_have(): void
    {
        $staff = $this->staff('trust_safety.acp.view');
        DataExport::factory()->count(7)->create();
        DataErasureRequest::factory()->count(12)->create();

        $this->actingAs($staff)->get(route('acp.trust-safety.index', ['per_page' => 5]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('acp/TrustSafety')
                ->has('exports.data', 5)
                ->where('exports.meta.total', 7)
                ->where('exports.meta.last_page', 2)
                ->where('exports.meta.current_page', 1)
                ->where('exports.links.prev', null)
                ->whereNot('exports.links.next', null)
                ->has('erasureRequests.data', 5)
                ->where('erasureRequests.meta.total', 12)
                ->where('erasureRequests.meta.last_page', 3)
                ->where('erasureRequests.meta.current_page', 1)
            );
    }

    public function test_the_two_trust_and_safety_lists_turn_their_pages_on_their_own(): void
    {
        $staff = $this->staff('trust_safety.acp.view');
        DataExport::factory()->count(7)->create();
        DataErasureRequest::factory()->count(12)->create();

        $this->actingAs($staff)->get(route('acp.trust-safety.index', ['per_page' => 5, 'export_page' => 2, 'erasure_page' => 3]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('exports.data', 2)
                ->where('exports.meta.current_page', 2)
                ->where('exports.links.next', null)
                ->has('erasureRequests.data', 2)
                ->where('erasureRequests.meta.current_page', 3)
                ->where('erasureRequests.links.next', null)
            );
    }

    public function test_a_list_with_nothing_in_it_still_has_one_page(): void
    {
        $staff = $this->staff('billing.acp.view', 'trust_safety.acp.view');

        $this->actingAs($staff)->get(route('acp.billing.invoices.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('invoices.data', 0)
                ->where('invoices.meta.total', 0)
                ->where('invoices.meta.last_page', 1)
                ->where('invoices.meta.from', null)
            );

        $this->actingAs($staff)->get(route('acp.trust-safety.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('exports.data', 0)
                ->where('exports.meta.last_page', 1)
                ->has('erasureRequests.data', 0)
                ->where('erasureRequests.meta.last_page', 1)
            );
    }
}
