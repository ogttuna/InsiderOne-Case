<?php

namespace App\Campaigns;

use App\Audience\AudienceCount;
use App\Audience\SegmentRule;
use App\Delivery\DeliveryScheduler;
use App\Delivery\MessageSender;
use App\Enums\CampaignStatus;
use App\Enums\RevisionSource;
use App\Generation\Draft;
use App\Generation\DraftCheck;
use App\Generation\DraftChecker;
use App\Models\Campaign;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Saving, editing and approving campaigns (DECISIONS.md §16).
 *
 * - A campaign is saved only from a finished, checked generation; its audience rule never changes afterwards.
 * - Every edit names the revision it was made on (`base_revision`) and becomes the next revision. If someone else
 *   saved in between, the edit is rejected instead of overwriting their version.
 * - An approval names the revision and the audience state (`audience_version`) the marketer reviewed. It goes
 *   through only for the latest saved revision of a draft campaign, only if the audience is still exactly the
 *   reviewed one (the same people, channels, addresses and message values), the texts still pass the checks and
 *   someone can be reached. The approved audience is stored person by person, and in the same transaction one
 *   message per person and channel is written and queued (DeliveryScheduler): all of it, or nothing.
 * - An approval may name a later time for the delivery (§24). Everything above happens at approval all the same; the
 *   messages only wait for their time. Until then the schedule can be cancelled, never once a message was tried.
 *
 * Edits and approvals lock the campaign row first, so two requests for the same campaign run one after the other:
 * of two simultaneous approvals exactly one succeeds, and of two simultaneous edits on the same revision exactly
 * one is saved.
 */
final readonly class CampaignReview
{
    public const string BLOCKED_APPROVED = 'already_approved';

    public const string BLOCKED_INVALID = 'invalid_draft';

    public const string BLOCKED_UNREACHABLE = 'no_reachable_recipients';

    public function __construct(
        private DraftChecker $checker,
        private CampaignAudiences $audiences,
        private DeliveryScheduler $scheduler,
        private MessageSender $sender,
    ) {}

    public function create(string $brief, SegmentRule $rule, Draft $draft): Campaign
    {
        return DB::transaction(function () use ($brief, $rule, $draft): Campaign {
            $campaign = Campaign::query()->create([
                'brief' => $brief,
                'rule' => $rule->toArray(),
                'status' => CampaignStatus::Draft,
                'current_revision' => 1,
            ]);
            $this->addRevision($campaign, 1, $draft, RevisionSource::Generated);

            return $campaign;
        });
    }

    /**
     * Saves an edit as the next revision. An edit identical to the latest revision saves nothing.
     *
     * @return array{Campaign, bool} the campaign and whether a new revision was created
     *
     * @throws CampaignRejected
     */
    public function saveRevision(Campaign $campaign, int $baseRevision, Draft $draft): array
    {
        return DB::transaction(function () use ($campaign, $baseRevision, $draft): array {
            $campaign = $this->lock($campaign);

            if ($campaign->isApproved()) {
                throw CampaignRejected::alreadyApproved($campaign);
            }

            if ($campaign->current_revision !== $baseRevision) {
                throw CampaignRejected::staleRevision($campaign, $baseRevision);
            }

            $check = $this->checker->check($draft, $this->audiences->now($campaign));

            if (! $check->isValid()) {
                throw CampaignRejected::invalidDraft($campaign, $check);
            }

            if ($campaign->currentRevision()->draft() == $draft) {
                return [$campaign, false];
            }

            $campaign->current_revision = $baseRevision + 1;
            $campaign->save();
            $this->addRevision($campaign, $campaign->current_revision, $draft, RevisionSource::Edited);

            return [$campaign, true];
        });
    }

    /**
     * @throws CampaignRejected
     */
    public function approve(Campaign $campaign, int $revision, string $audienceVersion, ?CarbonImmutable $scheduledFor = null): Campaign
    {
        return DB::transaction(function () use ($campaign, $revision, $audienceVersion, $scheduledFor): Campaign {
            $campaign = $this->lock($campaign);

            if ($campaign->isApproved()) {
                throw CampaignRejected::alreadyApproved($campaign);
            }

            if ($campaign->current_revision !== $revision) {
                throw CampaignRejected::staleRevision($campaign, $revision);
            }

            // One read of the audience: the version compared, the texts checked and the people stored all come
            // from it.
            $audience = $this->audiences->now($campaign);

            if ($audience->version !== $audienceVersion) {
                throw CampaignRejected::audienceChanged($campaign, $audienceVersion);
            }

            $draft = $campaign->currentRevision()->draft();
            $check = $this->checker->check($draft, $audience);
            $blockers = self::blockers($campaign, $audience->counts(), $check);

            if (in_array(self::BLOCKED_INVALID, $blockers, true)) {
                throw CampaignRejected::invalidDraft($campaign, $check);
            }

            if (in_array(self::BLOCKED_UNREACHABLE, $blockers, true)) {
                throw CampaignRejected::noReachableRecipients($campaign);
            }

            $campaign->status = CampaignStatus::Approved;
            $campaign->approved_revision = $revision;
            $campaign->approved_audience_id = $this->audiences->record($campaign, $audience);
            $campaign->approved_at = now()->toImmutable();
            $campaign->scheduled_for = $scheduledFor;
            $campaign->save();
            $this->scheduler->schedule($campaign, $audience, $draft, $scheduledFor ?? $campaign->approved_at);

            return $campaign;
        });
    }

    /**
     * Cancels a scheduled delivery before its time (§24): every message ends as skipped and nothing is ever sent.
     * Refused once the time has come or any message was tried; a cancellation already made is simply returned, so
     * asking again after a lost answer is safe.
     *
     * @throws CampaignRejected
     */
    public function cancelSchedule(Campaign $campaign): Campaign
    {
        return DB::transaction(function () use ($campaign): Campaign {
            $campaign = $this->lock($campaign);

            if ($campaign->schedule_cancelled_at !== null) {
                return $campaign;
            }

            if (! $campaign->isApproved() || $campaign->scheduled_for === null) {
                throw CampaignRejected::notScheduled($campaign);
            }

            // Thrown inside the transaction: messages already marked by cancelUnstarted() are rolled back.
            if (! now()->lessThan($campaign->scheduled_for) || ! $this->sender->cancelUnstarted($campaign->id)) {
                throw CampaignRejected::sendingStarted($campaign);
            }

            $campaign->schedule_cancelled_at = now()->toImmutable();
            $campaign->save();

            return $campaign;
        });
    }

    /**
     * Why the campaign's latest revision cannot be approved right now; empty when it can.
     *
     * @return list<self::BLOCKED_*>
     */
    public static function blockers(Campaign $campaign, AudienceCount $counts, DraftCheck $check): array
    {
        $blockers = [];

        if ($campaign->isApproved()) {
            $blockers[] = self::BLOCKED_APPROVED;
        }

        if (! $check->isValid()) {
            $blockers[] = self::BLOCKED_INVALID;
        }

        if ($counts->reachable === 0) {
            $blockers[] = self::BLOCKED_UNREACHABLE;
        }

        return $blockers;
    }

    private function lock(Campaign $campaign): Campaign
    {
        return Campaign::query()->whereKey($campaign->getKey())->lockForUpdate()->firstOrFail();
    }

    private function addRevision(Campaign $campaign, int $number, Draft $draft, RevisionSource $source): void
    {
        $campaign->revisions()->create([
            'number' => $number,
            'sms_text' => $draft->smsText,
            'email_subject' => $draft->emailSubject,
            'email_body' => $draft->emailBody,
            'source' => $source,
        ]);
    }
}
