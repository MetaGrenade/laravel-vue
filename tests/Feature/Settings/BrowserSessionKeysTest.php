<?php

namespace Tests\Feature\Settings;

use App\Models\User;
use App\Support\Security\BrowserSessions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A session id is what a browser shows the site to be signed in: whoever has it is that browser. The Security page used to print the id of
 * every signed-in browser in the page, where any script on it (and anyone reading the page source) could take it. The page names a session
 * by a key made from the id with the app key instead, and ending one is asked by that key. docs/two-factor.md, "Browser sessions".
 */
class BrowserSessionKeysTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['session.driver' => 'database']);
        app('session')->forgetDrivers();
    }

    /**
     * @return array{id: string, user_id: int, ip_address: string, user_agent: string, payload: string, last_activity: int}
     */
    private function sessionRow(User $user): array
    {
        return [
            'id' => Str::random(40),
            'user_id' => $user->id,
            'ip_address' => '203.0.113.9',
            'user_agent' => 'Some other browser',
            'payload' => '',
            'last_activity' => now()->timestamp,
        ];
    }

    /**
     * Make the requests with this session id, the way a browser sends its session cookie.
     */
    private function asBrowser(string $sessionId): static
    {
        return $this->withCookie((string) config('session.cookie'), $sessionId);
    }

    #[Test]
    public function the_page_carries_no_session_id(): void
    {
        $user = User::factory()->create();
        $current = $this->sessionRow($user);
        $rows = [$this->sessionRow($user), $this->sessionRow($user)];
        DB::table('sessions')->insert([$current, ...$rows]);
        $currentId = $current['id'];

        $response = $this->actingAs($user)->asBrowser($currentId)->get(route('security.edit'))->assertOk();

        $this->assertSame($currentId, session()->getId(), 'the request was made by the listed browser');

        $response->assertInertia(fn (Assert $page) => $page
            ->has('sessions', 3)
            ->has('sessions.0', fn (Assert $session) => $session
                ->has('key')
                ->has('ip_address')
                ->has('user_agent')
                ->has('last_active_at')
                ->has('last_active_for_humans')
                ->has('is_current_device')));

        $html = $response->getContent();

        foreach ([...array_column($rows, 'id'), $currentId] as $id) {
            $this->assertStringNotContainsString($id, (string) $html, 'a session id is in the page');
        }

        $sessions = collect($response->viewData('page')['props']['sessions']);
        $this->assertSame(1, $sessions->where('is_current_device', true)->count());
        $this->assertSame(BrowserSessions::key($currentId), $sessions->firstWhere('is_current_device', true)['key']);
    }

    #[Test]
    public function a_session_is_ended_by_its_key(): void
    {
        $user = User::factory()->create();
        $row = $this->sessionRow($user);
        DB::table('sessions')->insert($row);

        $this->actingAs($user)->delete(route('security.sessions.destroy', BrowserSessions::key($row['id'])))
            ->assertRedirect()
            ->assertSessionHas('status', 'session-revoked');

        $this->assertDatabaseMissing('sessions', ['id' => $row['id']]);
    }

    #[Test]
    public function the_raw_id_ends_nothing(): void
    {
        $user = User::factory()->create();
        $row = $this->sessionRow($user);
        DB::table('sessions')->insert($row);

        $this->actingAs($user)->delete(route('security.sessions.destroy', $row['id']))
            ->assertRedirect()
            ->assertSessionHas('status', 'session-not-found');

        $this->assertDatabaseHas('sessions', ['id' => $row['id']]);
    }

    #[Test]
    public function the_key_of_someone_elses_session_ends_nothing(): void
    {
        $user = User::factory()->create();
        $theirs = $this->sessionRow(User::factory()->create());
        DB::table('sessions')->insert($theirs);

        $this->actingAs($user)->delete(route('security.sessions.destroy', BrowserSessions::key($theirs['id'])))
            ->assertSessionHas('status', 'session-not-found');

        $this->assertDatabaseHas('sessions', ['id' => $theirs['id']]);
    }

    #[Test]
    public function the_key_of_this_browser_keeps_it(): void
    {
        $user = User::factory()->create();

        $current = $this->sessionRow($user);
        DB::table('sessions')->insert($current);
        $currentId = $current['id'];

        $this->actingAs($user)->asBrowser($currentId)->delete(route('security.sessions.destroy', BrowserSessions::key($currentId)))
            ->assertSessionHas('status', 'current-session-retained');

        $this->assertDatabaseHas('sessions', ['id' => $currentId]);
    }

    #[Test]
    public function the_key_depends_on_the_app_key(): void
    {
        $id = Str::random(40);
        $before = BrowserSessions::key($id);

        $this->assertSame(64, strlen($before));
        $this->assertStringNotContainsString($id, $before);
        $this->assertNotSame($before, BrowserSessions::key(Str::random(40)));

        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);

        $this->assertNotSame($before, BrowserSessions::key($id));
    }
}
