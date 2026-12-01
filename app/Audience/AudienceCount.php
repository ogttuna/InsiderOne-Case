<?php

namespace App\Audience;

use Carbon\CarbonImmutable;

/**
 * How many recipients a rule matches and how many of them each channel can reach (consent and an address).
 */
final readonly class AudienceCount
{
    public function __construct(
        public int $matching,
        public int $reachable,
        public int $sms,
        public int $email,
        public CarbonImmutable $referenceDate,
    ) {}

    /**
     * @return array{matching: int, reachable: int, sms: int, email: int, reference_date: string}
     */
    public function toArray(): array
    {
        return [
            'matching' => $this->matching,
            'reachable' => $this->reachable,
            'sms' => $this->sms,
            'email' => $this->email,
            'reference_date' => $this->referenceDate->toDateString(),
        ];
    }
}
