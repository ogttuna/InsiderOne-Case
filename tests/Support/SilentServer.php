<?php

namespace Tests\Support;

use RuntimeException;

/**
 * A server that accepts connections and never answers (tests/Support/silent-server.php), started as a separate
 * process: a database that hangs instead of refusing, so a time limit has to end the wait.
 */
final class SilentServer
{
    /** @var resource */
    private $process;

    public readonly int $port;

    public function __construct()
    {
        $process = proc_open([PHP_BINARY, __DIR__.'/silent-server.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if ($process === false) {
            throw new RuntimeException('cannot start the silent server');
        }

        $this->process = $process;
        $port = trim((string) fgets($pipes[1]));
        if (! ctype_digit($port)) {
            $this->stop();

            throw new RuntimeException('the silent server did not start: '.stream_get_contents($pipes[2]));
        }

        $this->port = (int) $port;
    }

    public function stop(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process, 9);
            proc_close($this->process);
        }
    }
}
