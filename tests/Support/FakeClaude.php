<?php

namespace Tests\Support;

use Anthropic\Client;
use App\Generation\Claude;
use GuzzleHttp\Psr7\Response;
use Illuminate\Contracts\Foundation\Application;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * Replaces the Claude API at the SDK's HTTP layer: the official SDK builds the requests and parses these answers
 * exactly as in production, and no network is used. The audience-rule call (not streamed) gets `$segment`; the
 * draft call (streamed) gets `$draft` as server-sent events, in small pieces.
 */
final class FakeClaude implements ClientInterface
{
    /** @var list<array<string, mixed>> request bodies, in order */
    public array $requests = [];

    /**
     * @param  array<string, mixed>|string|Throwable  $segment  the answer's JSON (array or raw text), or a failure
     * @param  array<string, mixed>|string|null  $draft  the answer's JSON (array or raw text)
     * @param  'end_turn'|'max_tokens'|'cut'  $ending  how the draft stream ends; `cut` stops before message_stop
     */
    public function __construct(
        private readonly array|string|Throwable $segment,
        private readonly array|string|null $draft = null,
        private readonly string $ending = 'end_turn',
    ) {}

    public static function json(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
    }

    public function bind(Application $app): self
    {
        $client = new Client(
            apiKey: 'test-key',
            baseUrl: 'http://fake-claude.test',
            requestOptions: ['transporter' => $this, 'streamingTransporter' => $this, 'maxRetries' => 0],
        );
        $app->instance(Claude::class, new Claude($client, 'claude-opus-5-5'));

        return $this;
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        /** @var array<string, mixed> $body */
        $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $this->requests[] = $body;

        if (($body['stream'] ?? false) !== true) {
            if ($this->segment instanceof Throwable) {
                throw $this->segment;
            }

            return new Response(200, ['Content-Type' => 'application/json'], self::json([
                'id' => 'msg_test_segment', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5',
                'content' => [['type' => 'text', 'text' => is_string($this->segment) ? $this->segment : self::json($this->segment)]],
                'stop_reason' => 'end_turn', 'stop_sequence' => null,
                'usage' => ['input_tokens' => 10, 'output_tokens' => 20],
            ]));
        }

        $text = is_string($this->draft) ? $this->draft : self::json($this->draft);

        return new Response(200, ['Content-Type' => 'text/event-stream'], $this->serverSentEvents(mb_str_split($text, 7)));
    }

    /**
     * @param  list<string>  $deltas
     */
    private function serverSentEvents(array $deltas): string
    {
        $events = [
            ['message_start', ['type' => 'message_start', 'message' => [
                'id' => 'msg_test_draft', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5',
                'content' => [], 'stop_reason' => null, 'stop_sequence' => null,
                'usage' => ['input_tokens' => 10, 'output_tokens' => 1],
            ]]],
            ['content_block_start', ['type' => 'content_block_start', 'index' => 0,
                'content_block' => ['type' => 'text', 'text' => '']]],
        ];

        foreach ($deltas as $text) {
            $events[] = ['content_block_delta', ['type' => 'content_block_delta', 'index' => 0,
                'delta' => ['type' => 'text_delta', 'text' => $text]]];
        }

        if ($this->ending !== 'cut') {
            $events[] = ['content_block_stop', ['type' => 'content_block_stop', 'index' => 0]];
            $events[] = ['message_delta', ['type' => 'message_delta',
                'delta' => ['stop_reason' => $this->ending, 'stop_sequence' => null], 'usage' => ['output_tokens' => 2]]];
            $events[] = ['message_stop', ['type' => 'message_stop']];
        }

        return implode('', array_map(
            fn (array $event): string => "event: {$event[0]}\ndata: ".json_encode($event[1], JSON_THROW_ON_ERROR)."\n\n",
            $events,
        ));
    }
}
