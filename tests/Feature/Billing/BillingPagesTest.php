<?php

namespace Tests\Feature\Billing;

use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Support\Billing\SubscriptionManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Cashier\Subscription;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Stripe\ApiRequestor;
use Stripe\HttpClient\CurlClient;
use Tests\Support\RoutedStripeHttpClient;
use Tests\TestCase;

/**
 * What the billing pages show of a subscription, its invoices and its cards. Stripe's HTTP layer is replaced by one that answers by
 * route and knows nothing else, so a call the page makes that the test did not expect fails it (the key in .env is a real one).
 */
class BillingPagesTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private RoutedStripeHttpClient $stripe;

    protected function setUp(): void
    {
        parent::setUp();

        config(['cashier.secret' => 'sk_test_fake']);

        $this->user = User::factory()->create(['stripe_id' => 'cus_pages1']);
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(CurlClient::instance());

        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $routes
     */
    private function stripeKnows(array $routes): void
    {
        ApiRequestor::setHttpClient($this->stripe = new RoutedStripeHttpClient($routes));
    }

    private function subscribe(string $type = 'default'): Subscription
    {
        return Subscription::create([
            'user_id' => $this->user->id,
            'type' => $type,
            'stripe_id' => 'sub_pages1',
            'stripe_status' => 'active',
            'stripe_price' => 'price_pages',
            'quantity' => 1,
        ]);
    }

    #[Test]
    public function the_billing_page_names_the_subscription_by_the_name_the_site_gave_it(): void
    {
        $this->stripeKnows([]);
        $this->subscribe();

        $this->actingAs($this->user)->get(route('settings.billing.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('settings/Billing')
                ->where('subscription.name', 'default')
                ->where('subscription.stripe_status', 'active'));
    }

    #[Test]
    public function a_site_that_names_its_subscription_otherwise_sees_that_name(): void
    {
        $this->stripeKnows([]);
        config(['billing.subscription_name' => 'membership']);
        $this->subscribe('membership');

        $this->actingAs($this->user)->get(route('settings.billing.index'))
            ->assertInertia(fn (Assert $page) => $page->where('subscription.name', 'membership'));
    }

    #[Test]
    public function starting_a_subscription_answers_with_its_name_from_the_billing_page_and_from_the_pricing_page(): void
    {
        $this->stripeKnows([]);
        $plan = SubscriptionPlan::factory()->create();
        $subscription = $this->subscribe();

        $manager = Mockery::mock(SubscriptionManager::class);
        $manager->shouldReceive('create')->twice()->andReturn($subscription);
        $this->app->instance(SubscriptionManager::class, $manager);

        $body = ['plan_id' => $plan->id, 'payment_method' => 'pm_test'];

        foreach (['settings.billing.subscribe', 'pricing.subscribe'] as $route) {
            $this->actingAs($this->user)->postJson(route($route), $body)
                ->assertOk()
                ->assertJsonPath('status', 'success')
                ->assertJsonPath('subscription.name', 'default')
                ->assertJsonPath('subscription.stripe_id', 'sub_pages1');
        }
    }

    #[Test]
    public function the_invoices_page_lists_what_stripe_says_of_each_invoice(): void
    {
        $this->stripeKnows(['GET /v1/invoices' => ['object' => 'list', 'has_more' => false, 'data' => [
            ['id' => 'in_1', 'object' => 'invoice', 'number' => 'ABC-0001', 'status' => 'paid', 'total' => 2900, 'currency' => 'usd', 'created' => 1_760_000_000, 'customer' => 'cus_pages1'],
            ['id' => 'in_2', 'object' => 'invoice', 'number' => null, 'status' => 'open', 'total' => 1250, 'currency' => 'eur', 'created' => 1_760_100_000, 'customer' => 'cus_pages1'],
        ]]]);

        $this->actingAs($this->user)->get(route('settings.billing.invoices.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('settings/Invoices')
                ->has('invoices', 2)
                ->has('invoices.0', fn (Assert $invoice) => $invoice
                    ->where('id', 'in_1')
                    ->where('number', 'ABC-0001')
                    ->where('status', 'paid')
                    ->where('total', 2900)
                    ->where('currency', 'usd')
                    ->whereType('created_at', 'string')
                    ->whereType('paid_at', 'string'))
                ->has('invoices.1', fn (Assert $invoice) => $invoice
                    ->where('id', 'in_2')
                    ->where('number', 'in_2')
                    ->where('status', 'open')
                    ->where('total', 1250)
                    ->where('currency', 'eur')
                    ->where('paid_at', null)
                    ->etc()));
    }

    #[Test]
    public function the_cards_page_lists_each_card_and_which_one_is_the_default(): void
    {
        $visa = ['id' => 'pm_visa', 'object' => 'payment_method', 'type' => 'card', 'customer' => 'cus_pages1', 'card' => ['brand' => 'visa', 'last4' => '4242', 'exp_month' => 12, 'exp_year' => 2031]];
        $amex = ['id' => 'pm_amex', 'object' => 'payment_method', 'type' => 'card', 'customer' => 'cus_pages1', 'card' => ['brand' => 'amex', 'last4' => '0005', 'exp_month' => 3, 'exp_year' => 2029]];

        $this->stripeKnows([
            'GET /v1/payment_methods' => ['object' => 'list', 'has_more' => false, 'data' => [$visa, $amex]],
            'GET /v1/customers/cus_pages1' => ['id' => 'cus_pages1', 'object' => 'customer', 'invoice_settings' => ['default_payment_method' => $amex]],
        ]);

        $this->actingAs($this->user)->get(route('settings.billing.payment-methods.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('settings/PaymentMethods')
                ->where('default_payment_method', 'pm_amex')
                ->has('payment_methods', 2)
                ->has('payment_methods.0', fn (Assert $card) => $card
                    ->where('id', 'pm_visa')
                    ->where('type', 'card')
                    ->where('brand', 'visa')
                    ->where('last_four', '4242')
                    ->where('exp_month', 12)
                    ->where('exp_year', 2031))
                ->has('payment_methods.1', fn (Assert $card) => $card
                    ->where('id', 'pm_amex')
                    ->where('brand', 'amex')
                    ->where('last_four', '0005')
                    ->where('exp_month', 3)
                    ->where('exp_year', 2029)
                    ->etc()));
    }
}
