<?php

namespace Tests\Feature;

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\Support\ProbeJob;
use Tests\Support\SimulatedFailure;
use Tests\TestCase;

/**
 * Stage 2 experiment (docs/PLAN.md): an application record and its queued job are written on the same open
 * PostgreSQL connection, inside the same transaction. On commit both appear; on rollback neither does.
 *
 * The transactions here are committed for real, so the tests truncate tables instead of wrapping each test in a
 * transaction, and every outcome is checked from a second, independent PostgreSQL session ("observer").
 */
class QueueAtomicityTest extends TestCase
{
    use DatabaseTruncation;

    private const string RECORDS = 'queue_atomicity_probe_records';

    protected function setUp(): void
    {
        parent::setUp();

        // Stand-in for an application record; the real data model comes in later stages.
        Schema::create(self::RECORDS, function (Blueprint $table) {
            $table->id();
            $table->string('label');
        });

        // Same settings as the default connection, but a separate session that only sees committed data.
        config(['database.connections.observer' => config('database.connections.'.config('database.default'))]);
    }

    protected function tearDown(): void
    {
        DB::purge('observer');
        Schema::dropIfExists(self::RECORDS);
        // These tests commit for real; don't leave queued rows behind for other test classes.
        DB::table('jobs')->delete();

        parent::tearDown();
    }

    public function test_the_queue_writes_jobs_through_the_application_connection(): void
    {
        $queue = Queue::connection('database');

        $this->assertInstanceOf(DatabaseQueue::class, $queue);
        $this->assertSame(DB::connection(), $queue->getDatabase());
        $this->assertNotSame($this->backendPid(DB::connection()), $this->backendPid($this->observer()));
    }

    public function test_commit_makes_the_record_and_its_job_visible_together(): void
    {
        $observer = $this->observer();

        $recordId = DB::transaction(function () use ($observer): int {
            $recordId = $this->insertRecordAndDispatchJob();

            // Inside the transaction: this session already sees both rows, the observer sees neither.
            $this->assertTrue($this->recordExists(DB::connection(), $recordId));
            $this->assertSame([$recordId], $this->queuedRecordIds(DB::connection()));
            $this->assertFalse($this->recordExists($observer, $recordId));
            $this->assertSame([], $this->queuedRecordIds($observer));

            return $recordId;
        });

        $this->assertTrue($this->recordExists($observer, $recordId));
        $this->assertSame([$recordId], $this->queuedRecordIds($observer));
    }

    public function test_rollback_discards_the_record_and_its_job_together(): void
    {
        $observer = $this->observer();

        try {
            DB::transaction(function () use ($observer): void {
                $recordId = $this->insertRecordAndDispatchJob();

                $this->assertSame([$recordId], $this->queuedRecordIds(DB::connection()));
                $this->assertSame([], $this->queuedRecordIds($observer));

                throw new SimulatedFailure('Simulated failure after the job was dispatched.');
            });
        } catch (SimulatedFailure $exception) {
            $this->assertSame('Simulated failure after the job was dispatched.', $exception->getMessage());
        }

        foreach ([DB::connection(), $observer] as $connection) {
            $this->assertSame(0, $connection->table(self::RECORDS)->count());
            $this->assertSame(0, $connection->table('jobs')->count());
        }
    }

    private function insertRecordAndDispatchJob(): int
    {
        $recordId = DB::table(self::RECORDS)->insertGetId(['label' => 'probe']);

        ProbeJob::dispatch($recordId)->onConnection('database');

        return $recordId;
    }

    private function recordExists(Connection $connection, int $recordId): bool
    {
        return $connection->table(self::RECORDS)->where('id', $recordId)->exists();
    }

    /**
     * Record ids carried by the ProbeJob rows in the jobs table, as seen by the given session.
     *
     * @return list<int>
     */
    private function queuedRecordIds(Connection $connection): array
    {
        $recordIds = [];

        foreach ($connection->table('jobs')->pluck('payload') as $payload) {
            $job = json_decode((string) $payload, true);

            if (is_array($job) && ($job['displayName'] ?? null) === ProbeJob::class) {
                $command = unserialize($job['data']['command'], ['allowed_classes' => [ProbeJob::class]]);
                $recordIds[] = $command->recordId;
            }
        }

        return $recordIds;
    }

    private function observer(): Connection
    {
        return DB::connection('observer');
    }

    private function backendPid(Connection $connection): int
    {
        return (int) $connection->scalar('select pg_backend_pid()');
    }
}
