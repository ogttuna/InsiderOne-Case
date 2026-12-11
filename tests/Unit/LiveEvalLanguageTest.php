<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Tests\Experiments\LiveEval\LiveEval;

/** Saved content only: no model, network, application or database is used. */
class LiveEvalLanguageTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function englishSubjects(): array
    {
        return [
            'recorded response' => ['{{first_name}}, get 17% off with code SEPET17'],
            'no marker words' => ['Complete checkout: 17% off, code SEPET17'],
        ];
    }

    #[DataProvider('englishSubjects')]
    public function test_valid_english_is_not_rejected_for_missing_marker_words(string $subject): void
    {
        $variants = $this->variants();
        $variants['b']['en']['subject'] = $subject;

        $this->assertSame([], $this->problems($variants));
    }

    public function test_a_mixed_language_sentence_is_not_an_automatic_pass(): void
    {
        $variants = $this->variants();
        $variants['b']['en']['subject'] = 'your sepetindeki urunler icin SEPET17 koduyla %17 indirim';
        $directory = sys_get_temp_dir().'/language-review-'.bin2hex(random_bytes(8));
        mkdir($directory);
        ob_start();
        try {
            $evaluation = new LiveEval($directory);
            $code = (new ReflectionMethod($evaluation, 'verdict'))->invoke(
                $evaluation, 'L01', $this->problems($variants), [], [], [], true, false, true, $variants,
            );
            $result = json_decode((string) file_get_contents($directory.'/results.jsonl'), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame(6, $code);
            $this->assertSame('REVIEW REQUIRED', $result['verdict']);
            $this->assertSame('REVIEW REQUIRED', $result['model']['verdict']);
            $this->assertSame('PASS', $result['backend']['verdict']);
        } finally {
            ob_end_clean();
            foreach (glob($directory.'/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($directory);
        }
    }

    /** @return array<string, array{string, string}> */
    public static function concreteErrors(): array
    {
        return [
            'blank' => ["\u{00a0}\u{2003}", 'is blank'],
            'invented offer' => ['Your 70% off, code SEPET17', 'a rate the brief does not give'],
            'invented code' => ['Your 17% off, code SALE70', 'a code the brief does not give'],
        ];
    }

    #[DataProvider('concreteErrors')]
    public function test_removing_language_guessing_preserves_concrete_failures(string $subject, string $problem): void
    {
        $variants = $this->variants();
        $variants['b']['en']['subject'] = $subject;
        $this->assertStringContainsString($problem, implode('; ', $this->problems($variants)));
    }

    /** @return array<string, array<string, array<string, string>>> */
    private function variants(): array
    {
        return json_decode((string) file_get_contents(__DIR__.'/../Fixtures/live-eval-language.json'), true, flags: JSON_THROW_ON_ERROR)['variants'];
    }

    /**
     * @param  array<string, array<string, array<string, string>>>  $variants
     * @return list<string>
     */
    private function problems(array $variants): array
    {
        $config = json_decode((string) file_get_contents(__DIR__.'/../Experiments/LiveEval/live-eval.json'), true, flags: JSON_THROW_ON_ERROR);
        $evaluation = new LiveEval(sys_get_temp_dir());

        return (new ReflectionMethod($evaluation, 'contentProblems'))->invoke($evaluation, $config['scenarios']['L01'], $variants);
    }
}
