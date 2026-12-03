<?php

namespace App\Monitoring;

use Illuminate\Database\Connectors\PostgresConnector;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;

/**
 * Whether the database answers `select 1` within a time limit: the readiness check's first question (DECISIONS.md
 * §21).
 *
 * The question is asked by a separate PHP process (database-probe.php, with the app's own connection settings), which
 * is stopped once the limit has passed. Inside the request the wait could not be cut short: the driver waits for the
 * name lookup (about 8 s per attempt once the database container has stopped, measured 2026-12-03), for the
 * connection (30 s by default) and for the answer, and Laravel tries a lost connection again; /api/health took 32 s.
 */
final readonly class DatabaseProbe
{
    /**
     * @return array{answered: bool, timed_out: bool, ms: int, error: string|null}
     */
    public function check(int $seconds): array
    {
        $config = DB::connection()->getConfig();
        $started = microtime(true);
        $elapsed = fn (): int => (int) round((microtime(true) - $started) * 1000);

        try {
            $result = Process::timeout($seconds)
                ->env([
                    'PROBE_DSN' => self::dsn($config),
                    'PROBE_USERNAME' => (string) ($config['username'] ?? ''),
                    'PROBE_PASSWORD' => (string) ($config['password'] ?? ''),
                ])
                ->run([PHP_BINARY, __DIR__.'/database-probe.php']);
        } catch (ProcessTimedOutException) {
            return ['answered' => false, 'timed_out' => true, 'ms' => $elapsed(), 'error' => null];
        }

        return [
            'answered' => $result->successful(),
            'timed_out' => false,
            'ms' => $elapsed(),
            'error' => $result->successful() ? null : trim($result->errorOutput()),
        ];
    }

    /**
     * The DSN Laravel itself builds for these settings, so the probe connects exactly as the app does.
     *
     * @param  array<string, mixed>  $config
     */
    private static function dsn(array $config): string
    {
        return (new class extends PostgresConnector
        {
            /**
             * @param  array<string, mixed>  $config
             */
            public function dsnFor(array $config): string
            {
                return $this->getDsn($config);
            }
        })->dsnFor($config);
    }
}
