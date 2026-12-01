<?php

namespace App\Experiments;

use Anthropic\Client;
use Anthropic\Messages\RawContentBlockDeltaEvent;
use Anthropic\Messages\RawMessageDeltaEvent;
use Anthropic\Messages\RawMessageStopEvent;
use Anthropic\Messages\TextDelta;
use Generator;
use Throwable;

/**
 * Stage 3 experiment (docs/PLAN.md): relays a streamed Claude answer as NDJSON-ready events.
 *
 * An answer counts as complete only when the upstream stream delivered `message_stop`. Any other ending, including
 * a dropped connection, becomes an `error` event, so a cut-off answer is never reported as done.
 */
final class StreamExperiment
{
    public function __construct(
        private readonly Client $client,
        private readonly string $model,
    ) {}

    /**
     * The experiment only ever talks to the local fake Claude API, never to the real one.
     */
    public static function againstFakeClaude(string $baseUrl, string $model): self
    {
        $client = new Client(
            apiKey: 'fake-key-for-the-local-test-service',
            baseUrl: $baseUrl,
            requestOptions: ['maxRetries' => 0],
        );

        return new self($client, $model);
    }

    /**
     * @return Generator<int, array{type: 'delta', text: string}|array{type: 'done', stop_reason: string|null}|array{type: 'error', message: string}>
     */
    public function events(string $prompt): Generator
    {
        $completed = false;
        $stopReason = null;

        try {
            $stream = $this->client->messages->createStream(
                maxTokens: 1024,
                messages: [['role' => 'user', 'content' => $prompt]],
                model: $this->model,
            );

            foreach ($stream as $event) {
                if ($event instanceof RawContentBlockDeltaEvent && $event->delta instanceof TextDelta) {
                    yield ['type' => 'delta', 'text' => $event->delta->text];
                } elseif ($event instanceof RawMessageDeltaEvent) {
                    $stopReason = $event->delta->stopReason;
                } elseif ($event instanceof RawMessageStopEvent) {
                    $completed = true;
                }
            }
        } catch (Throwable $exception) {
            report($exception);

            yield ['type' => 'error', 'message' => 'Yanıt alınırken bir hata oluştu; yanıt tamamlanmadı.'];

            return;
        }

        yield $completed
            ? ['type' => 'done', 'stop_reason' => $stopReason]
            : ['type' => 'error', 'message' => 'Bağlantı yanıt tamamlanmadan kesildi.'];
    }
}
