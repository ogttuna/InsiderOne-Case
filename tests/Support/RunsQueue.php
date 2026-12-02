<?php

namespace Tests\Support;

use App\Enums\MessageStatus;
use App\Models\Message;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Queue\Worker;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\DB;

/**
 * Runs queued jobs with Laravel's real worker (releases, backoffs and failed() included), one at a time, in the
 * test's own clock, with the options `queue:work` has by default.
 */
trait RunsQueue
{
    /**
     * Runs every job that is due now; returns how many ran.
     */
    protected function work(int $max = 200): int
    {
        /** @var Worker $worker */
        $worker = app('queue.worker');
        // As `queue:work`: with a cache (where a job's exceptions are counted), and a single try unless the job sets
        // its own.
        $worker->setCache(app(Repository::class));
        $options = new WorkerOptions(sleep: 0, maxTries: 1);
        $ran = 0;

        while ($ran < $max && $this->dueJobs() > 0) {
            $worker->runNextJob('database', 'default', $options);
            $ran++;
        }

        return $ran;
    }

    /**
     * Runs jobs and lets time pass until every message is final (backoffs and Retry-After included).
     */
    protected function workUntilDelivered(int $rounds = 30): void
    {
        for ($round = 0; $round < $rounds; $round++) {
            $this->work();

            if (Message::query()->whereNotIn('status', MessageStatus::finalValues())->doesntExist()) {
                return;
            }

            $this->travel(31)->seconds();
        }

        $this->fail('Messages still not final after '.$rounds.' rounds.');
    }

    protected function dueJobs(): int
    {
        return DB::table('jobs')->whereNull('reserved_at')->where('available_at', '<=', now()->getTimestamp())->count();
    }
}
