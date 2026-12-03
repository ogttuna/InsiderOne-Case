<?php

namespace Tests\Feature;

use Carbon\CarbonImmutable;
use Database\Seeders\ReferenceAudienceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Tests\Support\ExampleBrief;
use Tests\Support\FakeClaude;
use Tests\Support\SlowClaude;
use Tests\TestCase;

/**
 * The two time limits of a model call (DECISIONS.md §20), against a server that is really slow (SlowClaude, a local
 * process), through the app's own HTTP transport. Short limits keep the tests short:
 *
 * - the call budget (connecting and waiting for the answer to start, retries included), and
 * - the time the drafts' answer may take once it has started, with the longest pause allowed.
 */
class ClaudeTimeLimitsTest extends TestCase
{
    use RefreshDatabase;

    private ?SlowClaude $server = null;

    /** @var list<array<string, mixed>> */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-01 15:30:00', 'UTC'));
        $this->seed(ReferenceAudienceSeeder::class);
        Sleep::fake();
        Log::spy()->shouldReceive('info')->andReturnUsing(function (string $message, array $context): void {
            $this->calls[] = $context;
        });
    }

    protected function tearDown(): void
    {
        $this->server?->stop();

        parent::tearDown();
    }

    public function test_waiting_for_the_drafts_answer_to_start_is_bounded_by_the_call_budget_not_by_the_answer_limit(): void
    {
        $this->serve('silent', budget: 2, answer: 6, idle: 6);

        [$events, $seconds] = $this->generate();

        $this->assertSame(['audience', 'error'], array_column($events, 'type'));
        $this->assertSame(['unavailable', 'content'], [$events[1]['code'], $events[1]['stage']]);
        $this->assertGreaterThan(1.5, $seconds);
        $this->assertLessThan(4, $seconds, 'the budget (2 s), not the answer limit (6 s), ended the wait');
        $this->assertSame([1, 'incomplete'], [$this->calls[1]['attempts'], $this->calls[1]['usage']]);
    }

    public function test_the_budget_includes_the_retry(): void
    {
        $this->serve('silent', budget: 4, answer: 6, idle: 1);

        [$events, $seconds] = $this->generate();

        $this->assertSame(['unavailable', 'content'], [$events[1]['code'], $events[1]['stage']]);
        // Two silent attempts of about 1 s each (the pause limit). The 1 s wait between them is faked here but
        // still counted against the budget: a retry needs the wait plus a second for itself to fit.
        $this->assertSame(2, $this->calls[1]['attempts']);
        $this->assertLessThan(3, $seconds);
        Sleep::assertSequence([Sleep::usleep(1_000_000)]);
    }

    public function test_the_answer_limit_counts_from_the_start_of_the_answer_and_ends_an_answer_that_never_finishes(): void
    {
        // The answer starts after 0.8 s, which fits in the budget; then it never finishes, only pings.
        $this->serve('late-endless', budget: 2, answer: 2, idle: 1);

        [$events, $seconds] = $this->generate();
        $last = $events[count($events) - 1];

        $this->assertContains('delta', array_column($events, 'type'), 'the text that came was shown');
        $this->assertSame(['error', 'incomplete', 'content'], [$last['type'], $last['code'], $last['stage']]);
        $this->assertStringContainsString('yanıt başladıktan sonra 2 sn içinde tamamlanmadı', $last['message']);
        $this->assertGreaterThan(2.6, $seconds, '0.8 s to start + 2 s answer limit: counted from the start');
        $this->assertLessThan(4, $seconds);
        $this->assertSame(['too_slow', 'incomplete', 10, null], [
            $this->calls[1]['outcome'], $this->calls[1]['usage'], $this->calls[1]['input_tokens'], $this->calls[1]['output_tokens'],
        ]);
        $this->assertDatabaseEmpty('campaigns');
    }

    public function test_an_answer_that_goes_quiet_ends_after_the_longest_pause(): void
    {
        $this->serve('start-quiet', budget: 2, answer: 6, idle: 1);

        [$events, $seconds] = $this->generate();
        $last = $events[count($events) - 1];

        $this->assertSame(['error', 'incomplete'], [$last['type'], $last['code']]);
        $this->assertStringContainsString('1 sn boyunca hiçbir şey göndermedi', $last['message']);
        $this->assertGreaterThan(0.8, $seconds);
        $this->assertLessThan(2.5, $seconds);
        $this->assertDatabaseEmpty('campaigns');
    }

    /**
     * @param  'silent'|'late-endless'|'start-quiet'  $scenario
     */
    private function serve(string $scenario, int $budget, int $answer, int $idle): void
    {
        $this->server = new SlowClaude($scenario, FakeClaude::json(ExampleBrief::answer()));
        config([
            'services.anthropic.mode' => 'fake',
            'services.anthropic.fake_base_url' => $this->server->baseUrl,
            'services.anthropic.call_budget_seconds' => $budget,
            'services.anthropic.stream_timeout_seconds' => $answer,
            'services.anthropic.stream_idle_timeout_seconds' => $idle,
        ]);
    }

    /**
     * @return array{list<array<string, mixed>>, float} the events and how long the generation took
     */
    private function generate(): array
    {
        $started = microtime(true);
        $content = (string) $this->postJson('/api/generations', ['brief' => 'Örnek brief'])->assertOk()->streamedContent();
        $seconds = microtime(true) - $started;

        $events = array_values(array_map(
            fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
            array_filter(explode("\n", $content), fn (string $line): bool => trim($line) !== ''),
        ));

        return [$events, $seconds];
    }
}
