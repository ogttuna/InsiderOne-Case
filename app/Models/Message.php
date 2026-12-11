<?php

namespace App\Models;

use App\Enums\Channel;
use App\Enums\MessageStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One approved message to one person on one channel (DECISIONS.md §17). Created only by
 * App\Delivery\DeliveryScheduler at approval; its status changes only through App\Delivery\MessageSender.
 *
 * @property int $id
 * @property int $campaign_id
 * @property int $recipient_id
 * @property string $recipient_name
 * @property Channel $channel
 * @property string $address
 * @property string|null $subject
 * @property string $body
 * @property 'a'|'b'|null $variant the A/B variant the text was written from; null for a campaign with one content
 * @property 'tr'|'en'|null $language the language the text was written in; null for messages written before languages
 * @property string $idempotency_key
 * @property MessageStatus $status
 * @property int $attempts monotonically increasing send claims, including rate-limited sends
 * @property int $rate_limited_attempts direct send 429s durably recorded; excluded from the retry budget
 * @property bool $outcome_unknown
 * @property string|null $skip_reason
 * @property string|null $last_error
 * @property string|null $provider_message_id
 * @property CarbonImmutable $not_before
 * @property CarbonImmutable|null $next_attempt_at
 * @property CarbonImmutable|null $finished_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
class Message extends Model
{
    protected $guarded = [];

    /**
     * @return BelongsTo<Campaign, $this>
     */
    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class);
    }

    public function countedAttempts(): int
    {
        return $this->attempts - $this->rate_limited_attempts;
    }

    protected function casts(): array
    {
        return [
            'channel' => Channel::class,
            'status' => MessageStatus::class,
            'attempts' => 'integer',
            'rate_limited_attempts' => 'integer',
            'outcome_unknown' => 'boolean',
            'not_before' => 'immutable_datetime',
            'next_attempt_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
