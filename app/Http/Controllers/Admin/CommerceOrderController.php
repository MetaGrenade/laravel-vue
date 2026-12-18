<?php

namespace App\Http\Controllers\Admin;

use App\Enums\OrderPaymentStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\RefundStatus;
use App\Http\Controllers\Concerns\InteractsWithInertiaPagination;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\FulfilOrderRequest;
use App\Models\DownloadGrant;
use App\Models\Order;
use App\Models\OrderEvent;
use App\Models\Payment;
use App\Models\ProductFile;
use App\Models\ProviderSubscription;
use App\Models\Refund;
use App\Models\UserEntitlement;
use App\Payments\Capability;
use App\Payments\PaymentManager;
use App\Support\Commerce\Digital\LicenceKeys;
use App\Support\Commerce\OrderLifecycle;
use App\Support\Commerce\OrderRefunder;
use App\Support\Commerce\ProviderSubscriptions;
use App\Support\Http\RequestText;
use App\Support\Search\LikePattern;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * Staff view of orders: find them, see what happened, mark them fulfilled, cancel
 * unpaid ones and keep notes. Money going back is {@see CommerceOrderRefundController}.
 */
class CommerceOrderController extends Controller
{
    use InteractsWithInertiaPagination;

    private const PER_PAGE = 20;

    public function __construct(
        private readonly OrderLifecycle $lifecycle,
        private readonly OrderRefunder $refunder,
        private readonly PaymentManager $payments,
        private readonly LicenceKeys $keys,
        private readonly ProviderSubscriptions $subscriptions,
    ) {}

    public function index(Request $request): Response
    {
        $search = trim(RequestText::query($request, 'search', ''));
        $status = OrderStatus::tryFrom(RequestText::query($request, 'status', ''));
        $paymentStatus = OrderPaymentStatus::tryFrom(RequestText::query($request, 'payment_status', ''));

        $paginator = Order::query()
            ->withCount('items')
            ->when($search !== '', function ($query) use ($search) {
                $like = LikePattern::contains($search);

                $query->where(function ($inner) use ($like) {
                    $inner->whereRaw(LikePattern::clause('number'), [$like])
                        ->orWhereRaw(LikePattern::clause('customer_email'), [$like])
                        ->orWhereRaw(LikePattern::clause('customer_name'), [$like]);
                });
            })
            ->when($status !== null, fn ($query) => $query->where('status', $status?->value))
            ->when($paymentStatus !== null, fn ($query) => $query->where('payment_status', $paymentStatus?->value))
            ->latest('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        $orders = $paginator->getCollection()->map(fn (Order $order) => [
            'public_id' => $order->public_id,
            'number' => $order->number,
            'status' => $order->status->value,
            'status_label' => $order->status->label(),
            'payment_status' => $order->payment_status->value,
            'payment_status_label' => $order->payment_status->label(),
            'currency' => $order->currency,
            'grand_total' => $order->grand_total,
            'refunded_total' => $order->refunded_total,
            'customer_name' => $order->customer_name,
            'customer_email' => $order->customer_email,
            'items_count' => $order->items_count,
            'placed_at' => ($order->placed_at ?? $order->created_at)?->toIso8601String(),
        ])->values()->all();

        return Inertia::render('acp/CommerceOrders', [
            'orders' => [
                'data' => $orders,
                ...$this->inertiaPagination($paginator),
            ],
            'filters' => [
                'search' => $search,
                'status' => $status->value ?? '',
                'payment_status' => $paymentStatus->value ?? '',
            ],
            'statuses' => array_map(fn (OrderStatus $case) => ['value' => $case->value, 'label' => $case->label()], OrderStatus::cases()),
            'paymentStatuses' => array_map(fn (OrderPaymentStatus $case) => ['value' => $case->value, 'label' => $case->label()], OrderPaymentStatus::cases()),
            // How many orders are in each state, so the orders waiting to ship are easy to spot.
            'counts' => Order::query()
                ->select('status', DB::raw('COUNT(*) as aggregate'))
                ->groupBy('status')
                ->pluck('aggregate', 'status'),
        ]);
    }

    public function show(Request $request, Order $order): Response
    {
        $user = $request->user();
        $order->load(['items', 'payments', 'refunds.user:id,nickname', 'events.user:id,nickname', 'user:id,nickname,email']);

        $refundable = $this->refunder->refundable($order);
        $primary = $this->refunder->primaryPayment($order);
        $licenceKeys = $this->keys->forStaff($order);

        return Inertia::render('acp/CommerceOrderShow', [
            'order' => [
                'public_id' => $order->public_id,
                'number' => $order->number,
                'status' => $order->status->value,
                'status_label' => $order->status->label(),
                'payment_status' => $order->payment_status->value,
                'payment_status_label' => $order->payment_status->label(),
                'currency' => $order->currency,
                'subtotal' => $order->subtotal,
                'tax_total' => $order->tax_total,
                'shipping_total' => $order->shipping_total,
                'discount_total' => $order->discount_total,
                'coupon_code' => $order->coupon_code,
                'grand_total' => $order->grand_total,
                // What a gift card paid of it, and what was left to pay by card. The card is only ever shown by the
                // end of its code.
                'gift_card' => $order->gift_card_id === null ? null : [
                    'id' => $order->gift_card_id,
                    'last_four' => $order->giftCard?->last_four,
                    'amount' => $order->gift_card_total,
                ],
                'amount_due' => $order->amountDue()->toDecimal(),
                'refunded_total' => $order->refunded_total,
                // The game account a Tebex package is delivered to, as Tebex knows the buyer.
                'game_account' => $this->gameAccount($order),
                'customer_name' => $order->customer_name,
                'customer_email' => $order->customer_email,
                'customer' => $order->user ? [
                    'id' => $order->user->id,
                    'nickname' => $order->user->nickname,
                    'email' => $order->user->email,
                ] : null,
                'shipping_method' => $order->shipping_method,
                'shipping_address' => $order->shipping_address,
                'billing_address' => $order->billing_address,
                'tax_lines' => $order->metadata['tax_lines'] ?? [],
                'shipment' => $order->metadata['shipment'] ?? null,
                // Paid just as the order was being cancelled: a person should check it.
                'late_payment' => (bool) ($order->metadata['late_payment'] ?? false),
                'placed_at' => ($order->placed_at ?? $order->created_at)?->toIso8601String(),
                'paid_at' => $order->paid_at?->toIso8601String(),
                'fulfilled_at' => $order->fulfilled_at?->toIso8601String(),
                'cancelled_at' => $order->cancelled_at?->toIso8601String(),
                'items' => $order->items->map(fn ($item) => [
                    'id' => $item->id,
                    'description' => $item->description,
                    'quantity' => $item->quantity,
                    'unit_price' => $item->unit_price,
                    'subtotal' => $item->subtotal,
                ])->values(),
            ],
            'downloads' => $this->downloads($order),
            'licence_keys' => $licenceKeys,
            // The recurring payments this order started (Tebex's recurring packages), and what Tebex has said about them.
            'subscriptions' => $this->subscriptions->present(ProviderSubscription::query()->with(['order', 'package'])->where('order_id', $order->id)->orderBy('id')->get(), forStaff: true),
            // What this order gave the account, and whether each is still held.
            'entitlements' => $this->entitlementGrants($order),
            'payments' => $order->payments->map(fn (Payment $payment) => [
                'id' => $payment->id,
                'provider' => $payment->provider,
                // A payment Tebex took for a recurring package after the first: money in, not the order being paid again.
                'renewal' => ($payment->raw['renewal'] ?? false) === true,
                'status' => $payment->status->value,
                'amount' => $payment->amount,
                'currency' => $payment->currency,
                'reference' => $payment->provider_payment_id ?? $payment->provider_reference,
                'paid_at' => $payment->paid_at?->toIso8601String(),
                'created_at' => $payment->created_at?->toIso8601String(),
                'url' => $this->dashboardUrl($payment),
            ])->values(),
            'refunds' => $order->refunds->sortByDesc('id')->map(fn (Refund $refund) => [
                'id' => $refund->id,
                'amount' => $refund->amount,
                'currency' => $refund->currency,
                'status' => $refund->status->value,
                'status_label' => $refund->status->label(),
                'reason' => $refund->reason,
                'note' => $refund->note,
                'failure_reason' => $refund->failure_reason,
                'provider' => $refund->provider,
                'gift_card' => $refund->isGiftCard(),
                'reference' => $refund->provider_reference,
                'restock' => $refund->restock,
                'issued_by' => $refund->user?->nickname,
                'created_at' => $refund->created_at?->toIso8601String(),
                'processed_at' => $refund->processed_at?->toIso8601String(),
                'can_check' => (bool) $user?->can('commerce.acp.refund')
                    && $refund->status === RefundStatus::Pending
                    && $refund->isProviderRefund(),
            ])->values(),
            'events' => $order->events->sortByDesc('id')->map(fn (OrderEvent $event) => [
                'id' => $event->id,
                'type' => $event->type,
                'message' => $event->message,
                'by' => $event->user?->nickname,
                'created_at' => $event->created_at->toIso8601String(),
            ])->values(),
            'refunding' => [
                'refundable' => $refundable->toDecimal(),
                // What of a refund goes back onto the gift card first, up to what the card paid.
                'gift_card_refundable' => $this->refunder->giftCardRefundable($order)->toDecimal(),
                'gift_card_last_four' => $order->giftCard?->last_four,
                'can_refund' => $order->isPaid() && ! $refundable->isZero(),
                // Whether the provider can send the money back itself. If not, staff can only
                // record a refund they made some other way.
                'via_provider' => $this->canRefundThroughProvider($primary),
                // Whether it can send back less than the whole payment. If not, the amount is fixed.
                'partial_refunds' => $primary === null || $this->providerCan($primary, Capability::PARTIAL_REFUNDS),
                'provider_label' => $primary ? $this->providerLabel($primary->provider) : null,
                'reasons' => [
                    ['value' => 'requested_by_customer', 'label' => 'Customer asked for it'],
                    ['value' => 'duplicate', 'label' => 'Duplicate payment'],
                    ['value' => 'fraudulent', 'label' => 'Fraudulent'],
                    ['value' => 'other', 'label' => 'Other'],
                ],
            ],
            'actions' => [
                'can_fulfil' => $order->status === OrderStatus::Processing && $order->isPaid(),
                'can_cancel' => $order->status === OrderStatus::Pending && ! $order->isPaid(),
                // Paid, and a line is still owed a key that the pool could supply now.
                'can_issue_keys' => $this->keys->owes($order)
                    && collect($licenceKeys)->contains(fn (array $line) => $line['waiting'] > 0),
                'can_check_payment' => $order->status === OrderStatus::Pending
                    && $order->payments->contains(fn (Payment $payment) => $payment->status === PaymentStatus::Pending),
            ],
            'can' => [
                'edit' => (bool) $user?->can('commerce.acp.edit'),
                'refund' => (bool) $user?->can('commerce.acp.refund'),
                'editMembers' => (bool) $user?->can('users.acp.edit'),
            ],
        ]);
    }

    public function fulfil(FulfilOrderRequest $request, Order $order): RedirectResponse
    {
        $validated = $request->validated();

        $done = $this->lifecycle->fulfil(
            $order,
            [
                'carrier' => $validated['carrier'] ?? null,
                'tracking_number' => $validated['tracking_number'] ?? null,
                'tracking_url' => $validated['tracking_url'] ?? null,
            ],
            $request->boolean('notify_customer', true),
            $request->user(),
        );

        return $done
            ? back()->with('success', 'Order marked as fulfilled.')
            : back()->with('error', 'This order is not waiting to be fulfilled.');
    }

    public function cancel(Request $request, Order $order): RedirectResponse
    {
        // Only an unpaid order is cancelled; a paid one is refunded instead.
        $done = $this->lifecycle->cancel($order, by: $request->user());

        return $done
            ? back()->with('success', 'Order cancelled and its stock released.')
            : back()->with('error', 'Only an unpaid order can be cancelled. Refund a paid order instead.');
    }

    /**
     * What this order gave the account (a feature switched on, a limit raised), and whether each is still held: taken
     * back because the order was refunded or the recurring payment ended, with why.
     *
     * @return list<array<string, mixed>>
     */
    private function entitlementGrants(Order $order): array
    {
        return UserEntitlement::query()
            ->where('order_id', $order->id)
            ->with(['entitlement', 'orderItem'])
            ->orderBy('id')
            ->get()
            ->map(fn (UserEntitlement $grant) => [
                'id' => $grant->id,
                'key' => $grant->entitlement->key,
                'label' => $grant->entitlement->label,
                'type' => $grant->entitlement->type->value,
                'value' => $grant->value,
                'line' => $grant->orderItem?->description,
                'active' => $grant->isActive(),
                'revoked_at' => $grant->revoked_at?->toIso8601String(),
                'revoked_reason' => $grant->revoked_reason,
                // A guest's order has no account to give it to yet.
                'held_by_account' => $grant->owner_type !== null,
            ])
            ->values()
            ->all();
    }

    /**
     * What each line with files can download, and how often each file has been.
     *
     * @return list<array<string, mixed>>
     */
    private function downloads(Order $order): array
    {
        $limit = (int) config('commerce.downloads.limit', 10);
        $grants = $order->downloadGrants()->with(['item', 'counts'])->orderBy('id')->get();

        if ($grants->isEmpty()) {
            return [];
        }

        $files = ProductFile::query()
            ->whereIn('product_id', $grants->pluck('product_id')->filter()->all())
            ->orderBy('position')
            ->orderBy('id')
            ->get()
            ->groupBy('product_id');

        return $grants->map(fn (DownloadGrant $grant) => [
            'id' => $grant->public_id,
            'description' => (string) ($grant->item->description ?? 'Item'),
            'status' => $grant->status(),
            'revoked_reason' => $grant->revoked_reason,
            'expires_at' => $grant->expires_at?->toIso8601String(),
            'files' => ($files[$grant->product_id] ?? collect())->map(fn (ProductFile $file) => [
                'id' => $file->id,
                'name' => $file->name,
                'is_active' => $file->is_active,
                'downloads' => (int) ($grant->counts->firstWhere('product_file_id', $file->id)->downloads ?? 0),
                'limit' => $limit > 0 ? $limit : null,
            ])->values()->all(),
        ])->values()->all();
    }

    public function storeNote(Request $request, Order $order): RedirectResponse
    {
        $validated = $request->validate([
            'note' => ['required', 'string', 'max:1000'],
        ]);

        OrderEvent::record($order, OrderEvent::NOTE, $validated['note'], by: $request->user());

        return back()->with('success', 'Note added.');
    }

    /**
     * Ask the payment provider what became of an unpaid order's payment, for when its
     * message was late or lost.
     */
    public function checkPayment(Order $order): RedirectResponse
    {
        $payment = $order->payments()->where('status', PaymentStatus::Pending->value)->latest('id')->first();

        if ($payment === null) {
            return back()->with('error', 'There is no pending payment to check.');
        }

        try {
            $this->payments->provider($payment->provider)->reconcile($payment);
        } catch (Throwable $exception) {
            report($exception);

            return back()->with('error', 'Could not reach the payment provider: '.$exception->getMessage());
        }

        return back()->with('success', 'Checked with the payment provider.');
    }

    private function canRefundThroughProvider(?Payment $payment): bool
    {
        if ($payment === null || blank($payment->provider_payment_id)) {
            return false;
        }

        return $this->providerCan($payment, Capability::REFUNDS);
    }

    private function providerCan(Payment $payment, string $capability): bool
    {
        try {
            return in_array($capability, $this->payments->provider($payment->provider)->capabilities(), true);
        } catch (Throwable) {
            return false;
        }
    }

    private function providerLabel(string $key): string
    {
        try {
            return $this->payments->provider($key)->label();
        } catch (Throwable) {
            return ucfirst($key);
        }
    }

    /**
     * The game account a Tebex package is delivered to, as Tebex knows the buyer: the name and the id Tebex uses.
     *
     * The id is a number when it was kept from the basket, and a string once the payment's own webhook has replaced it
     * (Tebex sends it as text, and for some platforms it is not a number at all), so both are shown as they are.
     *
     * @return array{username: string|null, id: int|string}|null
     */
    private function gameAccount(Order $order): ?array
    {
        $buyer = $order->payments->where('provider', 'tebex')->sortByDesc('id')->first()?->raw['buyer'] ?? null;
        $id = is_array($buyer) ? ($buyer['username_id'] ?? null) : null;

        return is_array($buyer) && (is_int($id) || (is_string($id) && $id !== ''))
            ? ['username' => is_string($buyer['username'] ?? null) ? $buyer['username'] : null, 'id' => $id]
            : null;
    }

    private function dashboardUrl(Payment $payment): ?string
    {
        try {
            return $this->payments->provider($payment->provider)->paymentUrl($payment);
        } catch (Throwable) {
            return null;
        }
    }
}
