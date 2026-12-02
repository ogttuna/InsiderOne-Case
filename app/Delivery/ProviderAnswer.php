<?php

namespace App\Delivery;

/**
 * What one provider call told us (DECISIONS.md §18).
 */
final readonly class ProviderAnswer
{
    public const string ACCEPTED = 'accepted';

    /** A status lookup found no message under the key (yet: the call it asks about may still be under way). */
    public const string NOT_ACCEPTED = 'not_accepted';

    public const string RATE_LIMITED = 'rate_limited';

    public const string TEMPORARY = 'temporary';

    public const string PERMANENT = 'permanent';

    /** The call got no answer (timeout, dropped connection): it may or may not have been accepted. */
    public const string NO_ANSWER = 'no_answer';

    private function __construct(
        public string $kind,
        public ?string $error = null,
        public ?string $providerId = null,
        public int $retryAfterSeconds = 0,
    ) {}

    public static function accepted(string $providerId): self
    {
        return new self(self::ACCEPTED, providerId: $providerId);
    }

    public static function notAccepted(string $error): self
    {
        return new self(self::NOT_ACCEPTED, $error);
    }

    public static function rateLimited(int $retryAfterSeconds, string $error): self
    {
        return new self(self::RATE_LIMITED, $error, retryAfterSeconds: $retryAfterSeconds);
    }

    public static function temporary(string $error): self
    {
        return new self(self::TEMPORARY, $error);
    }

    public static function permanent(string $error): self
    {
        return new self(self::PERMANENT, $error);
    }

    public static function noAnswer(string $error): self
    {
        return new self(self::NO_ANSWER, $error);
    }
}
