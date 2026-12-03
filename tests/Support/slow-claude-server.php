<?php

/*
 * A stand-in for the Claude Messages API on 127.0.0.1 that is slow on purpose (Tests\Support\SlowClaude). Usage:
 *
 *     php slow-claude-server.php <scenario> <audience answer text>
 *
 * Prints its port, then serves one connection at a time until it is killed. A request that is not streamed (the
 * audience call) gets the given answer at once. A streamed request (the drafts) gets the scenario:
 *
 *   silent        never answers
 *   late-endless  starts answering after 0.8 s, sends one piece of text, then only pings (for at most 10 s)
 *   start-quiet   starts answering at once, sends one piece of text, then nothing (for at most 10 s)
 *
 * Nothing here leaves this machine.
 */

[, $scenario, $segment] = $argv;

$server = stream_socket_server('tcp://127.0.0.1:0', $code, $message);
if ($server === false) {
    fwrite(STDERR, "cannot listen: {$message}\n");
    exit(1);
}
echo parse_url('tcp://'.stream_socket_get_name($server, false), PHP_URL_PORT), "\n";

$event = fn (string $type, array $data): string => "event: {$type}\ndata: ".json_encode($data)."\n\n";
$start = "HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\nConnection: close\r\n\r\n"
    .$event('message_start', ['type' => 'message_start', 'message' => [
        'id' => 'msg_slow', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5', 'content' => [],
        'stop_reason' => null, 'stop_sequence' => null, 'usage' => ['input_tokens' => 10, 'output_tokens' => 1],
    ]])
    .$event('content_block_start', ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']])
    .$event('content_block_delta', ['type' => 'content_block_delta', 'index' => 0,
        'delta' => ['type' => 'text_delta', 'text' => '{"sms": {"text": "Merhaba']]);

// Runs until SlowClaude kills it.
while (is_resource($server)) {
    $connection = @stream_socket_accept($server, 3600);
    if ($connection === false) {
        continue;
    }

    $head = '';
    while (! str_contains($head, "\r\n\r\n") && ($line = fgets($connection)) !== false) {
        $head .= $line;
    }
    $length = preg_match('/^content-length:\s*(\d+)/im', $head, $match) === 1 ? (int) $match[1] : 0;
    $body = $length > 0 ? (string) stream_get_contents($connection, $length) : '';

    if ((json_decode($body, true)['stream'] ?? false) !== true) {
        $answer = json_encode([
            'id' => 'msg_slow_segment', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5',
            'content' => [['type' => 'text', 'text' => $segment]], 'stop_reason' => 'end_turn', 'stop_sequence' => null,
            'usage' => ['input_tokens' => 10, 'output_tokens' => 20],
        ]);
        fwrite($connection, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: ".strlen((string) $answer)
            ."\r\nConnection: close\r\n\r\n".$answer);
        fclose($connection);

        continue;
    }

    if ($scenario === 'silent') {
        sleep(3600);
    } elseif ($scenario === 'late-endless') {
        usleep(800_000);
        fwrite($connection, $start);
        for ($i = 0; $i < 50 && @fwrite($connection, $event('ping', ['type' => 'ping'])) !== false; $i++) {
            usleep(200_000);
        }
    } elseif ($scenario === 'start-quiet') {
        fwrite($connection, $start);
        sleep(10);
    }

    @fclose($connection);
}
