<?php

namespace Tests\Feature;

use App\Generation\CampaignGenerator;
use App\Generation\Draft;
use App\Models\Campaign;
use Database\Seeders\ReferenceAudienceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\Support\ExampleBrief;
use Tests\Support\FakeClaude;
use Tests\Support\Texts;
use Tests\TestCase;

class GenerationRepairTest extends TestCase
{
    use RefreshDatabase;

    private const string BRIEF = "Son 30 günde sepetine ürün ekleyip alışveriş yapmayan İstanbul'daki kullanıcılara %30 indirim hatırlatması gönder.";

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ReferenceAudienceSeeder::class);
    }

    public function test_two_segment_corrections_receive_the_last_answer_and_errors_before_content_is_requested(): void
    {
        $badRule = ExampleBrief::answer();
        $badRule['rule']['conditions'][1]['within_days'] = '30';
        $claude = (new FakeClaude(ExampleBrief::answer(), self::draft()))
            ->segments('{broken', $badRule)
            ->bind($this->app);
        $logs = [];
        Log::spy()->shouldReceive('info')->andReturnUsing(function (string $message, array $context) use (&$logs): void {
            if ($message === 'claude.call') {
                $logs[] = $context;
            }
        });

        $events = $this->generate();

        $this->assertSame(['repairing', 'repairing', 'audience'], array_slice(array_column($events, 'type'), 0, 3));
        $this->assertSame([1, 2], array_column(array_slice($events, 0, 2), 'attempt'));
        $this->assertSame('done', $events[array_key_last($events)]['type']);
        $this->assertSame([false, false, false, true], array_map(fn (array $r): bool => $r['stream'] ?? false, $claude->requests));
        $first = self::feedback($claude->requests[1]);
        $second = self::feedback($claude->requests[2]);
        $this->assertSame('{broken', $first['previous_answer']);
        $this->assertStringContainsString('JSON', implode(' ', $first['validation_errors']));
        $this->assertSame(FakeClaude::json($badRule), $second['previous_answer']);
        $this->assertStringContainsString('within_days', implode(' ', $second['validation_errors']));
        foreach (array_slice($claude->requests, 1) as $request) {
            $this->assertStringContainsString(self::BRIEF, $request['messages'][0]['content']);
        }
        $this->assertSame([0, 1, 2, 0], array_column($logs, 'repair'));
        $this->assertDatabaseCount('campaigns', 1);
        $this->assertDatabaseCount('campaign_revisions', 1);
    }

    public function test_a_bilingual_ab_draft_is_replaced_after_schema_and_length_errors_and_saved_once(): void
    {
        $valid = ['a' => self::draft('A'), 'b' => self::draft('B')];
        $missing = $valid;
        unset($missing['b']['en']['email']['body']);
        $long = $valid;
        $long['b']['en']['sms']['text'] = str_repeat('x', 161);
        $claude = (new FakeClaude(ExampleBrief::answer(), $valid))->drafts($missing, $long)->bind($this->app);

        $events = $this->generate(ab: true);

        $repairs = array_values(array_filter($events, fn (array $event): bool => $event['type'] === 'repairing'));
        $this->assertSame([1, 2], array_column($repairs, 'attempt'));
        $this->assertSame(['content', 'content'], array_column($repairs, 'stage'));
        $this->assertCount(4, $claude->requests);
        $this->assertStringContainsString('b.en.email.body', implode(' ', self::feedback($claude->requests[2])['validation_errors']));
        $this->assertStringContainsString('161', implode(' ', self::feedback($claude->requests[3])['validation_errors']));
        $done = $events[array_key_last($events)];
        $this->assertSame(['done', $valid['a'], $valid['b']], [$done['type'], $done['draft'], $done['draft_b']]);
        $this->assertDatabaseCount('campaigns', 1);
        $this->assertDatabaseCount('campaign_revisions', 1);
        $this->assertSame($valid['b'], Campaign::query()->sole()->currentRevision()->variantB()?->toArray());
    }

    public function test_segment_and_content_share_two_corrections_instead_of_each_getting_two(): void
    {
        $claude = (new FakeClaude(ExampleBrief::answer(), self::draft('{{unknown}}')))
            ->segments('{broken')
            ->bind($this->app);

        $events = $this->generate();

        $repairs = array_values(array_filter($events, fn (array $event): bool => $event['type'] === 'repairing'));
        $this->assertSame(['segment', 'content'], array_column($repairs, 'stage'));
        $this->assertSame([1, 2], array_column($repairs, 'attempt'));
        $this->assertCount(4, $claude->requests);
        $last = $events[array_key_last($events)];
        $this->assertSame(['error', 'invalid_output'], [$last['type'], $last['code']]);
        $this->assertNotContains('done', array_column($events, 'type'));
        $this->assertDatabaseEmpty('campaigns');
    }

    public function test_a_correction_that_reports_an_unsupported_brief_stops_without_content_or_more_corrections(): void
    {
        $claude = (new FakeClaude([
            'status' => 'needs_changes', 'rule' => null, 'unclear' => [],
            'unsupported' => [['request' => '30 yaş üstü', 'reason' => 'Yaş desteklenmiyor.']],
        ]))->segments('{broken')->bind($this->app);

        $events = $this->generate();

        $this->assertSame(['repairing', 'error'], array_column($events, 'type'));
        $this->assertSame('needs_changes', $events[1]['code']);
        $this->assertCount(2, $claude->requests);
        $this->assertDatabaseEmpty('campaigns');
    }

    public function test_stopping_the_generator_at_the_correction_event_does_not_start_another_call(): void
    {
        $claude = (new FakeClaude('{broken'))->bind($this->app);
        $events = app(CampaignGenerator::class)->events(self::BRIEF);

        $event = $events->current();
        $this->assertIsArray($event);
        $this->assertSame('repairing', $event['type']);
        unset($events);

        $this->assertCount(1, $claude->requests);
        $this->assertDatabaseEmpty('campaigns');
    }

    /** @return array<string, mixed> */
    private static function draft(string $text = 'Merhaba'): array
    {
        return Texts::same(Draft::normalized($text, 'Konu', 'Gövde'))->toArray();
    }

    /** @return non-empty-list<array<string, mixed>> */
    private function generate(bool $ab = false): array
    {
        $response = $this->postJson('/api/generations', ['brief' => self::BRIEF, 'ab_test' => $ab])->assertOk();

        $events = array_values(array_map(
            fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
            array_filter(explode("\n", (string) $response->streamedContent())),
        ));
        if ($events === []) {
            self::fail('The generation returned no events.');
        }

        return $events;
    }

    /**
     * @param  array<string, mixed>  $request
     * @return array{previous_answer: string, validation_errors: list<string>}
     */
    private static function feedback(array $request): array
    {
        preg_match('~<validation_feedback>\n(.*?)\n</validation_feedback>~s', $request['messages'][0]['content'], $match);
        if (! isset($match[1])) {
            self::fail('The model must receive its validation feedback.');
        }

        return json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);
    }
}
