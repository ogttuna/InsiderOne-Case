<?php

namespace Tests\Feature;

use App\Models\Recipient;
use App\Models\RecipientEvent;
use App\Support\DemoReferenceDate;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoRecipientSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\ExampleBriefAudience;
use Tests\TestCase;

class DemoRecipientSeederTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // The first setup happens on this day; its start becomes the demo reference date.
        $this->travelTo(CarbonImmutable::parse('2026-12-01 15:30:00', 'UTC'));
    }

    public function test_it_seeds_3000_mock_recipients_with_history_before_the_reference_date(): void
    {
        $this->seed(DemoRecipientSeeder::class);
        $reference = DemoReferenceDate::get();

        $this->assertSame('2026-12-01T00:00:00+00:00', $reference->toIso8601String());
        $this->assertSame(3000, Recipient::count());
        $this->assertSame(3000, Recipient::where('locale', 'tr')->count());
        $this->assertSame(0, Recipient::whereNotNull('email')->where('email', 'not like', '%@example.com')->count());
        $this->assertSame(0, Recipient::whereNotNull('phone')->where('phone', 'not like', '+999%')->count());
        $this->assertGreaterThan(0, RecipientEvent::count());
        $this->assertSame(0, RecipientEvent::where('occurred_at', '>=', $reference)
            ->orWhere('occurred_at', '<', $reference->subDays(90))
            ->count());
    }

    public function test_the_example_brief_finds_recipients_in_the_demo_data(): void
    {
        $this->seed(DemoRecipientSeeder::class);

        $audience = ExampleBriefAudience::evaluate(DemoReferenceDate::get(), 'seed-');

        $this->assertCount(3000, $audience);
        $this->assertGreaterThan(0, count(array_filter($audience, fn (array $row): bool => $row['matches'])));
    }

    public function test_rerunning_the_seed_on_a_later_day_keeps_edits_and_adds_nothing_twice(): void
    {
        $this->seed(DemoRecipientSeeder::class);
        $recipient = Recipient::where('sms_consent', true)->orderBy('id')->firstOrFail();
        $recipient->update(['sms_consent' => false]);
        $before = $this->snapshot();

        $this->travelTo(CarbonImmutable::parse('2027-01-15 09:00:00', 'UTC'));
        $this->seed(DemoRecipientSeeder::class);

        $this->assertFalse($recipient->refresh()->sms_consent);
        $this->assertSame($before, $this->snapshot());
        $this->assertSame('2026-12-01', DemoReferenceDate::get()->toDateString());
    }

    public function test_a_missing_recipient_is_added_back_with_the_same_data(): void
    {
        $this->seed(DemoRecipientSeeder::class);
        $original = $this->describe('seed-00042');
        Recipient::where('external_ref', 'seed-00042')->delete();

        $this->seed(DemoRecipientSeeder::class);

        $this->assertSame(3000, Recipient::count());
        $this->assertSame($original, $this->describe('seed-00042'));
    }

    /**
     * Row counts plus a fingerprint of every recipient and event row.
     *
     * @return array<string, int|string>
     */
    private function snapshot(): array
    {
        return [
            'recipients' => Recipient::count(),
            'events' => RecipientEvent::count(),
            'recipients_md5' => (string) DB::scalar("select md5(string_agg(concat_ws('|', id, external_ref, first_name,
                last_name, email, phone, city, locale, sms_consent, email_consent), ',' order by id)) from recipients"),
            'events_md5' => (string) DB::scalar("select md5(string_agg(concat_ws('|', id, recipient_id, type,
                occurred_at), ',' order by id)) from recipient_events"),
        ];
    }

    /**
     * @return array{recipient: array<string, mixed>, events: array<int, array{string, string}>}
     */
    private function describe(string $externalRef): array
    {
        $recipient = Recipient::where('external_ref', $externalRef)->firstOrFail();

        return [
            'recipient' => $recipient->only([
                'first_name', 'last_name', 'email', 'phone', 'city', 'locale', 'sms_consent', 'email_consent',
            ]),
            'events' => $recipient->events()->orderBy('occurred_at')->orderBy('type')->get()
                ->map(fn (RecipientEvent $event): array => [$event->type->value, $event->occurred_at->toIso8601String()])
                ->values()
                ->all(),
        ];
    }
}
