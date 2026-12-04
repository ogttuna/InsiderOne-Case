<?php

namespace App\Campaigns;

use App\Generation\DraftChecker;
use App\Models\Campaign;
use App\Models\CampaignAudience;
use App\Models\CampaignRevision;

/**
 * A campaign as the review screen needs it: the latest saved revision, its audience and checks computed now, and
 * whether it can be approved. The audience state shown is recorded (CampaignAudiences); its `version` is what an
 * approval names.
 */
final readonly class CampaignDetails
{
    public const int SAMPLE_SIZE = 10;

    public function __construct(
        private CampaignAudiences $audiences,
        private DraftChecker $checker,
    ) {}

    /**
     * @param  string|null  $audienceSince  the audience version the screen last reviewed: when the audience is no
     *                                      longer that one, `audience.changes` says what changed
     * @return array<string, mixed>
     */
    public function toArray(Campaign $campaign, ?string $audienceSince = null): array
    {
        $rule = $campaign->segmentRule();
        $revision = $campaign->currentRevision();
        $audience = $this->audiences->now($campaign);
        $this->audiences->record($campaign, $audience);
        $counts = $audience->counts();
        $check = $this->checker->check($revision->draft(), $audience);
        $blockers = CampaignReview::blockers($campaign, $counts, $check);
        $changes = $audienceSince === null || $audienceSince === $audience->version || $campaign->isApproved()
            ? null
            : $this->audiences->changesSince($campaign, $audienceSince, $audience);

        return [
            'id' => $campaign->id,
            'brief' => $campaign->brief,
            'status' => $campaign->status->value,
            'revision' => self::revision($revision),
            'approved_revision' => $campaign->approved_revision,
            'approved_at' => $campaign->approved_at?->toIso8601String(),
            'scheduled_for' => $campaign->scheduled_for?->toIso8601String(),
            'schedule_cancelled_at' => $campaign->schedule_cancelled_at?->toIso8601String(),
            'approved_audience' => self::approvedAudience($campaign->approvedAudience),
            'audience' => [
                'rule' => $rule->toArray(),
                'summary' => $rule->describe(),
                'version' => $audience->version,
                'counts' => $counts->toArray(),
                'changes' => $changes?->toArray(),
            ],
            'checks' => $check->toArray(),
            'approval' => ['allowed' => $blockers === [], 'blockers' => $blockers],
            'samples' => $audience->sample(self::SAMPLE_SIZE),
            'created_at' => $campaign->created_at->toIso8601String(),
            'updated_at' => $campaign->updated_at->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function summary(Campaign $campaign): array
    {
        return [
            'id' => $campaign->id,
            'brief' => $campaign->brief,
            'status' => $campaign->status->value,
            'current_revision' => $campaign->current_revision,
            'approved_revision' => $campaign->approved_revision,
            'created_at' => $campaign->created_at->toIso8601String(),
            'updated_at' => $campaign->updated_at->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function approvedAudience(?CampaignAudience $audience): ?array
    {
        return $audience === null ? null : [
            'version' => $audience->version,
            'counts' => $audience->counts()->toArray(),
            'recorded_at' => $audience->created_at->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function revision(CampaignRevision $revision): array
    {
        return [
            'number' => $revision->number,
            'source' => $revision->source->value,
            'created_at' => $revision->created_at->toIso8601String(),
            ...$revision->draft()->toArray(),
        ];
    }
}
