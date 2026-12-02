<?php

namespace App\Enums;

/**
 * Where a message stands (DECISIONS.md §17, §18). Sent, failed, skipped and unknown are final: nothing changes a
 * message once it reaches one of them, not even a late or repeated job.
 */
enum MessageStatus: string
{
    /** Waiting for its first attempt. */
    case Queued = 'queued';

    /** A provider call is being made. A worker that dies here leaves it so; the repeated job carries on. */
    case Sending = 'sending';

    /** A temporary failure; the next attempt is scheduled. */
    case Retrying = 'retrying';

    /** The provider accepted it. */
    case Sent = 'sent';

    /** Refused for good, or every attempt failed while the provider certainly did not accept it. */
    case Failed = 'failed';

    /** Not sent: at sending time the person's consent or address no longer allowed this channel. */
    case Skipped = 'skipped';

    /** Attempts are over and whether the provider accepted it could not be learned. */
    case Unknown = 'unknown';

    public function isFinal(): bool
    {
        return in_array($this, [self::Sent, self::Failed, self::Skipped, self::Unknown], true);
    }

    /**
     * @return list<string>
     */
    public static function finalValues(): array
    {
        return array_values(array_map(fn (self $status): string => $status->value, array_filter(self::cases(), fn (self $status): bool => $status->isFinal())));
    }
}
