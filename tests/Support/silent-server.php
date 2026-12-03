<?php

// A TCP server on 127.0.0.1 that accepts connections and never answers (Tests\Support\SilentServer). Prints its port.

$server = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
if ($server === false) {
    fwrite(STDERR, "cannot listen: {$errorMessage}\n");
    exit(1);
}

echo substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1), "\n";
fflush(STDOUT);

$held = [];
while (is_resource($server)) {
    $client = @stream_socket_accept($server, 60);
    if ($client !== false) {
        $held[] = $client;
    }
}
