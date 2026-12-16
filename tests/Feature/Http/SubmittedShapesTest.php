<?php

namespace Tests\Feature\Http;

use App\Models\Address;
use App\Models\Entitlement;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductOption;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\Support\InteractsWithCommerce;
use Tests\TestCase;

/**
 * A form field that expects text must refuse a list (`password[]=x`, which PHP hands over as an array), not answer 500. Nobody's
 * browser sends this; a scanner or a hand-written request does. The query string has its own test, {@see QueryStringShapesTest}.
 *
 * The places that failed all used a value before, or regardless of, the rule that says it is text: the `current_password` rule (and
 * the page that confirms a password, which has no rule), code that tidies input before it is validated, and checks that run after it.
 */
class SubmittedShapesTest extends TestCase
{
    use InteractsWithCommerce;
    use RefreshDatabase;

    private const LIST = ['x'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    private function administrator(): User
    {
        $admin = User::factory()->create();
        $admin->assignRole('admin');

        return $admin;
    }

    /** @param array<string, mixed> $data */
    private function submit(string $method, string $uri, array $data): TestResponse
    {
        return $this->from('/dashboard')->{$method}($uri, $data);
    }

    /** @return array<string, array{string, string, string, array<string, mixed>}> the form, where it goes, and its password field */
    public static function formsThatAskForThePassword(): array
    {
        return [
            'the password confirmation page' => ['post', '/confirm-password', 'password', []],
            'changing the password' => ['put', '/settings/password', 'current_password', ['password' => 'A-new-passw0rd!', 'password_confirmation' => 'A-new-passw0rd!']],
            'signing out the other browsers' => ['post', '/settings/security/sessions/others', 'password', []],
            'deleting the account' => ['delete', '/settings/profile', 'password', []],
            'changing the email address' => ['patch', '/settings/profile', 'current_password', ['nickname' => 'Someone', 'email' => 'new@example.com']],
            'creating an API key' => ['post', '/settings/api-keys', 'current_password', ['name' => 'phone']],
        ];
    }

    /** @param array<string, mixed> $data */
    #[Test]
    #[DataProvider('formsThatAskForThePassword')]
    public function a_list_sent_as_the_password_is_refused_and_nothing_changes(string $method, string $uri, string $field, array $data): void
    {
        $user = User::factory()->create(['email' => 'old@example.com']);
        $this->actingAs($user);

        $this->submit($method, $uri, $data + [$field => self::LIST])
            ->assertRedirect('/dashboard')
            ->assertSessionHasErrors($field)
            ->assertSessionMissing('auth.password_confirmed_at');

        $this->assertModelExists($user);
        $this->assertSame('old@example.com', $user->fresh()->email);
        $this->assertTrue(Hash::check('password', $user->fresh()->password));
        $this->assertSame(0, $user->tokens()->count());
    }

    #[Test]
    public function a_list_sent_as_the_password_does_not_rotate_an_api_key(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('phone')->accessToken;
        $this->actingAs($user);

        $this->submit('post', "/settings/api-keys/{$token->id}/rotate", ['current_password' => self::LIST])
            ->assertRedirect('/dashboard')
            ->assertSessionHasErrors('current_password');

        $this->assertSame($token->token, $token->fresh()->token);
    }

    #[Test]
    public function every_rule_that_checks_the_current_password_first_makes_sure_it_is_text(): void
    {
        // `current_password` hashes what it is given, and Laravel goes on to it after `required` and `string` have failed. Only `bail`
        // stops there, and only with `string` in front.
        $found = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path())) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            preg_match_all('/\[[^\[\]]*,\s*\'current_password[^\[\]]*\]/', (string) file_get_contents($file->getPathname()), $lists);

            foreach ($lists[0] as $list) {
                if (preg_match('/^\[\s*\'bail\',.*\'string\',.*\'current_password/s', $list) !== 1) {
                    $found[] = $file->getFilename().': '.$list;
                }
            }
        }

        $this->assertSame([], $found, "Write these as ['bail', 'required', 'string', 'current_password']:\n".implode("\n", $found));
    }

    #[Test]
    public function a_list_sent_as_the_country_of_a_saved_address_is_refused(): void
    {
        $user = User::factory()->create();
        $address = Address::factory()->forOwner($user)->create(['country' => 'GB']);
        $this->actingAs($user);
        $fields = ['name' => 'Ada Buyer', 'line1' => '1 Test Street', 'city' => 'London', 'postal_code' => 'N1 1AA', 'country' => self::LIST];

        foreach ([['post', '/settings/addresses'], ['put', "/settings/addresses/{$address->id}"]] as [$method, $uri]) {
            $this->submit($method, $uri, $fields)->assertRedirect('/dashboard')->assertSessionHasErrors('country');
        }

        $this->assertSame(1, Address::count());
        $this->assertSame('GB', $address->fresh()->country);
    }

    #[Test]
    public function a_list_sent_as_the_country_at_checkout_is_refused(): void
    {
        $this->setUpCommerce();
        $this->cartWith(Product::factory()->priced('25.00')->stocked(5)->create());

        $this->submit('post', '/checkout', $this->checkoutPayload(['shipping_address' => ['country' => self::LIST]]))
            ->assertRedirect('/dashboard')
            ->assertSessionHasErrors('shipping_address.country');

        $this->submit('post', '/checkout', $this->checkoutPayload([
            'billing_same_as_shipping' => false,
            'billing_address' => ['country' => self::LIST] + $this->addressFields(),
        ]))->assertRedirect('/dashboard')->assertSessionHasErrors('billing_address.country');

        $this->assertSame(0, Order::count());
    }

    #[Test]
    public function a_list_where_a_product_option_expects_text_is_refused(): void
    {
        $product = Product::factory()->create();
        $option = ProductOption::create(['product_id' => $product->id, 'name' => 'Colour', 'display_name' => 'Colour', 'position' => 1]);
        $this->actingAs($this->administrator());
        $store = "/acp/commerce/products/{$product->id}/options";

        // The display name is only looked at when the name is text.
        $this->submit('post', $store, ['name' => 'Size', 'display_name' => self::LIST])
            ->assertRedirect('/dashboard')->assertSessionHasErrors('display_name');
        $this->submit('post', $store, ['name' => 'Size', 'values' => [self::LIST]])
            ->assertRedirect('/dashboard')->assertSessionHasErrors('values.0');
        $this->submit('put', "/acp/commerce/options/{$option->id}", ['name' => 'Colour', 'display_name' => 'Colour', 'values' => ['Red', self::LIST]])
            ->assertRedirect('/dashboard')->assertSessionHasErrors('values.1');

        $this->assertSame(1, ProductOption::count());
        $this->assertSame(0, $option->values()->count());
    }

    /** @return array<string, array{string}> */
    public static function planFields(): array
    {
        return ['the address' => ['slug'], 'the description' => ['description'], 'the currency' => ['currency'], 'the price' => ['price']];
    }

    #[Test]
    #[DataProvider('planFields')]
    public function a_list_where_a_plan_expects_one_value_is_refused(string $field): void
    {
        $this->actingAs($this->administrator());
        $plan = SubscriptionPlan::factory()->create(['price' => 500]);
        $fields = [
            'name' => 'Pro', 'stripe_price_id' => 'price_probe', 'interval' => 'month', 'price' => 1000, 'currency' => 'USD', 'is_active' => true,
        ];

        foreach ([['post', '/acp/billing/plans'], ['put', "/acp/billing/plans/{$plan->id}"]] as [$method, $uri]) {
            $this->submit($method, $uri, [$field => self::LIST] + $fields)->assertRedirect('/dashboard')->assertSessionHasErrors($field);
        }

        $this->assertSame(1, SubscriptionPlan::count());
        $this->assertSame(500, $plan->fresh()->price);
    }

    #[Test]
    public function a_list_where_a_support_time_is_expected_is_refused(): void
    {
        $this->actingAs($this->administrator());

        foreach (['priority_escalations.low.after', 'priority_escalations.low.to', 'reassign_after.low'] as $field) {
            $data = ['priority_escalations' => ['low' => ['after' => '2 days', 'to' => 'medium']], 'reassign_after' => ['low' => '1 day']];
            data_set($data, $field, self::LIST);

            $this->submit('put', '/acp/support/sla', $data)->assertRedirect('/dashboard')->assertSessionHasErrors($field);
        }
    }

    #[Test]
    public function a_list_inside_a_list_of_an_automatic_moderation_rule_is_refused(): void
    {
        $this->actingAs($this->administrator());

        foreach (['words' => 'phrases', 'links' => 'blocked_domains'] as $type => $setting) {
            $this->submit('post', '/acp/forums/automod', ['name' => 'Probe', 'type' => $type, 'action' => 'hold', 'settings' => [$setting => [self::LIST]]])
                ->assertRedirect('/dashboard')
                ->assertSessionHasErrors("settings.{$setting}.0");
        }

        $this->assertDatabaseCount('automod_rules', 0);
    }

    #[Test]
    public function a_list_sent_as_the_entitlement_of_a_row_is_refused(): void
    {
        $this->actingAs($this->administrator());
        $plan = SubscriptionPlan::factory()->create();
        Entitlement::factory()->create();

        $this->submit('put', "/acp/billing/plans/{$plan->id}/entitlements", ['entitlements' => [['id' => self::LIST]]])
            ->assertRedirect('/dashboard')
            ->assertSessionHasErrors('entitlements.0.id');

        $this->assertDatabaseCount('subscription_plan_entitlements', 0);
    }
}
