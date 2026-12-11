<?php

namespace Tests\Feature\Http;

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\AuditLog;
use App\Models\User;
use App\Support\Impersonation\Impersonation;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * What is flashed for the next page (a notice, a form's errors, a key shown once) is still there when the page asks for something else first
 * (App\Http\Middleware\KeepFlashForNextPage). A browser does that whenever a request it makes by itself lands between a redirect and the page
 * it leads to.
 */
class FlashForNextPageTest extends TestCase
{
    use RefreshDatabase;

    /**
     * What a page asks for beside its visits.
     *
     * @return array<string, array{string, string, array<string, string>}>
     */
    public static function besideThePage(): array
    {
        return [
            'a search as you type' => ['/search?q=anything'],
            'what a settings page loads as it opens' => ['/discord/user/notification-preferences'],
            'a request to the API from the site' => ['/api/v1/blogs'],
        ];
    }

    private function askBesideThePage(string $uri = '/search?q=anything'): TestResponse
    {
        // The address it comes from is what makes a request to the API one from the site, which has the session.
        return $this->getJson($uri, ['Referer' => config('app.url')]);
    }

    private function createKey(User $user): void
    {
        $this->actingAs($user)
            ->post(route('settings.api-keys.store'), ['name' => 'Script', 'scopes' => ['profile:read'], 'expires_in' => '90', 'current_password' => 'password'])
            ->assertRedirect(route('settings.api-keys.index'));
    }

    #[Test]
    #[DataProvider('besideThePage')]
    public function a_notice_and_a_key_shown_once_wait_for_the_page(string $uri): void
    {
        $this->createKey(User::factory()->create());

        $this->askBesideThePage($uri)->assertSuccessful();
        $this->askBesideThePage($uri)->assertSuccessful();

        $this->get(route('settings.api-keys.index'))->assertInertia(fn (Assert $page) => $page
            ->where('flash.success', 'API key created.')
            ->where('flash.plain_text_token', fn (?string $token): bool => (string) $token !== ''));

        // The page has had them. They are not kept for another.
        $this->askBesideThePage($uri)->assertSuccessful();

        $this->get(route('settings.api-keys.index'))->assertInertia(fn (Assert $page) => $page
            ->where('flash.success', null)
            ->where('flash.plain_text_token', null));
    }

    #[Test]
    public function a_forms_errors_wait_for_the_page(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->from(route('profile.edit'))
            ->patch(route('profile.update'), ['nickname' => '', 'email' => $user->email])
            ->assertRedirect(route('profile.edit'));

        $this->askBesideThePage();

        $this->get(route('profile.edit'))->assertInertia(fn (Assert $page) => $page->has('errors.nickname'));
    }

    /**
     * @return array<string, array{string, string, int}>
     */
    public static function askedForInAView(): array
    {
        return [
            'live updates, which are turned away' => ['POST', '/broadcasting/auth', 403],
            'what a page loads as it opens, which is served' => ['GET', '/discord/user/notification-preferences', 200],
        ];
    }

    #[Test]
    #[DataProvider('askedForInAView')]
    public function a_change_refused_in_a_read_only_view_is_still_said(string $method, string $uri, int $status): void
    {
        $this->seed(RolePermissionSeeder::class);
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        $customer = User::factory()->create(['nickname' => 'Jane Customer']);

        $this->actingAs($admin)->withSession([Impersonation::SESSION_KEY => [
            'admin_id' => $admin->id,
            'user_id' => $customer->id,
            'reason' => 'Ticket 4411: cannot see their invoice',
            'started_at' => now()->getTimestamp(),
            'expires_at' => now()->addMinutes(30)->getTimestamp(),
            'views' => 0,
        ]]);

        $this->from(route('profile.edit'))
            ->patch(route('profile.update'), ['nickname' => 'Changed', 'email' => $customer->email])
            ->assertStatus(303);

        $this->json($method, $uri, ['socket_id' => '1234.5678', 'channel_name' => 'private-App.Models.User.'.$customer->id])->assertStatus($status);

        $this->get(route('profile.edit'))->assertInertia(fn (Assert $page) => $page
            ->where('flash.error', 'This is a read-only view: nothing can be changed while you are viewing as Jane Customer.')
            // Without this the form on the page reports "Saved.".
            ->has('errors.impersonation'));
    }

    #[Test]
    public function a_visit_inside_the_app_uses_the_message_up(): void
    {
        $this->createKey(User::factory()->create());

        $visit = [
            'X-Inertia' => 'true',
            'X-Requested-With' => 'XMLHttpRequest',
            'Accept' => 'text/html, application/xhtml+xml',
            'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
        ];

        $this->get(route('settings.api-keys.index'), $visit)->assertOk()->assertJsonPath('props.flash.success', 'API key created.');
        $this->get(route('settings.api-keys.index'), $visit)->assertOk()->assertJsonPath('props.flash.success', null);
    }

    #[Test]
    public function an_error_that_is_waiting_is_not_taken_for_a_failure_of_the_request_beside_the_page(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $admin = User::factory()->create();
        $admin->assignRole('admin');

        // An error from the request before, waiting for its page.
        $this->actingAs($admin)->startSession();
        session()->flash('error', 'Something else did not work.');
        session()->save();

        $this->postJson(route('acp.blog-categories.store'), ['name' => 'News'])->assertRedirect();

        $this->assertSame(AuditLog::SUCCEEDED, AuditLog::query()->latest('id')->sole()->outcome);
        $this->assertSame('Something else did not work.', session('error'));
    }
}
