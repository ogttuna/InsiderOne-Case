<?php

namespace Tests\Support;

use App\Generation\Claude;
use GuzzleHttp\Psr7\Response;
use Illuminate\Contracts\Foundation\Application;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * Replaces Claude at the SDK's HTTP layer: the app's own Claude client (as configured, fake or real mode) builds
 * the requests through the official SDK and parses these answers exactly as in production, and no network is used.
 * The audience-rule call (not streamed) gets `$segment`; the draft call (streamed) gets `$draft` as server-sent
 * events, in small pieces. `failFirst()` puts error answers (429, 529, a lost connection...) before them.
 */
final class FakeClaude implements ClientInterface
{
    /** @var list<array<string, mixed>> request bodies, in order (failed attempts included) */
    public array $requests = [];

    /** @var list<array<string, mixed>> the Guzzle options (timeouts) each attempt was sent with, and `answer_seconds` */
    public array $transportOptions = [];

    /** @var list<ResponseInterface|Throwable> */
    private array $failures = [];

    /** @var list<ResponseInterface|Throwable> */
    private array $contentFailures = [];

    /** @var list<array<string, mixed>|string> Completed answers to successive audience calls. */
    private array $segmentAnswers = [];

    /** @var list<array<string, mixed>|string> Completed answers to successive content calls. */
    private array $draftAnswers = [];

    /**
     * @param  array<string, mixed>|string|Throwable  $segment  the answer's JSON (array or raw text), or a failure
     * @param  array<string, mixed>|string|null  $draft  the answer's JSON (array or raw text)
     * @param  'end_turn'|'max_tokens'|'refusal'|'cut'|'error_event'  $ending  how the draft stream ends: `cut` stops
     *                                                                         before message_stop, `error_event` sends
     *                                                                         an `event: error` halfway
     * @param  'end_turn'|'max_tokens'|'refusal'  $segmentStop  the audience answer's stop reason
     */
    public function __construct(
        private readonly array|string|Throwable $segment,
        private readonly array|string|null $draft = null,
        private readonly string $ending = 'end_turn',
        private readonly string $segmentStop = 'end_turn',
    ) {}

    public static function json(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
    }

    /**
     * An error answer from Claude, as the API sends it.
     *
     * @param  array<string, string>  $headers
     * @param  string|null  $errorCode  `error.details.error_code`, e.g. enforced_spend_limit_reached
     */
    public static function error(int $status, string $type, array $headers = [], ?string $errorCode = null): Response
    {
        $error = ['type' => $type, 'message' => "test {$type}"];
        if ($errorCode !== null) {
            $error['details'] = ['error_code' => $errorCode];
        }

        return new Response($status, ['Content-Type' => 'application/json', ...$headers], self::json([
            'type' => 'error',
            'error' => $error,
            'request_id' => 'req_test',
        ]));
    }

    /**
     * The next attempts, whichever call they belong to, get these answers first, in order.
     */
    public function failFirst(ResponseInterface|Throwable ...$failures): self
    {
        $this->failures = [...$this->failures, ...array_values($failures)];

        return $this;
    }

    /**
     * Like failFirst(), but only for attempts of the content call (streamed), before its stream starts.
     */
    public function failContentFirst(ResponseInterface|Throwable ...$failures): self
    {
        $this->contentFailures = [...$this->contentFailures, ...array_values($failures)];

        return $this;
    }

    /** @param array<string, mixed>|string ...$answers */
    public function segments(array|string ...$answers): self
    {
        $this->segmentAnswers = array_values($answers);

        return $this;
    }

    /** @param array<string, mixed>|string ...$answers */
    public function drafts(array|string ...$answers): self
    {
        $this->draftAnswers = array_values($answers);

        return $this;
    }

    /**
     * Uses the app's own client for the configured mode (fake unless the test changes services.anthropic), with
     * this class as its HTTP transport.
     */
    public function bind(Application $app): self
    {
        $app->instance(Claude::class, Claude::fromConfig(function (array $options, ?float $answerSeconds): ClientInterface {
            $this->transportOptions[] = [...$options, 'answer_seconds' => $answerSeconds];

            return $this;
        }));

        return $this;
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        /** @var array<string, mixed> $body */
        $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $this->requests[] = $body;

        $streamed = ($body['stream'] ?? false) === true;
        $failure = $streamed && $this->contentFailures !== [] ? array_shift($this->contentFailures) : array_shift($this->failures);
        if ($failure instanceof Throwable) {
            throw $failure;
        }
        if ($failure !== null) {
            return $failure;
        }

        if (($body['stream'] ?? false) !== true) {
            if ($this->segment instanceof Throwable) {
                throw $this->segment;
            }

            $answer = array_shift($this->segmentAnswers) ?? $this->segment;

            return new Response(200, ['Content-Type' => 'application/json'], self::json([
                'id' => 'msg_test_segment', 'type' => 'message', 'role' => 'assistant', 'model' => $body['model'],
                'content' => [['type' => 'text', 'text' => is_string($answer) ? $answer : self::json($answer)]],
                'stop_reason' => $this->segmentStop, 'stop_sequence' => null,
                'stop_details' => $this->segmentStop === 'refusal' ? ['type' => 'refusal', 'category' => 'cyber', 'explanation' => null] : null,
                'usage' => ['input_tokens' => 10, 'output_tokens' => 20],
            ]));
        }

        $answer = array_shift($this->draftAnswers) ?? $this->draft;
        $text = is_string($answer) ? $answer : self::json($answer);

        return new Response(200, ['Content-Type' => 'text/event-stream'], $this->serverSentEvents(mb_str_split($text, 7), (string) $body['model']));
    }

    /**
     * @param  list<string>  $deltas
     */
    private function serverSentEvents(array $deltas, string $model): string
    {
        $events = [
            ['message_start', ['type' => 'message_start', 'message' => [
                'id' => 'msg_test_draft', 'type' => 'message', 'role' => 'assistant', 'model' => $model,
                'content' => [], 'stop_reason' => null, 'stop_sequence' => null,
                'usage' => ['input_tokens' => 10, 'output_tokens' => 1],
            ]]],
            ['content_block_start', ['type' => 'content_block_start', 'index' => 0,
                'content_block' => ['type' => 'text', 'text' => '']]],
        ];

        foreach ($deltas as $index => $text) {
            if ($this->ending === 'error_event' && $index === intdiv(count($deltas), 2)) {
                $events[] = ['error', ['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'Overloaded']]];

                break;
            }

            $events[] = ['content_block_delta', ['type' => 'content_block_delta', 'index' => 0,
                'delta' => ['type' => 'text_delta', 'text' => $text]]];
        }

        if (in_array($this->ending, ['end_turn', 'max_tokens', 'refusal'], true)) {
            $events[] = ['content_block_stop', ['type' => 'content_block_stop', 'index' => 0]];
            $events[] = ['message_delta', ['type' => 'message_delta',
                'delta' => [
                    'stop_reason' => $this->ending, 'stop_sequence' => null,
                    'stop_details' => $this->ending === 'refusal' ? ['type' => 'refusal', 'category' => 'cyber', 'explanation' => null] : null,
                ],
                'usage' => ['output_tokens' => 2]]];
            $events[] = ['message_stop', ['type' => 'message_stop']];
        }

        return implode('', array_map(
            fn (array $event): string => "event: {$event[0]}\ndata: ".json_encode($event[1], JSON_THROW_ON_ERROR)."\n\n",
            $events,
        ));
    }
}
