<?php

namespace Tests\Feature\Security;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * APP_DEBUG=true on a live site (APP_ENV=production): staff see a banner across the admin area, `php artisan about` fails a line, and
 * the site still starts (docs/security.md). The installer's line is in InstallCommandTest and RequirementsTest.
 */
class DebugModeWarningTest extends TestCase
{
    use RefreshDatabase;

    private function live(bool $debug = true): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        config(['app.debug' => $debug]);
    }

    private function staff(string $role = 'admin'): User
    {
        Role::findOrCreate($role);

        return User::factory()->create()->assignRole($role);
    }

    #[Test]
    public function staff_see_the_banner_in_the_admin_area_on_a_live_site_with_debug_on(): void
    {
        $this->live();

        foreach (['admin', 'editor', 'moderator'] as $role) {
            $this->actingAs($this->staff($role))
                ->get(route('acp.dashboard'))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page->where('debugModeExposed', true));
        }
    }

    #[Test]
    public function there_is_no_banner_away_from_a_live_site(): void
    {
        config(['app.debug' => true]);

        $this->actingAs($this->staff())
            ->get(route('acp.dashboard'))
            ->assertInertia(fn (Assert $page) => $page->where('debugModeExposed', false));
    }

    #[Test]
    public function there_is_no_banner_on_a_live_site_with_debug_off(): void
    {
        $this->live(debug: false);

        $this->actingAs($this->staff())
            ->get(route('acp.dashboard'))
            ->assertInertia(fn (Assert $page) => $page->where('debugModeExposed', false));
    }

    #[Test]
    public function members_and_visitors_are_never_told(): void
    {
        $this->live();

        $this->actingAs(User::factory()->create())
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('debugModeExposed', false));

        $this->app['auth']->forgetGuards();

        $this->get(route('login'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('debugModeExposed', false));
    }

    #[Test]
    public function the_about_command_fails_the_line_on_a_live_site_with_debug_on(): void
    {
        $this->live();

        $this->artisan('about', ['--only' => 'metaforger'])
            ->expectsOutputToContain('FAIL: set APP_DEBUG=false')
            ->assertSuccessful();
    }

    #[Test]
    public function the_about_command_passes_the_line_otherwise(): void
    {
        $this->live(debug: false);

        $this->artisan('about', ['--only' => 'metaforger'])
            ->doesntExpectOutputToContain('FAIL')
            ->assertSuccessful();

        $this->artisan('about', ['--only' => 'metaforger', '--json' => true])
            ->expectsOutputToContain('"debug_mode_on_a_live_site":"ok"')
            ->assertSuccessful();
    }
}
