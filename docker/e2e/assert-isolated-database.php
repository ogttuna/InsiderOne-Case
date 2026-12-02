<?php

/*
 * Guard of the isolated end-to-end stack (compose.e2e.yaml, DECISIONS.md §7). Runs before the migrations, the seed
 * and every queue worker of that stack, and stops them unless Laravel, with exactly the configuration they will
 * use, is connected to the stack's own database server (marked by its cluster_name) and to the database and role
 * the stack names. Old settings that point anywhere else (an .env, a config cache, a DB_URL) end here, before
 * anything is written. Exits 0 when the database is the isolated one, 2 otherwise.
 */

use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$refuse = function (string $why): never {
    fwrite(STDERR, "REFUSED: {$why}. Nothing was migrated, seeded or started.\n");
    exit(2);
};

$expected = [
    'cluster' => (string) getenv('E2E_DB_CLUSTER'),
    'database' => (string) getenv('DB_DATABASE'),
    'role' => (string) getenv('DB_USERNAME'),
];

if (in_array('', $expected, true)) {
    $refuse('E2E_DB_CLUSTER, DB_DATABASE and DB_USERNAME must all be set');
}

try {
    $actual = (array) $app->make('db')->connection()->selectOne(
        "select current_setting('cluster_name') as cluster, current_database() as database, current_user as role",
    );
} catch (Throwable $exception) {
    $refuse('the database cannot be reached ('.$exception->getMessage().')');
}

if ($actual !== $expected) {
    $refuse('connected to '.json_encode($actual).', expected '.json_encode($expected));
}

echo 'isolated database confirmed: '.json_encode($actual).PHP_EOL;
