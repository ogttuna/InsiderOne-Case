<?php

namespace App\Models;

use App\Enums\RecipientEventType;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One entry of a recipient's shopping history.
 *
 * @property int $id
 * @property int $recipient_id
 * @property RecipientEventType $type
 * @property CarbonImmutable $occurred_at
 */
class RecipientEvent extends Model
{
    public $timestamps = false;

    protected $fillable = ['recipient_id', 'type', 'occurred_at'];

    /**
     * @return BelongsTo<Recipient, $this>
     */
    public function recipient(): BelongsTo
    {
        return $this->belongsTo(Recipient::class);
    }

    protected function casts(): array
    {
        return [
            'type' => RecipientEventType::class,
            'occurred_at' => 'immutable_datetime',
        ];
    }
}
