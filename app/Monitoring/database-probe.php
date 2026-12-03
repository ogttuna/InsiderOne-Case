<?php

// The readiness check's question to the database (App\Monitoring\DatabaseProbe). It runs as a process of its own so
// that the caller can stop it once its time limit has passed, wherever it waits: the name lookup, the connection or
// the answer. Exit code 0: the database answered `select 1`; otherwise the error is on stderr.

try {
    $pdo = new PDO((string) getenv('PROBE_DSN'), (string) getenv('PROBE_USERNAME'), (string) getenv('PROBE_PASSWORD'), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
    $pdo->query('select 1');
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage());
    exit(1);
}
