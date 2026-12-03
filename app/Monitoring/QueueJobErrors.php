<?php

namespace App\Monitoring;

use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Remembers queue jobs whose runs end with an exception (DECISIONS.md §21). SendMessage never gives up (§18), so a job
 * that throws on every run would otherwise go round the queue unseen. One row per job, by its uuid (kept when the job
 * is released): how many runs in a row ended with an exception, and the last one. A run that ends without one
 * removes the row.
 *
 * Only for watching: a failure to record is reported and never disturbs the job.
 */
final class QueueJobErrors
{
    public function failed(JobExceptionOccurred $event): void
    {
        $uuid = $event->job->uuid();

        if ($uuid === null) {
            return;
        }

        $command = $event->job->payload()['data']['command'] ?? '';
        // The job's own message, when it has one (SendMessage): read from the serialized job, never unserialized.
        $messageId = is_string($command) && preg_match('/"messageId";i:(\d+);/', $command, $match) === 1 ? (int) $match[1] : null;

        $this->quietly(fn () => DB::statement(
            'insert into queue_job_errors (job_uuid, job_name, message_id, errors, last_error, first_error_at, last_error_at)
             values (?, ?, ?, 1, ?, ?, ?)
             on conflict (job_uuid) do update set errors = queue_job_errors.errors + 1,
                 last_error = excluded.last_error, last_error_at = excluded.last_error_at',
            [
                $uuid,
                $event->job->resolveName(),
                $messageId,
                Str::limit(class_basename($event->exception).': '.$event->exception->getMessage(), 500),
                now(),
                now(),
            ],
        ));
    }

    public function processed(JobProcessed $event): void
    {
        $uuid = $event->job->uuid();

        if ($uuid !== null) {
            $this->quietly(fn () => DB::table('queue_job_errors')->where('job_uuid', $uuid)->delete());
        }
    }

    private function quietly(\Closure $write): void
    {
        try {
            $write();
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
