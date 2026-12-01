<?php

namespace Tests\Feature;

use Carbon\CarbonImmutable;
use Database\Seeders\ReferenceAudienceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ExampleBrief;
use Tests\TestCase;

/**
 * POST /api/audience/count: the HTTP contract, and the example brief on the reference dataset (KT-9: 4, 3, 2, 2).
 */
class AudienceCountEndpointTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_returns_each_count_and_the_reference_date_for_the_reference_dataset(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-01 15:30:00', 'UTC'));
        $this->seed(ReferenceAudienceSeeder::class);

        $this->postJson('/api/audience/count', ['rule' => ExampleBrief::rule()])
            ->assertOk()
            ->assertExactJson(['data' => [
                'matching' => 4,
                'reachable' => 3,
                'sms' => 2,
                'email' => 2,
                'reference_date' => '2026-12-01',
            ]]);
    }

    public function test_an_invalid_rule_is_answered_with_422_and_the_reason(): void
    {
        $this->postJson('/api/audience/count', ['rule' => ['conditions' => []]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('rule.conditions');
    }
}
