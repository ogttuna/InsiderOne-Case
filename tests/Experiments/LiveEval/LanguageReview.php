<?php

namespace Tests\Experiments\LiveEval;

use RuntimeException;

/** Offline review of the exact recorded texts; never guesses their language from marker words. */
final class LanguageReview
{
    public const int REQUIRED = 6;

    /**
     * @param  array<string, array<string, array<string, string>>>  $variants
     * @return array{sha256: string, texts: array<string, string>}
     */
    public static function snapshot(array $variants): array
    {
        $texts = [];
        foreach ($variants as $variant => $languages) {
            foreach ($languages as $language => $fields) {
                foreach ($fields as $field => $text) {
                    $texts["{$variant}/{$language}/{$field}"] = $text;
                }
            }
        }
        ksort($texts);
        if ($texts === []) {
            throw new RuntimeException('No texts to review.');
        }

        return ['sha256' => hash('sha256', json_encode($texts, JSON_THROW_ON_ERROR)), 'texts' => $texts];
    }

    /**
     * @param  array{sha256: string, texts: array<string, string>}  $snapshot
     * @return array<string, mixed>
     */
    public static function template(string $run, array $snapshot): array
    {
        return [
            'run' => $run,
            'sha256' => $snapshot['sha256'],
            'instructions' => 'Read every field in its named language (tr/en), including fluency and mixed-language text. Change only verdict (pending/pass/fail) and reason. Give a reason for every pass/fail. Do not change recorded texts or the hash.',
            'fields' => array_map(fn (string $text): array => ['text' => $text, 'verdict' => 'pending', 'reason' => ''], $snapshot['texts']),
        ];
    }

    /**
     * Apply a review without overriding an automated failure. Missing or unfinished review is not a pass.
     *
     * @param  array<string, mixed>  $result
     * @param  array<string, mixed>|null  $review
     * @return array<string, mixed>
     */
    public static function apply(array $result, ?array $review = null): array
    {
        $snapshot = $result['model']['language_texts'] ?? null;
        if ($snapshot === null) {
            return $result;
        }
        if (! is_array($snapshot) || ! is_array($snapshot['texts'] ?? null) || $snapshot['texts'] === []
            || count(array_filter($snapshot['texts'], is_string(...))) !== count($snapshot['texts'])
            || hash('sha256', json_encode($snapshot['texts'], JSON_THROW_ON_ERROR)) !== ($snapshot['sha256'] ?? null)) {
            throw new RuntimeException('The recorded language texts are incomplete or their hash does not match.');
        }
        $language = 'REVIEW REQUIRED';
        if ($review !== null) {
            $fields = $review['fields'] ?? null;
            if (($review['run'] ?? null) !== $result['run'] || ($review['sha256'] ?? null) !== $snapshot['sha256'] || ! is_array($fields)) {
                throw new RuntimeException('Review does not match the recorded run and texts.');
            }
            ksort($fields);
            if (array_keys($fields) !== array_keys($snapshot['texts'])) {
                throw new RuntimeException('Review must include every recorded field, with no extra fields.');
            }
            $statuses = [];
            foreach ($fields as $name => $field) {
                if (! is_array($field) || ($field['text'] ?? null) !== $snapshot['texts'][$name]
                    || ! in_array($field['verdict'] ?? null, ['pending', 'pass', 'fail'], true)) {
                    throw new RuntimeException("Review field {$name} is invalid or its text was changed.");
                }
                if ($field['verdict'] !== 'pending' && (! is_string($field['reason'] ?? null)
                    || preg_match('~[^\s\p{Z}\p{Cf}]~u', $field['reason']) !== 1)) {
                    throw new RuntimeException("Review field {$name} needs a reason.");
                }
                $statuses[] = $field['verdict'];
            }
            $language = in_array('fail', $statuses, true) ? 'FAIL' : (in_array('pending', $statuses, true) ? 'REVIEW REQUIRED' : 'PASS');
        }
        $result['automatic_verdict'] ??= $result['verdict'];
        $result['model']['automatic_verdict'] ??= $result['model']['verdict'];
        $result['model']['verdict'] = $result['model']['automatic_verdict'] === 'FAIL' ? 'FAIL' : $language;
        $result['language'] = ['verdict' => $language, 'review' => $review];
        $result['verdict'] = match (true) {
            $result['automatic_verdict'] === 'FAIL', $language === 'FAIL' => 'FAIL',
            $language === 'REVIEW REQUIRED' => 'REVIEW REQUIRED',
            default => $result['automatic_verdict'],
        };
        $result['why'] = 'model '.$result['model']['verdict'].'; backend '.$result['backend']['verdict'].'; language '.$language;

        return $result;
    }

    public static function exitCode(string $verdict): int
    {
        return match ($verdict) {
            'PASS', 'SAFE REFUSAL' => 0,
            'REVIEW REQUIRED' => self::REQUIRED,
            default => 1,
        };
    }
}
