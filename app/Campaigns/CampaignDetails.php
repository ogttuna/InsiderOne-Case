<?php

namespace App\Campaigns;

use App\Audience\AudienceState;
use App\Audience\SegmentRule;
use App\Delivery\VariantSplit;
use App\Generation\DraftChecker;
use App\Models\Campaign;
use App\Models\CampaignAudience;
use App\Models\CampaignRevision;
use Illuminate\Support\Facades\DB;

/**
 * A campaign as the review screen needs it: the latest saved revision, its audience and checks computed now, and
 * whether it can be approved. The audience state shown is recorded (CampaignAudiences); its `version` is what an
 * approval names.
 *
 * The texts and checks are in every language (§26): Turkish at the top, English under `en`; `audience.languages`
 * says how many reachable people get each language.
 *
 * An A/B campaign (§25) also has `revision.b` and `checks_b`, and `split`: how many people, and of them how many SMS
 * and email recipients, each variant has. Before approval that is the split of the current audience; afterwards the
 * one stored on the messages.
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
        $check = $this->checker->check($revision->content(), $audience);
        $variantB = $revision->variantB();
        $checkB = $variantB === null ? null : $this->checker->check($variantB, $audience);
        $blockers = CampaignReview::blockers($campaign, $counts, $check, $checkB);
        $changes = $audienceSince === null || $audienceSince === $audience->version || $campaign->isApproved()
            ? null
            : $this->audiences->changesSince($campaign, $audienceSince, $audience);

        return [
            'id' => $campaign->id,
            'brief' => $campaign->brief,
            'status' => $campaign->status->value,
            'ab_test' => $campaign->ab_test,
            'revision' => self::revision($revision),
            'approved_revision' => $campaign->approved_revision,
            'approved_at' => $campaign->approved_at?->toIso8601String(),
            'scheduled_for' => $campaign->scheduled_for?->toIso8601String(),
            'schedule_cancelled_at' => $campaign->schedule_cancelled_at?->toIso8601String(),
            'approved_audience' => self::approvedAudience($campaign->approvedAudience),
            'audience' => [...self::audience($rule, $audience), 'changes' => $changes?->toArray()],
            'rule_options' => [
                'cities' => DB::table('recipients')->distinct()->orderBy('city')->pluck('city')->all(),
                'max_conditions' => SegmentRule::MAX_CONDITIONS,
                'max_days' => SegmentRule::MAX_DAYS,
            ],
            'checks' => $check->toArray(),
            'checks_b' => $checkB?->toArray(),
            'split' => ! $campaign->ab_test ? null : ($campaign->isApproved()
                ? self::approvedSplit($campaign)
                : VariantSplit::counts(VariantSplit::assign($campaign->id, $audience), $audience)),
            'approval' => ['allowed' => $blockers === [], 'blockers' => $blockers],
            'samples' => $audience->sample(self::SAMPLE_SIZE),
            'created_at' => $campaign->created_at->toIso8601String(),
            'updated_at' => $campaign->updated_at->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public static function audience(SegmentRule $rule, AudienceState $audience): array
    {
        return [
            'rule' => $rule->toArray(),
            'summary' => $rule->describe(),
            'version' => $audience->version,
            'counts' => $audience->counts()->toArray(),
            'languages' => $audience->languages(),
            'changes' => null,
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
            'ab_test' => $campaign->ab_test,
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
     * The split as the approval stored it on the messages.
     *
     * @return array{a: array{people: int, sms: int, email: int}, b: array{people: int, sms: int, email: int}}
     */
    public static function approvedSplit(Campaign $campaign): array
    {
        $split = ['a' => ['people' => 0, 'sms' => 0, 'email' => 0], 'b' => ['people' => 0, 'sms' => 0, 'email' => 0]];
        $rows = DB::table('messages')
            ->where('campaign_id', $campaign->id)
            ->whereNotNull('variant')
            ->groupBy('variant')
            ->select('variant')
            ->selectRaw("count(distinct recipient_id) as people, count(*) filter (where channel = 'sms') as sms, count(*) filter (where channel = 'email') as email")
            ->get();

        foreach ($rows as $row) {
            if (isset($split[$row->variant])) {
                $split[$row->variant] = ['people' => (int) $row->people, 'sms' => (int) $row->sms, 'email' => (int) $row->email];
            }
        }

        return $split;
    }

    /**
     * @return array<string, mixed>
     */
    private static function revision(CampaignRevision $revision): array
    {
        return [
            'number' => $revision->number,
            'rule' => SegmentRule::fromStoredArray($revision->rule)->toArray(),
            'source' => $revision->source->value,
            'created_at' => $revision->created_at->toIso8601String(),
            ...$revision->content()->toArray(),
            'b' => $revision->variantB()?->toArray(),
        ];
    }
}
