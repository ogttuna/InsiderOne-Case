<?php

namespace Tests\Support;

use Closure;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Runs callbacks truly at the same time, each in a forked process with its own PostgreSQL session.
 *
 * A "gate" session first locks the row the contenders will fight over. Every contender then starts and blocks on
 * that lock; only when all of them are waiting does the gate let go, so they really race for the row instead of
 * running one after the other by chance.
 *
 * Needs committed data (use DatabaseTruncation, not RefreshDatabase): the contenders' sessions cannot see another
 * session's open transaction.
 */
final class Race
{
    private const float WAIT_SECONDS = 10.0;

    /**
     * @param  string  $lockSql  e.g. "select id from campaigns where id = ? for update"
     * @param  list<mixed>  $bindings
     * @param  list<Closure(): mixed>  $contenders  each returns JSON-encodable data
     * @return array{results: list<mixed>, raced: bool} what each contender returned, and whether all of them were
     *                                                  waiting on the lock at the same moment
     */
    public static function run(string $lockSql, array $bindings, array $contenders): array
    {
        $default = (string) config('database.default');
        config(['database.connections.race_gate' => config("database.connections.{$default}")]);
        $gate = DB::connection('race_gate');
        $gate->beginTransaction();
        $gate->select($lockSql, $bindings);

        $children = [];

        foreach ($contenders as $index => $contender) {
            $file = (string) tempnam(sys_get_temp_dir(), 'race');
            $pid = pcntl_fork();

            if ($pid === -1) {
                throw new RuntimeException('pcntl_fork failed');
            }

            if ($pid === 0) {
                self::contend($contender, $default, $file);
            }

            $children[$index] = [$pid, $file];
        }

        $raced = self::waitUntilBlocked($default, count($contenders));
        $gate->commit();
        DB::purge('race_gate');

        $results = [];

        foreach ($children as [$pid, $file]) {
            pcntl_waitpid($pid, $status);
            /** @var array{value: mixed, error: string|null} $outcome */
            $outcome = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
            unlink($file);

            if ($outcome['error'] !== null) {
                throw new RuntimeException("A contender failed: {$outcome['error']}");
            }

            $results[] = $outcome['value'];
        }

        return ['results' => $results, 'raced' => $raced];
    }

    /**
     * Runs in the child process and never returns into the test runner.
     */
    private static function contend(Closure $contender, string $default, string $file): never
    {
        $outcome = ['value' => null, 'error' => null];

        try {
            // A session of its own. The inherited one is shared with the parent and is never used or closed here.
            config(['database.connections.race_contender' => config("database.connections.{$default}")]);
            DB::setDefaultConnection('race_contender');
            $outcome['value'] = $contender();
        } catch (Throwable $exception) {
            $outcome['error'] = $exception::class.': '.$exception->getMessage();
        }

        file_put_contents($file, json_encode($outcome, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR));

        // Exit without running destructors: closing the inherited connections would close the parent's sessions.
        posix_kill(posix_getpid(), SIGKILL);

        exit(1); // not reached
    }

    private static function waitUntilBlocked(string $connection, int $count): bool
    {
        $deadline = microtime(true) + self::WAIT_SECONDS;

        while (microtime(true) < $deadline) {
            $waiting = (int) DB::connection($connection)->scalar(
                "select count(*) from pg_stat_activity where datname = current_database() and wait_event_type = 'Lock'",
            );

            if ($waiting >= $count) {
                return true;
            }

            usleep(10_000);
        }

        return false;
    }
}
