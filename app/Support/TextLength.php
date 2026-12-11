<?php

namespace App\Support;

use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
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

    /**
     * Blank: nothing left once Unicode spaces and invisible characters are trimmed. This is how every request is
     * trimmed (Laravel's TrimStrings uses Str::trim), so a text from the model, an edit and a recipient's value are
     * blank in exactly the same cases. PHP's trim() only knows ASCII spaces: a no-break space passed it.
     */
    public static function isBlank(?string $text): bool
    {
        return $text === null || Str::trim($text) === '';
    }

    /**
     * Str::trim's whitespace and invisible characters for a bound PostgreSQL btrim character set.
     * NUL is omitted because PostgreSQL text cannot contain it. No stored text is changed by this check.
     */
    public static function blankCharacters(): string
    {
        $invisible = preg_replace_callback('/\\\\x\{([0-9A-F]+)\}/i', static function (array $match): string {
            return mb_chr((int) hexdec($match[1]), 'UTF-8')
                ?: throw new LogicException('Invalid invisible character in the framework trim definition.');
        }, Str::INVISIBLE_CHARACTERS);

        return " \t\n\r\v\f\u{0085}\u{2028}\u{2029}".($invisible
            ?? throw new LogicException('Could not read the framework trim definition.'));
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
