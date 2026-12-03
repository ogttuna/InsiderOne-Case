<?php

namespace Tests\Support;

use RuntimeException;

/**
 * Starts tests/Support/slow-claude-server.php as a separate process on 127.0.0.1, so the app's own HTTP transport
 * (ClaudeHttp) and its time limits meet a server that is really slow. A separate process, not a fork: it shares
 * nothing with the test, such as its database connection.
 */
final class SlowClaude
{
    /** @var resource */
    private $process;

    public readonly string $baseUrl;

    /**
     * @param  'silent'|'late-endless'|'start-quiet'  $scenario  what the streamed (drafts) request gets
     */
    public function __construct(string $scenario, string $segmentAnswer)
    {
        $process = proc_open(
            [PHP_BINARY, __DIR__.'/slow-claude-server.php', $scenario, $segmentAnswer],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        if ($process === false) {
            throw new RuntimeException('cannot start the slow Claude server');
        }

        $this->process = $process;
        $port = trim((string) fgets($pipes[1]));
        if (! ctype_digit($port)) {
            $this->stop();

            throw new RuntimeException('the slow Claude server did not start: '.stream_get_contents($pipes[2]));
        }

        $this->baseUrl = "http://127.0.0.1:{$port}";
    }

    public function stop(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process, 9);
            proc_close($this->process);
        }
    }
}
