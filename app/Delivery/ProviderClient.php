<?php

namespace App\Delivery;

use App\Enums\Channel;
use App\Models\Message;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * The only class that talks to the SMS / email provider (DECISIONS.md §17, §18). Every call for a message carries
 * the message's idempotency key, so repeating a call can never make the provider accept the message twice.
 *
 * Only a 2xx that names the provider's message id counts as accepted. A 2xx without one (an empty or broken body)
 * does not prove anything: it is treated like a call without an answer, whose outcome is then looked up.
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

        try {
            $response = $this->request($message)->post("/v1/{$message->channel->value}", $payload);
        } catch (ConnectionException $exception) {
            return ProviderAnswer::noAnswer('Yanıt alınamadı: '.self::short($exception->getMessage()));
        }

        return match (true) {
            $response->successful() => self::accepted($response),
            $response->status() === 429 => ProviderAnswer::rateLimited(self::retryAfter($response), self::error($response)),
            $response->serverError(), $response->status() === 408 => ProviderAnswer::temporary(self::error($response)),
            default => ProviderAnswer::permanent(self::error($response)),
        };
    }

    /**
     * Asks whether the provider accepted the message (after a call that got no answer).
     */
    public function lookup(Message $message): ProviderAnswer
    {
        try {
            $response = $this->request($message)->get("/v1/{$message->channel->value}/{$message->idempotency_key}");
        } catch (ConnectionException $exception) {
            return ProviderAnswer::noAnswer('Durum sorgusu yanıtsız kaldı: '.self::short($exception->getMessage()));
        }

        return match (true) {
            $response->successful() => self::accepted($response),
            $response->status() === 404 => ProviderAnswer::notAccepted('Provider mesajı almamış.'),
            $response->status() === 429 => ProviderAnswer::rateLimited(self::retryAfter($response), self::error($response)),
            default => ProviderAnswer::noAnswer('Durum sorgulanamadı: '.self::error($response)),
        };
    }

    private function request(Message $message): PendingRequest
    {
        return Http::baseUrl((string) config('delivery.provider_url'))
            ->connectTimeout((float) config('delivery.connect_timeout_seconds'))
            ->timeout((float) config('delivery.timeout_seconds'))
            ->acceptJson()
            ->withHeaders(['Idempotency-Key' => $message->idempotency_key]);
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
