<?php

namespace App\Monitoring;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * GET /api/health (R-16, DECISIONS.md §21): whether the app can do its work. Liveness stays Laravel's `/up`.
 *
 * - database: answers a query within `readiness_timeout_seconds` (DatabaseProbe). Otherwise the app is `unhealthy`
 *   (HTTP 503) and nothing else is checked. The other checks' queries get the same limit each (statement_timeout).
 * - queue: the jobs table can be read; a due job waiting longer than `queue_stall_seconds` (workers not running or
 *   not keeping up) or left by a stopped worker is a warning.
 * - delivery: a job going round with an exception on every run, or a message still open after its deadline, is a
 *   warning.
 *
 * Warnings make the status `degraded` (HTTP 200: the app still serves, delivery needs a look).
 */
final readonly class Readiness
{
    public function __construct(private DeliveryWatch $watch, private DatabaseProbe $probe) {}

    /**
     * @return array{status: 'ok'|'degraded'|'unhealthy', checked_at: string, checks: array<string, array<string, mixed>>}
     */
    public function check(): array
    {
        $now = now()->toImmutable();
        $checks = [];

        $limit = max(1, (int) config('delivery.readiness_timeout_seconds'));
        $database = $this->probe->check($limit);

        if (! $database['answered']) {
            Log::warning('Readiness: the database did not answer.', ['timed_out' => $database['timed_out'], 'ms' => $database['ms'], 'error' => $database['error']]);

            return [
                'status' => 'unhealthy',
                'checked_at' => $now->toIso8601String(),
                'checks' => [
                    'database' => [
                        'status' => 'fail',
                        'message' => $database['timed_out'] ? "Veritabanı {$limit} sn içinde yanıt vermedi." : 'Veritabanına ulaşılamıyor.',
                        'ms' => $database['ms'],
                    ],
                    'queue' => ['status' => 'unknown', 'message' => 'Veritabanı olmadan kontrol edilemedi.'],
                    'delivery' => ['status' => 'unknown', 'message' => 'Veritabanı olmadan kontrol edilemedi.'],
                ],
            ];
        }

        $checks['database'] = ['status' => 'ok', 'ms' => $database['ms']];

        try {
            [$queue, $overdue] = DB::transaction(function () use ($now, $limit): array {
                // Only for these queries: the transaction ends the setting.
                DB::statement('set local statement_timeout = '.($limit * 1000));

                return [$this->watch->queue($now), $this->watch->overdue($now)];
            });
        } catch (Throwable $exception) {
            report($exception);
            $checks['queue'] = ['status' => 'fail', 'message' => 'Kuyruk tablosu okunamadı.'];
            $checks['delivery'] = ['status' => 'unknown', 'message' => 'Kuyruk okunamadığı için kontrol edilemedi.'];

            return ['status' => 'unhealthy', 'checked_at' => $now->toIso8601String(), 'checks' => $checks];
        }

        $queueProblems = array_values(array_filter([
            $queue['oldest_ready_seconds'] !== null && $queue['oldest_ready_seconds'] > $queue['stall_after_seconds']
                ? "Sırası gelmiş bir iş {$queue['oldest_ready_seconds']} sn'dir bekliyor: kuyruk işçisi çalışmıyor ya da yetişemiyor olabilir."
                : null,
            $queue['stale_reserved'] > 0
                ? "{$queue['stale_reserved']} iş, durmuş bir işçide kalmış görünüyor; süresi dolunca başka işçi alır."
                : null,
        ]));
        $checks['queue'] = [
            'status' => $queueProblems === [] ? 'ok' : 'warn',
            'problems' => $queueProblems,
            'ready' => $queue['ready'],
            'delayed' => $queue['delayed'],
            'reserved' => $queue['reserved'],
            'oldest_ready_seconds' => $queue['oldest_ready_seconds'],
        ];

        $deliveryProblems = array_values(array_filter([
            $queue['looping_jobs'] > 0
                ? "{$queue['looping_jobs']} iş art arda en az {$queue['looping_after_errors']} kez hata verdi ve kuyrukta dönüyor."
                : null,
            $overdue['count'] > 0
                ? "{$overdue['count']} mesaj, {$overdue['deadline_minutes']} dakikalık gönderim süresini geçtiği hâlde açık."
                : null,
        ]));
        $checks['delivery'] = [
            'status' => $deliveryProblems === [] ? 'ok' : 'warn',
            'problems' => $deliveryProblems,
            'looping_jobs' => $queue['looping_jobs'],
            'overdue_open_messages' => $overdue['count'],
        ];

        $warn = in_array('warn', array_column($checks, 'status'), true);

        return ['status' => $warn ? 'degraded' : 'ok', 'checked_at' => $now->toIso8601String(), 'checks' => $checks];
    }
}
