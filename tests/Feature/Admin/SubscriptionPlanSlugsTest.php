<?php

namespace Tests\Feature\Admin;

use App\Models\SubscriptionPlan;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A plan with no address typed gets one from its name, in the model. A name with nothing in it to make an address from (a row of emoji) made an
 * empty one, and the second such plan was refused by the unique column; two plans of the same name are refused by the form, but not when they
 * are made in code (a seeder, an import).
 */
class SubscriptionPlanSlugsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    /**
     * @return array<string, mixed>
     */
    private function fields(string $name, string $priceId): array
    {
        return [
            'name' => $name,
            'stripe_price_id' => $priceId,
            'interval' => 'month',
            'price' => 1200,
            'currency' => 'usd',
            'features' => ['One'],
            'is_active' => true,
        ];
    }

    #[Test]
    public function plans_with_a_name_that_has_no_letters_in_it_each_get_an_address(): void
    {
        $staff = User::factory()->create();
        $staff->givePermissionTo(['billing.acp.view', 'billing.acp.create']);

        $this->actingAs($staff)->post(route('acp.billing.plans.store'), $this->fields('🚀🚀', 'price_first'))->assertSessionHasNoErrors();
        $this->actingAs($staff)->post(route('acp.billing.plans.store'), $this->fields('🚀🚀', 'price_second'))->assertSessionHasNoErrors();

        $slugs = SubscriptionPlan::query()->orderBy('id')->pluck('slug')->all();

        $this->assertCount(2, $slugs);
        $this->assertNotContains('', $slugs);
        $this->assertCount(2, array_unique($slugs));
    }

    #[Test]
    public function a_plan_made_in_code_without_an_address_gets_one_from_its_name_that_nobody_else_has(): void
    {
        $first = SubscriptionPlan::factory()->create(['name' => 'Pro', 'slug' => null]);
        $second = SubscriptionPlan::factory()->create(['name' => 'Pro', 'slug' => null]);

        $this->assertSame('pro', $first->slug);
        $this->assertSame('pro-1', $second->slug);
    }

    #[Test]
    public function a_plan_made_with_an_address_keeps_it(): void
    {
        $plan = SubscriptionPlan::factory()->create(['name' => 'Pro', 'slug' => 'the-one-i-chose']);

        $this->assertSame('the-one-i-chose', $plan->slug);
    }
}
