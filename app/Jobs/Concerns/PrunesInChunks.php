<?php

namespace App\Jobs\Concerns;

use Closure;

/**
 * The loop of a job that deletes what has run out, a chunk at a time, for as long as there is a chunk to delete.
 *
 * A worker stops a job that runs for more than 60 seconds (`--timeout`, docs/redis.md), and a table that nobody has ever pruned can hold
 * more than that: the first night after an upgrade is the longest this job will ever have. A job that is stopped is a failed job and a
 * worker that has to be started again, and it goes on from where it was the next time it is given, only to be stopped again. So a job
 * stops by itself after `queue.prune_budget_seconds`, well before that, and, if the last chunk was a full one and so there may be more,
 * puts a job of the same kind on the queue to go on, with 60 seconds of its own. Each chunk is deleted and committed on its own, so
 * nothing that was deleted is ever deleted again.
 */
trait PrunesInChunks
{
    /**
     * @param  Closure(): int  $deleteOneChunk  deletes the next chunk of what has run out and says how many rows it deleted
     */
    protected function pruneInChunks(Closure $deleteOneChunk): void
    {
        $budget = max(0.0, (float) config('queue.prune_budget_seconds', 30));
        $started = hrtime(true);

        while ($deleteOneChunk() > 0) {
            if ((hrtime(true) - $started) / 1_000_000_000 >= $budget) {
                // On the connection and the queue this one is on, set as properties: no queue is named here, so there is nothing new for
                // tests/Unit/QueueConfigTest.php to check against the workers.
                $next = new self;
                $next->connection = $this->connection;
                $next->queue = $this->queue;
                dispatch($next);

                return;
            }
        }
    }
}
