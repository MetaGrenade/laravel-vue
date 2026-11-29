<?php

namespace Tests\Feature\Database;

use App\Enums\OrderStatus;
use App\Jobs\AggregateSearchQueryStats;
use App\Jobs\PruneAuditLogs;
use App\Jobs\PruneFailedJobs;
use App\Jobs\PruneReadNotifications;
use App\Jobs\PruneSearchQueryLogs;
use App\Jobs\PruneTokenLogs;
use App\Jobs\PruneUsageEvents;
use App\Models\AuditLog;
use App\Models\DownloadGrant;
use App\Models\Order;
use App\Models\PersonalAccessToken;
use App\Models\Product;
use App\Models\ProductFile;
use App\Models\SearchQuery;
use App\Models\SearchQueryAggregate;
use App\Models\User;
use App\Support\Api\ApiKeys;
use App\Support\Commerce\OrderLifecycle;
use App\Support\Database\TimestampRange;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\InteractsWithCommerce;
use Tests\TestCase;

/**
 * Settings counted in days or months become dates, and a large count asks for a date nobody can keep: MySQL and MariaDB hold nothing after
 * January 2038 in a `timestamp` column, PostgreSQL refuses a year long enough ago, and a count large enough wraps round to the other side
 * of today. What lasts that long ends with the range (TimestampRange), and what would be deleted from before it is nothing.
 */
class LongLifetimesTest extends TestCase
{
    use InteractsWithCommerce;
    use RefreshDatabase;

    private const LAST = '2037-12-31 23:59:59';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-10-15 12:00:00'));
        Notification::fake();
    }

    /**
     * @return array<string, array{string, int, string}> today, the setting in days, when it ends
     */
    public static function lifetimes(): array
    {
        return [
            'a month' => ['2026-10-15 12:00:00', 30, '2026-11-14 12:00:00'],
            'ten years that end inside the range' => ['2026-10-15 12:00:00', 3650, '2036-10-12 12:00:00'],
            'ten years that end in its last year' => ['2027-06-01 12:00:00', 3650, '2037-05-29 12:00:00'],
            'ten years that end after it' => ['2028-06-01 12:00:00', 3650, self::LAST],
            'a century' => ['2026-10-15 12:00:00', 36500, self::LAST],
            'more days than date arithmetic takes' => ['2026-10-15 12:00:00', PHP_INT_MAX, self::LAST],
        ];
    }

    #[Test]
    #[DataProvider('lifetimes')]
    public function a_paid_order_is_completed_and_its_downloads_end_when_the_database_can_say(string $today, int $days, string $ends): void
    {
        $this->travelTo(CarbonImmutable::parse($today));
        Storage::fake('local');
        config(['commerce.downloads.disk' => 'local', 'commerce.downloads.expires_after_days' => $days]);
        $this->setUpCommerce();

        $product = Product::factory()->priced('15.00')->digital()->create();
        ProductFile::factory()->for($product)->withContents('the file')->create();
        $this->cartWith($product);
        $this->post(route('shop.checkout.store'), $this->checkoutPayload())->assertRedirect();
        $order = Order::query()->sole();

        // Paid directly: a webhook is signed against the real clock, which a travelled one does not match.
        app(OrderLifecycle::class)->markPaid($order, $order->payments()->sole());

        $this->assertSame(OrderStatus::Completed, $order->refresh()->status);
        $this->assertSame($ends, DownloadGrant::query()->sole()->expires_at->format('Y-m-d H:i:s'));
    }

    #[Test]
    #[DataProvider('lifetimes')]
    public function signing_in_over_the_api_makes_a_key_that_ends_when_the_database_can_say(string $today, int $days, string $ends): void
    {
        $this->travelTo(CarbonImmutable::parse($today));
        config(['api.sign_in.expiry_days' => $days]);
        $user = User::factory()->create();

        $this->postJson('/api/v1/auth/token', ['email' => $user->email, 'password' => 'password', 'device_name' => 'phone'])->assertCreated();

        $this->assertSame($ends, PersonalAccessToken::query()->sole()->expires_at->format('Y-m-d H:i:s'));
    }

    #[Test]
    public function a_key_for_a_year_made_in_the_last_year_of_the_range_ends_with_it(): void
    {
        $this->travelTo(CarbonImmutable::parse('2037-06-01 12:00:00'));

        $key = app(ApiKeys::class)->create(User::factory()->create(), 'Reporting', ['profile:read'], 365);

        $this->assertSame(self::LAST, $key->accessToken->expires_at->format('Y-m-d H:i:s'));
    }

    /** MySQL and MariaDB keep nothing by then. SQLite and PostgreSQL go on, and what starts then must not end before it starts. */
    #[Test]
    public function after_the_range_a_lifetime_and_a_retention_are_what_was_asked_for(): void
    {
        $this->travelTo(CarbonImmutable::parse('2040-03-01 12:00:00'));

        $this->assertSame('2040-05-30 12:00:00', TimestampRange::daysFromNow(90)->format('Y-m-d H:i:s'));
        $this->assertSame('2040-03-01 13:00:00', TimestampRange::ending(now()->addHour())->format('Y-m-d H:i:s'));
        $this->assertSame('2040-01-31 12:00:00', TimestampRange::daysAgo(30)->format('Y-m-d H:i:s'));
        $this->assertSame('2039-12-01 00:00:00', TimestampRange::monthsAgo(3)->format('Y-m-d H:i:s'));
    }

    #[Test]
    public function after_the_range_an_order_is_held_for_its_window(): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('MySQL and MariaDB keep no time this late.');
        }

        $this->travelTo(CarbonImmutable::parse('2040-03-01 12:00:00'));
        $this->setUpCommerce();

        [$order] = $this->placeOrder();

        $this->assertSame('2040-03-01 13:00:00', $order->expires_at->format('Y-m-d H:i:s'));
    }

    /**
     * @return array<string, array{class-string, string, string, int}> the job, its setting, its table, the count
     */
    public static function retentions(): array
    {
        $jobs = [
            'the API request log' => [PruneTokenLogs::class, 'api.token_log.retention_days', 'token_logs'],
            'the audit log' => [PruneAuditLogs::class, 'audit.retention_days', 'audit_logs'],
            'read notifications' => [PruneReadNotifications::class, 'notifications.read_retention_days', 'notifications'],
            'failed jobs' => [PruneFailedJobs::class, 'queue.failed.retention_days', 'failed_jobs'],
            'logged searches' => [PruneSearchQueryLogs::class, 'search.queries.retention_days', 'search_queries'],
            'usage events' => [PruneUsageEvents::class, 'billing.usage.retention_months', 'usage_events'],
        ];

        $cases = [];

        foreach ($jobs as $name => $job) {
            foreach (['longer than the range' => 999_999_999, 'longer than date arithmetic takes' => PHP_INT_MAX] as $length => $count) {
                $cases["{$name}, {$length}"] = [...$job, $count];
            }
        }

        return $cases;
    }

    #[Test]
    #[DataProvider('retentions')]
    public function a_retention_nothing_is_older_than_deletes_nothing_and_asks_for_no_date_outside_the_range(string $job, string $setting, string $table, int $count): void
    {
        $this->oldRow($table);
        config([$setting => $count]);

        $years = $this->yearsAskedFor(fn () => app()->call([new $job, 'handle']));

        $this->assertSame(1, DB::table($table)->count(), 'nothing is that old');
        $this->assertNotEmpty($years);
        $this->assertGreaterThanOrEqual(TimestampRange::FIRST_YEAR, min($years));
        $this->assertLessThanOrEqual(TimestampRange::LAST_YEAR, max($years));
    }

    /**
     * @return array<string, array{int}>
     */
    public static function windows(): array
    {
        return ['longer than the range' => [999_999_999], 'longer than date arithmetic takes' => [PHP_INT_MAX]];
    }

    #[Test]
    #[DataProvider('windows')]
    public function search_totals_over_a_window_longer_than_the_range_add_up_every_search(int $days): void
    {
        SearchQuery::factory()->create(['term' => 'hat', 'created_at' => now()->subDays(400)]);
        config(['search.queries.aggregation_window_days' => $days]);

        $years = $this->yearsAskedFor(fn () => app()->call([new AggregateSearchQueryStats, 'handle']));

        $this->assertSame(1, (int) SearchQueryAggregate::query()->where('term', 'hat')->value('total_count'));
        $this->assertGreaterThanOrEqual(TimestampRange::FIRST_YEAR, min($years));
        $this->assertLessThanOrEqual(TimestampRange::LAST_YEAR, max($years));
    }

    /** One row, 400 days old, in a table that is pruned. */
    private function oldRow(string $table): void
    {
        $then = now()->subDays(400);
        $user = User::factory()->create();

        match ($table) {
            'token_logs' => DB::table($table)->insert(['personal_access_token_id' => $user->createToken('old')->accessToken->getKey(), 'route' => 'api.v1.profile', 'method' => 'GET', 'status' => 'success', 'created_at' => $then, 'updated_at' => $then]),
            'audit_logs' => AuditLog::factory()->create(['created_at' => $then]),
            'notifications' => DB::table($table)->insert(['id' => (string) Str::uuid(), 'type' => 'test', 'notifiable_type' => User::class, 'notifiable_id' => $user->id, 'data' => '{}', 'read_at' => $then, 'created_at' => $then, 'updated_at' => $then]),
            'failed_jobs' => DB::table($table)->insert(['uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => 'default', 'payload' => '{}', 'exception' => 'Failed', 'failed_at' => $then]),
            'search_queries' => SearchQuery::factory()->create(['created_at' => $then]),
            'usage_events' => DB::table($table)->insert(['user_id' => $user->id, 'meter' => 'api_calls', 'quantity' => 1, 'occurred_at' => $then, 'created_at' => $then]),
        };
    }

    /**
     * The year of every date a query was given while the work ran. SQLite takes any, so this is where a date another database refuses shows.
     *
     * @return list<int>
     */
    private function yearsAskedFor(callable $work): array
    {
        $years = [];

        DB::listen(function (QueryExecuted $query) use (&$years): void {
            foreach (DB::connection()->prepareBindings($query->bindings) as $binding) {
                if (is_string($binding) && preg_match('/^([+-]?\d{4,})-\d\d-\d\d /', $binding, $found)) {
                    $years[] = (int) $found[1];
                }
            }
        });

        $work();

        return $years;
    }
}
