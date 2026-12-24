<?php

namespace Tests\Feature\Api;

use App\Models\PersonalAccessToken;
use App\Models\TokenLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class TokenQuotaTest extends TestCase
{
    use RefreshDatabase;

    private function signInAdmin(): User
    {
        $role = Role::firstOrCreate(['name' => 'admin']);
        $admin = User::factory()->create();
        $admin->assignRole($role);

        $this->actingAs($admin);

        return $admin;
    }

    private function createTokenLog(PersonalAccessToken $token, array $overrides = []): TokenLog
    {
        $log = new TokenLog([
            'personal_access_token_id' => $token->id,
            'token_name' => $token->name,
            'route' => $overrides['route'] ?? '/api/example',
            'method' => $overrides['method'] ?? 'GET',
            'status' => $overrides['status'] ?? 'success',
            'http_status' => $overrides['http_status'] ?? 200,
        ]);

        $createdAt = $overrides['created_at'] ?? Carbon::now();
        $updatedAt = $overrides['updated_at'] ?? $createdAt;

        $log->created_at = $createdAt;
        $log->updated_at = $updatedAt;

        $log->save();

        return $log;
    }

    public function test_token_requests_are_throttled_when_daily_quota_exceeded(): void
    {
        $user = User::factory()->create();
        $newToken = $user->createToken('Integration Test');

        $accessToken = $newToken->accessToken;
        $accessToken->forceFill([
            'hourly_quota' => 10,
            'daily_quota' => 2,
        ])->save();

        $plainText = $newToken->plainTextToken;

        $headers = [
            'Authorization' => 'Bearer '.$plainText,
            'Accept' => 'application/json',
        ];

        $this->withHeaders($headers)->getJson('/api/user')->assertOk();
        $this->withHeaders($headers)->getJson('/api/user')->assertOk();

        $response = $this->withHeaders($headers)->getJson('/api/user');

        $response->assertStatus(429)
            ->assertJson([
                'message' => 'API quota exceeded for this token.',
                'limit' => 2,
                'period' => 'day',
            ]);

        $this->assertTrue($response->headers->has('Retry-After'));
        $this->assertSame(2, TokenLog::where('personal_access_token_id', $accessToken->id)->count());
    }

    /**
     * @return array<string, array{string, string, int}>
     */
    public static function quotaWindows(): array
    {
        return [
            'an hour' => ['hourly_quota', 'hour', 3600],
            'a day' => ['daily_quota', 'day', 86400],
        ];
    }

    #[DataProvider('quotaWindows')]
    public function test_a_refusal_says_how_long_until_the_oldest_call_leaves_the_window(string $quota, string $period, int $window): void
    {
        $this->travelTo(Carbon::parse('2026-01-15 12:00:00.600000'));

        $newToken = User::factory()->create()->createToken('Integration Test');
        $newToken->accessToken->forceFill([$quota => 2])->save();

        // The oldest call counts until it is older than the window, one second after it is exactly that old.
        $this->createTokenLog($newToken->accessToken, ['created_at' => now()->subSeconds($window - 1800)]);
        $this->createTokenLog($newToken->accessToken, ['created_at' => now()->subSeconds(60)]);

        $this->withToken($newToken->plainTextToken)->getJson('/api/user')
            ->assertTooManyRequests()
            ->assertHeader('Retry-After', '1801')
            ->assertJsonPath('period', $period)
            ->assertJsonPath('retry_after', 1801);

        // Within the minute the answer is cached for, the wait still gets shorter.
        $this->travel(20)->seconds();

        $this->withToken($newToken->plainTextToken)->getJson('/api/user')
            ->assertTooManyRequests()
            ->assertHeader('Retry-After', '1781')
            ->assertJsonPath('retry_after', 1781);
    }

    public function test_a_client_that_waits_as_long_as_it_was_told_is_let_in(): void
    {
        $this->travelTo(Carbon::parse('2026-01-15 12:00:00'));

        $newToken = User::factory()->create()->createToken('Integration Test');
        $newToken->accessToken->forceFill(['hourly_quota' => 1])->save();

        $this->createTokenLog($newToken->accessToken, ['created_at' => now()->subSeconds(3600 - 10)]);

        $this->withToken($newToken->plainTextToken)->getJson('/api/user')
            ->assertTooManyRequests()
            ->assertHeader('Retry-After', '11');

        $this->travel(10)->seconds();

        $this->withToken($newToken->plainTextToken)->getJson('/api/user')
            ->assertTooManyRequests()
            ->assertHeader('Retry-After', '1');

        // The count was cached less than a minute ago, and must not outlive the call it counted.
        $this->travel(1)->seconds();

        $this->withToken($newToken->plainTextToken)->getJson('/api/user')->assertOk();
    }

    public function test_token_dashboard_includes_quota_metrics(): void
    {
        $this->signInAdmin();

        $tokenOwner = User::factory()->create();
        $newToken = $tokenOwner->createToken('Metrics Token');
        $token = $newToken->accessToken;
        $token->forceFill([
            'hourly_quota' => 5,
            'daily_quota' => 20,
        ])->save();

        $now = Carbon::now();

        $this->createTokenLog($token, ['created_at' => $now->copy()->subMinutes(10)]);
        $this->createTokenLog($token, ['created_at' => $now->copy()->subMinutes(45)]);
        $this->createTokenLog($token, ['created_at' => $now->copy()->subHours(5)]);
        $this->createTokenLog($token, ['created_at' => $now->copy()->subDays(2)]);

        $response = $this->get(route('acp.tokens.index'));

        $response->assertOk();

        $response->assertInertia(fn (Assert $page) => $page
            ->component('acp/Tokens')
            ->where('tokens.data.0.hourly_quota', 5)
            ->where('tokens.data.0.daily_quota', 20)
            ->where('tokens.data.0.hourly_usage', 2)
            ->where('tokens.data.0.daily_usage', 3)
        );
    }
}
