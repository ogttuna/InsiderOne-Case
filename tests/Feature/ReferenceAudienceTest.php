<?php

namespace Tests\Feature;

use App\Enums\RecipientEventType;
use App\Models\Recipient;
use App\Models\RecipientEvent;
use App\Support\DemoReferenceDate;
use Carbon\CarbonImmutable;
use Database\Seeders\ReferenceAudienceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The 6-person reference dataset must hold exactly the data in the docs/ACCEPTANCE.md table. What the example
 * brief's rule finds in it (4, 3, 2, 2) is checked in AudienceCountEndpointTest.
 */
class ReferenceAudienceTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_reference_dataset_matches_the_acceptance_table(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-01 15:30:00', 'UTC'));
        $this->seed(ReferenceAudienceSeeder::class);
        $reference = DemoReferenceDate::get();

        $rows = Recipient::query()
            ->where('external_ref', 'like', 'ref-%')
            ->orderBy('external_ref')
            ->with('events')
            ->get()
            ->mapWithKeys(fn (Recipient $recipient): array => [$recipient->external_ref => [
                'city' => $recipient->city,
                'sms' => $this->channel($recipient->sms_consent, $recipient->phone),
                'email' => $this->channel($recipient->email_consent, $recipient->email),
                'cart_add_days_ago' => $this->daysAgo($recipient, RecipientEventType::CartAdd, $reference),
                'purchase_days_ago' => $this->daysAgo($recipient, RecipientEventType::Purchase, $reference),
            ]])
            ->all();

        $this->assertSame([
            'ref-K1' => ['city' => 'İstanbul', 'sms' => 'var', 'email' => 'var', 'cart_add_days_ago' => [5], 'purchase_days_ago' => []],
            'ref-K2' => ['city' => 'İstanbul', 'sms' => 'var', 'email' => 'izin yok', 'cart_add_days_ago' => [5], 'purchase_days_ago' => []],
            'ref-K3' => ['city' => 'İstanbul', 'sms' => 'izin yok', 'email' => 'var', 'cart_add_days_ago' => [5], 'purchase_days_ago' => []],
            'ref-K4' => ['city' => 'İstanbul', 'sms' => 'izin var, adres yok', 'email' => 'izin yok', 'cart_add_days_ago' => [5], 'purchase_days_ago' => []],
            'ref-K5' => ['city' => 'Ankara', 'sms' => 'var', 'email' => 'var', 'cart_add_days_ago' => [5], 'purchase_days_ago' => []],
            'ref-K6' => ['city' => 'İstanbul', 'sms' => 'var', 'email' => 'var', 'cart_add_days_ago' => [5], 'purchase_days_ago' => [3]],
        ], $rows);
    }

    public function test_reseeding_the_reference_dataset_adds_nothing(): void
    {
        $this->seed(ReferenceAudienceSeeder::class);
        $this->seed(ReferenceAudienceSeeder::class);

        $this->assertSame(6, Recipient::count());
        $this->assertSame(7, RecipientEvent::count()); // six cart additions plus K6's purchase
    }

    private function channel(bool $consent, ?string $address): string
    {
        return match (true) {
            ! $consent => 'izin yok',
            $address === null => 'izin var, adres yok',
            default => 'var',
        };
    }

    /**
     * @return array<int, int>
     */
    private function daysAgo(Recipient $recipient, RecipientEventType $type, CarbonImmutable $reference): array
    {
        return $recipient->events
            ->filter(fn (RecipientEvent $event): bool => $event->type === $type)
            ->map(fn (RecipientEvent $event): int => (int) $event->occurred_at->startOfDay()->diffInDays($reference))
            ->values()
            ->all();
    }
}
