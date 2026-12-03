<?php

namespace Tests\Support;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * The mock provider's behaviour inside PHPUnit, without a network (CLAUDE.md): Laravel's HTTP fake answering like
 * docker/mock-provider does. It accepts a key once and answers a repeated key with the first acceptance.
 *
 * Answers can be scripted per address, in order; once a script runs out the provider accepts:
 *   accept     store the message (once per key) and answer 202
 *   503        temporary failure
 *   429:N      rate limited, Retry-After: N
 *   422        permanent refusal
 *   timeout    no answer, and the message did not arrive
 *   lose       the message is stored, but the answer never arrives
 *   late       no answer; the call is still under way and stores the message only after the next call for the
 *              same key has been answered (a status lookup in between does not find it)
 *   empty      200 with an empty body; nothing is stored
 *   crash      the run stops during the call (an exception, as if its worker died); the message did not arrive
 *   crash:stored  the same, but the provider had already stored the message
 * Status lookups are scripted the same way per address: `truth` (the default: 200 if stored, else 404), 503,
 * 429:N, empty, timeout.
 * The list of accepted messages (the reconciliation's call) is scripted with listings(): `timeout`, `429:N`, `503`,
 * or a closure that gets the records the provider would list and returns the body to answer with.
 *
 * during() runs a callback inside the next call to an address, while that call is still under way.
 */
final class FakeProvider
{
    /** @var array<string, array{id: string, campaign_id: string|null, channel: string, to: string, subject: string|null, body: string}> by key */
    public array $accepted = [];

    /** @var list<string|\Closure(list<array<string, mixed>>): mixed> */
    private array $listings = [];

    /** @var list<array{kind: string, channel: string, to: string, key: string, at: float, clock: int}> when made: `at` by the real clock, `clock` in µs by the test's (Carbon) clock */
    public array $calls = [];

    /** @var array<string, list<string>> */
    private array $sends = [];

    /** @var array<string, list<string>> */
    private array $lookups = [];

    /** @var array<string, array{channel: string, data: array<string, mixed>}> calls still under way, by key */
    private array $late = [];

    /** @var array<string, \Closure(): void> */
    private array $during = [];

    public static function install(): self
    {
        $provider = new self;
        Http::preventStrayRequests();
        Http::fake(['mock-provider.invalid/*' => fn (Request $request): mixed => $provider->answer($request)]);

        return $provider;
    }

    public function sends(string $to, string ...$answers): self
    {
        $this->sends[$to] = [...($this->sends[$to] ?? []), ...array_values($answers)];

        return $this;
    }

    /**
     * @param  string|\Closure(list<array<string, mixed>>): mixed  ...$answers
     */
    public function listings(string|\Closure ...$answers): self
    {
        array_push($this->listings, ...$answers);

        return $this;
    }

    public function lookups(string $to, string ...$answers): self
    {
        $this->lookups[$to] = [...($this->lookups[$to] ?? []), ...array_values($answers)];

        return $this;
    }

    /**
     * @param  \Closure(): void  $callback
     */
    public function during(string $to, \Closure $callback): self
    {
        $this->during[$to] = $callback;

        return $this;
    }

    /**
     * @return list<array{kind: string, channel: string, to: string, key: string, at: float, clock: int}>
     */
    public function callsTo(string $to): array
    {
        return array_values(array_filter($this->calls, fn (array $call): bool => $call['to'] === $to));
    }

    private function answer(Request $request): mixed
    {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        $parts = array_values(array_filter(explode('/', $path)));
        $channel = $parts[1] ?? '';
        $key = $request->header('Idempotency-Key')[0] ?? '';

        if ($request->method() === 'GET' && $path === '/v1/messages') {
            $answer = array_shift($this->listings);
            $records = $this->listed($request->data());

            return match (true) {
                $answer === null => Http::response(['data' => $records]),
                $answer instanceof \Closure => Http::response($answer($records)),
                $answer === 'timeout' => $this->noAnswer($request),
                str_starts_with($answer, '429') => Http::response(['message' => 'Yoğunluk'], 429, ['Retry-After' => substr($answer, 4) ?: '1']),
                default => Http::response(['message' => 'Hata'], (int) $answer),
            };
        }

        if ($request->method() === 'GET') {
            $to = $this->addressOf($key);
            $this->calls[] = ['kind' => 'lookup', 'channel' => $channel, 'to' => $to, 'key' => $key, 'at' => microtime(true), 'clock' => (int) now()->getPreciseTimestamp(6)];
            $answer = ($this->lookups[$to] ?? []) === [] ? 'truth' : array_shift($this->lookups[$to]);

            return match (true) {
                $answer === 'truth' => isset($this->accepted[$key])
                    ? Http::response([...$this->accepted[$key], 'status' => 'accepted'], 200)
                    : Http::response(['error' => 'not_found'], 404),
                $answer === '503' => Http::response(['message' => 'Geçici hata'], 503),
                str_starts_with($answer, '429') => Http::response(['message' => 'Yoğunluk'], 429, ['Retry-After' => substr($answer, 4) ?: '1']),
                $answer === 'empty' => Http::response('', 200),
                default => $this->noAnswer($request),
            };
        }

        $data = $request->data();
        $to = (string) $data['to'];
        $this->calls[] = ['kind' => 'send', 'channel' => $channel, 'to' => $to, 'key' => $key, 'at' => microtime(true), 'clock' => (int) now()->getPreciseTimestamp(6)];
        $answer = ($this->sends[$to] ?? []) === [] ? 'accept' : array_shift($this->sends[$to]);

        if (isset($this->during[$to])) {
            $callback = $this->during[$to];
            unset($this->during[$to]);
            $callback();
        }
        if (str_starts_with($answer, 'crash')) {
            if ($answer === 'crash:stored') {
                $this->store($key, $channel, $data);
            }

            throw new \RuntimeException('The worker stopped during the call (simulated).');
        }

        $response = match (true) {
            str_starts_with($answer, '429') => Http::response(['message' => 'Yoğunluk'], 429, ['Retry-After' => substr($answer, 4) ?: '1']),
            $answer === 'accept' => $this->accept($key, $channel, $data),
            $answer === '503' => Http::response(['message' => 'Geçici hata'], 503),
            $answer === '422' => Http::response(['message' => 'Alıcı reddedildi'], 422),
            $answer === 'timeout' => $this->noAnswer($request),
            $answer === 'lose' => $this->lose($request, $key, $channel, $data),
            $answer === 'late' => $this->noAnswer($request),
            $answer === 'empty' => Http::response('', 200),
            default => throw new \LogicException("Unknown scripted answer {$answer}"),
        };

        // An earlier call for this key that was still under way arrives now, after this one was answered.
        if (isset($this->late[$key])) {
            $this->store($key, $this->late[$key]['channel'], $this->late[$key]['data']);
            unset($this->late[$key]);
        }
        if ($answer === 'late') {
            $this->late[$key] = ['channel' => $channel, 'data' => $data];
        }

        return $response;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function accept(string $key, string $channel, array $data): PromiseInterface
    {
        $duplicate = $this->store($key, $channel, $data);

        return Http::response(['id' => $this->accepted[$key]['id'], 'status' => 'accepted', 'duplicate' => $duplicate], 202);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function lose(Request $request, string $key, string $channel, array $data): mixed
    {
        $this->store($key, $channel, $data);

        return $this->noAnswer($request);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return bool whether the key was already accepted
     */
    private function store(string $key, string $channel, array $data): bool
    {
        if (isset($this->accepted[$key])) {
            return true;
        }

        $this->accepted[$key] = [
            'id' => 'msg_'.(count($this->accepted) + 1),
            'campaign_id' => isset($data['metadata']['campaign_id']) ? (string) $data['metadata']['campaign_id'] : null,
            'channel' => $channel,
            'to' => (string) $data['to'],
            'subject' => isset($data['subject']) ? (string) $data['subject'] : null,
            'body' => (string) ($data['text'] ?? $data['body']),
        ];

        return false;
    }

    /**
     * GET /v1/messages?campaign_id=&channel=&limit=: the accepted messages, as the mock provider lists them.
     *
     * @param  array<string, mixed>  $query
     * @return list<array<string, mixed>>
     */
    private function listed(array $query): array
    {
        $listed = [];

        foreach ($this->accepted as $key => $record) {
            if ((! isset($query['campaign_id']) || (string) $query['campaign_id'] === $record['campaign_id'])
                && (! isset($query['channel']) || $query['channel'] === $record['channel'])) {
                $listed[] = ['idempotency_key' => $key, ...$record];
            }
        }

        return array_slice($listed, 0, (int) ($query['limit'] ?? 1000));
    }

    private function noAnswer(Request $request): mixed
    {
        return (Http::failedConnection('cURL error 28: Operation timed out'))($request);
    }

    private function addressOf(string $key): string
    {
        foreach ($this->calls as $call) {
            if ($call['key'] === $key) {
                return $call['to'];
            }
        }

        return '';
    }
}
