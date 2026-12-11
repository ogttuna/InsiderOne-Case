<?php

namespace App\Models;

use App\Enums\RevisionSource;
use App\Generation\Content;
use App\Generation\Draft;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One saved version of a campaign's rule and texts. Never updated: an edit creates the next number.
 *
 * The plain columns are the Turkish texts, `en_*` the English ones (DECISIONS.md §26); `b_*` and `b_en_*` the same
 * for variant B of an A/B campaign (§25). A revision saved before languages existed has no English texts: they read
 * as blank, so the checks ask for them before such a draft is approved.
 *
 * @property int $id
 * @property int $campaign_id
 * @property int $number
 * @property array<string, mixed> $rule
 * @property string $sms_text
 * @property string $email_subject
 * @property string $email_body
 * @property string|null $b_sms_text
 * @property string|null $b_email_subject
 * @property string|null $b_email_body
 * @property string|null $en_sms_text
 * @property string|null $en_email_subject
 * @property string|null $en_email_body
 * @property string|null $b_en_sms_text
 * @property string|null $b_en_email_subject
 * @property string|null $b_en_email_body
 * @property RevisionSource $source
 * @property CarbonImmutable $created_at
 */
class CampaignRevision extends Model
{
    public const null UPDATED_AT = null;

    protected $fillable = [
        'number', 'rule', 'sms_text', 'email_subject', 'email_body', 'en_sms_text', 'en_email_subject', 'en_email_body',
        'b_sms_text', 'b_email_subject', 'b_email_body', 'b_en_sms_text', 'b_en_email_subject', 'b_en_email_body', 'source',
    ];

    /**
     * @return BelongsTo<Campaign, $this>
     */
    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class);
    }

    /** The texts in every language; in an A/B campaign, variant A. */
    public function content(): Content
    {
        return new Content(
            new Draft($this->sms_text, $this->email_subject, $this->email_body),
            new Draft($this->en_sms_text ?? '', $this->en_email_subject ?? '', $this->en_email_body ?? ''),
        );
    }

    /** Variant B of an A/B campaign (DECISIONS.md §25); null for a campaign with one content. */
    public function variantB(): ?Content
    {
        return $this->b_sms_text === null || $this->b_email_subject === null || $this->b_email_body === null
            ? null
            : new Content(
                new Draft($this->b_sms_text, $this->b_email_subject, $this->b_email_body),
                new Draft($this->b_en_sms_text ?? '', $this->b_en_email_subject ?? '', $this->b_en_email_body ?? ''),
            );
    }

    protected function casts(): array
    {
        return [
            'number' => 'integer',
            'rule' => 'array',
            'source' => RevisionSource::class,
            'created_at' => 'immutable_datetime',
        ];
    }
}
