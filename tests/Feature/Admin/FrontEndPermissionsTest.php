<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * What the pages ask about permissions before they show a link or a button (resources/js/composables/usePermissions.ts), against
 * what the server does. The pages themselves show an administrator everything, which tests/e2e drives (docs/acp-permissions.md).
 */
class FrontEndPermissionsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    /**
     * An administrator is shown a link or a button whatever it asks for, so a name that is no permission would hide it from
     * everybody else without an administrator seeing anything wrong.
     */
    #[Test]
    public function every_permission_the_pages_ask_about_is_one_the_role_seeder_makes(): void
    {
        $asked = [];

        foreach (File::allFiles(resource_path('js')) as $file) {
            preg_match_all('/\b(?:hasPermission|can)\(\s*\'([a-z_.| -]+\.acp\.[a-z_.| -]+)\'/', $file->getContents(), $matches);

            foreach ($matches[1] as $names) {
                foreach (explode('|', $names) as $name) {
                    $asked[trim($name)] = str_replace('\\', '/', $file->getRelativePathname());
                }
            }
        }

        $this->assertGreaterThan(40, count($asked), 'the pages were not read');
        $this->assertSame([], array_diff_key($asked, Permission::query()->pluck('name', 'name')->all()), 'asked about, and made by nothing');
    }

    /**
     * The browser is given the names of the permissions a person has been given, and the role names. For an administrator the first do
     * not say what the server allows, so the pages go by the role: every page the menu then links to has to open.
     */
    #[Test]
    public function an_administrator_whose_role_lists_nothing_opens_every_page_the_admin_menu_links_to(): void
    {
        Role::findByName('admin')->syncPermissions([]);
        $admin = User::factory()->create();
        $admin->syncRoles(['admin']);

        preg_match_all('#href: \'(/acp/[a-z/-]+)\'#', File::get(resource_path('js/layouts/acp/AdminLayout.vue')), $matches);

        $this->assertGreaterThan(30, count($matches[1]), 'the menu was not read');

        foreach ($matches[1] as $address) {
            $response = $this->actingAs($admin->fresh())->get($address);

            $this->assertSame(200, $response->getStatusCode(), $address);
            $response->assertInertia(fn ($page) => $page->where('auth.permissions', [])->where('auth.user.roles.0.name', 'admin'));
        }
    }
}
