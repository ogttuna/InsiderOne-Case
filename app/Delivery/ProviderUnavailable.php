<?php

namespace App\Delivery;

use RuntimeException;

/**
 * The provider could not be asked for its records (no answer, an error, a 429, or a list that cannot be trusted).
 * After a 429, $retryAfterSeconds is the provider's Retry-After: the caller pauses the channel for it (§18).
 */
final class ProviderUnavailable extends RuntimeException
{
    public function __construct(string $message, public readonly ?int $retryAfterSeconds = null)
    {
        parent::__construct($message);
    }
}
