<?php

namespace App\Generation;

/** A bounded, untrusted account of the last invalid answer, never the whole conversation or recipient data. */
final readonly class ModelCorrection
{
    public const int MAX_REPAIRS = 2;

    /** The serialized feedback's ceiling, also used by the live evaluation's cost reservation. */
    public const int MAX_FEEDBACK_BYTES = 16384;

    /** @param list<string> $problems */
    public function __construct(
        public int $attempt,
        private string $answer,
        private array $problems,
    ) {}

    public function feedback(): string
    {
        $answer = mb_strcut($this->answer, 0, 8192, 'UTF-8');
        $errors = array_map(fn (string $problem): string => mb_strcut($problem, 0, 256, 'UTF-8'), array_slice($this->problems, 0, 8));

        do {
            $json = json_encode([
                'attempt' => $this->attempt,
                'previous_answer' => $answer,
                'validation_errors' => $errors,
                'truncated' => $answer !== $this->answer || $errors !== $this->problems,
            ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
            // Errors alone fit the ceiling even with JSON escaping. Shorten only the previous answer until it fits.
            $answer = mb_strcut($answer, 0, intdiv(strlen($answer), 2), 'UTF-8');
        } while (strlen($json) > self::MAX_FEEDBACK_BYTES);

        return $json;
    }

    /**
     * @param  'segment'|'content'  $stage
     * @return array{type: string, stage: string, attempt: int, limit: int}
     */
    public function event(string $stage): array
    {
        return ['type' => 'repairing', 'stage' => $stage, 'attempt' => $this->attempt, 'limit' => self::MAX_REPAIRS];
    }
}
