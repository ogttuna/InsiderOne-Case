<?php

namespace Tests\Feature;

use App\Models\Recipient;
use App\Models\RecipientEvent;
use App\Support\DemoReferenceDate;
use Carbon\CarbonImmutable;
use Database\Seeders\ReferenceAudienceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ExampleBriefAudience;
use Tests\TestCase;

/**
 * The 6-person reference dataset must match the table in docs/ACCEPTANCE.md.
 */
class ReferenceAudienceTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_reference_dataset_matches_the_acceptance_table(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-01 15:30:00', 'UTC'));
        $this->seed(ReferenceAudienceSeeder::class);

        $audience = ExampleBriefAudience::evaluate(DemoReferenceDate::get(), 'ref-');

        $this->assertSame([
            'ref-K1' => ['matches' => true, 'sms' => true, 'email' => true],
            'ref-K2' => ['matches' => true, 'sms' => true, 'email' => false],
            'ref-K3' => ['matches' => true, 'sms' => false, 'email' => true],
            'ref-K4' => ['matches' => true, 'sms' => false, 'email' => false],
            'ref-K5' => ['matches' => false, 'sms' => true, 'email' => true],
            'ref-K6' => ['matches' => false, 'sms' => true, 'email' => true],
        ], $audience);

        $matching = array_filter($audience, fn (array $row): bool => $row['matches']);
        $this->assertCount(4, $matching);
        $this->assertCount(3, array_filter($matching, fn (array $row): bool => $row['sms'] || $row['email']));
        $this->assertCount(2, array_filter($matching, fn (array $row): bool => $row['sms']));
        $this->assertCount(2, array_filter($matching, fn (array $row): bool => $row['email']));
    }

    public function test_reseeding_the_reference_dataset_adds_nothing(): void
    {
        $this->seed(ReferenceAudienceSeeder::class);
        $this->seed(ReferenceAudienceSeeder::class);

        $this->assertSame(6, Recipient::count());
        $this->assertSame(7, RecipientEvent::count()); // six cart additions plus K6's purchase
    }
}
