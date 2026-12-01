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
}
