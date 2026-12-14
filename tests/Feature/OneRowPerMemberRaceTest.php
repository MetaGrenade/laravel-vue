<?php

namespace Tests\Feature;

use App\Models\Blog;
use App\Models\BlogView;
use App\Models\Faq;
use App\Models\FaqFeedback;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\InteractsWithCommerce;
use Tests\TestCase;

/**
 * A few tables keep one row for a pair (a member and a post, a member and an answer, a provider and its reference), under a unique index.
 * Writing one with "look, and if it is not there make it" is two steps, and a second request for the same pair (a double click, two tabs,
 * a link opened twice) that lands between them makes the same row first: the first request's insert then fails on the index and the
 * person gets an error page for something that worked. Each test here lets a second request win that gap, by writing the row from the
 * "creating" event of the first, and expects the first to carry on with the row that is there.
 */
class OneRowPerMemberRaceTest extends TestCase
{
    use InteractsWithCommerce;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpCommerce();
    }

    /**
     * Another request makes the row in the gap between this code's look at the table (its first select on it) and its own write: the
     * way two requests for the same pair interleave. Written from the query listener, after the select has answered "none", and outside
     * anything the code opens itself (a write from the model's "creating" event would sit inside the savepoint that createOrFirst takes
     * in these tests, which is rolled back with the failed insert, and the row would be gone before the code looks for it).
     *
     * @param  callable(): array<string, mixed>  $row
     * @param  string  $lookup  Part of the look's own SQL, when the code looks at the table more than once and only one of those is the gap
     */
    private function anotherRequestWinsTheRace(string $table, callable $row, string $lookup = ''): void
    {
        $done = false;

        DB::listen(function (QueryExecuted $query) use (&$done, $table, $row, $lookup): void {
            if ($done || ! preg_match('/^select .* from [`"]?'.$table.'[`"]? /i', $query->sql) || ! str_contains($query->sql, $lookup)) {
                return;
            }

            $done = true;

            DB::table($table)->insert(array_merge($row(), ['created_at' => now(), 'updated_at' => now()]));
        });
    }

    #[Test]
    public function the_first_view_of_a_post_by_a_member_survives_another_request_making_the_row_first(): void
    {
        $user = User::factory()->create();
        $blog = Blog::factory()->published()->create();

        $this->anotherRequestWinsTheRace('blog_views', fn () => ['user_id' => $user->id, 'blog_id' => $blog->id, 'view_count' => 1, 'last_viewed_at' => now()]);

        $this->actingAs($user)->get(route('blogs.view', $blog->slug))->assertOk();

        $this->assertSame(1, BlogView::query()->where('user_id', $user->id)->where('blog_id', $blog->id)->count());
        $this->assertSame(2, BlogView::query()->where('user_id', $user->id)->where('blog_id', $blog->id)->value('view_count'), 'both views are counted');
    }

    #[Test]
    public function views_by_a_member_are_still_counted_one_by_one(): void
    {
        $user = User::factory()->create();
        $blog = Blog::factory()->published()->create();

        $this->actingAs($user);

        foreach ([1, 2, 3] as $expected) {
            $this->get(route('blogs.view', $blog->slug))->assertOk();

            $this->assertSame($expected, BlogView::query()->where('user_id', $user->id)->where('blog_id', $blog->id)->value('view_count'));
        }
    }

    #[Test]
    public function a_second_click_on_the_same_answer_to_an_faq_is_thanked_not_an_error(): void
    {
        $user = User::factory()->create();
        $faq = Faq::factory()->create(['published' => true]);

        $this->anotherRequestWinsTheRace('faq_feedback', fn () => ['faq_id' => $faq->id, 'user_id' => $user->id, 'is_helpful' => true]);

        $this->actingAs($user)
            ->from(route('support'))
            ->post(route('support.faqs.feedback.store', $faq), ['value' => 'helpful'])
            ->assertRedirect(route('support'))
            ->assertSessionHas('info', 'Thanks! You already told us how helpful this answer was.');

        $this->assertSame(1, FaqFeedback::query()->where('faq_id', $faq->id)->where('user_id', $user->id)->count());
        $this->assertTrue(FaqFeedback::query()->where('faq_id', $faq->id)->firstOrFail()->is_helpful);
    }

    #[Test]
    public function a_click_that_changes_the_answer_while_another_one_made_the_row_wins(): void
    {
        $user = User::factory()->create();
        $faq = Faq::factory()->create(['published' => true]);

        $this->anotherRequestWinsTheRace('faq_feedback', fn () => ['faq_id' => $faq->id, 'user_id' => $user->id, 'is_helpful' => true]);

        $this->actingAs($user)
            ->from(route('support'))
            ->post(route('support.faqs.feedback.store', $faq), ['value' => 'not_helpful'])
            ->assertRedirect(route('support'))
            ->assertSessionHas('success', 'Feedback updated. Thanks for helping us improve our FAQs!');

        $this->assertSame(1, FaqFeedback::query()->where('faq_id', $faq->id)->where('user_id', $user->id)->count());
        $this->assertFalse(FaqFeedback::query()->where('faq_id', $faq->id)->firstOrFail()->is_helpful);
    }

    #[Test]
    public function feedback_on_an_faq_is_still_given_repeated_and_changed_in_the_words_it_always_was(): void
    {
        $user = User::factory()->create();
        $faq = Faq::factory()->create(['published' => true]);

        $this->actingAs($user)->from(route('support'));

        $this->post(route('support.faqs.feedback.store', $faq), ['value' => 'helpful'])
            ->assertSessionHas('success', 'Feedback submitted. Thanks for helping us improve our FAQs!');

        $this->post(route('support.faqs.feedback.store', $faq), ['value' => 'helpful'])
            ->assertSessionHas('info', 'Thanks! You already told us how helpful this answer was.');

        $this->post(route('support.faqs.feedback.store', $faq), ['value' => 'not_helpful'])
            ->assertSessionHas('success', 'Feedback updated. Thanks for helping us improve our FAQs!');

        $this->assertSame(1, FaqFeedback::query()->count());
        $this->assertFalse(FaqFeedback::query()->firstOrFail()->is_helpful);
    }

    #[Test]
    public function a_checkout_whose_payment_was_recorded_by_a_request_that_got_past_the_lock_still_goes_to_the_provider(): void
    {
        // The same session, recorded by a request that got past the per-cart lock and was a moment ahead (a provider answers a repeated request with the same one).
        $this->anotherRequestWinsTheRace('payments', fn () => [
            'order_id' => Order::query()->latest('id')->value('id'),
            'provider' => 'stripe',
            'provider_reference' => 'cs_test_1',
            'status' => 'pending',
            'amount' => '25.00',
            'currency' => 'USD',
            'checkout_url' => 'https://checkout.stripe.test/c/pay/cs_test_1',
        ], lookup: 'provider_reference');

        [$order, $payment] = $this->placeOrder();

        $this->assertSame(1, Payment::query()->count(), 'one payment for the one checkout session');
        $this->assertSame('cs_test_1', $payment->provider_reference);
        $this->assertSame($order->id, $payment->order_id);
    }

    #[Test]
    public function a_new_payment_is_given_the_owner_of_its_order(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        [$order, $payment] = $this->placeOrder();

        $this->assertSame($order->owner_type, $payment->owner_type);
        $this->assertSame($order->owner_id, $payment->owner_id);
        $this->assertNotNull($payment->owner_id, 'a signed-in buyer owns it');
    }
}
