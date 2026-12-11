<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tests\Experiments\LiveEval\LiveEval;

/**
 * The live Claude evaluation's budget (tests/Experiments/LiveEval, DECISIONS.md §20): a run is paid for by the usage
 * Claude reported in its call log. When that log is missing, empty, broken or incomplete, the usage is not known: the
 * run counts as everything that was reserved for it, never as zero, and no new run starts. No model, network or
 * database is involved.
 */
class LiveEvalBudgetTest extends TestCase
{
    private const array PRICE = ['input_per_mtok' => 2, 'output_per_mtok' => 10];

    /** What an API run reserved: its audience call and the content call it may make. */
    private const array RESERVATIONS = ['segment' => 0.098, 'content' => 0.18];

    private const float RESERVED = 0.278;

    public function test_an_empty_log_is_not_free(): void
    {
        $settlement = LiveEval::settlement('', ['segment', 'content'], self::RESERVATIONS, self::PRICE);

        $this->assertEqualsWithDelta(self::RESERVED, $settlement['cost'], 1e-9, 'An empty call log was counted as $'.$settlement['cost'].'.');
        $this->assertNotSame([], $settlement['uncertain']);
    }

    public function test_a_log_that_could_not_be_read_is_not_free(): void
    {
        $settlement = LiveEval::settlement(null, ['segment'], self::RESERVATIONS, self::PRICE);

        $this->assertEqualsWithDelta(self::RESERVED, $settlement['cost'], 1e-9, 'A missing call log was counted as $'.$settlement['cost'].'.');
        $this->assertNotSame([], $settlement['uncertain']);
    }

    public function test_a_broken_line_makes_the_whole_run_count_as_reserved(): void
    {
        $log = self::line('segment')."\n".'{"stage":"content","attempts":1,"usa';

        $settlement = LiveEval::settlement($log, ['segment', 'content'], self::RESERVATIONS, self::PRICE);

        $this->assertEqualsWithDelta(self::RESERVED, $settlement['cost'], 1e-9, 'A broken line was skipped: $'.$settlement['cost'].'.');
        $this->assertNotSame([], $settlement['uncertain']);
    }

    public function test_a_record_without_its_usage_is_not_trusted(): void
    {
        $settlement = LiveEval::settlement('{"stage":"segment","attempts":1}', ['segment'], self::RESERVATIONS, self::PRICE);

        $this->assertEqualsWithDelta(self::RESERVED, $settlement['cost'], 1e-9);
        $this->assertNotSame([], $settlement['uncertain']);
    }

    public function test_a_call_missing_from_the_log_is_noticed(): void
    {
        // The stream shows the audience, so the content call was made, but the log lists only the audience call.
        $settlement = LiveEval::settlement(self::line('segment'), ['segment', 'content'], self::RESERVATIONS, self::PRICE);

        $this->assertEqualsWithDelta(self::RESERVED, $settlement['cost'], 1e-9, 'A run whose content call is missing from the log cost $'.$settlement['cost'].'.');
        $this->assertNotSame([], $settlement['uncertain']);
    }

    public function test_unreported_usage_counts_the_whole_reservation(): void
    {
        $log = self::line('segment')."\n".self::line('content', 'incomplete', null, null);

        $settlement = LiveEval::settlement($log, ['segment', 'content'], self::RESERVATIONS, self::PRICE);

        $this->assertEqualsWithDelta(self::RESERVED, $settlement['cost'], 1e-9);
        $this->assertNotSame([], $settlement['uncertain']);
    }

    public function test_a_stage_listed_twice_or_one_the_run_cannot_make_is_not_trusted(): void
    {
        foreach ([self::line('segment')."\n".self::line('segment'), self::line('segment')."\n".self::line('summary')] as $log) {
            $settlement = LiveEval::settlement($log, ['segment'], self::RESERVATIONS, self::PRICE);

            $this->assertEqualsWithDelta(self::RESERVED, $settlement['cost'], 1e-9);
            $this->assertNotSame([], $settlement['uncertain']);
        }
    }

    public function test_a_whole_log_costs_what_claude_reported(): void
    {
        $log = self::line('segment', 'complete', 1650, 111)."\n".self::line('content', 'complete', 1743, 958)."\n";

        $settlement = LiveEval::settlement($log, ['segment', 'content'], self::RESERVATIONS, self::PRICE);

        $this->assertSame([], $settlement['uncertain']);
        $this->assertEqualsWithDelta((1650 * 2 + 111 * 10 + 1743 * 2 + 958 * 10) / 1e6, $settlement['cost'], 1e-12);
    }

    public function test_a_refused_call_costs_nothing(): void
    {
        // usage none: every attempt was refused with an error status, nothing was generated.
        $settlement = LiveEval::settlement(self::line('segment', 'none', 0, 0), ['segment'], self::RESERVATIONS, self::PRICE);

        $this->assertSame([], $settlement['uncertain']);
        $this->assertSame(0.0, $settlement['cost']);
    }

    public function test_two_corrections_are_reserved_before_the_run_and_all_four_calls_are_charged(): void
    {
        $reservations = LiveEval::withCorrectionReservations(self::RESERVATIONS, 0.2);
        $this->assertSame(['segment', 'content', 'repair_1', 'repair_2'], array_keys($reservations));
        $log = implode("\n", [self::line('segment'), self::line('content'), self::line('content', repair: 1), self::line('content', repair: 2)]);
        $settlement = LiveEval::settlement($log, array_keys($reservations), $reservations, self::PRICE);

        $this->assertSame([], $settlement['uncertain']);
        $this->assertCount(4, $settlement['calls']);
        $this->assertEqualsWithDelta(4 * (1650 * 2 + 111 * 10) / 1e6, $settlement['cost'], 1e-12);
        $ledger = ['budget_usd' => 0.5, 'spent_usd' => 0.0, 'runs' => 0, 'calls' => 0, 'entries' => []];
        $this->assertNotNull(LiveEval::refusal($ledger, 10, 20, count($reservations), array_sum($reservations)));
    }

    public function test_missing_duplicate_or_incomplete_correction_usage_is_never_counted_as_free(): void
    {
        $reservations = LiveEval::withCorrectionReservations(self::RESERVATIONS, 0.2);
        $base = self::line('segment')."\n".self::line('content')."\n";
        foreach ([
            $base,
            $base.self::line('content', repair: 2),
            $base.self::line('content', repair: 1)."\n".self::line('content', repair: 1),
            $base.self::line('content', 'incomplete', null, null, repair: 1),
        ] as $log) {
            $settlement = LiveEval::settlement($log, ['segment', 'content', 'repair_1'], $reservations, self::PRICE);
            $this->assertNotSame([], $settlement['uncertain']);
            $this->assertEqualsWithDelta(array_sum($reservations), $settlement['cost'], 1e-12);
        }
    }

    public function test_after_an_unknown_usage_no_new_run_starts(): void
    {
        $ledger = LiveEval::afterRun(self::ledger(), 'L01-r', LiveEval::settlement('', ['segment'], self::RESERVATIONS, self::PRICE));

        $this->assertEqualsWithDelta(self::RESERVED, $ledger['spent_usd'], 1e-9);
        $this->assertSame(2, $ledger['calls'], 'Every call the run could make is counted.');
        // A cheap run would still fit in the budget: it is stopped because the spending is not known.
        $this->assertNotNull(LiveEval::refusal($ledger, 10, 16, 1, 0.01), 'A new run started after a run whose usage is not known.');
    }

    public function test_a_run_that_was_never_settled_stops_the_next(): void
    {
        // Reserved, then the script stopped before its usage was read.
        $this->assertNotNull(LiveEval::refusal(self::ledger(), 10, 16, 1, 0.01));
    }

    public function test_a_run_that_fits_starts(): void
    {
        $ledger = LiveEval::afterRun(self::ledger(), 'L01-r', LiveEval::settlement(self::line('segment'), ['segment'], self::RESERVATIONS, self::PRICE));

        $this->assertNull(LiveEval::refusal($ledger, 10, 16, 2, 0.3));
        $this->assertNotNull(LiveEval::refusal($ledger, 10, 16, 2, 1.0), 'A run that does not fit in what is left started.');
    }

    /**
     * @return array<string, mixed>
     */
    private static function ledger(): array
    {
        return ['budget_usd' => 1.0, 'spent_usd' => 0.0, 'runs' => 0, 'calls' => 0, 'entries' => [
            'L01-r' => ['path' => 'api', 'reserved_usd' => self::RESERVED, 'reservations' => self::RESERVATIONS, 'status' => 'running'],
        ]];
    }

    private static function line(string $stage, string $usage = 'complete', ?int $input = 1650, ?int $output = 111, int $repair = 0): string
    {
        return (string) json_encode(['stage' => $stage, 'repair' => $repair, 'attempts' => 1, 'outcome' => 'end_turn', 'usage' => $usage,
            'input_tokens' => $input, 'output_tokens' => $output]);
    }
}
