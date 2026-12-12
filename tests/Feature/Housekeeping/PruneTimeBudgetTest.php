<?php

namespace Tests\Feature\Housekeeping;

use App\Jobs\Concerns\PrunesInChunks;
use App\Jobs\PruneAuditLogs;
use App\Jobs\PruneExpiredCacheEntries;
use App\Jobs\PruneReadNotifications;
use App\Jobs\PruneTokenLogs;
use App\Jobs\PruneUsageEvents;
use App\Models\AuditLog;
use App\Models\UsageEvent;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A job that deletes what has run out goes on for a time of its own and then hands the rest to a job of the same kind (docs/redis.md,
 * "Housekeeping jobs"): a worker stops a job after 60 seconds, and the first night after an upgrade may be longer than that.
 */
class PruneTimeBudgetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        StandInPrune::$chunks = [];
        StandInPrune::$taken = 0;
    }

    // --- The loop ------------------------------------------------------------------------------------------

    #[Test]
    public function it_goes_on_until_there_is_nothing_left_and_then_stops_without_another_job(): void
    {
        StandInPrune::$chunks = [5, 5, 3, 0, 9];

        (new StandInPrune)->handle();

        $this->assertSame(4, StandInPrune::$taken, 'it stops at the first chunk that deleted nothing');
        Queue::assertNothingPushed();
    }

    #[Test]
    public function it_stops_when_the_time_is_up_and_hands_the_rest_to_a_job_of_the_same_kind(): void
    {
        config(['queue.prune_budget_seconds' => 0]);
        StandInPrune::$chunks = [5, 5, 3, 0];

        (new StandInPrune)->handle();

        $this->assertSame(1, StandInPrune::$taken, 'one chunk was deleted, and the time was up');
        Queue::assertPushed(StandInPrune::class, 1);
    }

    #[Test]
    public function a_chunk_that_deleted_nothing_is_the_end_however_late_it_is(): void
    {
        config(['queue.prune_budget_seconds' => 0]);
        StandInPrune::$chunks = [0];

        (new StandInPrune)->handle();

        Queue::assertNothingPushed();
    }

    #[Test]
    public function the_time_is_counted_in_seconds_across_all_the_chunks(): void
    {
        // A chunk takes a tenth of a second and the time is 0.4 s: it takes about four, and the margin is wide so that a busy machine does not
        // matter. One chunk would be a time counted in the wrong unit, all forty one that is not counted at all.
        config(['queue.prune_budget_seconds' => 0.4]);
        StandInPrune::$chunks = array_fill(0, 40, 5);
        StandInPrune::$pause = 100_000;

        try {
            (new StandInPrune)->handle();
        } finally {
            StandInPrune::$pause = 0;
        }

        $this->assertGreaterThanOrEqual(2, StandInPrune::$taken, 'it stopped before the time was up');
        $this->assertLessThan(40, StandInPrune::$taken, 'it did not go on to the end');
        Queue::assertPushed(StandInPrune::class, 1);
    }

    #[Test]
    public function the_job_that_goes_on_has_the_connection_and_the_queue_of_the_one_that_stopped(): void
    {
        config(['queue.prune_budget_seconds' => 0]);
        StandInPrune::$chunks = [5, 5];

        (new StandInPrune)->onConnection('redis')->onQueue('housekeeping')->handle();

        Queue::assertPushed(StandInPrune::class, fn (StandInPrune $job): bool => $job->connection === 'redis' && $job->queue === 'housekeeping');
    }

    #[Test]
    public function the_time_is_well_under_what_a_worker_allows(): void
    {
        // A worker is stopped after 60 seconds (`--timeout`, docs/redis.md) and a job is given to a second worker after `retry_after`.
        $this->assertGreaterThan(0, config('queue.prune_budget_seconds'));
        $this->assertLessThanOrEqual(30, config('queue.prune_budget_seconds'));
    }

    // --- The jobs that use it ------------------------------------------------------------------------------

    /**
     * @return array<string, array{class-string, string}>
     */
    public static function jobs(): array
    {
        return [
            'audit log entries' => [PruneAuditLogs::class, 'audit'],
            'the log of API requests' => [PruneTokenLogs::class, 'tokenLog'],
            'usage events' => [PruneUsageEvents::class, 'usage'],
            'notifications that were read' => [PruneReadNotifications::class, 'notification'],
            'expired cache rows' => [PruneExpiredCacheEntries::class, 'cache'],
        ];
    }

    /**
     * @param  class-string  $job
     */
    #[Test]
    #[DataProvider('jobs')]
    public function a_job_that_runs_out_of_time_deletes_a_chunk_and_hands_the_rest_on(string $job, string $kind): void
    {
        $this->makeDue($kind);
        config(['queue.prune_budget_seconds' => 0]);

        (new $job)->handle();

        $this->assertSame(0, $this->left($kind), 'what was due was deleted');
        Queue::assertPushed($job, 1);
    }

    /**
     * @param  class-string  $job
     */
    #[Test]
    #[DataProvider('jobs')]
    public function a_job_with_the_time_it_needs_does_it_all_and_hands_nothing_on(string $job, string $kind): void
    {
        $this->makeDue($kind);

        (new $job)->handle();

        $this->assertSame(0, $this->left($kind));
        Queue::assertNothingPushed();
    }

    // --- Rows that are due ---------------------------------------------------------------------------------

    private function makeDue(string $kind): void
    {
        $long = now()->subYears(3);

        match ($kind) {
            'audit' => $this->dueAuditLog($long),
            'tokenLog' => $this->dueTokenLog($long),
            'usage' => UsageEvent::query()->create(['user_id' => User::factory()->create()->id, 'meter' => 'api-calls', 'quantity' => 1, 'occurred_at' => $long, 'idempotency_key' => (string) Str::uuid()]),
            'notification' => $this->dueNotification($long),
            'cache' => DB::table('cache')->insert(['key' => 'metaforger-cache-old', 'value' => 's:1:"x";', 'expiration' => $long->getTimestamp()]),
        };
    }

    private function left(string $kind): int
    {
        return match ($kind) {
            'audit' => DB::table('audit_logs')->count(),
            'tokenLog' => DB::table('token_logs')->count(),
            'usage' => DB::table('usage_events')->count(),
            'notification' => DB::table('notifications')->count(),
            'cache' => DB::table('cache')->where('key', 'metaforger-cache-old')->count(),
        };
    }

    private function dueAuditLog(\DateTimeInterface $at): void
    {
        config(['audit.retention_days' => 30]);

        AuditLog::factory()->create(['created_at' => $at]);
    }

    private function dueTokenLog(\DateTimeInterface $at): void
    {
        $token = User::factory()->create()->createToken('Integration')->accessToken;

        DB::table('token_logs')->insert([
            'personal_access_token_id' => $token->id,
            'token_name' => $token->name,
            'route' => '/api/user',
            'method' => 'GET',
            'status' => 'success',
            'http_status' => 200,
            'created_at' => $at,
            'updated_at' => $at,
        ]);
    }

    private function dueNotification(\DateTimeInterface $at): void
    {
        DB::table('notifications')->insert([
            'id' => (string) Str::uuid(),
            'type' => 'App\\Notifications\\Example',
            'notifiable_type' => 'user',
            'notifiable_id' => User::factory()->create()->id,
            'data' => json_encode(['title' => 'Example']),
            'read_at' => $at,
            'created_at' => $at,
            'updated_at' => $at,
        ]);
    }
}

/**
 * A job of the kind, with chunks that are given to it: each call takes the next one and says how many rows it deleted.
 */
class StandInPrune implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, PrunesInChunks, Queueable, SerializesModels;

    /** @var list<int> */
    public static array $chunks = [];

    public static int $taken = 0;

    /** Microseconds each chunk takes. */
    public static int $pause = 0;

    public function handle(): void
    {
        $this->pruneInChunks(function (): int {
            static::$taken++;

            if (static::$pause > 0) {
                usleep(static::$pause);
            }

            return (int) array_shift(static::$chunks);
        });
    }
}
