<?php

namespace App\Support;

use InvalidArgumentException;
use Normalizer;

/**
 * Counts characters the way a reader sees them: the text is normalised to Unicode NFC and grapheme clusters are
 * counted, so "Ş", a decomposed "S + ◌̧", "👋🏽", "👨‍👩‍👧" and "🇹🇷" each count as one.
 *
 * The browser counts the same way (`resources/js/lib/textLength.ts`, `Intl.Segmenter`); both are tested against
 * `tests/Fixtures/text-length.json`. See DECISIONS.md §15.
 */
final class TextLength
{
    public static function of(string $text): int
    {
        $normalized = Normalizer::normalize($text, Normalizer::FORM_C);
        $length = is_string($normalized) ? grapheme_strlen($normalized) : false;

        if (! is_int($length)) {
            throw new InvalidArgumentException('The text is not valid UTF-8.');
        }

        return $length;
    }

    public static function normalize(string $text): string
    {
        $normalized = Normalizer::normalize($text, Normalizer::FORM_C);

        if (! is_string($normalized)) {
            throw new InvalidArgumentException('The text is not valid UTF-8.');
        }

        return $normalized;
    }
}
