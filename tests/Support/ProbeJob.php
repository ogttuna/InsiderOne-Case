<?php

namespace Tests\Support;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Minimal queued job for the queue atomicity tests. It is only enqueued and inspected, never processed.
 */
class ProbeJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly int $recordId) {}

    public function handle(): void {}
}
