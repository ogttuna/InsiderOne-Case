<?php

namespace Tests\Feature;

use Anthropic\Client;
use App\Experiments\StreamExperiment;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Testing\TestResponse;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Tests\TestCase;
use Throwable;

/**
 * Stage 3 experiment endpoint. The Claude API is replaced at the SDK's HTTP layer, so the official SDK parses the
 * server-sent events exactly as it would in production and no network is used.
 */
class StreamExperimentTest extends TestCase
{
    public function test_the_answer_is_relayed_as_ndjson_and_ends_with_done(): void
    {
        $this->fakeClaude($this->serverSentEvents(['Merhaba ', '{{first_name}}!'], complete: true));

        $response = $this->postJson('/api/experiments/stream', ['scenario' => 'normal']);

        $response->assertOk()->assertHeader('Content-Type', 'application/x-ndjson');
        $this->assertSame([
            ['type' => 'delta', 'text' => 'Merhaba '],
            ['type' => 'delta', 'text' => '{{first_name}}!'],
            ['type' => 'done', 'stop_reason' => 'end_turn'],
        ], $this->ndjson($response));
    }

    public function test_an_answer_cut_off_before_message_stop_ends_with_an_error_not_done(): void
    {
        $this->fakeClaude($this->serverSentEvents(['Merhaba ', 'dün'], complete: false));

        $events = $this->ndjson($this->postJson('/api/experiments/stream', ['scenario' => 'normal']));

        $this->assertSame(['delta', 'delta', 'error'], array_column($events, 'type'));
    }

    public function test_a_connection_failure_ends_with_an_error(): void
    {
        $this->fakeClaude(new ConnectException('Connection refused', new Request('POST', 'http://fake-claude.test')));

        $events = $this->ndjson($this->postJson('/api/experiments/stream', ['scenario' => 'normal']));

        $this->assertSame(['error'], array_column($events, 'type'));
    }

    public function test_the_scenario_is_validated(): void
    {
        $this->postJson('/api/experiments/stream', ['scenario' => 'something-else'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('scenario');
    }

    /**
     * Binds the experiment to an SDK client whose HTTP transport returns the given body (or throws).
     */
    private function fakeClaude(string|Throwable $result): void
    {
        $transporter = new class($result) implements ClientInterface
        {
            public function __construct(private readonly string|Throwable $result) {}

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                if ($this->result instanceof Throwable) {
                    throw $this->result;
                }

                return new Response(200, ['Content-Type' => 'text/event-stream'], $this->result);
            }
        };

        $client = new Client(
            apiKey: 'test-key',
            baseUrl: 'http://fake-claude.test',
            requestOptions: ['transporter' => $transporter, 'streamingTransporter' => $transporter, 'maxRetries' => 0],
        );

        $this->app->instance(StreamExperiment::class, new StreamExperiment($client, 'claude-opus-5-5'));
    }

    /**
     * The event sequence of the Messages API streaming format. Without `complete`, it stops before message_stop.
     *
     * @param  list<string>  $deltas
     */
    private function serverSentEvents(array $deltas, bool $complete): string
    {
        $events = [
            ['message_start', ['type' => 'message_start', 'message' => [
                'id' => 'msg_test', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5',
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

        if ($complete) {
            $events[] = ['content_block_stop', ['type' => 'content_block_stop', 'index' => 0]];
            $events[] = ['message_delta', ['type' => 'message_delta',
                'delta' => ['stop_reason' => 'end_turn', 'stop_sequence' => null], 'usage' => ['output_tokens' => 2]]];
            $events[] = ['message_stop', ['type' => 'message_stop']];
        }

        return implode('', array_map(
            fn (array $event): string => "event: {$event[0]}\ndata: ".json_encode($event[1])."\n\n",
            $events,
        ));
    }

    /**
     * @param  TestResponse<\Symfony\Component\HttpFoundation\Response>  $response
     * @return list<array<string, mixed>>
     */
    private function ndjson(TestResponse $response): array
    {
        $lines = array_filter(explode("\n", (string) $response->streamedContent()));

        return array_values(array_map(
            fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
            $lines,
        ));
    }
}
