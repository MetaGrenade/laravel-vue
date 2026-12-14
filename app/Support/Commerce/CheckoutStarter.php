<?php

namespace App\Support\Commerce;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Cart;
use App\Models\Order;
use App\Models\Payment;
use App\Payments\Data\CheckoutClosure;
use App\Payments\Data\CheckoutContext;
use App\Payments\Exceptions\AmountTooSmall;
use App\Payments\Exceptions\BuyerIdentityRejected;
use App\Payments\Exceptions\PaymentException;
use App\Payments\PaymentManager;
use App\Payments\Tebex\TebexSelling;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\URL;

/**
 * Starts a checkout for a cart: places the order, creates the checkout at the
 * store's payment provider and records the pending payment. Returns where to
 * send the customer.
 *
 * A cart has at most one payable checkout at a time. Starting again closes the
 * earlier checkout at the provider and waits for that to be confirmed before a
 * replacement is created, so a shopper can never pay both.
 */
class CheckoutStarter
{
    public function __construct(
        private readonly PaymentManager $payments,
        private readonly OrderPlacer $placer,
        private readonly OrderLifecycle $lifecycle,
    ) {}

    public function isAvailable(): bool
    {
        return $this->payments->active()->isConfigured();
    }

    /**
     * @return array{order: Order, url: string}
     *
     * @throws CheckoutException
     * @throws InvalidCheckoutInput When something on the form has to change: an address, a shipping method, what there is to pay.
     * @throws OrderAlreadyPaidException When the earlier checkout turns out to have been paid.
     */
    public function start(Cart $cart, CustomerDetails $customer, CheckoutInput $input, ?string $idempotencyKey = null): array
    {
        // Two requests for one cart (a double click, two tabs) must not both
        // close and create checkouts at once.
        $lock = Cache::lock('checkout:cart:'.$cart->id, 120);

        try {
            $lock->block(3);
        } catch (LockTimeoutException) {
            throw new CheckoutException('Your checkout is already being prepared. Please wait a moment and try again.');
        }

        try {
            return $this->begin($cart, $customer, $input, $idempotencyKey);
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array{order: Order, url: string}
     */
    private function begin(Cart $cart, CustomerDetails $customer, CheckoutInput $input, ?string $idempotencyKey): array
    {
        $provider = $this->payments->active();

        // Pressing the button twice must not create two orders.
        $existing = $this->placer->existing($idempotencyKey);

        if ($existing !== null) {
            return ['order' => $existing, 'url' => $this->resumeUrl($existing)];
        }

        // Packages are sold through Tebex and products are not, so a cart is only checked out through the provider
        // that sells what it holds (the store's provider can change while a cart is waiting).
        // (A cart that mixes the two is refused by the pricer, which says so.)
        $kind = CartManager::kind($cart);

        if ($kind !== CartManager::MIXED && ($kind === CartManager::PACKAGES) !== TebexSelling::packages($provider->key())) {
            throw new CheckoutException('What is in your cart is not sold the way this shop takes payment now. Please empty it and add something again.');
        }

        // Something to pay needs a provider to pay through. (An order that costs nothing needs none.)
        $requireProvider = function (Pricing $pricing) use ($provider): void {
            if (! $pricing->amountDue()->isZero() && ! $provider->isConfigured()) {
                throw new CheckoutException('Checkout is not available right now. Please try again later.');
            }
        };

        // Priced and checked BEFORE the cart's earlier checkout is touched. Replacing it closes that
        // session for good, so an order that cannot be placed (a provider that has lost part of its
        // configuration, an address that is not accepted) must not cost the shopper the checkout they
        // could still have paid.
        $requireProvider($this->placer->preview($cart, $customer, $input));

        $this->supersedeEarlierCheckouts($cart);

        // Checked again as the order is written, in case something changed in between.
        $order = $this->placer->place($cart, $customer, $provider->key(), $input, $idempotencyKey, $requireProvider);

        // Should a concurrent duplicate ever slip past the lock, it lands on the order the other request placed.
        if ($order->payments()->exists()) {
            return ['order' => $order, 'url' => $this->resumeUrl($order)];
        }

        // An order that costs nothing (a free product, or a code that covers all of it) is paid on the
        // spot. No payment is taken, so no provider is asked, or even needed.
        if ($order->amountDue()->isZero()) {
            $this->lifecycle->markFree($order);

            return ['order' => $order->refresh(), 'url' => $this->completeUrl($order)];
        }

        try {
            $session = $provider->startCheckout($order, new CheckoutContext(
                successUrl: $this->completeUrl($order),
                cancelUrl: route('shop.cart'),
                expiresAt: $order->expires_at ?? now()->addMinutes(60),
                locale: null,
                ipAddress: $customer->ip,
                buyerUsername: $customer->gameUsername,
            ));
        } catch (BuyerIdentityRejected $exception) {
            // Not the provider's fault: the buyer gave a name it does not know. Fixed on the form, so they stay there.
            $this->abandon($order, 'invalid_identity');

            throw new InvalidCheckoutInput($exception->getMessage(), $exception->field);
        } catch (AmountTooSmall $exception) {
            // Trying again cannot work, so the shopper is told what is left to pay and what would change it. They stay on
            // the form, where a gift card can be taken off. Nothing is broken, so nothing is reported.
            $this->abandon($order, 'amount_too_small');

            throw new InvalidCheckoutInput($this->tooSmallMessage($order), 'payment');
        } catch (PaymentException $exception) {
            $this->abandon($order, 'provider_error');
            report($exception);

            throw new CheckoutException('We could not start the payment. Please try again in a moment.', previous: $exception);
        }

        // Providers return the same session for a repeated request, so a racing duplicate lands on the payment the first request
        // recorded: the row is made the way that survives the second request making it between our look and our write (the unique
        // index on provider and reference would otherwise fail this one with an error page, for a payment that is fine). The owner is
        // not mass assignable, so it goes in unguarded, from the order only.
        $payment = Payment::unguarded(fn (): Payment => Payment::query()->firstOrCreate(
            ['provider' => $session->provider, 'provider_reference' => $session->reference],
            [
                'order_id' => $order->id,
                'status' => PaymentStatus::Pending,
                // What the provider takes: the total less any part a gift card paid.
                'amount' => $order->amountDue()->toDecimal(),
                'currency' => $order->currency,
                'checkout_url' => $session->redirectUrl,
                'expires_at' => $session->expiresAt,
                'raw' => $session->raw ?: null,
                'owner_type' => $order->owner_type,
                'owner_id' => $order->owner_id,
            ],
        ));

        // The stock is held for as long as the checkout can be paid. A provider that cannot take the window asked for says when its own
        // ends, and an order that has stopped waiting meanwhile is left as it is.
        if ($session->expiresAt !== null && $session->expiresAt->getTimestamp() !== $order->expires_at?->getTimestamp()) {
            Order::query()
                ->whereKey($order->id)
                ->where('status', OrderStatus::Pending->value)
                ->update(['expires_at' => $session->expiresAt]);
        }

        return ['order' => $order, 'url' => $session->redirectUrl];
    }

    /**
     * Give back what an order holds when the shopper could not be sent anywhere to pay it.
     *
     * They may press the button again on the same form (it is where they were, or Back brings it back as it was), which
     * carries the same token: that must make a new order, not find this cancelled one.
     */
    private function abandon(Order $order, string $reason): void
    {
        $this->lifecycle->cancel($order, $reason);

        $order->forceFill(['idempotency_key' => null])->save();
    }

    private function tooSmallMessage(Order $order): string
    {
        $due = $order->amountDue()->toDecimal().' '.$order->currency;
        $message = "There is {$due} left to pay, which is less than the smallest payment we can take. Add something to your cart";

        return Money::parse($order->gift_card_total ?? 0, $order->currency)->isZero()
            ? "{$message}."
            : "{$message}, or take the gift card off and use it on another order.";
    }

    /**
     * Retire the cart's earlier unpaid orders before a new one is placed.
     *
     * Each earlier checkout is closed at its provider and the answer is
     * confirmed first; only then is the order cancelled and its stock freed.
     * If the provider cannot confirm, nothing is replaced and the shopper is
     * asked to try again, because an earlier checkout that stays payable next to
     * its replacement could be paid twice.
     */
    private function supersedeEarlierCheckouts(Cart $cart): void
    {
        $earlier = Order::query()
            ->where('cart_id', $cart->id)
            ->where('status', OrderStatus::Pending->value)
            ->get();

        foreach ($earlier as $order) {
            // A payment held for review has money behind it: a person decides.
            if ($order->payments()->where('status', PaymentStatus::Review->value)->exists()) {
                throw new CheckoutException('Your earlier payment is being reviewed, so a new checkout cannot be started yet.');
            }

            foreach ($order->payments()->where('status', PaymentStatus::Pending->value)->get() as $payment) {
                try {
                    $closure = $this->payments->provider($payment->provider)->closeCheckout($payment);
                } catch (PaymentException $exception) {
                    report($exception);

                    throw new CheckoutException("We couldn't close your earlier checkout, so a new one was not started. Please try again in a moment.", previous: $exception);
                }

                if ($closure === CheckoutClosure::Paid) {
                    throw new OrderAlreadyPaidException($order->refresh());
                }

                if ($closure === CheckoutClosure::Unresolved) {
                    throw new CheckoutException('Your earlier payment is still being confirmed. Please wait for it to finish before starting again.');
                }
            }

            $this->lifecycle->cancel($order, 'replaced');
        }
    }

    /**
     * The link the customer returns to after paying. Signed so a guest, who has
     * no account to authorise against, can open their own confirmation.
     */
    public function completeUrl(Order $order): string
    {
        return URL::signedRoute('shop.checkout.complete', ['order' => $order->public_id]);
    }

    /**
     * Where to send someone who submits an order they already started.
     */
    private function resumeUrl(Order $order): string
    {
        $payment = $order->payments()->latest('id')->first();

        if ($order->status === OrderStatus::Pending && $payment?->checkout_url) {
            return $payment->checkout_url;
        }

        return $this->completeUrl($order);
    }
}
