<?php

namespace Tests\Feature;

use App\Enums\EntitlementType;
use App\Models\Entitlement;
use App\Models\TebexPackage;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Lang;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\InteractsWithTebex;
use Tests\TestCase;

/**
 * What a form says when a field of a list is refused: the name of the field as a person calls it, not its key. A field that is one of a
 * list (`social_links.0.url`) or sits inside another (`settings.max_links`) is shown by the validator as it is written in the rules
 * ("The social_links.0.url field must be a valid URL.", "The settings.max links field must be at least 0."), unless the language file
 * names it (`validation.attributes`).
 */
class FieldNamesInMessagesTest extends TestCase
{
    use InteractsWithTebex;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpTebex();
        $this->seed(RolePermissionSeeder::class);
    }

    private function admin(): User
    {
        return User::factory()->create()->assignRole('admin');
    }

    #[Test]
    public function a_link_on_a_profile_is_refused_in_the_words_of_the_page(): void
    {
        $member = User::factory()->create();

        $this->actingAs($member)->patch('/settings/profile', [
            'nickname' => $member->nickname,
            'email' => $member->email,
            'social_links' => [['label' => str_repeat('a', 256), 'url' => 'not an address'], ['label' => 'Fine', 'url' => 'https://example.com/me']],
        ])->assertSessionHasErrors([
            'social_links.0.label' => 'The link label field must not be greater than 255 characters.',
            'social_links.0.url' => 'The link address field must be a valid URL.',
        ])->assertSessionDoesntHaveErrors(['social_links.1.label', 'social_links.1.url']);
    }

    #[Test]
    public function the_settings_of_an_automod_rule_are_named_as_the_page_names_them(): void
    {
        $admin = $this->actingAs($this->admin());
        $base = ['name' => 'A rule', 'action' => 'hold', 'only_new_days' => null];

        $admin->post(route('acp.forums.automod.store'), $base + ['type' => 'links', 'settings' => ['max_links' => 101]])
            ->assertSessionHasErrors(['settings.max_links' => 'The link limit field must not be greater than 100.']);

        $admin->post(route('acp.forums.automod.store'), $base + ['type' => 'duplicate', 'settings' => ['minutes' => 0, 'copies' => 21]])
            ->assertSessionHasErrors([
                'settings.minutes' => 'The minutes field must be at least 1.',
                'settings.copies' => 'The copies field must not be greater than 20.',
            ]);

        $admin->post(route('acp.forums.automod.store'), $base + ['type' => 'rate', 'settings' => ['posts' => 101, 'minutes' => 10]])
            ->assertSessionHasErrors(['settings.posts' => 'The posts field must not be greater than 100.']);

        $admin->post(route('acp.forums.automod.store'), $base + ['type' => 'words', 'settings' => ['phrases' => [str_repeat('a', 121)]]])
            ->assertSessionHasErrors(['settings.phrases.0' => 'The phrase field must not be greater than 120 characters.']);
    }

    #[Test]
    public function the_amount_of_an_entitlement_is_called_an_amount(): void
    {
        $package = TebexPackage::factory()->create();
        $limit = Entitlement::factory()->create(['key' => 'seats', 'type' => EntitlementType::Limit]);

        $this->actingAs($this->admin())
            ->put(route('acp.commerce.tebex.packages.entitlements.update', $package), ['entitlements' => [['id' => $limit->id, 'value' => 0]]])
            ->assertSessionHasErrors(['entitlements.0.value' => 'The amount field must be at least 1.']);
    }

    #[Test]
    public function every_name_in_the_language_file_is_a_field_that_a_rule_names(): void
    {
        $names = array_keys(Arr::dot((array) Lang::get('validation.attributes', [], 'en')));
        $source = collect(File::allFiles(app_path()))->map(fn ($file) => File::get($file->getPathname()))->implode("\n");

        $this->assertGreaterThan(5, count($names), 'no field names were read');

        // A name that no rule has is a typo, or what is left of a field that was renamed: it would name nothing and look as if it worked.
        $unused = array_values(array_filter($names, fn (string $name) => ! str_contains($source, "'{$name}'") && ! str_contains($source, "\"{$name}\"")));

        $this->assertSame([], $unused, 'these names in lang/en/validation.php are in no rule under app/: '.implode(', ', $unused));
    }
}
