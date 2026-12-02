<?php

namespace App\Audience;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;

/**
 * The recipient lives in the given city (exact match).
 */
final readonly class CityCondition
{
    public function __construct(public string $city) {}

    public function applyTo(Builder $recipients, CarbonImmutable $reference): void
    {
        $recipients->where('recipients.city', '=', $this->city);
    }

    /**
     * @return array{type: 'city', equals: string}
     */
    public function toArray(): array
    {
        return ['type' => 'city', 'equals' => $this->city];
    }

    public function describe(): string
    {
        return "Şehir: {$this->city}";
    }
}
