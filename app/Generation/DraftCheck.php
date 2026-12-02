<?php

namespace App\Generation;

/**
 * The outcome of DraftChecker. With problems the draft is invalid; missing values are only reported.
 */
final readonly class DraftCheck
{
    /**
     * @param  list<string>  $problems
     * @param  array<string, array{limit: int, longest: int, over: int, recipients: int}>  $lengths
     * @param  list<array{channel: 'sms'|'email', field: string, recipients: int}>  $missingValues
     */
    public function __construct(
        public array $problems,
        public array $lengths = [],
        public array $missingValues = [],
    ) {}

    /**
     * @return array{lengths: array<string, array{limit: int, longest: int, over: int, recipients: int}>, missing_values: list<array{channel: 'sms'|'email', field: string, recipients: int}>}
     */
    public function toArray(): array
    {
        return ['lengths' => $this->lengths, 'missing_values' => $this->missingValues];
    }
}
