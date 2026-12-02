<?php

namespace App\Models;

use App\Audience\AudienceCount;
use App\Audience\AudienceMembers;
use App\Audience\AudienceState;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * One recorded state of a campaign's audience (DECISIONS.md §16). Written only through
 * App\Campaigns\CampaignAudiences and never changed.
 *
 * @phpstan-import-type Member from AudienceMembers
 *
 * @property int $id
 * @property int $campaign_id
 * @property string $version
 * @property CarbonImmutable $reference_date
 * @property int $matching
 * @property int $reachable
 * @property int $sms
 * @property int $email
 * @property list<Member> $members
 * @property CarbonImmutable $created_at
 */
class CampaignAudience extends Model
{
    public const null UPDATED_AT = null;

    public function state(): AudienceState
    {
        return AudienceState::of($this->members, $this->reference_date);
    }

    public function counts(): AudienceCount
    {
        return new AudienceCount($this->matching, $this->reachable, $this->sms, $this->email, $this->reference_date);
    }

    protected function casts(): array
    {
        return [
            'members' => 'array',
            'reference_date' => 'immutable_date',
            'matching' => 'integer',
            'reachable' => 'integer',
            'sms' => 'integer',
            'email' => 'integer',
            'created_at' => 'immutable_datetime',
        ];
    }
}
