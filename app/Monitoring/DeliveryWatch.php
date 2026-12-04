<?php

namespace App\Monitoring;

use App\Enums\MessageStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * What can go wrong with delivery without anyone seeing it (DECISIONS.md §21): read by both the metrics and the
 * readiness check, so they always agree.
 */
final readonly class DeliveryWatch
{
    public const int LISTED = 20;

    /**
     * The queue: jobs waiting, how long the oldest due job has waited, jobs a stopped worker left reserved, and jobs
     * whose latest runs all ended with an exception.
     *
     * @return array<string, mixed>
     */
    public function queue(CarbonImmutable $now): array
    {
        $at = $now->getTimestamp();
        $staleBefore = $at - (int) config('queue.connections.database.retry_after');
        $row = DB::table('jobs')
            ->selectRaw('count(*) as total')
            ->selectRaw('count(*) filter (where reserved_at is null and available_at <= ?) as ready', [$at])
            ->selectRaw('count(*) filter (where reserved_at is null and available_at > ?) as delayed', [$at])
            ->selectRaw('count(*) filter (where reserved_at is not null) as reserved')
            ->selectRaw('count(*) filter (where reserved_at is not null and reserved_at <= ?) as stale_reserved', [$staleBefore])
            ->selectRaw('min(available_at) filter (where reserved_at is null and available_at <= ?) as oldest_ready_at', [$at])
            ->first();

        // Only jobs still in the queue: a row left by a job that has since gone is not a loop.
        $erroring = DB::table('queue_job_errors')
            ->whereExists(fn ($query) => $query->from('jobs')->whereRaw("(jobs.payload::json->>'uuid') = queue_job_errors.job_uuid::text"))
            ->orderByDesc('errors')
            ->orderByDesc('last_error_at')
            ->get();
        $threshold = (int) config('delivery.looping_job_errors');

        return [
            'jobs' => (int) $row?->total,
            'ready' => (int) $row?->ready,
            'delayed' => (int) $row?->delayed,
            'reserved' => (int) $row?->reserved,
            'stale_reserved' => (int) $row?->stale_reserved,
            'oldest_ready_seconds' => $row?->oldest_ready_at === null ? null : max(0, $at - (int) $row->oldest_ready_at),
            'stall_after_seconds' => (int) config('delivery.queue_stall_seconds'),
            'failed_jobs' => DB::table('failed_jobs')->count(),
            'erroring_jobs' => $erroring->count(),
            'looping_jobs' => $erroring->where('errors', '>=', $threshold)->count(),
            'looping_after_errors' => $threshold,
            'erroring' => $erroring->take(self::LISTED)->map(fn (object $job): array => [
                'job_uuid' => $job->job_uuid,
                'job_name' => class_basename($job->job_name),
                'message_id' => $job->message_id === null ? null : (int) $job->message_id,
                'errors' => (int) $job->errors,
                'last_error' => $job->last_error,
                'first_error_at' => CarbonImmutable::parse($job->first_error_at)->toIso8601String(),
                'last_error_at' => CarbonImmutable::parse($job->last_error_at)->toIso8601String(),
            ])->values()->all(),
        ];
    }

    /**
     * Messages still open after their delivery deadline, counted from the delivery's start (the approval, or the time
     * it was scheduled for: §24, so a delivery waiting for its time is never overdue). MessageSender ends such a
     * message on its job's next run, so one that stays open means its job is not running.
     *
     * @return array{count: int, deadline_minutes: int, listed: list<array<string, mixed>>}
     */
    public function overdue(CarbonImmutable $now): array
    {
        $minutes = (int) config('delivery.job_deadline_minutes');
        $query = DB::table('messages')
            ->whereNotIn('status', MessageStatus::finalValues())
            ->where('not_before', '<', $now->subMinutes($minutes));

        return [
            'count' => (clone $query)->count(),
            'deadline_minutes' => $minutes,
            'listed' => array_values($query->orderBy('not_before')->orderBy('id')->limit(self::LISTED)
                ->get(['id', 'campaign_id', 'channel', 'status', 'attempts', 'last_error', 'not_before'])
                ->map(fn (object $message): array => [
                    'id' => (int) $message->id,
                    'campaign_id' => (int) $message->campaign_id,
                    'channel' => $message->channel,
                    'status' => $message->status,
                    'attempts' => (int) $message->attempts,
                    'last_error' => $message->last_error,
                    'open_minutes' => (int) CarbonImmutable::parse($message->not_before)->diffInMinutes($now, true),
                ])->all()),
        ];
    }
}
