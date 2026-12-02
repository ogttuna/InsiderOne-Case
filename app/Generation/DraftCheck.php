<?php

namespace App\Generation;

/**
 * The outcome of DraftChecker. With problems the draft is invalid; missing values are only reported.
 *
 * @phpstan-type Length array{limit: int, longest: int, over: int, recipients: int}
 * @phpstan-type Problem array{field: string, message: string}
 * @phpstan-type MissingValue array{channel: 'sms'|'email', field: string, recipients: int}
 */
final readonly class DraftCheck
{
    /**
     * @param  list<Problem>  $problems  each tied to a draft field (`sms.text`, `email.subject`, `email.body`)
     * @param  array{sms: Length, email_subject: Length}  $lengths
     * @param  list<MissingValue>  $missingValues
     */
    public function __construct(
        public array $problems,
        public array $lengths,
        public array $missingValues,
    ) {}

    public function isValid(): bool
    {
        return $this->problems === [];
    }

    /**
     * @return array<string, list<string>> problems keyed by field, in the shape of Laravel's validation errors
     */
    public function problemsByField(): array
    {
        $byField = [];

        foreach ($this->problems as $problem) {
            $byField[$problem['field']][] = $problem['message'];
        }

        return $byField;
    }

    /**
     * @return list<string> e.g. "SMS: boş olamaz."
     */
    public function labelledProblems(): array
    {
        return array_map(
            fn (array $problem): string => (DraftChecker::LABELS[$problem['field']] ?? $problem['field']).': '.$problem['message'],
            $this->problems,
        );
    }

    /**
     * @return array{problems: list<Problem>, lengths: array{sms: Length, email_subject: Length}, missing_values: list<MissingValue>}
     */
    public function toArray(): array
    {
        return ['problems' => $this->problems, 'lengths' => $this->lengths, 'missing_values' => $this->missingValues];
    }
}
