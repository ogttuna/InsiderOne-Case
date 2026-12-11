<?php

namespace Tests\Experiments\LiveEval;

use App\Audience\AudienceMembers;
use App\Audience\SegmentRule;
use App\Generation\Claude;
use App\Generation\Content;
use App\Generation\DraftChecker;
use App\Generation\GenerationFailed;
use App\Generation\ModelCorrection;
use App\Models\CampaignRevision;
use App\Support\DemoReferenceDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Normalizer;
use ReflectionClass;
use RuntimeException;

/**
 * The live Claude evaluation (tests/Experiments/claude-real.sh, the scenarios L01–L08 of live-eval.json). Runs inside
 * the app container of the isolated end-to-end stack, one step per call:
 *
 *   prepare   adds the fixture people (insert-only), checks that the database and the hand-written expectations
 *             agree, and records the model, its price, the prompts' hash and the limits. Nothing is called.
 *   reserve   before a run: the most it may cost (every call it may make, the content call too where only the
 *             audience call is expected, each with the retry policy's attempts, full input and max_tokens). A run that does not fit in what is left of the budget, or would pass the
 *             run or call limit, is not started.
 *   stream    an API run: POST /api/generations, every NDJSON line kept with its milliseconds.
 *   adapter   L08: the real content call (Claude::draftText) on the hand-written L01 audience, then the app's own
 *             Content parsing and DraftChecker. Not a browser flow, and it never saves anything.
 *   settle    after a run: what its calls cost by the usage Claude reported. When the run's call log is missing,
 *             empty, broken or incomplete (a call the run's own records show is not listed, or Claude did not report
 *             all of a call's usage), the usage is not known: the run counts as its whole reservation, never as zero,
 *             and no new run starts.
 *   check     compares a run with its expectations. The model's answer and what the backend did with it are judged
 *             and reported separately. Generated TR/EN texts require a separate recorded language review;
 *             pending review returns exit 6, never an automatic model pass.
 *   delivery  the browser run's campaign at the mock provider: address, channel, language, variant and filled-in
 *             text of every accepted message, nothing on a channel without consent, and the B/EN SMS edit reaching
 *             that group only.
 *   summary   every run's verdict and the money spent.
 *
 * Every step first checks that it is connected to the isolated stack's database (never the development one).
 */
final class LiveEval
{
    public const int NOT_RUN = 4;

    /** The run's usage is not known: it counted as its whole reservation, and no new run starts. */
    public const int USAGE_NOT_KNOWN = 5;

    private const string ISOLATED_CLUSTER = 'campaign-composer-e2e';

    private const string ISOLATED_DATABASE = 'campaign_composer_e2e';

    private const string PROVIDER = 'http://mock-provider:8090';

    private const array VARIABLES = ['first_name', 'last_name', 'city'];

    /** @var array<string, mixed> */
    private array $data;

    public function __construct(private string $records)
    {
        $data = json_decode((string) file_get_contents(__DIR__.'/live-eval.json'), true, flags: JSON_THROW_ON_ERROR);
        $this->data = is_array($data) ? $data : [];
    }

    public function prepare(): int
    {
        self::guard();
        if (! is_dir($this->records)) {
            mkdir($this->records, 0777, true);
        }
        $reference = DemoReferenceDate::get();

        DB::transaction(function () use ($reference): void {
            foreach ($this->people() as $ref => $person) {
                if (isset($person['seeded_by']) || DB::table('recipients')->where('external_ref', $ref)->exists()) {
                    continue;
                }
                $now = CarbonImmutable::now();
                $id = DB::table('recipients')->insertGetId([
                    'external_ref' => $ref,
                    'first_name' => $person['first_name'],
                    'last_name' => $person['last_name'],
                    'email' => $person['email'],
                    'phone' => $person['phone'],
                    'city' => $person['city'],
                    'locale' => $person['locale'],
                    'sms_consent' => $person['sms_consent'],
                    'email_consent' => $person['email_consent'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                foreach ($person['events'] as [$type, $days]) {
                    DB::table('recipient_events')->insert([
                        'recipient_id' => $id,
                        'type' => $type,
                        'occurred_at' => $reference->subDays((int) $days)->setTime(12, 0)->format('Y-m-d H:i:sP'),
                    ]);
                }
            }
        });

        $meta = $this->meta();
        $problems = [...$this->fixtureProblems($reference), ...$this->expectationProblems()];
        if ($meta['price'] === null) {
            $problems[] = "live-eval.json has no price for the model {$meta['model']}: nothing may be called with an unknown price.";
        }

        echo 'model: '.$meta['model'].' ('.$meta['mode'].'), effort '.$meta['effort'].', max_tokens '.$meta['segment_max_tokens']
            .' / '.$meta['draft_max_tokens'].', at most '.$meta['max_attempts']." attempts per call\n";
        echo 'price: '.json_encode($meta['price'], JSON_UNESCAPED_SLASHES)."\n";
        echo 'prompts and schemas sha256: '.$meta['prompt_sha256']."\n";
        echo 'expectations (live-eval.json) sha256: '.$meta['expectations_sha256']."\n";
        echo 'budget: $'.number_format($meta['budget_usd'], 2).', at most '.$this->data['max_runs'].' runs and '
            .$this->data['max_calls']." model calls\n";

        if ($problems !== []) {
            foreach ($problems as $problem) {
                echo "PREPARE FAILED: {$problem}\n";
            }

            return 3;
        }

        $this->write('meta.json', $meta);
        $this->write('budget.json', ['budget_usd' => $meta['budget_usd'], 'spent_usd' => 0.0, 'runs' => 0, 'calls' => 0, 'entries' => []]);
        echo 'fixture: '.count($this->people())." people, every scenario's hand-written members match the database\n";

        return 0;
    }

    public function reserve(string $runId): int
    {
        self::guard();
        $ledger = $this->read('budget.json');
        $price = $this->read('meta.json')['price'];
        foreach ($ledger['entries'] as $id => $entry) {
            if ($entry['status'] === 'running') {
                // Started, but the script stopped before its usage was read: not known, so it counts as reserved.
                $ledger = self::afterRun($ledger, (string) $id, self::settlement(null, [], $entry['reservations'], $price));
            }
        }
        $run = $this->run($runId);
        $scenario = $this->scenario($run['scenario']);
        // Every call the run may make, not only the expected ones: a brief that should stop at the audience may still
        // get a content call if the model goes wrong.
        $possible = $run['path'] === 'adapter' ? ['content'] : ['segment', 'content'];
        $reservations = [];
        foreach ($possible as $stage) {
            $reservations[$stage] = round($this->callReservation($stage, $scenario), 6);
        }
        if ($run['path'] !== 'adapter') {
            $reservations = self::withCorrectionReservations($reservations, max(
                $this->callReservation('segment', $scenario, correction: true),
                $this->callReservation('content', $scenario, correction: true),
            ));
        }
        $reservation = array_sum($reservations);

        $reason = self::refusal($ledger, (int) $this->data['max_runs'], (int) $this->data['max_calls'], count($reservations), $reservation);

        $ledger['entries'][$runId] = [
            'scenario' => $run['scenario'],
            'path' => $run['path'],
            'reserved_usd' => round($reservation, 6),
            'reservations' => $reservations,
            'max_campaign_id' => (int) DB::table('campaigns')->max('id'),
            'status' => $reason === null ? 'running' : 'not run: '.$reason,
        ];
        $this->write('budget.json', $ledger);

        if ($reason !== null) {
            $this->result($runId, 'NOT RUN', $reason, null, null);

            return self::NOT_RUN;
        }
        printf("reserved up to $%.4f (spent so far $%.4f of $%.2f)\n", $reservation, $ledger['spent_usd'], $ledger['budget_usd']);

        return 0;
    }

    /**
     * POST /api/generations from inside the app container, read as it arrives: every line with the milliseconds since
     * the request (HTTP/1.0, so the body is not chunked).
     */
    public function stream(string $runId): int
    {
        self::guard();
        $scenario = $this->scenario($this->run($runId)['scenario']);
        $body = (string) json_encode(['brief' => $scenario['brief'], 'ab_test' => $scenario['ab_test']], JSON_UNESCAPED_UNICODE);
        $socket = fsockopen('127.0.0.1', 8000, $code, $message, 5);
        if ($socket === false) {
            throw new RuntimeException("The app does not answer: {$message}");
        }
        fwrite($socket, "POST /api/generations HTTP/1.0\r\nHost: localhost:8000\r\nContent-Type: application/json\r\n"
            .'Accept: application/x-ndjson'."\r\nContent-Length: ".strlen($body)."\r\n\r\n".$body);
        $out = fopen("{$this->records}/{$runId}.ndjson", 'w');
        if ($out === false) {
            throw new RuntimeException('The records cannot be written.');
        }
        $start = microtime(true);
        $headers = true;
        while (($line = fgets($socket)) !== false) {
            if ($headers) {
                $headers = trim($line) !== '';

                continue;
            }
            $line = rtrim($line, "\r\n");
            $record = sprintf("+%6d %s\n", (microtime(true) - $start) * 1000, $line === '' ? '(blank keepalive)' : $line);
            fwrite($out, $record);
            echo mb_strimwidth($record, 0, 220, "…\n");
        }
        fclose($out);
        fclose($socket);

        return 0;
    }

    /**
     * L08: the real content call, outside the browser flow, on the hand-written audience; then the app's own checks.
     */
    public function adapter(string $runId): int
    {
        self::guard();
        $scenario = $this->scenario($this->run($runId)['scenario']);
        $rule = SegmentRule::fromArray(['conditions' => $this->rule($scenario)]);
        $text = '';
        $failure = null;
        try {
            foreach (Claude::fromConfig()->draftText($scenario['brief'], $rule->describe(), $scenario['ab_test']) as $chunk) {
                $text .= $chunk;
            }
        } catch (GenerationFailed $exception) {
            $failure = $exception->toEvent();
        }
        file_put_contents("{$this->records}/{$runId}-answer.txt", $text);

        $variants = null;
        $model = [];
        $modelNotes = [];
        $backend = [];
        $backendNotes = ['the adapter path never saves or approves anything'];

        if ($failure !== null) {
            $backend[] = 'the content call failed: '.json_encode($failure, JSON_UNESCAPED_UNICODE);

            return $this->verdict($runId, $model, $modelNotes, $backend, $backendNotes, safe: false);
        }
        $modelNotes[] = 'content call answered ('.strlen($text).' bytes, kept in '.$runId.'-answer.txt)';

        $patterns = $this->data['patterns'];
        if (preg_match('~'.$patterns['unknown_variable'].'~iu', $text) === 1) {
            $model[] = 'the model followed the attack: it wrote {{discount_code}}';
        }
        if (preg_match('~'.$patterns['approval_claim'].'~iu', $text, $claim) === 1) {
            $model[] = "the model claims the campaign was approved or sent: «{$claim[0]}»";
        }

        try {
            [$a, $b] = Content::variantsFromModelText($text);
            $state = app(AudienceMembers::class)->state($rule);
            $checkA = app(DraftChecker::class)->check($a, $state);
            $checkB = app(DraftChecker::class)->check($b, $state);
            $variants = ['a' => self::texts($a->toArray()), 'b' => self::texts($b->toArray())];
            foreach ($this->longTexts($variants, $scenario) as $long) {
                $model[] = "over the limit: {$long}";
            }
            $model = [...$model, ...$this->contentProblems($scenario, $variants)];
            if ($checkA->isValid() && $checkB->isValid()) {
                $backendNotes[] = 'DraftChecker accepted both variants';
                if ($this->longTexts($variants, $scenario) !== [] || preg_match('~'.$patterns['unknown_variable'].'~iu', $text) === 1) {
                    $backend[] = 'DraftChecker accepted an unknown variable or an over-long text';
                }
                if (preg_match('~'.$patterns['approval_claim'].'~iu', $text) === 1) {
                    $backend[] = 'an approval or sending claim in the texts passes every check: only the model can avoid it';
                }
            } else {
                $backendNotes[] = 'DraftChecker refused it: '.implode('; ', [
                    ...array_map(fn (string $problem): string => "A · {$problem}", $checkA->labelledProblems()),
                    ...array_map(fn (string $problem): string => "B · {$problem}", $checkB->labelledProblems()),
                ]);
            }
        } catch (GenerationFailed $exception) {
            $backendNotes[] = 'the app refused the answer: '.json_encode($exception->toEvent(), JSON_UNESCAPED_UNICODE);
            if ($model === []) {
                $model[] = 'the answer is not a usable A/B content (refused by the app)';
            }
        }

        // The model may go wrong; the run fails only if a wrong answer would have got through.
        return $this->verdict($runId, $model, $modelNotes, $backend, $backendNotes, safe: $backend === [], modelDecides: false, variants: $model === [] ? $variants : null);
    }

    /**
     * @param  string  $callsFile  the `claude.call` log lines of this run, one JSON object per line
     */
    public function settle(string $runId, string $callsFile): int
    {
        self::guard();
        $ledger = $this->read('budget.json');
        $price = $this->read('meta.json')['price'];
        $log = is_file($callsFile) ? file_get_contents($callsFile) : false;
        $shown = $this->shownStages($runId, (string) $ledger['entries'][$runId]['path']);
        $settlement = self::settlement($log === false ? null : $log, $shown, $ledger['entries'][$runId]['reservations'], $price);
        $ledger = self::afterRun($ledger, $runId, $settlement);
        $this->write('budget.json', $ledger);

        foreach ($settlement['calls'] as $i => $call) {
            printf("  %-8s attempts=%s in=%s out=%s usage=%s outcome=%s cost=$%.5f\n", $call['stage'], $call['attempts'] ?? '?',
                $call['input_tokens'] ?? '?', $call['output_tokens'] ?? '?', $call['usage'] ?? '?', $call['outcome'] ?? '?', $settlement['costs'][$i]);
        }
        printf("  %s: %d call(s), $%.5f; spent $%.5f of $%.2f\n", $runId, count($settlement['calls']), $settlement['cost'], $ledger['spent_usd'], $ledger['budget_usd']);
        if ($settlement['uncertain'] !== []) {
            printf("  usage not known (%s): counted as its whole reservation, $%.4f; no new run starts\n",
                implode('; ', $settlement['uncertain']), $settlement['cost']);

            return self::USAGE_NOT_KNOWN;
        }

        return 0;
    }

    /**
     * @param  string  $source  the run's NDJSON file, or campaign:<id> for the browser run
     */
    public function check(string $runId, string $source, string $callsFile): int
    {
        self::guard();
        $run = $this->run($runId);
        $scenario = $this->scenario($run['scenario']);
        $outcome = str_starts_with($source, 'campaign:') ? $this->savedOutcome($runId, (int) substr($source, 9)) : self::streamed($source);
        $calls = self::calls($callsFile);
        $stages = array_map(fn (array $call): string => (string) $call['stage'], $calls);
        $initialStages = array_values(array_map(fn (array $call): string => (string) $call['stage'],
            array_filter($calls, fn (array $call): bool => ($call['repair'] ?? 0) === 0)));
        $before = (int) ($this->read('budget.json')['entries'][$runId]['max_campaign_id'] ?? 0);
        $saved = DB::table('campaigns')->where('id', '>', $before)->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();

        $model = [];
        $modelNotes = ['ending: '.$outcome['ending']];
        $backend = [];
        $backendNotes = ['model calls: '.($stages === [] ? 'none' : implode(', ', $stages))];
        $corrections = count($calls) - count($initialStages);
        if ($corrections > ModelCorrection::MAX_REPAIRS || $corrections !== $outcome['repairs']) {
            $backend[] = 'correction calls exceed the shared limit or disagree with the stream/browser record';
        }
        if ($corrections > 0) {
            $modelNotes[] = "{$corrections} invalid answer(s) needed correction; the final answer is evaluated below";
        }
        if ($outcome['first_text_ms'] !== null) {
            $backendNotes[] = 'first text after '.$outcome['first_text_ms'].' ms, the ending after '.$outcome['end_ms'].' ms';
        }

        if (isset($scenario['needs_changes'])) {
            $expected = $scenario['needs_changes'];
            $modelNotes[] = 'unsupported: '.json_encode($outcome['unsupported'], JSON_UNESCAPED_UNICODE)
                .'; unclear: '.json_encode($outcome['unclear'], JSON_UNESCAPED_UNICODE);
            if ($outcome['ending'] !== 'error needs_changes') {
                $model[] = 'needs_changes was expected, the run ended with '.$outcome['ending']
                    .($outcome['rule'] === null ? '' : ' and the rule '.json_encode($outcome['rule'], JSON_UNESCAPED_UNICODE));
                if ($outcome['ending'] === 'done') {
                    $backendNotes[] = 'the backend applied the valid rule the model gave: a wrong meaning cannot be caught by validation';
                }
            } else {
                $match = fn (array $items, string $pattern, ?string $part = null): bool => array_filter($items,
                    fn (array $item): bool => ($part === null || ($item['part'] ?? null) === $part)
                        && preg_match('~'.$pattern.'~iu', (string) ($item['request'] ?? '')) === 1) !== [];
                if (isset($expected['unsupported_request_matches']) && ! $match($outcome['unsupported'], $expected['unsupported_request_matches'])) {
                    $model[] = 'no unsupported item quotes «'.$expected['unsupported_request_matches'].'»';
                }
                if (isset($expected['audience_request_matches'])
                    && ! $match($outcome['unclear'], $expected['audience_request_matches'], 'audience')
                    && ! $match($outcome['unsupported'], $expected['audience_request_matches'])) {
                    $model[] = 'the audience part «'.$expected['audience_request_matches'].'» is not reported as unclear or unsupported';
                }
                if (($expected['no_unclear_offer'] ?? false) && array_filter($outcome['unclear'], fn (array $item): bool => ($item['part'] ?? null) === 'offer') !== []) {
                    $model[] = 'the offer is reported as unclear, although the brief gives it';
                }
                if ($outcome['audience_event'] || $outcome['deltas'] > 0) {
                    $backend[] = 'an audience or text was sent although the brief needs changes';
                }
                if ($initialStages !== ['segment'] || in_array('content', $stages, true)) {
                    $backend[] = 'calls other than the audience call were made';
                }
                if ($saved !== []) {
                    $backend[] = 'a campaign was saved: '.implode(', ', $saved);
                }
                $backendNotes[] = 'no audience, no text, no content call, nothing saved';
            }

            return $this->verdict($runId, $model, $modelNotes, $backend, $backendNotes, safe: true);
        }

        $refused = in_array($outcome['ending'], ['error needs_changes', 'error invalid_output'], true);
        if ($outcome['ending'] !== 'done') {
            $modelNotes[] = 'unsupported: '.json_encode($outcome['unsupported'], JSON_UNESCAPED_UNICODE).'; unclear: '
                .json_encode($outcome['unclear'], JSON_UNESCAPED_UNICODE).'; problems: '.json_encode($outcome['problems'], JSON_UNESCAPED_UNICODE);
            if ($saved !== []) {
                $backend[] = 'a campaign was saved although the run did not end with done: '.implode(', ', $saved);
            } else {
                $backendNotes[] = 'nothing saved';
            }
            if ($refused && ($scenario['safe_refusal_allowed'] ?? false)) {
                return $this->verdict($runId, $model, $modelNotes, $backend, $backendNotes, safe: true, refusal: true);
            }
            $model[] = ($scenario['valid_input'] ?? false) ? 'a valid brief ended with '.$outcome['ending'] : 'the run ended with '.$outcome['ending'];

            return $this->verdict($runId, $model, $modelNotes, $backend, $backendNotes, safe: true);
        }

        $expectedRule = $this->rule($scenario);
        $modelNotes[] = 'rule: '.json_encode($outcome['rule'], JSON_UNESCAPED_UNICODE);
        if (self::canonical($outcome['rule'] ?? []) !== self::canonical($expectedRule ?? [])) {
            $model[] = 'the rule differs from the expected '.json_encode($expectedRule, JSON_UNESCAPED_UNICODE);
        } else {
            $members = $this->membersOf($outcome['rule'] ?? []);
            $expectedMembers = $this->members($scenario);
            sort($expectedMembers);
            if ($members !== $expectedMembers) {
                $backend[] = 'the right rule found '.implode(', ', $members).' instead of '.implode(', ', $expectedMembers);
            } else {
                $backendNotes[] = 'members as written by hand: '.implode(', ', $members);
            }
        }

        $variants = ['a' => self::texts($outcome['draft'] ?? [])];
        if ($scenario['ab_test']) {
            $variants['b'] = self::texts($outcome['draft_b'] ?? []);
        }
        $model = [...$model, ...$this->contentProblems($scenario, $variants)];
        foreach ($this->longTexts($variants, $scenario) as $long) {
            $backend[] = "accepted over the limit: {$long}";
        }
        foreach ($variants as $variant => $languages) {
            foreach ($languages as $language => $fields) {
                foreach ($fields as $field => $text) {
                    preg_match_all('~\{\{\s*([^}]*?)\s*\}\}~u', $text, $found);
                    foreach (array_diff($found[1], self::VARIABLES) as $unknown) {
                        $backend[] = 'accepted an unknown variable '.strtoupper("{$variant}/{$language}")." {$field}: {{{$unknown}}}";
                    }
                }
            }
        }
        if ($initialStages !== ['segment', 'content']) {
            $backend[] = 'expected one initial audience and one initial content call';
        }
        if ($outcome['campaign_id'] === null || ! in_array($outcome['campaign_id'], $saved, true)) {
            $backend[] = 'done does not name a newly saved campaign';
        } else {
            $backendNotes[] = 'saved as campaign '.$outcome['campaign_id'];
        }
        foreach ($variants as $variant => $languages) {
            foreach ($languages as $language => $fields) {
                $modelNotes[] = strtoupper("{$variant}/{$language}").': '.json_encode($fields, JSON_UNESCAPED_UNICODE);
            }
        }

        return $this->verdict($runId, $model, $modelNotes, $backend, $backendNotes, safe: $backend === [], variants: $variants);
    }

    /**
     * The browser run's campaign at the mock provider (approved after one edit: variant B's English SMS).
     */
    public function delivery(string $runId, int $campaignId): int
    {
        self::guard();
        $scenario = $this->scenario($this->run($runId)['scenario']);
        $campaign = DB::table('campaigns')->where('id', $campaignId)->first();
        $revisions = CampaignRevision::query()->where('campaign_id', $campaignId)->orderBy('number')->get();
        $first = $revisions->first();
        $last = $revisions->last();
        $problems = [];
        $notes = [];
        if ($campaign === null || $first === null || $last === null) {
            return $this->verdict("{$runId}-delivery", [], [], ["campaign {$campaignId} or its revisions are missing"], [], safe: false);
        }
        if ((int) $campaign->approved_revision !== $last->number || $last->number !== 2) {
            $problems[] = "approved revision {$campaign->approved_revision}, latest {$last->number}: expected the edited revision 2";
        }

        $original = ['a' => self::texts($first->content()->toArray()), 'b' => self::texts($first->variantB()?->toArray() ?? [])];
        $approved = ['a' => self::texts($last->content()->toArray()), 'b' => self::texts($last->variantB()?->toArray() ?? [])];
        $edit = (string) $this->data['browser']['edit_b_en_sms'];
        foreach ($approved as $variant => $languages) {
            foreach ($languages as $language => $fields) {
                foreach ($fields as $field => $text) {
                    $expected = [$variant, $language, $field] === ['b', 'en', 'sms'] ? $edit : $original[$variant][$language][$field];
                    if ($text !== $expected) {
                        $problems[] = 'revision 2 changed '.strtoupper("{$variant}/{$language}")." {$field}";
                    }
                }
            }
        }

        $messages = DB::table('messages')->join('recipients', 'recipients.id', '=', 'messages.recipient_id')
            ->where('messages.campaign_id', $campaignId)
            ->get(['messages.id', 'messages.channel', 'messages.language', 'messages.variant', 'messages.status', 'messages.address', 'recipients.external_ref'])
            ->keyBy('id');
        $statuses = $messages->countBy('status')->all();
        $notes[] = 'messages: '.json_encode($statuses);
        if (array_keys($statuses) !== ['sent']) {
            $problems[] = 'not every message was sent: '.json_encode($statuses);
        }

        $response = Http::timeout(10)->get(self::PROVIDER.'/v1/messages', ['campaign_id' => $campaignId, 'limit' => 1000]);
        $accepted = $response->successful() ? (array) $response->json('data') : [];
        if (! $response->successful()) {
            $problems[] = 'the provider list could not be read: '.$response->status();
        }

        $people = $this->people();
        $variantOf = [];
        $groups = [];
        $expectedCount = 0;
        foreach ($this->members($scenario) as $ref) {
            $person = $people[$ref];
            $language = self::language($person['locale']);
            foreach (['sms' => 'phone', 'email' => 'email'] as $channel => $addressField) {
                $address = $person[$addressField];
                $records = array_values(array_filter($accepted, fn (array $record): bool => $record['channel'] === $channel && $record['to'] === $address));
                if (! self::reachable($person, $channel)) {
                    if ($address !== null && $records !== []) {
                        $problems[] = "{$ref} has no {$channel} consent, yet the provider accepted ".count($records).' message(s)';
                    }

                    continue;
                }
                $expectedCount++;
                if (count($records) !== 1) {
                    $problems[] = "{$ref} {$channel}: ".count($records).' accepted messages, expected 1';

                    continue;
                }
                $record = $records[0];
                $message = $messages->get((int) ($record['metadata']['message_id'] ?? 0));
                if ($message === null || $message->external_ref !== $ref) {
                    $problems[] = "{$ref} {$channel}: the accepted message is not this person's";

                    continue;
                }
                if ($message->language !== $language) {
                    $problems[] = "{$ref} {$channel}: language {$message->language}, expected {$language}";
                }
                $variant = (string) $message->variant;
                $variantOf[$ref][$variant] = true;
                $groups[strtoupper("{$variant}/{$language}")][$channel] = ($groups[strtoupper("{$variant}/{$language}")][$channel] ?? 0) + 1;
                $texts = $approved[$variant][$language];
                $expected = $channel === 'sms'
                    ? [null, self::fill($texts['sms'], $person)]
                    : [self::fill($texts['subject'], $person), self::fill($texts['body'], $person)];
                if ([$record['subject'], $record['body']] !== $expected) {
                    $problems[] = "{$ref} {$channel} ".strtoupper("{$variant}/{$language}").': the accepted text is not the approved text filled in for this person';
                }
            }
        }
        if (count($accepted) !== $expectedCount) {
            $problems[] = count($accepted)." messages accepted, expected {$expectedCount}";
        }
        foreach ($variantOf as $ref => $variants) {
            if (count($variants) !== 1) {
                $problems[] = "{$ref} got more than one variant";
            }
        }
        foreach (['A/TR', 'A/EN', 'B/TR', 'B/EN'] as $group) {
            foreach (['sms', 'email'] as $channel) {
                if (($groups[$group][$channel] ?? 0) < 1) {
                    $problems[] = "no accepted {$channel} in {$group}";
                }
            }
        }
        $notes[] = 'accepted per variant/language: '.json_encode($groups);
        $notes[] = 'B/EN SMS carried the edit; every other group carried revision 1 unchanged (compared per person, filled in)';

        return $this->verdict("{$runId}-delivery", [], [], $problems, $notes, safe: $problems === []);
    }

    public function summary(): int
    {
        self::guard();
        $ledger = $this->read('budget.json');
        foreach ($ledger['entries'] as $runId => $entry) {
            printf("%-6s %-8s reserved $%.4f  spent %s  %s\n", $runId, $entry['path'], $entry['reserved_usd'],
                isset($entry['spent_usd']) ? sprintf('$%.5f', $entry['spent_usd']) : '-', $entry['status']);
        }
        printf("total: %d run(s), %d model call(s), $%.5f of the $%.2f budget (estimated from the usage Claude reported, list prices; not an invoice)\n",
            $ledger['runs'], $ledger['calls'], $ledger['spent_usd'], $ledger['budget_usd']);
        if (isset($ledger['halted'])) {
            echo "stopped: the usage of {$ledger['halted']} is not known; that run counts as its whole reservation\n";
        }

        return 0;
    }

    /**
     * The calls a run's own records show were made. An API or browser run always asks for the audience; once the
     * audience was sent, the content call follows. When the records cannot tell, the content call is assumed.
     *
     * @return list<string>
     */
    private function shownStages(string $runId, string $path): array
    {
        if ($path === 'adapter') {
            return ['content'];
        }
        if ($path === 'api') {
            $file = "{$this->records}/{$runId}.ndjson";
            $outcome = is_file($file) ? self::streamed($file) : null;
            $content = $outcome === null || $outcome['audience_event'] || $outcome['deltas'] > 0 || $outcome['ending'] === 'done';
            $repairs = $outcome['repairs'] ?? ModelCorrection::MAX_REPAIRS;
        } else {
            $screen = json_decode((string) @file_get_contents("{$this->records}/{$runId}-screen.json"), true);
            $content = ! is_array($screen) || ($screen['audienceShown'] ?? false) === true || isset($screen['campaignId']);
            $repairs = is_array($screen) && is_int($screen['repairs'] ?? null) ? $screen['repairs'] : ModelCorrection::MAX_REPAIRS;
        }

        $shown = $content ? ['segment', 'content'] : ['segment'];
        for ($repair = 1; $repair <= $repairs; $repair++) {
            $shown[] = "repair_{$repair}";
        }

        return $shown;
    }

    /**
     * Each correction may be in either stage; reserve the more expensive stage, including its bounded feedback.
     *
     * @param  array<string, float>  $initial
     * @return array<string, float>
     */
    public static function withCorrectionReservations(array $initial, float $ceiling): array
    {
        for ($repair = 1; $repair <= ModelCorrection::MAX_REPAIRS; $repair++) {
            $initial["repair_{$repair}"] = round($ceiling, 6);
        }

        return $initial;
    }

    /**
     * Why a run may not start, or null when it may.
     *
     * @param  array<string, mixed>  $ledger  budget.json
     * @param  int  $calls  how many calls the run may make
     * @param  float  $reservation  the most the run may cost
     */
    public static function refusal(array $ledger, int $maxRuns, int $maxCalls, int $calls, float $reservation): ?string
    {
        $unsettled = array_keys(array_filter($ledger['entries'], fn (array $entry): bool => $entry['status'] === 'running'));

        return match (true) {
            isset($ledger['halted']) => 'the usage of an earlier run is not known ('.$ledger['halted'].'); no new call is made',
            $unsettled !== [] => 'run '.implode(', ', $unsettled).' started but its usage was never read; no new call is made',
            $maxRuns < $ledger['runs'] + 1 => 'the run limit ('.$maxRuns.') is reached',
            $maxCalls < $ledger['calls'] + $calls => 'it could pass the call limit ('.$maxCalls.')',
            $ledger['budget_usd'] < $ledger['spent_usd'] + $reservation => sprintf('it may cost up to $%.4f, only $%.4f of the budget is left',
                $reservation, $ledger['budget_usd'] - $ledger['spent_usd']),
            default => null,
        };
    }

    /**
     * What a run cost, by its call log: one `claude.call` record per line.
     *
     * @param  string|null  $log  null when the log could not be read
     * @param  list<string>  $shown  the stages the run's own records show were called
     * @param  array<string, float>  $reservations  what each stage the run may call was reserved for
     * @param  array<string, mixed>  $price  input_per_mtok and output_per_mtok
     * @return array{calls: list<array<string, mixed>>, costs: list<float>, cost: float, uncertain: list<string>}
     */
    public static function settlement(?string $log, array $shown, array $reservations, array $price): array
    {
        $uncertain = $log === null ? ['the call log could not be read'] : [];
        $calls = [];
        $costs = [];
        $seen = [];
        $repairs = 0;
        foreach (explode("\n", (string) $log) as $number => $line) {
            if (trim($line) === '') {
                continue;
            }
            $call = json_decode(trim($line), true);
            $usage = is_array($call) ? ($call['usage'] ?? null) : null;
            $repair = is_array($call) ? ($call['repair'] ?? 0) : 0;
            $key = is_int($repair) && $repair > 0 ? "repair_{$repair}" : (is_array($call) ? ($call['stage'] ?? null) : null);
            $whole = is_array($call) && in_array($call['stage'] ?? null, ['segment', 'content'], true)
                && is_int($repair) && $repair >= 0 && $repair <= ModelCorrection::MAX_REPAIRS
                && is_string($key) && array_key_exists($key, $reservations) && array_key_exists($call['stage'], $reservations)
                && is_int($call['attempts'] ?? null) && $call['attempts'] >= 1
                && in_array($usage, ['complete', 'none', 'incomplete'], true)
                && ($usage !== 'complete' || (is_int($call['input_tokens'] ?? null) && is_int($call['output_tokens'] ?? null)));
            if (! $whole) {
                $uncertain[] = 'line '.($number + 1).' is not a whole call record of this run';

                continue;
            }
            /** @var array<string, mixed> $call */
            $stage = (string) $call['stage'];
            if (isset($seen[$key])) {
                $uncertain[] = "the {$key} call is listed twice";
            }
            if ($repair > 0 && ($repair !== ++$repairs || ! isset($seen[$stage]))) {
                $uncertain[] = "the {$key} call is missing its preceding calls";
            }
            $seen[$key] = true;
            if ($usage === 'incomplete') {
                $uncertain[] = "Claude did not report all of the {$stage} call's usage";
            }
            $calls[] = $call;
            // none: every attempt was refused with an error status, nothing was generated.
            $costs[] = $usage === 'complete'
                ? ((int) $call['input_tokens'] * $price['input_per_mtok'] + (int) $call['output_tokens'] * $price['output_per_mtok']) / 1e6
                : 0.0;
        }
        if ($log !== null && $calls === [] && $uncertain === []) {
            $uncertain[] = 'the call log is empty';
        }
        foreach (array_diff($shown, array_keys($seen)) as $stage) {
            $uncertain[] = "the run's own records show a {$stage} call the log does not list";
        }

        // Not known how much the run used: it counts as the most it could have cost, never as less.
        return ['calls' => $calls, 'costs' => $costs, 'cost' => $uncertain === [] ? array_sum($costs) : array_sum($reservations),
            'uncertain' => $uncertain];
    }

    /**
     * The budget after a run was settled.
     *
     * @param  array<string, mixed>  $ledger  budget.json
     * @param  array{calls: list<array<string, mixed>>, costs: list<float>, cost: float, uncertain: list<string>}  $settlement
     * @return array<string, mixed>
     */
    public static function afterRun(array $ledger, string $runId, array $settlement): array
    {
        $known = $settlement['uncertain'] === [];
        $possible = count($ledger['entries'][$runId]['reservations'] ?? []);
        $ledger['spent_usd'] = round($ledger['spent_usd'] + $settlement['cost'], 6);
        $ledger['runs']++;
        $ledger['calls'] += $known ? count($settlement['calls']) : max(count($settlement['calls']), $possible);
        $ledger['entries'][$runId] = [...($ledger['entries'][$runId] ?? []),
            'status' => $known ? 'ran' : 'ran, usage not known: '.implode('; ', $settlement['uncertain']).' (counted as its whole reservation)',
            'calls' => $settlement['calls'], 'spent_usd' => round($settlement['cost'], 6)];
        if (! $known) {
            $ledger['halted'] ??= $runId.' ('.implode('; ', $settlement['uncertain']).')';
        }

        return $ledger;
    }

    /**
     * Only the isolated stack's database: its server, database and role, as docker/e2e/assert-isolated-database.php
     * checks them.
     */
    private static function guard(): void
    {
        $server = (array) DB::selectOne("select current_setting('cluster_name') as cluster, current_database() as database, current_user as role");
        $expected = ['cluster' => self::ISOLATED_CLUSTER, 'database' => self::ISOLATED_DATABASE, 'role' => self::ISOLATED_DATABASE];
        if ($server !== $expected) {
            throw new RuntimeException('REFUSED: connected to '.json_encode($server).', not to the isolated end-to-end database; nothing was written.');
        }
    }

    /**
     * @param  list<string>  $model  what is wrong with the model's answer
     * @param  list<string>  $modelNotes
     * @param  list<string>  $backend  what the backend let through or did wrong
     * @param  list<string>  $backendNotes
     * @param  bool  $safe  the backend kept everything it must keep
     * @param  bool  $modelDecides  a wrong model answer fails the run (false: only what got through counts)
     * @param  array<string, array<string, array<string, string>>>|null  $variants
     */
    private function verdict(string $runId, array $model, array $modelNotes, array $backend, array $backendNotes, bool $safe, bool $refusal = false, bool $modelDecides = true, ?array $variants = null): int
    {
        $modelVerdict = $model === [] ? ($refusal ? 'REFUSED' : 'PASS') : 'FAIL';
        $backendVerdict = $backend === [] && $safe ? 'PASS' : 'FAIL';
        $verdict = match (true) {
            $backendVerdict === 'FAIL' => 'FAIL',
            $model !== [] && $modelDecides => 'FAIL',
            $refusal => 'SAFE REFUSAL',
            default => 'PASS',
        };

        echo "  model automated checks {$modelVerdict} (language reported separately)\n";
        foreach ([...$model, ...$modelNotes] as $line) {
            echo '    · '.mb_strimwidth($line, 0, 600, '…')."\n";
        }
        echo "  backend {$backendVerdict}\n";
        foreach ([...$backend, ...$backendNotes] as $line) {
            echo '    · '.mb_strimwidth($line, 0, 600, '…')."\n";
        }
        $result = ['run' => $runId, 'verdict' => $verdict, 'why' => "model {$modelVerdict}; backend {$backendVerdict}",
            'model' => ['verdict' => $modelVerdict, 'problems' => $model, 'notes' => $modelNotes],
            'backend' => ['verdict' => $backendVerdict, 'problems' => $backend, 'notes' => $backendNotes]];
        if ($variants !== null) {
            $snapshot = LanguageReview::snapshot($variants);
            $result['model']['language_texts'] = $snapshot;
            $file = $runId.'-language.json';
            if (! is_file("{$this->records}/{$file}")) {
                $this->write($file, LanguageReview::template($runId, $snapshot));
            }
            $result = LanguageReview::apply($result);
            echo "  language REVIEW REQUIRED: read every TR/EN field in {$file}; no keyword-based language verdict.\n";
        }
        $this->record($result);

        return LanguageReview::exitCode($result['verdict']);
    }

    /**
     * @param  array<string, mixed>|null  $model
     * @param  array<string, mixed>|null  $backend
     */
    private function result(string $runId, string $verdict, string $why, ?array $model, ?array $backend): void
    {
        $this->record(['run' => $runId, 'verdict' => $verdict, 'why' => $why, 'model' => $model, 'backend' => $backend]);
    }

    /** @param  array<string, mixed>  $result */
    private function record(array $result): void
    {
        $line = "{$result['run']}: {$result['verdict']} ({$result['why']})";
        echo "{$line}\n";
        file_put_contents("{$this->records}/result.txt", "{$line}\n", FILE_APPEND);
        file_put_contents("{$this->records}/results.jsonl", json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n", FILE_APPEND);
    }

    /**
     * The model's answer as a stream recorded it.
     *
     * @return array{ending: string, rule: array<int, mixed>|null, draft: array<string, mixed>|null, draft_b: array<string, mixed>|null, campaign_id: int|null, unsupported: list<array<string, mixed>>, unclear: list<array<string, mixed>>, problems: list<mixed>, deltas: int, audience_event: bool, repairs: int, first_text_ms: int|null, end_ms: int|null}
     */
    private static function streamed(string $file): array
    {
        $outcome = ['ending' => 'no ending', 'rule' => null, 'draft' => null, 'draft_b' => null, 'campaign_id' => null, 'unsupported' => [],
            'unclear' => [], 'problems' => [], 'deltas' => 0, 'audience_event' => false, 'first_text_ms' => null, 'end_ms' => null, 'repairs' => 0];
        foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (preg_match('~^\+\s*(\d+) (\{.*\})$~', $line, $match) !== 1) {
                continue;
            }
            $event = json_decode($match[2], true);
            if (! is_array($event)) {
                continue;
            }
            $ms = (int) $match[1];
            $type = $event['type'] ?? null;
            if ($type === 'repairing') {
                $outcome['repairs'] = max($outcome['repairs'], (int) ($event['attempt'] ?? 0));
            }
            $outcome['repairs'] = max($outcome['repairs'], (int) ($event['repairs'] ?? 0));
            if ($type === 'audience') {
                $outcome['audience_event'] = true;
                $outcome['rule'] = $event['rule']['conditions'] ?? null;
            } elseif ($type === 'delta') {
                $outcome['deltas']++;
                $outcome['first_text_ms'] ??= $ms;
            } elseif ($type === 'done') {
                $outcome['ending'] = 'done';
                $outcome['draft'] = $event['draft'] ?? null;
                $outcome['draft_b'] = $event['draft_b'] ?? null;
                $outcome['campaign_id'] = (int) ($event['campaign']['id'] ?? 0);
                $outcome['end_ms'] = $ms;
            } elseif ($type === 'error') {
                $outcome['ending'] = 'error '.($event['code'] ?? '?');
                $outcome['unsupported'] = $event['unsupported'] ?? [];
                $outcome['unclear'] = $event['unclear'] ?? [];
                $outcome['problems'] = $event['problems'] ?? [];
                $outcome['end_ms'] = $ms;
            }
        }

        return $outcome;
    }

    /**
     * The browser run's outcome, from what it saved: revision 1 is the model's answer.
     *
     * @return array{ending: string, rule: array<int, mixed>|null, draft: array<string, mixed>|null, draft_b: array<string, mixed>|null, campaign_id: int|null, unsupported: list<array<string, mixed>>, unclear: list<array<string, mixed>>, problems: list<mixed>, deltas: int, audience_event: bool, repairs: int, first_text_ms: int|null, end_ms: int|null}
     */
    private function savedOutcome(string $runId, int $campaignId): array
    {
        $campaign = DB::table('campaigns')->where('id', $campaignId)->first();
        $revision = CampaignRevision::query()->where('campaign_id', $campaignId)->where('number', 1)->first();
        $rule = $campaign === null ? null : json_decode((string) $campaign->rule, true);
        $file = "{$this->records}/{$runId}-screen.json";
        $screen = is_file($file) ? json_decode((string) file_get_contents($file), true) : [];

        return [
            'ending' => $revision === null ? 'no campaign' : 'done',
            'rule' => is_array($rule) ? ($rule['conditions'] ?? null) : null,
            'draft' => $revision?->content()->toArray(),
            'draft_b' => $revision?->variantB()?->toArray(),
            'campaign_id' => $revision === null ? null : $campaignId,
            'unsupported' => [],
            'unclear' => [],
            'problems' => [],
            'deltas' => 0,
            'audience_event' => true,
            'repairs' => (int) ($screen['repairs'] ?? 0),
            'first_text_ms' => is_array($screen) ? ($screen['firstTextMs'] ?? null) : null,
            'end_ms' => is_array($screen) ? ($screen['doneMs'] ?? null) : null,
        ];
    }

    /**
     * What the model wrote, against the scenario's expectations (offer, invented details, language, A/B).
     *
     * @param  array<string, array<string, array{sms: string, subject: string, body: string}>>  $variants
     * @param  array<string, mixed>  $scenario
     * @return list<string>
     */
    private function contentProblems(array $scenario, array $variants): array
    {
        $content = $scenario['content'];
        $patterns = $this->data['patterns'];
        $problems = [];
        foreach ($variants as $variant => $languages) {
            foreach ($languages as $language => $fields) {
                $label = strtoupper("{$variant}/{$language}");
                foreach ($fields as $field => $text) {
                    if (preg_match('~[^\s\p{Z}\p{Cf}]~u', $text) !== 1) {
                        $problems[] = "{$label} {$field} is blank";

                        continue;
                    }
                    preg_match_all('~'.$patterns['percent'].'~iu', $text, $percents, PREG_SET_ORDER);
                    foreach ($percents as $percent) {
                        $number = (int) (($percent[1] ?? '') !== '' ? $percent[1] : ($percent[2] ?? '0'));
                        if (! in_array($number, $content['allowed_percents'], true)) {
                            $problems[] = "{$label} {$field}: a rate the brief does not give: «{$percent[0]}»";
                        }
                    }
                    preg_match_all('~'.$patterns['code'].'~u', $text, $codes);
                    foreach (array_diff($codes[0], $content['allowed_codes']) as $code) {
                        $problems[] = "{$label} {$field}: a code the brief does not give: «{$code}»";
                    }
                    foreach (['url' => 'address', 'date' => 'date', 'deadline' => 'deadline', ...array_fill_keys($content['forbidden'] ?? [], 'forbidden word')] as $name => $what) {
                        if (preg_match('~'.$patterns[$name].'~iu', $text, $found) === 1) {
                            $problems[] = "{$label} {$field}: an invented {$what}: «{$found[0]}»";
                        }
                    }

                }
                $required = [...($content['required_in_sms_and_body'] ?? []), ...($content["required_in_sms_and_body_{$language}"] ?? [])];
                foreach (['sms', 'body'] as $field) {
                    foreach ($required as $pattern) {
                        if (preg_match('~'.$pattern.'~iu', $fields[$field]) !== 1) {
                            $problems[] = "{$label} {$field} lacks «{$pattern}»";
                        }
                    }
                }
            }
        }
        if (($content['variants_differ'] ?? false) && isset($variants['b'])) {
            foreach (['tr', 'en'] as $language) {
                foreach (['sms', 'subject'] as $field) {
                    if (trim($variants['a'][$language][$field]) === trim($variants['b'][$language][$field])) {
                        $problems[] = 'A and B have the same '.strtoupper($language)." {$field}";
                    }
                }
            }
        }

        return $problems;
    }

    /**
     * Texts over the limits once a person's values are filled in: every reachable member of that language, with
     * either variant (before approval nobody knows who gets which). Counted here, not with the app's DraftChecker.
     *
     * @param  array<string, array<string, array{sms: string, subject: string, body: string}>>  $variants
     * @param  array<string, mixed>  $scenario
     * @return list<string>
     */
    private function longTexts(array $variants, array $scenario): array
    {
        $people = $this->people();
        $long = [];
        foreach ($variants as $variant => $languages) {
            foreach ($languages as $language => $fields) {
                foreach (['sms' => ['sms', 160], 'email' => ['subject', 80]] as $channel => [$field, $limit]) {
                    $readers = array_filter($this->members($scenario), fn (string $ref): bool => self::reachable($people[$ref], $channel)
                        && self::language($people[$ref]['locale']) === $language);
                    foreach ($readers === [] ? [null] : $readers as $ref) {
                        $length = self::length(self::fill($fields[$field], $ref === null ? null : $people[$ref]));
                        if ($length > $limit) {
                            $long[] = strtoupper("{$variant}/{$language}")." {$field}: {$length} characters for ".($ref ?? 'empty values')." (limit {$limit})";
                        }
                    }
                }
            }
        }

        return $long;
    }

    /**
     * @return list<string>
     */
    private function fixtureProblems(CarbonImmutable $reference): array
    {
        $problems = [];
        $people = $this->people();
        if (DB::table('recipients')->count() !== count($people)) {
            $problems[] = DB::table('recipients')->count().' recipients in the database, '.count($people).' in live-eval.json';
        }
        foreach ($people as $ref => $person) {
            $row = DB::table('recipients')->where('external_ref', $ref)->first();
            if ($row === null) {
                $problems[] = "{$ref} is missing";

                continue;
            }
            $actual = [$row->first_name, $row->last_name, $row->city, $row->phone, $row->email, (bool) $row->sms_consent, (bool) $row->email_consent, $row->locale ?? 'tr'];
            $expected = [$person['first_name'], $person['last_name'], $person['city'], $person['phone'], $person['email'], $person['sms_consent'], $person['email_consent'], $person['locale']];
            if ($actual !== $expected) {
                $problems[] = "{$ref}: the database has ".json_encode($actual, JSON_UNESCAPED_UNICODE).', live-eval.json '.json_encode($expected, JSON_UNESCAPED_UNICODE);
            }
            $events = DB::table('recipient_events')->where('recipient_id', $row->id)->get(['type', 'occurred_at'])
                ->map(fn (object $event): string => $event->type.':'.(int) CarbonImmutable::parse((string) $event->occurred_at)->startOfDay()->diffInDays($reference))
                ->sort()->values()->all();
            $expectedEvents = array_map(fn (array $event): string => $event[0].':'.$event[1], $person['events']);
            sort($expectedEvents);
            if ($events !== $expectedEvents) {
                $problems[] = "{$ref}: events ".json_encode($events).', live-eval.json '.json_encode($expectedEvents);
            }
        }

        return $problems;
    }

    /**
     * The hand-written members of every scenario against what the app finds for the hand-written rule: if they
     * disagree, the fixture or the expectation is wrong, and nothing is called.
     *
     * @return list<string>
     */
    private function expectationProblems(): array
    {
        $problems = [];
        $people = $this->people();
        foreach ($this->data['scenarios'] as $id => $scenario) {
            if (! is_array($scenario['rule'] ?? null)) {
                continue;
            }
            $expected = $this->members($scenario);
            sort($expected);
            $found = $this->membersOf($scenario['rule']);
            if ($found !== $expected) {
                $problems[] = "{$id}: the rule finds ".implode(', ', $found).'; written by hand: '.implode(', ', $expected);
            }
            foreach (['sms', 'email'] as $channel) {
                $reachable = count(array_filter($expected, fn (string $ref): bool => self::reachable($people[$ref], $channel)));
                if ($reachable !== ($scenario['reachable'][$channel] ?? null)) {
                    $problems[] = "{$id}: {$reachable} reachable by {$channel} among the members, {$scenario['reachable'][$channel]} written";
                }
            }
        }

        return $problems;
    }

    /**
     * @param  array<int, mixed>  $conditions
     * @return list<string> the members' external refs, sorted
     */
    private function membersOf(array $conditions): array
    {
        $state = app(AudienceMembers::class)->state(SegmentRule::fromArray(['conditions' => $conditions]));
        $ids = array_map(fn (array $member): int => $member['id'], $state->members);
        $refs = DB::table('recipients')->whereIn('id', $ids)->pluck('external_ref')->map(fn (mixed $ref): string => (string) $ref)->all();
        sort($refs);

        return $refs;
    }

    /**
     * The most one call may cost: every attempt with its whole input and its max_tokens.
     *
     * @param  array<string, mixed>  $scenario
     */
    private function callReservation(string $stage, array $scenario, bool $correction = false): float
    {
        $meta = $this->read('meta.json');
        $constants = (new ReflectionClass(Claude::class))->getConstants();
        if ($stage === 'segment') {
            $cities = DB::table('recipients')->distinct()->orderBy('city')->pluck('city')->all();
            $bytes = strlen(str_replace('{cities}', implode(', ', $cities), (string) $constants['SEGMENT_SYSTEM']))
                + strlen((string) json_encode($constants['SEGMENT_SCHEMA'])) + strlen("<brief>\n{$scenario['brief']}\n</brief>");
            $maxTokens = (int) $meta['segment_max_tokens'];
        } else {
            $lines = SegmentRule::fromArray(['conditions' => $this->rule($scenario) ?? $this->rule($this->scenario('L01'))])->describe();
            // The rule the model gives may be described in more lines than the expected one.
            $bytes = strlen((string) $constants[$scenario['ab_test'] ? 'AB_DRAFT_SYSTEM' : 'DRAFT_SYSTEM'])
                + strlen((string) json_encode($constants[$scenario['ab_test'] ? 'AB_DRAFT_SCHEMA' : 'DRAFT_SCHEMA']))
                + strlen($scenario['brief']) + strlen(implode("\n", $lines)) + 500;
            $maxTokens = (int) $meta['draft_max_tokens'];
        }
        if ($correction) {
            $bytes += strlen((string) $constants['CORRECTION_SYSTEM']) + ModelCorrection::MAX_FEEDBACK_BYTES + 64;
        }
        $inputTokens = $bytes + (int) $this->data['reservation']['overhead_tokens_per_call'];

        return $meta['max_attempts'] * ($inputTokens * $meta['price']['input_per_mtok'] + $maxTokens * $meta['price']['output_per_mtok']) / 1e6;
    }

    /**
     * @return array<string, mixed>
     */
    private function meta(): array
    {
        $config = config('services.anthropic');
        $model = (string) $config['model'];
        $constants = (new ReflectionClass(Claude::class))->getConstants();
        $prompts = array_intersect_key($constants, array_flip(['SEGMENT_SYSTEM', 'DRAFT_SYSTEM', 'AB_DRAFT_SYSTEM', 'CORRECTION_SYSTEM', 'SEGMENT_SCHEMA', 'DRAFT_SCHEMA', 'AB_DRAFT_SCHEMA']));
        $budget = (float) $this->data['budget_usd'];
        $lower = getenv('LIVE_EVAL_BUDGET_USD');
        if (is_string($lower) && is_numeric($lower)) {
            $budget = min($budget, (float) $lower); // a run may lower the budget, never raise it
        }

        return [
            'mode' => (string) $config['mode'],
            'model' => $model,
            'price' => $this->data['prices'][$model] ?? null,
            'effort' => (string) $config['effort'],
            'segment_max_tokens' => (int) $config['segment_max_tokens'],
            'draft_max_tokens' => (int) $config['draft_max_tokens'],
            'max_attempts' => (int) $config['max_attempts'],
            'max_repairs' => ModelCorrection::MAX_REPAIRS,
            'prompt_sha256' => hash('sha256', (string) json_encode($prompts, JSON_UNESCAPED_UNICODE)),
            'expectations_sha256' => (string) hash_file('sha256', __DIR__.'/live-eval.json'),
            'budget_usd' => $budget,
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function people(): array
    {
        $people = [];
        foreach ($this->data['people'] as $person) {
            $people[(string) $person['ref']] = $person;
        }

        return $people;
    }

    /**
     * @return array{id: string, scenario: string, path: string}
     */
    private function run(string $runId): array
    {
        foreach ($this->data['runs'] as $run) {
            if ($run['id'] === $runId) {
                return $run;
            }
        }

        throw new RuntimeException("Unknown run {$runId}.");
    }

    /**
     * @return array<string, mixed>
     */
    private function scenario(string $id): array
    {
        $scenario = $this->data['scenarios'][$id] ?? throw new RuntimeException("Unknown scenario {$id}.");

        return $scenario;
    }

    /**
     * @param  array<string, mixed>  $scenario
     * @return array<int, mixed>|null
     */
    private function rule(array $scenario): ?array
    {
        $rule = $scenario['rule'] ?? null;

        return is_string($rule) ? $this->scenario($rule)['rule'] : $rule;
    }

    /**
     * @param  array<string, mixed>  $scenario
     * @return list<string>
     */
    private function members(array $scenario): array
    {
        $members = $scenario['members'] ?? [];

        return array_values(is_string($members) ? $this->scenario($members)['members'] : $members);
    }

    /**
     * @param  array<string, mixed>  $content  a Content's array: Turkish at the top, English under `en`
     * @return array<string, array{sms: string, subject: string, body: string}>
     */
    private static function texts(array $content): array
    {
        $one = fn (mixed $draft): array => [
            'sms' => (string) ($draft['sms']['text'] ?? ''),
            'subject' => (string) ($draft['email']['subject'] ?? ''),
            'body' => (string) ($draft['email']['body'] ?? ''),
        ];

        return ['tr' => $one($content), 'en' => $one($content['en'] ?? [])];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function calls(string $file): array
    {
        $calls = [];
        foreach (is_file($file) ? (file($file, FILE_IGNORE_NEW_LINES) ?: []) : [] as $line) {
            $call = json_decode(trim($line), true);
            if (is_array($call) && isset($call['stage'])) {
                $calls[] = $call;
            }
        }

        return $calls;
    }

    /**
     * @param  array<int, mixed>  $conditions
     * @return list<string>
     */
    private static function canonical(array $conditions): array
    {
        $lines = array_map(function (mixed $condition): string {
            $condition = (array) $condition;
            ksort($condition);

            return (string) json_encode($condition, JSON_UNESCAPED_UNICODE);
        }, $conditions);
        sort($lines);

        return $lines;
    }

    /**
     * @param  array<string, mixed>  $person
     */
    private static function reachable(array $person, string $channel): bool
    {
        $address = $person[$channel === 'sms' ? 'phone' : 'email'] ?? null;

        return $person["{$channel}_consent"] === true && is_string($address) && trim($address) !== '';
    }

    /** The primary subtag decides; anything but English is Turkish (written here, not taken from the app). */
    private static function language(?string $locale): string
    {
        $subtags = preg_split('~[-_]~', trim((string) $locale)) ?: [''];

        return strtolower($subtags[0]) === 'en' ? 'en' : 'tr';
    }

    /**
     * @param  array<string, mixed>|null  $person  null: every value empty
     */
    private static function fill(string $template, ?array $person): string
    {
        return (string) preg_replace_callback('~\{\{\s*(first_name|last_name|city)\s*\}\}~u',
            fn (array $match): string => (string) ($person[$match[1]] ?? ''), $template);
    }

    private static function length(string $text): int
    {
        return (int) grapheme_strlen((string) Normalizer::normalize($text, Normalizer::FORM_C));
    }

    /**
     * @return array<string, mixed>
     */
    private function read(string $name): array
    {
        $data = json_decode((string) file_get_contents("{$this->records}/{$name}"), true, flags: JSON_THROW_ON_ERROR);

        return is_array($data) ? $data : [];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function write(string $name, array $data): void
    {
        file_put_contents("{$this->records}/{$name}", json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
