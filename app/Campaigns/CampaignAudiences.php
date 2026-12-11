<?php

namespace App\Campaigns;

use App\Audience\AudienceChanges;
use App\Audience\AudienceMembers;
use App\Audience\AudienceState;
use App\Audience\SegmentRule;
use App\Models\Campaign;
use App\Models\CampaignAudience;

/**
 * A campaign's audience as the review screen shows it (DECISIONS.md §16). Saved-rule states are recorded so the
 * screen can show what changed since review; unsaved candidate rules are evaluated without recording a state.
 */
final readonly class CampaignAudiences
{
    public function __construct(private AudienceMembers $members) {}

    /**
     * The audience the campaign is reviewed with: for a draft, everyone the rule matches now; for an approved
     * campaign, the approved audience as stored, so its preview shows what is sent.
     */
    public function now(Campaign $campaign): AudienceState
    {
        if ($campaign->isApproved() && $campaign->approvedAudience !== null) {
            return $campaign->approvedAudience->state();
        }

        return $this->members->state($campaign->segmentRule());
    }

    /** A candidate rule is evaluated without changing a campaign or storing a reviewed audience. */
    public function forRule(SegmentRule $rule): AudienceState
    {
        return $this->members->state($rule);
    }

    /**
     * Stores the state for the campaign unless it is already stored; returns the stored row's id.
     */
    public function record(Campaign $campaign, AudienceState $state): int
    {
        $stored = fn (): mixed => CampaignAudience::query()
            ->where('campaign_id', $campaign->id)
            ->where('version', $state->version)
            ->value('id');

        if ($stored() === null) {
            $counts = $state->counts();

            // Two requests may record the same state at once; the unique key keeps one.
            CampaignAudience::query()->insertOrIgnore([
                'campaign_id' => $campaign->id,
                'version' => $state->version,
                'reference_date' => $state->referenceDate->toDateString(),
                'matching' => $counts->matching,
                'reachable' => $counts->reachable,
                'sms' => $counts->sms,
                'email' => $counts->email,
                'members' => json_encode($state->members, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'created_at' => now(),
            ]);
        }

        return (int) $stored();
    }

    /**
     * What changed since a state this campaign was shown; null for a version it was never shown.
     */
    public function changesSince(Campaign $campaign, string $version, AudienceState $now): ?AudienceChanges
    {
        $before = CampaignAudience::query()
            ->where('campaign_id', $campaign->id)
            ->where('version', $version)
            ->first();

        return $before === null ? null : AudienceChanges::between($before->state(), $now);
    }
}
