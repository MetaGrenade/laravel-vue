<?php

namespace Tests\Feature\Commerce;

use App\Enums\OrderStatus;
use App\Models\GiftCard;
use App\Models\InventoryItem;
use App\Models\Order;
use App\Models\OrderEvent;
use App\Models\Payment;
use App\Models\Product;
use App\Payments\Stripe\CashierStripeGateway;
use App\Payments\Stripe\StripeGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Stripe\ApiRequestor;
use Stripe\Exception\InvalidRequestException;
use Stripe\HttpClient\CurlClient;
use Tests\Support\InteractsWithCommerce;
use Tests\Support\ScriptedStripeHttpClient;
use Tests\TestCase;

/**
 * Stripe takes no payment below a minimum that depends on the currency (and on what the account is paid out in). A gift card
 * or a code can leave less than that to pay, and the shopper has to be told, because trying again cannot work.
 */
class SmallestPaymentTest extends TestCase
{
    use InteractsWithCommerce;
    use RefreshDatabase;

    private const CODE = 'ABCD-EFGH-JKLM-NPQR';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpCommerce();
        Notification::fake();
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(CurlClient::instance());

        parent::tearDown();
    }

    private function cart(string $price): Product
    {
        $product = Product::factory()->priced($price)->stocked(10)->create();
        $this->cartWith($product);

        return $product;
    }

    private function giftCard(string $balance): GiftCard
    {
        $card = GiftCard::factory()->code(self::CODE)->worth($balance)->withHistory()->create();
        $this->post(route('shop.cart.gift-card.store'), ['gift_card' => self::CODE])->assertSessionHasNoErrors();

        return $card;
    }

    private function submit(array $data = []): TestResponse
    {
        return $this->from(route('shop.checkout'))->post(route('shop.checkout.store'), $this->checkoutPayload($data));
    }

    /**
     * What Stripe answers when there is less to pay than it will take.
     */
    private function stripeSaysTooSmall(): void
    {
        $this->stripe->failCreateWith = InvalidRequestException::factory(
            "The Checkout Session's total amount due must add up to at least $0.50 usd",
            400,
            stripeCode: 'amount_too_small',
        );
    }

    #[Test]
    public function a_gift_card_that_leaves_too_little_to_pay_says_what_to_do(): void
    {
        $this->cart('20.00');
        $card = $this->giftCard('19.80');
        $this->stripeSaysTooSmall();

        $this->submit()->assertRedirect(route('shop.checkout'))->assertSessionHasErrors([
            'payment' => 'There is 0.20 USD left to pay, which is less than the smallest payment we can take. Add something to your cart, or take the gift card off and use it on another order.',
        ]);

        // Nothing was kept: not the stock, not the card's money.
        $this->assertSame(OrderStatus::Cancelled, Order::sole()->status);
        $this->assertSame(0, Payment::count());
        $this->assertSame(10, InventoryItem::sole()->quantity);
        $this->assertSame('19.80', $card->fresh()->balance);
    }

    #[Test]
    public function the_order_history_says_why_it_was_cancelled(): void
    {
        $this->cart('0.20');
        $this->stripeSaysTooSmall();

        $this->submit();

        $this->assertSame(
            'Cancelled: the amount left to pay was below the smallest payment the provider takes',
            OrderEvent::query()->where('type', OrderEvent::CANCELLED)->sole()->message,
        );
    }

    #[Test]
    public function without_a_gift_card_the_advice_does_not_name_one(): void
    {
        $this->cart('0.20');
        $this->stripeSaysTooSmall();

        $this->submit()->assertRedirect(route('shop.checkout'))->assertSessionHasErrors([
            'payment' => 'There is 0.20 USD left to pay, which is less than the smallest payment we can take. Add something to your cart.',
        ]);
    }

    #[Test]
    public function taking_the_gift_card_off_lets_the_whole_order_be_paid(): void
    {
        $this->cart('20.00');
        $this->giftCard('19.80');
        $this->stripeSaysTooSmall();
        $this->submit();

        $this->delete(route('shop.cart.gift-card.destroy'));
        $this->stripe->failCreateWith = null;

        $this->submit()->assertRedirect('https://checkout.stripe.test/c/pay/cs_test_1');
    }

    #[Test]
    public function another_refusal_from_stripe_is_not_reported_as_too_small(): void
    {
        $this->cart('20.00');
        $this->stripe->failCreateWith = InvalidRequestException::factory('No such tax code', 400, stripeCode: 'resource_missing');

        $this->submit()
            ->assertSessionHas('error', 'We could not start the payment. Please try again in a moment.')
            ->assertSessionDoesntHaveErrors();
    }

    /**
     * The same through the real gateway and Stripe's own library, with only the network replaced.
     */
    #[Test]
    public function stripes_own_library_reports_the_refusal_the_same_way(): void
    {
        $this->app->instance(StripeGateway::class, new CashierStripeGateway);
        ApiRequestor::setHttpClient(new ScriptedStripeHttpClient([
            ScriptedStripeHttpClient::error(400, "The Checkout Session's total amount due must add up to at least $0.50 usd", code: 'amount_too_small'),
        ]));
        $this->cart('0.20');

        $this->submit()->assertSessionHasErrors('payment');
    }

    /**
     * Going back with the browser shows the checkout form as it was, with the same token. The order made the first time was
     * cancelled, so pressing the button again must make a new one and not show the cancelled one.
     */
    #[Test]
    public function the_same_form_can_be_sent_again_after_a_payment_could_not_be_started(): void
    {
        $this->cart('20.00');
        $token = (string) Str::uuid();

        $this->stripe->failCreateWith = new RuntimeException('Stripe is down');
        $this->submit(['token' => $token])->assertSessionHas('error');

        $this->stripe->failCreateWith = null;
        $this->submit(['token' => $token])->assertRedirect('https://checkout.stripe.test/c/pay/cs_test_1');

        $this->assertSame(
            [OrderStatus::Cancelled, OrderStatus::Pending],
            Order::query()->orderBy('id')->get()->map(fn (Order $order) => $order->status)->all(),
        );
    }

    #[Test]
    public function the_same_form_can_be_sent_again_after_too_little_was_left_to_pay(): void
    {
        $this->cart('20.00');
        $this->giftCard('19.80');
        $token = (string) Str::uuid();

        $this->stripeSaysTooSmall();
        $this->submit(['token' => $token]);

        $this->delete(route('shop.cart.gift-card.destroy'));
        $this->stripe->failCreateWith = null;

        $this->submit(['token' => $token])->assertRedirect('https://checkout.stripe.test/c/pay/cs_test_1');
    }
}
