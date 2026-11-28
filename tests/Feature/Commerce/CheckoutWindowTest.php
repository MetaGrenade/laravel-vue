<?php

namespace Tests\Feature\Commerce;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Payments\Data\CheckoutContext;
use App\Payments\PaymentManager;
use App\Support\Commerce\PendingOrderExpirer;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\InteractsWithCommerce;
use Tests\TestCase;

/**
 * `COMMERCE_PAYMENT_WINDOW` and what Stripe takes.
 *
 * Stripe's API reference: a Checkout Session may expire "anywhere from 30 minutes to 24 hours after Checkout Session creation". The shop
 * asks for an expiry inside that, a minute from each end, whatever the setting says, and holds the stock until that moment.
 */
class CheckoutWindowTest extends TestCase
{
    use InteractsWithCommerce;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpCommerce();
        Notification::fake();
        $this->freezeSecond();
    }

    /**
     * @return array<string, array{int, int}> the setting, and the minutes Stripe is asked for
     */
    public static function windows(): array
    {
        return [
            'the shortest the setting allows' => [30, 31],
            'a minute more' => [31, 31],
            'two minutes more' => [32, 32],
            'the default' => [60, 60],
            'a minute under the most' => [1438, 1438],
            'the most asked for' => [1439, 1439],
            'a day' => [1440, 1439],
            'two days' => [2880, 1439],
            'past what the database keeps' => [99999999, 1439],
            'more than date arithmetic takes' => [PHP_INT_MAX, 1439],
        ];
    }

    #[Test]
    #[DataProvider('windows')]
    public function stripe_is_asked_for_an_expiry_it_takes_and_the_order_is_held_until_then(int $window, int $minutes): void
    {
        config(['commerce.checkout.payment_window_minutes' => $window]);

        [$order, $payment] = $this->placeOrder();

        $ends = now()->addMinutes($minutes)->getTimestamp();

        $this->assertSame($ends, $this->stripe->lastCreatedParams()['expires_at'], 'what Stripe is asked for');
        $this->assertSame($ends, $order->expires_at->getTimestamp(), 'how long the stock is held');
        $this->assertSame($ends, $payment->expires_at->getTimestamp(), 'what the payment says');
        $this->assertSame(OrderStatus::Pending, $order->status);
    }

    #[Test]
    public function a_long_window_ends_when_the_checkout_does(): void
    {
        config(['commerce.checkout.payment_window_minutes' => 2880]);

        [$order] = $this->placeOrder();

        $expirer = app(PendingOrderExpirer::class);

        $this->travel(1438)->minutes();
        $this->assertSame([], $expirer->dueOrderIds(0, 10));

        $this->travel(1)->minutes();
        $this->assertSame([$order->id], $expirer->dueOrderIds(0, 10), 'nobody can pay it any more, so it is not left holding stock');
    }

    /**
     * @return array<string, array{int}>
     */
    public static function windowsToRepeat(): array
    {
        return ['too short for Stripe' => [30], 'the default' => [60], 'too long for Stripe' => [2880]];
    }

    /** A second request for the same checkout (a double click) reaches Stripe before the first has been recorded. */
    #[Test]
    #[DataProvider('windowsToRepeat')]
    public function asking_again_for_the_same_order_asks_stripe_for_the_same_thing(int $window): void
    {
        config(['commerce.checkout.payment_window_minutes' => $window]);

        [$order, $payment] = $this->placeOrder();
        $first = $this->stripe->lastCreatedParams();

        $this->travel(40)->seconds();

        // As the second request has it: the order as it was placed, before the first one's answer.
        $order->forceFill(['expires_at' => $order->placed_at->copy()->addMinutes($window)]);

        // The fake refuses an idempotency key that comes back with other parameters, as Stripe does.
        $again = app(PaymentManager::class)->provider('stripe')->startCheckout($order, new CheckoutContext(
            successUrl: $first['success_url'],
            cancelUrl: $first['cancel_url'],
            expiresAt: $order->expires_at,
        ));

        $this->assertSame($payment->provider_reference, $again->reference);
    }

    #[Test]
    public function an_order_that_ended_while_stripe_was_answering_is_given_no_expiry_back(): void
    {
        config(['commerce.checkout.payment_window_minutes' => 2880]);

        $this->stripe->whileCreating = function (): void {
            Order::query()->update(['status' => OrderStatus::Cancelled->value, 'expires_at' => null]);
        };

        [$order] = $this->placeOrder();

        $this->assertSame(OrderStatus::Cancelled, $order->status);
        $this->assertNull($order->expires_at);
    }

    /**
     * @return array<string, array{int}>
     */
    public static function windowsPastAnyDate(): array
    {
        return ['about 190 years' => [99999999], 'more than date arithmetic takes' => [PHP_INT_MAX]];
    }

    #[Test]
    #[DataProvider('windowsPastAnyDate')]
    public function no_window_puts_a_date_the_database_cannot_keep_into_a_query(int $window): void
    {
        config(['commerce.checkout.payment_window_minutes' => $window]);

        // What the order is placed with, before the provider says when its checkout ends.
        $placed = null;
        $this->stripe->whileCreating = function () use (&$placed): void {
            $placed = Order::query()->sole()->expires_at?->format('Y-m-d H:i:s');
        };

        $years = [];
        DB::listen(function (QueryExecuted $query) use (&$years): void {
            if (! str_contains($query->sql, 'orders')) {
                return;
            }

            foreach (DB::connection()->prepareBindings($query->bindings) as $binding) {
                if (is_string($binding) && preg_match('/^[+-]?(\d{4,})-\d\d-\d\d /', $binding, $found)) {
                    $years[] = (int) $found[1];
                }
            }
        });

        $this->placeOrder();

        $this->assertSame('2037-12-31 23:59:59', $placed);
        $this->assertNotEmpty($years);
        $this->assertLessThanOrEqual(2037, max($years));
    }
}
