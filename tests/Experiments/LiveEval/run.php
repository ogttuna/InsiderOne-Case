<?php

/*
 * One step of the live Claude evaluation, inside the app container of the isolated stack
 * (tests/Experiments/claude-real.sh; the steps are described in LiveEval.php):
 *
 *   php tests/Experiments/LiveEval/run.php <prepare|reserve|stream|adapter|settle|check|delivery|summary> <records> [run] [...]
 */

use Illuminate\Contracts\Console\Kernel;
use Tests\Experiments\LiveEval\LiveEval;

require __DIR__.'/../../../vendor/autoload.php';
require_once __DIR__.'/LiveEval.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$command = (string) ($argv[1] ?? '');
$eval = new LiveEval((string) ($argv[2] ?? ''));
$run = (string) ($argv[3] ?? '');

// Every failure ends with a non-zero code the script sees: 2 when the guard refused, 1 for anything else.
try {
    $code = match ($command) {
        'prepare' => $eval->prepare(),
        'reserve' => $eval->reserve($run),
        'stream' => $eval->stream($run),
        'adapter' => $eval->adapter($run),
        'settle' => $eval->settle($run, (string) ($argv[4] ?? '')),
        'check' => $eval->check($run, (string) ($argv[4] ?? ''), (string) ($argv[5] ?? '')),
        'delivery' => $eval->delivery($run, (int) ($argv[4] ?? 0)),
        'summary' => $eval->summary(),
        default => null,
    };
} catch (Throwable $exception) {
    fwrite(STDERR, get_class($exception).': '.$exception->getMessage()."\n");
    exit(str_starts_with($exception->getMessage(), 'REFUSED') ? 2 : 1);
}

if ($code === null) {
    fwrite(STDERR, "Usage: run.php <prepare|reserve|stream|adapter|settle|check|delivery|summary> <records> [run] [...]\n");
    exit(2);
}

exit($code);
