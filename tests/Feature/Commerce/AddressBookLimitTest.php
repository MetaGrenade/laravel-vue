<?php

namespace Tests\Feature\Commerce;

use App\Models\Address;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\InteractsWithCommerce;
use Tests\TestCase;

/**
 * The address book holds `COMMERCE_ADDRESSES_MAX` addresses (20 by default): the page says when it is full, the server refuses one more
 * however it is asked, and checkout still takes an order with an address it cannot save.
 */
class AddressBookLimitTest extends TestCase
{
    use InteractsWithCommerce;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpCommerce();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function fields(array $overrides = []): array
    {
        return array_replace([
            'name' => 'Ada Lovelace',
            'line1' => '12 Analytical Way',
            'city' => 'London',
            'postal_code' => 'N1 1AA',
            'country' => 'GB',
        ], $overrides);
    }

    private function bookWith(User $user, int $count): void
    {
        Address::factory()->forOwner($user)->default()->create();
        Address::factory()->count($count - 1)->forOwner($user)->create();
    }

    #[Test]
    public function the_twentieth_address_is_accepted_and_the_twenty_first_refused(): void
    {
        $user = User::factory()->create();
        $this->bookWith($user, 19);

        $this->actingAs($user)->post(route('settings.addresses.store'), $this->fields(['line1' => 'Twentieth']))
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertSame(20, Address::query()->ownedBy($user)->count());

        $this->actingAs($user)->post(route('settings.addresses.store'), $this->fields(['line1' => 'Twenty-first']))
            ->assertRedirect()
            ->assertSessionHasErrors('address_book');

        $this->assertSame(
            'Your address book is full: it holds 20 addresses. Remove one to add another.',
            session('errors')->get('address_book')[0],
        );
        $this->assertSame(20, Address::query()->ownedBy($user)->count());
        $this->assertFalse(Address::query()->where('line1', 'Twenty-first')->exists());
    }

    #[Test]
    public function a_full_book_is_said_before_the_fields_are_checked(): void
    {
        $user = User::factory()->create();
        $this->bookWith($user, 20);

        $this->actingAs($user)->post(route('settings.addresses.store'), ['name' => ''])
            ->assertSessionHasErrors('address_book')
            ->assertSessionDoesntHaveErrors(['name', 'line1']);
    }

    #[Test]
    public function the_setting_is_honoured(): void
    {
        config(['commerce.addresses.max' => 3]);
        $user = User::factory()->create();
        $this->bookWith($user, 2);

        $this->actingAs($user)->post(route('settings.addresses.store'), $this->fields())->assertSessionHasNoErrors();
        $this->actingAs($user)->post(route('settings.addresses.store'), $this->fields(['line1' => 'Fourth']))
            ->assertSessionHasErrors('address_book');

        $this->assertStringContainsString('it holds 3 addresses', session('errors')->get('address_book')[0]);
        $this->assertSame(3, Address::query()->ownedBy($user)->count());
    }

    #[Test]
    public function a_book_of_one_says_so_in_the_singular(): void
    {
        config(['commerce.addresses.max' => 1]);
        $user = User::factory()->create();
        $this->bookWith($user, 1);

        $this->actingAs($user)->post(route('settings.addresses.store'), $this->fields())->assertSessionHasErrors('address_book');

        $this->assertSame('Your address book is full: it holds one address. Remove it to add another.', session('errors')->get('address_book')[0]);
    }

    #[Test]
    public function the_book_is_per_member(): void
    {
        $full = User::factory()->create();
        $this->bookWith($full, 20);
        $other = User::factory()->create();

        $this->actingAs($other)->post(route('settings.addresses.store'), $this->fields())->assertSessionHasNoErrors();

        $this->assertSame(1, Address::query()->ownedBy($other)->count());
    }

    #[Test]
    public function editing_deleting_and_choosing_the_default_still_work_when_full(): void
    {
        $user = User::factory()->create();
        $this->bookWith($user, 20);
        [$first, $second] = Address::query()->ownedBy($user)->orderBy('id')->take(2)->get()->all();

        $this->actingAs($user)->put(route('settings.addresses.update', $second), $this->fields(['label' => 'Work']))->assertSessionHasNoErrors();
        $this->assertSame('Work', $second->refresh()->label);

        $this->actingAs($user)->put(route('settings.addresses.default', $second))->assertSessionHasNoErrors();
        $this->assertTrue($second->refresh()->is_default);

        $this->actingAs($user)->delete(route('settings.addresses.destroy', $first))->assertSessionHasNoErrors();
        $this->assertSame(19, Address::query()->ownedBy($user)->count());

        // And with one gone there is room again.
        $this->actingAs($user)->post(route('settings.addresses.store'), $this->fields())->assertSessionHasNoErrors();
        $this->assertSame(20, Address::query()->ownedBy($user)->count());
    }

    #[Test]
    public function the_page_says_whether_the_book_is_full(): void
    {
        $user = User::factory()->create();
        $this->bookWith($user, 19);

        $this->actingAs($user)->get(route('settings.addresses.index'))
            ->assertInertia(fn (Assert $page) => $page->where('limit', 20)->where('full', false)->has('addresses', 19));

        Address::factory()->forOwner($user)->create();

        $this->actingAs($user)->get(route('settings.addresses.index'))
            ->assertInertia(fn (Assert $page) => $page->where('limit', 20)->where('full', true)->has('addresses', 20));
    }

    /**
     * Two adds at once into a book with room for one. The second request is played here by inserting a row right after this one's
     * first look (the quick count before the fields are checked), as if the other had saved in between: the count that decides is
     * taken again under the lock, so this one is refused and the book stays at 20.
     */
    #[Test]
    public function an_add_that_loses_the_race_for_the_last_place_is_refused(): void
    {
        $user = User::factory()->create();
        $this->bookWith($user, 19);
        $inserted = false;

        DB::listen(function (QueryExecuted $query) use ($user, &$inserted) {
            if (! $inserted && preg_match('/^select count\(\*\) as ["`]?aggregate["`]? from ["`]addresses["`]/', $query->sql) === 1) {
                $inserted = true;
                DB::table('addresses')->insert([
                    'owner_type' => $user->getMorphClass(),
                    'owner_id' => $user->id,
                    'is_default' => false,
                    'name' => 'The other request',
                    'line1' => '1 Elsewhere',
                    'city' => 'London',
                    'country' => 'GB',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });

        $this->actingAs($user)->post(route('settings.addresses.store'), $this->fields(['line1' => 'Lost the race']))
            ->assertSessionHasErrors('address_book');

        $this->assertTrue($inserted, 'the race was played');
        $this->assertSame(20, Address::query()->ownedBy($user)->count());
        $this->assertFalse(Address::query()->where('line1', 'Lost the race')->exists());
    }

    #[Test]
    public function checkout_takes_the_order_but_does_not_save_an_address_into_a_full_book(): void
    {
        $user = User::factory()->create();
        $this->bookWith($user, 20);
        $this->cartWith(Product::factory()->priced('10.00')->stocked(10)->create(), 1, $user);

        $this->actingAs($user)->post(route('shop.checkout.store'), $this->checkoutPayload(['save_addresses' => true]))
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertSame(1, Order::count(), 'the order is placed with its own copy of the address');
        $this->assertSame(20, Address::query()->ownedBy($user)->count());
        $this->assertFalse(Address::query()->where('line1', '1 Test Street')->exists());
    }

    #[Test]
    public function checkout_saves_into_the_last_place_and_no_further(): void
    {
        $user = User::factory()->create();
        $this->bookWith($user, 19);
        $this->cartWith(Product::factory()->priced('10.00')->stocked(10)->create(), 1, $user);

        // Both addresses typed: the shipping one takes the last place, the billing one is not saved.
        $this->actingAs($user)->post(route('shop.checkout.store'), $this->checkoutPayload([
            'billing_same_as_shipping' => false,
            'billing_address' => $this->addressFields(['country' => 'IE', 'postal_code' => 'D01 F5P2', 'city' => 'Dublin']),
            'save_addresses' => true,
        ]))->assertSessionHasNoErrors();

        $this->assertSame(20, Address::query()->ownedBy($user)->count());
        $this->assertTrue(Address::query()->where('line1', '1 Test Street')->where('country', 'GB')->exists());
        $this->assertFalse(Address::query()->where('country', 'IE')->exists());
    }

    #[Test]
    public function the_checkout_page_says_when_the_book_is_full(): void
    {
        $user = User::factory()->create();
        $this->bookWith($user, 19);
        $this->cartWith(Product::factory()->priced('10.00')->stocked(10)->create(), 1, $user);

        $this->actingAs($user)->get(route('shop.checkout'))
            ->assertInertia(fn (Assert $page) => $page->component('commerce/Checkout')->where('addressBookFull', false));

        Address::factory()->forOwner($user)->create();

        $this->actingAs($user)->get(route('shop.checkout'))
            ->assertInertia(fn (Assert $page) => $page->where('addressBookFull', true));
    }
}
