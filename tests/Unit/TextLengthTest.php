<?php

namespace Tests\Unit;

use App\Support\TextLength;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Characters are counted as a reader sees them. The browser runs the same examples
 * (resources/js/lib/textLength.test.ts), so screen and server agree.
 */
class TextLengthTest extends TestCase
{
    #[DataProvider('sharedExamples')]
    public function test_it_counts_the_shared_examples(string $text, int $length): void
    {
        $this->assertSame($length, TextLength::of($text));
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function sharedExamples(): iterable
    {
        /** @var list<array{text: string, length: int, note: string}> $examples */
        $examples = json_decode((string) file_get_contents(__DIR__.'/../Fixtures/text-length.json'), true, flags: JSON_THROW_ON_ERROR);

        foreach ($examples as $example) {
            yield $example['note'] => [$example['text'], $example['length']];
        }
    }
}
