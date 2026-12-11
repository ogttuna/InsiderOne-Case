<?php

namespace App\Models;

use App\Audience\SegmentRule;
use App\Enums\CampaignStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A campaign under review: the brief, the audience rule it was generated with, its numbered revisions and, once
 * approved, the audience state the approval was given for. Changed only through App\Campaigns\CampaignReview
 * (DECISIONS.md §16).
 *
 * @property int $id
 * @property string $brief
 * @property array<string, mixed> $rule
 * @property CampaignStatus $status
 * @property bool $ab_test two contents, A and B, chosen at generation and fixed afterwards (§25)
 * @property int $current_revision
 * @property int|null $approved_revision
 * @property int|null $approved_audience_id
 * @property-read CampaignAudience|null $approvedAudience
 * @property CarbonImmutable|null $approved_at
 * @property CarbonImmutable|null $scheduled_for
 * @property CarbonImmutable|null $schedule_cancelled_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
class Campaign extends Model
{
    protected $fillable = ['brief', 'rule', 'status', 'current_revision', 'ab_test'];

    /**
     * @return HasMany<CampaignRevision, $this>
     */
    public function revisions(): HasMany
    {
        return $this->hasMany(CampaignRevision::class);
    }

    /**
     * The audience, person by person, that the approval was given for; sending uses it.
     *
     * @return BelongsTo<CampaignAudience, $this>
     */
    public function approvedAudience(): BelongsTo
    {
        return $this->belongsTo(CampaignAudience::class, 'approved_audience_id');
    }

    public function revision(int $number): CampaignRevision
    {
        return $this->revisions()->where('number', $number)->firstOrFail();
    }

    public function currentRevision(): CampaignRevision
    {
        return $this->revision($this->current_revision);
    }

    /**
     * The latest revision owns the rule. The legacy campaigns.rule column is only a compatibility mirror.
     */
    public function segmentRule(): SegmentRule
    {
        return SegmentRule::fromStoredArray($this->currentRevision()->rule);
    }

    public function isApproved(): bool
    {
        return $this->status === CampaignStatus::Approved;
    }

    /**
     * When the delivery starts and its deadline starts counting (DECISIONS.md §24): the chosen time of a scheduled
     * campaign, the approval otherwise. Null for a draft.
     */
    public function deliveryStartsAt(): ?CarbonImmutable
    {
        return $this->scheduled_for ?? $this->approved_at;
    }

    protected function casts(): array
    {
        return [
            'rule' => 'array',
            'status' => CampaignStatus::class,
            'ab_test' => 'boolean',
            'current_revision' => 'integer',
            'approved_revision' => 'integer',
            'approved_audience_id' => 'integer',
            'approved_at' => 'immutable_datetime',
            'scheduled_for' => 'immutable_datetime',
            'schedule_cancelled_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
