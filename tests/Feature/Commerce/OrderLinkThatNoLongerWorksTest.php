<?php

namespace Tests\Feature\Commerce;

use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\InteractsWithCommerce;
use Tests\TestCase;

/**
 * The page of an order opens for the signed link in the order's emails and on the way back from paying (a guest has nothing else), and
 * for the buyer when they are signed in. What anybody else was told, whoever they were, was "Your account cannot open this page." with a
 * 403: to a visitor who is not signed in at all (a tab left open past the end of the session, the unsigned address from the order list),
 * and to a guest whose link had been cut short or changed on its way (neither has anything wrong with an account).
 */
class OrderLinkThatNoLongerWorksTest extends TestCase
{
    use InteractsWithCommerce;
    use RefreshDatabase;

    private const BLAMES_THE_ACCOUNT = 'Your account cannot open this page.';

    private const LINK_WORDS = 'This link has expired or has been changed.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpCommerce();
        Notification::fake();
    }

    private function plainUrl(Order $order): string
    {
        return route('shop.checkout.complete', ['order' => $order->public_id]);
    }

    private function signedUrl(Order $order): string
    {
        return URL::signedRoute('shop.checkout.complete', ['order' => $order->public_id]);
    }

    /**
     * @return array{User, Order}
     */
    private function buyersOrder(): array
    {
        $buyer = User::factory()->create();

        return [$buyer, Order::factory()->forUser($buyer)->create()];
    }

    #[Test]
    public function a_visitor_who_is_not_signed_in_and_has_no_link_is_asked_to_sign_in(): void
    {
        [, $order] = $this->buyersOrder();

        $this->get($this->plainUrl($order))->assertRedirect(route('login'));

        $this->assertSame($this->plainUrl($order), session('url.intended'), 'and brought back to the order afterwards');
    }

    #[Test]
    public function signing_in_as_the_buyer_brings_them_back_to_the_order(): void
    {
        [$buyer, $order] = $this->buyersOrder();

        $this->get($this->plainUrl($order))->assertRedirect(route('login'));

        $this->post(route('login'), ['email' => $buyer->email, 'password' => 'password'])->assertRedirect($this->plainUrl($order));
        $this->get($this->plainUrl($order))->assertOk();
    }

    #[Test]
    public function signing_in_as_somebody_else_is_still_refused_in_the_words_about_the_account(): void
    {
        [, $order] = $this->buyersOrder();

        $this->actingAs(User::factory()->create())
            ->get($this->plainUrl($order))
            ->assertForbidden()
            ->assertSee(self::BLAMES_THE_ACCOUNT)
            ->assertDontSee(self::LINK_WORDS);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function changedLinks(): array
    {
        return [
            'a signature that was cut short' => ['cut'],
            'a signature with something added' => ['added'],
            'a signature that was never right' => ['wrong'],
        ];
    }

    private function changed(Order $order, string $how): string
    {
        $signed = $this->signedUrl($order);

        return match ($how) {
            'cut' => substr($signed, 0, -6),
            'added' => $signed.'tampered',
            default => $this->plainUrl($order).'?signature=not-the-signature-of-this-order',
        };
    }

    #[Test]
    #[DataProvider('changedLinks')]
    public function a_guest_whose_link_was_changed_is_told_it_is_the_link(string $how): void
    {
        [$order] = $this->placeOrder();

        $this->get($this->changed($order, $how))
            ->assertForbidden()
            ->assertSee(self::LINK_WORDS)
            ->assertDontSee(self::BLAMES_THE_ACCOUNT);
    }

    #[Test]
    public function a_link_for_another_order_is_the_link_too(): void
    {
        [$mine] = $this->placeOrder();
        [$other] = $this->placeOrder();

        $swapped = str_replace($mine->public_id, $other->public_id, $this->signedUrl($mine));

        $this->get($swapped)->assertForbidden()->assertSee(self::LINK_WORDS)->assertDontSee(self::BLAMES_THE_ACCOUNT);
    }

    #[Test]
    public function a_signed_in_member_with_a_changed_link_is_told_it_is_the_link_not_their_account(): void
    {
        [, $order] = $this->buyersOrder();

        $this->actingAs(User::factory()->create())
            ->get($this->signedUrl($order).'tampered')
            ->assertForbidden()
            ->assertSee(self::LINK_WORDS)
            ->assertDontSee(self::BLAMES_THE_ACCOUNT);
    }

    #[Test]
    public function the_link_as_it_was_sent_still_opens_the_order_for_a_guest(): void
    {
        [$order] = $this->placeOrder();

        $this->get($this->signedUrl($order))->assertOk();
    }

    #[Test]
    public function an_order_nobody_has_is_not_found_whoever_asks(): void
    {
        $this->get(route('shop.checkout.complete', ['order' => 'nobody-has-this-order']))->assertNotFound();
        $this->actingAs(User::factory()->create())->get(route('shop.checkout.complete', ['order' => 'nobody-has-this-order']))->assertNotFound();
    }
}
