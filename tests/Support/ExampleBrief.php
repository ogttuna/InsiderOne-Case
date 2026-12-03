<?php

namespace Tests\Support;

/**
 * The brief's example as an audience rule: in İstanbul, added to cart in the last 30 days, no purchase in the
 * last 30 days.
 */
final class ExampleBrief
{
    /**
     * @return array{conditions: list<array<string, mixed>>}
     */
    public static function rule(): array
    {
        return ['conditions' => [
            ['type' => 'city', 'equals' => 'İstanbul'],
            ['type' => 'activity', 'event' => 'cart_add', 'happened' => true, 'within_days' => 30],
            ['type' => 'activity', 'event' => 'purchase', 'happened' => false, 'within_days' => 30],
        ]];
    }

    /**
     * The model's audience answer carrying that rule (App\Generation\SegmentAnswer).
     *
     * @param  array<string, mixed>|null  $rule
     * @return array{status: 'ok', rule: array<string, mixed>, unsupported: list<never>, unclear: list<never>}
     */
    public static function answer(?array $rule = null): array
    {
        return ['status' => 'ok', 'rule' => $rule ?? self::rule(), 'unsupported' => [], 'unclear' => []];
    }
}
