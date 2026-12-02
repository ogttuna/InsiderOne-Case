<?php

namespace App\Models;

use App\Enums\RevisionSource;
use App\Generation\Draft;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One saved version of a campaign's texts. Never updated: an edit creates the next number.
 *
 * @property int $id
 * @property int $campaign_id
 * @property int $number
 * @property string $sms_text
 * @property string $email_subject
 * @property string $email_body
 * @property RevisionSource $source
 * @property CarbonImmutable $created_at
 */
class CampaignRevision extends Model
{
    public const null UPDATED_AT = null;

    protected $fillable = ['number', 'sms_text', 'email_subject', 'email_body', 'source'];

    /**
     * @return BelongsTo<Campaign, $this>
     */
    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class);
    }

    public function draft(): Draft
    {
        return new Draft($this->sms_text, $this->email_subject, $this->email_body);
    }

    protected function casts(): array
    {
        return [
            'number' => 'integer',
            'source' => RevisionSource::class,
            'created_at' => 'immutable_datetime',
        ];
    }
}
