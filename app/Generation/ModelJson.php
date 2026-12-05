<?php

namespace App\Generation;

use App\Support\TextLength;
use JsonException;

/**
 * Strict checks for the model's JSON answers: an answer is one JSON object with exactly the expected fields, and
 * text fields are non-blank strings. Problems are collected with the field's path so the user can see what was
 * wrong.
 */
final class ModelJson
{
    /**
     * @param  'segment'|'content'  $stage
     * @return array<string, mixed>
     *
     * @throws GenerationFailed
     */
    public static function decodeObject(string $text, string $stage): array
    {
        try {
            $data = json_decode(trim($text), true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw GenerationFailed::invalidOutput($stage, ["Yanıt geçerli bir JSON değil ({$exception->getMessage()})."]);
        }

        if (! is_array($data) || ($data !== [] && array_is_list($data))) {
            throw GenerationFailed::invalidOutput($stage, ['Yanıt bir JSON nesnesi değil.']);
        }

        /** @var array<string, mixed> $data */
        return $data;
    }

    /**
     * Checks that the value is an object with exactly the given keys.
     *
     * @param  list<string>  $keys
     * @param  list<string>  $problems
     *
     * @phpstan-assert-if-true array<string, mixed> $value
     */
    public static function hasExactly(mixed $value, string $path, array $keys, array &$problems): bool
    {
        $label = $path === '' ? 'Yanıt' : "`{$path}`";

        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            $problems[] = "{$label} bir nesne olmalı.";

            return false;
        }

        return self::keysMatch($value, $path, $keys, $problems);
    }

    /**
     * Checks that an object (already decoded as an array) has exactly the given keys.
     *
     * @param  array<mixed>  $value
     * @param  list<string>  $keys
     * @param  list<string>  $problems
     */
    public static function keysMatch(array $value, string $path, array $keys, array &$problems): bool
    {
        $label = $path === '' ? 'Yanıt' : "`{$path}`";
        $present = array_map('strval', array_keys($value));
        $missing = array_diff($keys, $present);
        $unexpected = array_diff($present, $keys);

        foreach ($missing as $key) {
            $problems[] = sprintf('`%s` eksik.', $path === '' ? $key : "{$path}.{$key}");
        }

        if ($unexpected !== []) {
            $problems[] = sprintf('%s beklenmeyen alanlar içeriyor: %s.', $label, implode(', ', $unexpected));
        }

        return $missing === [] && $unexpected === [];
    }

    /**
     * @param  list<string>  $problems
     *
     * @phpstan-assert-if-true non-empty-string $value
     */
    public static function isText(mixed $value, string $path, array &$problems): bool
    {
        if (! is_string($value) || TextLength::isBlank($value)) {
            $problems[] = "`{$path}` boş olmayan bir metin olmalı.";

            return false;
        }

        return true;
    }
}
