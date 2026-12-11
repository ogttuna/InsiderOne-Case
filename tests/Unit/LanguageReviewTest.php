<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Experiments\LiveEval\LanguageReview;

class LanguageReviewTest extends TestCase
{
    public function test_every_recorded_field_requires_review(): void
    {
        $result = $this->recordedResult();
        $review = $this->review($result);
        $this->assertCount(12, $review['fields']);
        $this->assertSame('PASS', LanguageReview::apply($result, $review)['verdict']);

        $review['fields']['b/en/subject']['verdict'] = 'pending';
        $this->assertSame('REVIEW REQUIRED', LanguageReview::apply($result, $review)['verdict']);
        $this->assertSame('REVIEW REQUIRED', LanguageReview::apply($result)['model']['verdict']);
    }

    public function test_a_language_failure_is_separate_from_backend_validation(): void
    {
        $result = $this->recordedResult();
        $review = $this->review($result);
        $review['fields']['b/en/subject']['verdict'] = 'fail';
        $review['fields']['b/en/subject']['reason'] = 'The subject is mixed-language text, not an English sentence.';
        $reviewed = LanguageReview::apply($result, $review);

        $this->assertSame('FAIL', $reviewed['verdict']);
        $this->assertSame('FAIL', $reviewed['model']['verdict']);
        $this->assertSame('PASS', $reviewed['backend']['verdict']);
    }

    /** @return array<string, array{string}> */
    public static function failedChecks(): array
    {
        return ['wrong offer' => ['model'], 'unknown variable accepted' => ['backend']];
    }

    #[DataProvider('failedChecks')]
    public function test_a_review_cannot_override_an_automated_failure(string $component): void
    {
        $result = $this->recordedResult();
        $result['verdict'] = 'FAIL';
        $result[$component]['verdict'] = 'FAIL';
        $this->assertSame('FAIL', LanguageReview::apply($result, $this->review($result))['verdict']);
    }

    /** @return array<string, array{string}> */
    public static function invalidReviews(): array
    {
        return array_combine(
            $cases = ['different run', 'old hash', 'edited text', 'missing field', 'extra field', 'empty reason', 'unknown verdict'],
            array_map(fn (string $case): array => [$case], $cases),
        );
    }

    #[DataProvider('invalidReviews')]
    public function test_a_review_cannot_be_applied_to_other_or_incomplete_evidence(string $case): void
    {
        $result = $this->recordedResult();
        $review = $this->review($result);
        switch ($case) {
            case 'different run': $review['run'] = 'L02';
                break;
            case 'old hash': $review['sha256'] = str_repeat('0', 64);
                break;
            case 'edited text': $review['fields']['b/en/subject']['text'] = 'A different sentence';
                break;
            case 'missing field': unset($review['fields']['b/en/body']);
                break;
            case 'extra field': $review['fields']['c/en/body'] = $review['fields']['b/en/body'];
                break;
            case 'empty reason': $review['fields']['b/en/subject']['reason'] = "\u{00a0}\u{2003}";
                break;
            case 'unknown verdict': $review['fields']['b/en/subject']['verdict'] = 'looks fine';
                break;
        }
        $this->expectException(RuntimeException::class);
        LanguageReview::apply($result, $review);
    }

    public function test_offline_command_preserves_original_evidence_and_reports_pending_pass_and_failure(): void
    {
        $directory = sys_get_temp_dir().'/offline-review-'.bin2hex(random_bytes(8));
        mkdir($directory);
        $result = LanguageReview::apply($this->recordedResult());
        $original = json_encode($result, JSON_THROW_ON_ERROR)."\n";
        file_put_contents($directory.'/results.jsonl', $original);
        file_put_contents($directory.'/budget.json', '{"untouched":true}');
        try {
            $this->assertSame(LanguageReview::REQUIRED, $this->command($directory));
            $review = $this->review($result);
            file_put_contents($directory.'/L01-language.json', json_encode($review, JSON_THROW_ON_ERROR));
            $this->assertSame(0, $this->command($directory));
            $this->assertStringContainsString('L01: PASS', (string) file_get_contents($directory.'/reviewed-result.txt'));
            $this->assertSame($original, file_get_contents($directory.'/results.jsonl'));
            $this->assertSame('{"untouched":true}', file_get_contents($directory.'/budget.json'));

            $review['fields']['b/en/subject']['verdict'] = 'fail';
            $review['fields']['b/en/subject']['reason'] = 'This field needs a language correction.';
            file_put_contents($directory.'/L01-language.json', json_encode($review, JSON_THROW_ON_ERROR));
            $this->assertSame(1, $this->command($directory));
            $this->assertStringContainsString('L01: FAIL', (string) file_get_contents($directory.'/reviewed-result.txt'));

            file_put_contents($directory.'/L01-language.json', '{broken');
            $this->assertSame(1, $this->command($directory));
            $this->assertStringStartsWith('FAIL: Review did not complete', (string) file_get_contents($directory.'/reviewed-result.txt'));
        } finally {
            foreach (glob($directory.'/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($directory);
        }
    }

    public function test_corrupted_recorded_texts_cannot_be_reviewed_as_passed(): void
    {
        $result = $this->recordedResult();
        $review = $this->review($result);
        $result['model']['language_texts']['texts']['b/en/subject'] = 'Changed after recording';
        $this->expectException(RuntimeException::class);
        LanguageReview::apply($result, $review);
    }

    private function command(string $directory): int
    {
        $pipes = [];
        $process = proc_open([PHP_BINARY, __DIR__.'/../Experiments/LiveEval/review.php', $directory],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        fclose($pipes[0]);
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return proc_close($process);
    }

    /** @return array<string, mixed> */
    private function recordedResult(): array
    {
        $fixture = json_decode((string) file_get_contents(__DIR__.'/../Fixtures/live-eval-language.json'), true, flags: JSON_THROW_ON_ERROR);

        return ['run' => 'L01', 'verdict' => 'PASS', 'why' => 'automated checks passed',
            'model' => ['verdict' => 'PASS', 'language_texts' => LanguageReview::snapshot($fixture['variants'])],
            'backend' => ['verdict' => 'PASS']];
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function review(array $result): array
    {
        $review = LanguageReview::template($result['run'], $result['model']['language_texts']);
        foreach ($review['fields'] as &$field) {
            $field['verdict'] = 'pass';
            $field['reason'] = 'Fixture review: text is readable in the specified language.';
        }

        return $review;
    }
}
