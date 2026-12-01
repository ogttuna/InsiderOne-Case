<?php

namespace Tests\Experiments;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Job for the Stage 2 worker-crash experiment (tests/Experiments/worker-crash.sh).
 *
 * Each run records which attempt it is and which worker container runs it, holds for a few seconds so the worker
 * can be killed mid-job, then marks the run as finished. It refuses to touch a database that is not a test database.
 */
class WorkerCrashProbeJob implements ShouldQueue
{
    use Queueable;

    public const string RUNS_TABLE = 'experiment_worker_crash_runs';

    public function __construct(public int $tries, public int $holdSeconds) {}

    public function handle(): void
    {
        $database = (string) DB::scalar('select current_database()');

        if (! str_ends_with($database, '_test')) {
            throw new RuntimeException("Refusing to run the worker-crash experiment against database [{$database}].");
        }

        $runId = DB::table(self::RUNS_TABLE)->insertGetId([
            'attempt' => $this->attempts(),
            'worker' => gethostname(),
        ]);

        sleep($this->holdSeconds);

        DB::table(self::RUNS_TABLE)->where('id', $runId)->update(['finished_at' => now()]);
    }
}
