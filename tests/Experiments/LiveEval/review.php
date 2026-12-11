<?php

// Offline only. No Laravel bootstrap, .env, database, network or model call.
// Fill each <run>-language.json, then: php tests/Experiments/LiveEval/review.php <records>

use Tests\Experiments\LiveEval\LanguageReview;

require __DIR__.'/../../../vendor/autoload.php';

$recordsReadable = false;
$directory = false;
try {
    $directory = realpath((string) ($argv[1] ?? ''));
    if ($directory === false || ! is_file($directory.'/results.jsonl')) {
        throw new RuntimeException('Usage: review.php <records directory containing results.jsonl>');
    }
    $recordsReadable = true;
    $lines = file($directory.'/results.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (! $lines) {
        throw new RuntimeException('Recorded results are empty or unreadable.');
    }
    $results = [];
    $codes = [];
    foreach ($lines as $line) {
        $result = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($result) || ! is_string($result['run'] ?? null)
            || preg_match('/^[A-Za-z0-9_-]+$/D', $result['run']) !== 1 || ! is_string($result['verdict'] ?? null)
            || ! is_string($result['why'] ?? null) || ! array_key_exists('model', $result) || ! array_key_exists('backend', $result)) {
            throw new RuntimeException('Invalid recorded result.');
        }
        $review = null;
        $file = $directory.'/'.$result['run'].'-language.json';
        if (isset($result['model']['language_texts']) && is_file($file)) {
            $review = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($review)) {
                throw new RuntimeException('Invalid language review.');
            }
        }
        $result = LanguageReview::apply($result, $review);
        $result['source_result_sha256'] = hash('sha256', $line);
        $results[] = $result;
        $codes[] = LanguageReview::exitCode($result['verdict']);
    }
    // Preserve the automatic report and cost evidence; write a separate review report only after validation.
    $json = array_map(fn (array $result): string => json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $results);
    $text = array_map(fn (array $result): string => "{$result['run']}: {$result['verdict']} ({$result['why']})", $results);
    file_put_contents($directory.'/reviewed-results.jsonl', implode("\n", $json)."\n");
    file_put_contents($directory.'/reviewed-result.txt', implode("\n", $text)."\n");
    echo implode("\n", $text)."\n";
    echo "Reviewed recorded model/backend results only; original trial, budget and logs are unchanged.\n";
    exit(in_array(1, $codes, true) ? 1 : (in_array(LanguageReview::REQUIRED, $codes, true) ? LanguageReview::REQUIRED : 0));
} catch (Throwable $exception) {
    $message = 'Review did not complete: '.$exception->getMessage();
    if ($recordsReadable && $directory !== false) {
        // A failed rerun must not leave a previous successful review looking current.
        file_put_contents($directory.'/reviewed-result.txt', 'FAIL: '.$message."\n");
        file_put_contents($directory.'/reviewed-results.jsonl', json_encode(['verdict' => 'FAIL', 'why' => $message], JSON_THROW_ON_ERROR)."\n");
    }
    fwrite(STDERR, $message."\n");
    exit(1);
}
