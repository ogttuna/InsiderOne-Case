<?php

namespace Tests\Feature;

use App\Audience\AudienceCount;
use App\Audience\AudienceCounter;
use App\Audience\SegmentRule;
use App\Models\Recipient;
use App\Models\RecipientEvent;
use Carbon\CarbonImmutable;
use Database\Seeders\ReferenceAudienceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Counting semantics. The demo reference date is 2026-12-01 (00:00 UTC) in every test.
 */
class AudienceCounterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-01 15:30:00', 'UTC'));
    }

    /**
     * On the reference dataset: everyone added to cart 5 days ago, K5 lives in Ankara, K6 bought 3 days ago.
     *
     * @param  list<array<string, mixed>>  $conditions
     * @param  array{int, int, int, int}  $expected  matching, reachable, sms, email
     */
    #[DataProvider('variants')]
    public function test_city_event_and_day_count_can_vary(array $conditions, array $expected): void
    {
        $this->seed(ReferenceAudienceSeeder::class);

        $count = $this->audienceOf($conditions);

        $this->assertSame($expected, [$count->matching, $count->reachable, $count->sms, $count->email]);
    }

    /**
     * @return iterable<string, array{list<array<string, mixed>>, array{int, int, int, int}}>
     */
    public static function variants(): iterable
    {
        $cartAdd = fn (int $days): array => ['type' => 'activity', 'event' => 'cart_add', 'happened' => true, 'within_days' => $days];
        $purchased = fn (int $days): array => ['type' => 'activity', 'event' => 'purchase', 'happened' => true, 'within_days' => $days];

        yield 'Ankara, added to cart in the last 30 days (K5)' => [[['type' => 'city', 'equals' => 'Ankara'], $cartAdd(30)], [1, 1, 1, 1]];
        yield 'purchased in the last 7 days (K6)' => [[$purchased(7)], [1, 1, 1, 1]];
        yield 'purchased in the last 2 days (nobody)' => [[$purchased(2)], [0, 0, 0, 0]];
        yield 'added to cart in the last 5 days (all six)' => [[$cartAdd(5)], [6, 5, 4, 4]];
        yield 'added to cart in the last 4 days (nobody)' => [[$cartAdd(4)], [0, 0, 0, 0]];
    }

    public function test_the_window_includes_its_start_excludes_its_end_and_counts_each_person_once(): void
    {
        // "Added to cart in the last 30 days" means [2026-11-01 00:00, 2026-12-01 00:00).
        $this->recipientWithCartAdds('at-start', ['2026-11-01 00:00:00']);
        $this->recipientWithCartAdds('before-start', ['2026-10-31 23:59:59']);
        $this->recipientWithCartAdds('just-before-end', ['2026-11-30 23:59:59']);
        $this->recipientWithCartAdds('at-end', ['2026-12-01 00:00:00']);
        $this->recipientWithCartAdds('three-times', ['2026-11-05 09:00:00', '2026-11-12 09:00:00', '2026-11-20 09:00:00']);

        $added = ['type' => 'activity', 'event' => 'cart_add', 'within_days' => 30];

        $this->assertSame(3, $this->audienceOf([[...$added, 'happened' => true]])->matching);
        $this->assertSame(2, $this->audienceOf([[...$added, 'happened' => false]])->matching);
    }

    #[DataProvider('blankAddresses')]
    public function test_a_blank_address_does_not_make_its_channel_reachable_but_the_other_channel_still_counts(?string $blank): void
    {
        $person = fn (string $name, ?string $phone, ?string $email) => Recipient::create([
            'external_ref' => "test-{$name}",
            'first_name' => $name,
            'last_name' => 'Test',
            'phone' => $phone,
            'email' => $email,
            'city' => 'İstanbul',
            'sms_consent' => true,
            'email_consent' => true,
        ]);
        $person('empty-phone', $blank, 'empty-phone@example.com'); // email only
        $person('blank-both', $blank, $blank);                     // neither
        $person('empty-email', '+9990000000100', $blank);           // SMS only

        $count = $this->audienceOf([['type' => 'city', 'equals' => 'İstanbul']]);

        $this->assertSame([3, 2, 1, 1], [$count->matching, $count->reachable, $count->sms, $count->email]);
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function blankAddresses(): iterable
    {
        yield 'null' => [null];
        yield 'empty string' => [''];
        yield 'ASCII whitespace' => [" \t\r\n"];
        yield 'no-break space (U+00A0)' => ["\u{00A0}"];
        yield 'narrow no-break space (U+202F)' => ["\u{202F}"];
        yield 'zero-width space (U+200B)' => ["\u{200B}"];
        yield 'byte order mark (U+FEFF)' => ["\u{FEFF}"];
        yield 'mixed Unicode whitespace' => [" \t\u{00A0}\u{2003}\u{2028}\n"];
    }

    public function test_rule_values_reach_sql_only_as_bound_parameters(): void
    {
        $this->seed(ReferenceAudienceSeeder::class);
        $hostile = "İstanbul' OR '1'='1";
        $this->recipientWithCartAdds('hostile-city', [], city: $hostile);

        $rule = SegmentRule::fromArray(['conditions' => [
            ['type' => 'city', 'equals' => $hostile],
            ['type' => 'activity', 'event' => 'purchase', 'happened' => false, 'within_days' => 30],
        ]]);
        $query = $rule->applyTo(DB::table('recipients'), CarbonImmutable::parse('2026-12-01', 'UTC'));

        $this->assertStringNotContainsString($hostile, $query->toSql());
        $this->assertStringNotContainsString('purchase', $query->toSql());
        $this->assertContains($hostile, $query->getBindings());
        // Matched as a literal city name: only that one recipient, not all seven.
        $this->assertSame(1, app(AudienceCounter::class)->count($rule)->matching);
    }

    /**
     * @param  list<array<string, mixed>>  $conditions
     */
    private function audienceOf(array $conditions): AudienceCount
    {
        return app(AudienceCounter::class)->count(SegmentRule::fromArray(['conditions' => $conditions]));
    }

    /**
     * @param  list<string>  $cartAdds  UTC timestamps
     */
    private function recipientWithCartAdds(string $name, array $cartAdds, string $city = 'İstanbul'): void
    {
        $recipient = Recipient::create([
            'external_ref' => "test-{$name}",
            'first_name' => $name,
            'last_name' => 'Test',
            'email' => "{$name}@example.com",
            'phone' => null,
            'city' => $city,
            'sms_consent' => false,
            'email_consent' => true,
        ]);

        foreach ($cartAdds as $at) {
            RecipientEvent::create([
                'recipient_id' => $recipient->id,
                'type' => 'cart_add',
                'occurred_at' => CarbonImmutable::parse($at, 'UTC'),
            ]);
        }
    }
}
