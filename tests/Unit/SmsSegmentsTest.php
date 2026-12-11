<?php

namespace Tests\Unit;

use App\Support\SmsSegments;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SmsSegmentsTest extends TestCase
{
    /** @param array{encoding: string, units: int, segments: int} $expected */
    #[DataProvider('sharedExamples')]
    public function test_exact_payload_transport_estimates_match_the_shared_examples(string $text, array $expected): void
    {
        $this->assertSame($expected, SmsSegments::measure($text));
    }

    /** @return iterable<string, array{string, array{encoding: string, units: int, segments: int}}> */
    public static function sharedExamples(): iterable
    {
        /** @var list<array{note: string, parts: list<array{text: string, repeat: int}>, expected: array{encoding: string, units: int, segments: int}}> $examples */
        $examples = json_decode((string) file_get_contents(__DIR__.'/../Fixtures/sms-segments.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach ($examples as $example) {
            $text = implode('', array_map(static fn (array $part): string => str_repeat($part['text'], $part['repeat']), $example['parts']));
            yield $example['note'] => [$text, $example['expected']];
        }
    }
}
