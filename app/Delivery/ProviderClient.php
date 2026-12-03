<?php

namespace App\Delivery;

use App\Enums\Channel;
use App\Models\Campaign;
use App\Models\Message;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * The only class that talks to the SMS / email provider (DECISIONS.md §17, §18). Every call for a message carries
 * the message's idempotency key, so repeating a call can never make the provider accept the message twice.
 *
 * Only a 2xx that names the provider's message id counts as accepted. A 2xx without one (an empty or broken body)
 * does not prove anything: it is treated like a call without an answer, whose outcome is then looked up.
 *
 * Every call is written to `provider_calls` once its answer is known (DECISIONS.md §21), for the call rate and the
 * 429s per channel. That record is only for watching: if it cannot be written, delivery goes on.
 */
final readonly class ProviderClient
{
    private const int MAX_RETRY_AFTER = 365 * 24 * 3600;

    public function send(Message $message): ProviderAnswer
    {
        $payload = $message->channel === Channel::Sms
            ? ['to' => $message->address, 'text' => $message->body]
            : ['to' => $message->address, 'subject' => (string) $message->subject, 'body' => $message->body];
        $payload['metadata'] = ['campaign_id' => $message->campaign_id, 'message_id' => $message->id];

        $started = now()->toImmutable();

        try {
            $response = $this->request($message)->post("/v1/{$message->channel->value}", $payload);
        } catch (ConnectionException $exception) {
            return $this->logged($message, 'send', $started, null, ProviderAnswer::noAnswer('Yanıt alınamadı: '.self::short($exception->getMessage())));
        }

        return $this->logged($message, 'send', $started, $response, match (true) {
            $response->successful() => self::accepted($response),
            $response->status() === 429 => ProviderAnswer::rateLimited(self::retryAfter($response), self::error($response)),
            $response->serverError(), $response->status() === 408 => ProviderAnswer::temporary(self::error($response)),
            default => ProviderAnswer::permanent(self::error($response)),
        });
    }

    /**
     * Asks whether the provider accepted the message (after a call that got no answer).
     */
    public function lookup(Message $message): ProviderAnswer
    {
        $started = now()->toImmutable();

        try {
            $response = $this->request($message)->get("/v1/{$message->channel->value}/{$message->idempotency_key}");
        } catch (ConnectionException $exception) {
            return $this->logged($message, 'lookup', $started, null, ProviderAnswer::noAnswer('Durum sorgusu yanıtsız kaldı: '.self::short($exception->getMessage())));
        }

        return $this->logged($message, 'lookup', $started, $response, match (true) {
            $response->successful() => self::accepted($response),
            $response->status() === 404 => ProviderAnswer::notAccepted('Provider mesajı almamış.'),
            $response->status() === 429 => ProviderAnswer::rateLimited(self::retryAfter($response), self::error($response)),
            default => ProviderAnswer::noAnswer('Durum sorgulanamadı: '.self::error($response)),
        });
    }

    /**
     * The messages of a campaign the provider has accepted on a channel, by idempotency key, for the reconciliation
     * (DECISIONS.md §21). At most $limit records are asked for; the caller learns from the count whether the list
     * may be cut short.
     *
     * The list is used whole or not at all: a record that cannot be read (no provider id or idempotency key), that
     * belongs to another channel or campaign, or a key listed twice makes the whole list untrustworthy. Skipping such
     * a record would turn it into a false difference, or hide a real one.
     *
     * @return array<string, string> provider message id by idempotency key
     *
     * @throws ProviderUnavailable when the provider gave no usable list; after a 429 it carries the Retry-After
     */
    public function acceptedMessages(Campaign $campaign, Channel $channel, int $limit): array
    {
        $started = now()->toImmutable();
        $log = fn (string $outcome, ?Response $response) => $this->log($channel, $campaign->id, null, 'list', $outcome, $response, $started);

        try {
            $response = Http::baseUrl((string) config('delivery.provider_url'))
                ->connectTimeout((float) config('delivery.connect_timeout_seconds'))
                ->timeout((float) config('delivery.timeout_seconds'))
                ->acceptJson()
                ->get('/v1/messages', ['campaign_id' => $campaign->id, 'channel' => $channel->value, 'limit' => $limit]);
        } catch (ConnectionException $exception) {
            $log(ProviderAnswer::NO_ANSWER, null);

            throw new ProviderUnavailable('Provider yanıt vermedi: '.self::short($exception->getMessage()));
        }

        if ($response->status() === 429) {
            $log(ProviderAnswer::RATE_LIMITED, $response);
            $seconds = self::retryAfter($response);

            throw new ProviderUnavailable("Provider listesi alınamadı: HTTP 429, {$seconds} sn beklenmesini istedi.", $seconds);
        }

        $records = $response->successful() ? $response->json('data') : null;

        if (! is_array($records)) {
            $log(ProviderAnswer::NO_ANSWER, $response);

            throw new ProviderUnavailable('Provider listesi alınamadı: '.self::error($response));
        }

        try {
            $accepted = self::acceptedByKey($records, $campaign, $channel);
        } catch (ProviderUnavailable $exception) {
            $log(ProviderAnswer::NO_ANSWER, $response);

            throw $exception;
        }

        $log('listed', $response);

        return $accepted;
    }

    /**
     * @param  array<mixed>  $records
     * @return array<string, string>
     */
    private static function acceptedByKey(array $records, Campaign $campaign, Channel $channel): array
    {
        $broken = fn (string $reason): ProviderUnavailable => new ProviderUnavailable("Provider listesi tutarsız geldi ({$reason}); karşılaştırma yapılmadı.");

        if (! array_is_list($records)) {
            throw $broken('`data` bir liste değil');
        }

        $accepted = [];

        foreach ($records as $index => $record) {
            $number = $index + 1;

            if (! is_array($record)) {
                throw $broken("{$number}. kayıt okunamadı");
            }

            $key = $record['idempotency_key'] ?? null;
            $id = $record['id'] ?? null;

            match (true) {
                ! is_string($id) || $id === '' => throw $broken("{$number}. kayıtta mesaj kimliği yok"),
                ! is_string($key) || $key === '' => throw $broken("{$number}. kayıtta idempotency anahtarı yok"),
                array_key_exists('channel', $record) && $record['channel'] !== $channel->value => throw $broken("{$number}. kayıt başka bir kanala ait"),
                array_key_exists('campaign_id', $record) && ! in_array($record['campaign_id'], [$campaign->id, (string) $campaign->id], true) => throw $broken("{$number}. kayıt başka bir kampanyaya ait"),
                isset($accepted[$key]) => throw $broken("aynı idempotency anahtarı iki kez listelendi: {$accepted[$key]}, {$id}"),
                default => null,
            };

            $accepted[$key] = $id;
        }

        return $accepted;
    }

    private function request(Message $message): PendingRequest
    {
        return Http::baseUrl((string) config('delivery.provider_url'))
            ->connectTimeout((float) config('delivery.connect_timeout_seconds'))
            ->timeout((float) config('delivery.timeout_seconds'))
            ->acceptJson()
            ->withHeaders(['Idempotency-Key' => $message->idempotency_key]);
    }

    private function logged(Message $message, string $kind, CarbonImmutable $started, ?Response $response, ProviderAnswer $answer): ProviderAnswer
    {
        $this->log($message->channel, $message->campaign_id, $message->id, $kind, $answer->kind, $response, $started);

        return $answer;
    }

    private function log(Channel $channel, ?int $campaignId, ?int $messageId, string $kind, string $outcome, ?Response $response, CarbonImmutable $started): void
    {
        try {
            DB::table('provider_calls')->insert([
                'channel' => $channel->value,
                'campaign_id' => $campaignId,
                'message_id' => $messageId,
                'kind' => $kind,
                'outcome' => $outcome,
                'http_status' => $response?->status(),
                'duration_ms' => max(0, (int) round($started->diffInMilliseconds(now()))),
                'created_at' => $started->format('Y-m-d H:i:s.uP'),
            ]);
        } catch (Throwable $exception) {
            // Only for watching (metrics); the answer itself must still be handled.
            report($exception);
        }
    }

    private static function accepted(Response $response): ProviderAnswer
    {
        $id = $response->json('id');

        return is_string($id) && $id !== ''
            ? ProviderAnswer::accepted($id)
            : ProviderAnswer::noAnswer("HTTP {$response->status()} geldi ama yanıtta mesaj kimliği yok; kabul edildiği belli değil.");
    }

    /**
     * Retry-After in seconds or as an HTTP date, never shortened (DECISIONS.md §18); 1 second when missing. Bounded
     * by a year only so that the arithmetic in microseconds cannot overflow.
     */
    private static function retryAfter(Response $response): int
    {
        $header = trim($response->header('Retry-After'));
        $seconds = match (true) {
            ctype_digit($header) => strlen($header) > 9 ? self::MAX_RETRY_AFTER : (int) $header,
            $header !== '' && strtotime($header) !== false => (int) ceil(strtotime($header) - now()->getTimestamp()),
            default => 1,
        };

        return max(1, min($seconds, self::MAX_RETRY_AFTER));
    }

    private static function error(Response $response): string
    {
        $message = $response->json('message');

        return "HTTP {$response->status()}".(is_string($message) ? ": {$message}" : '');
    }

    private static function short(string $text): string
    {
        return Str::limit($text, 240);
    }
}
