<?php

namespace Tests\Feature;

use App\Audience\AudienceCounter;
use App\Audience\SegmentRule;
use App\Models\Recipient;
use App\Models\RecipientEvent;
use App\Support\DemoReferenceDate;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoRecipientSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\ExampleBrief;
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

    public function test_it_seeds_mock_recipients_in_three_language_groups_with_history_before_the_reference_date(): void
    {
        $this->seed(DemoRecipientSeeder::class);
        $reference = DemoReferenceDate::get();

        $this->assertSame('2026-12-01T00:00:00+00:00', $reference->toIso8601String());
        $this->assertSame(3330, Recipient::count());
        // 3,000 Turkish speakers; 300 English speakers, their locale written four ways; 30 people whose locale is
        // blank or not a supported language (DECISIONS.md §26).
        $this->assertSame(3000, Recipient::where('external_ref', 'like', 'seed-0%')->where('locale', 'tr')->count());
        $this->assertSame(['EN' => 75, 'en' => 75, 'en-GB' => 75, 'en-US' => 75], Recipient::where('external_ref', 'like', 'seed-en-%')
            ->groupBy('locale')->orderBy('locale')->selectRaw('locale, count(*) as n')->pluck('n', 'locale')->map(fn ($n): int => (int) $n)->all());
        $this->assertSame(['' => 7, 'de' => 8, 'es' => 7, 'fr-FR' => 8], Recipient::where('external_ref', 'like', 'seed-xx-%')
            ->groupBy('locale')->orderBy('locale')->selectRaw('locale, count(*) as n')->pluck('n', 'locale')->map(fn ($n): int => (int) $n)->all());
        $this->assertSame(3330, Recipient::query()->distinct()->count('phone') + Recipient::whereNull('phone')->count());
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

        $count = app(AudienceCounter::class)->count(SegmentRule::fromArray(ExampleBrief::rule()));

        $this->assertGreaterThan(0, $count->matching);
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
        $english = $this->describe('seed-en-00007');
        Recipient::whereIn('external_ref', ['seed-00042', 'seed-en-00007'])->delete();

        $this->seed(DemoRecipientSeeder::class);

        $this->assertSame(3330, Recipient::count());
        $this->assertSame($original, $this->describe('seed-00042'));
        $this->assertSame($english, $this->describe('seed-en-00007'));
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
