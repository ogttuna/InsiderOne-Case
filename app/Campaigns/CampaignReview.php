<?php

namespace App\Campaigns;

use App\Audience\AudienceCount;
use App\Audience\SegmentRule;
use App\Delivery\DeliveryScheduler;
use App\Delivery\MessageSender;
use App\Enums\CampaignStatus;
use App\Enums\RevisionSource;
use App\Generation\Content;
use App\Generation\ContentCheck;
use App\Generation\DraftChecker;
use App\Models\Campaign;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Saving, editing and approving campaigns (DECISIONS.md §16).
 *
 * - A campaign is saved only from a finished, checked generation; rule and texts are saved in one revision.
 * - Every edit names the revision it was made on (`base_revision`) and becomes the next revision. If someone else
 *   saved in between, the edit is rejected instead of overwriting their version.
 * - An approval names the revision and the audience state (`audience_version`) the marketer reviewed. It goes
 *   through only for the latest saved revision of a draft campaign, only if the audience is still exactly the
 *   reviewed one (the same people, channels, addresses and message values), the texts still pass the checks and
 *   someone can be reached. The approved audience is stored person by person, and in the same transaction one
 *   message per person and channel is written and queued (DeliveryScheduler): all of it, or nothing.
 * - An A/B campaign (§25) has two contents, A and B, in every revision. That is decided at generation and never
 *   changes: an edit always names both, and both pass the same checks for every edit and at approval.
 * - Every revision has its texts in every language (§26), and every language passes the checks against the people
 *   who get it. Which language each person gets is part of the reviewed audience state.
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

    /**
     * @param  Content|null  $variantB  variant B: the campaign is then an A/B campaign, `$draft` its variant A
     */
    public function create(string $brief, SegmentRule $rule, Content $draft, ?Content $variantB = null): Campaign
    {
        return DB::transaction(function () use ($brief, $rule, $draft, $variantB): Campaign {
            $campaign = Campaign::query()->create([
                'brief' => $brief,
                'rule' => $rule->toArray(),
                'status' => CampaignStatus::Draft,
                'current_revision' => 1,
                'ab_test' => $variantB !== null,
            ]);
            $this->addRevision($campaign, 1, $rule, $draft, $variantB, RevisionSource::Generated);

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
    public function saveRevision(Campaign $campaign, int $baseRevision, Content $draft, ?Content $variantB = null, ?SegmentRule $rule = null): array
    {
        return DB::transaction(function () use ($campaign, $baseRevision, $draft, $variantB, $rule): array {
            $campaign = $this->lock($campaign);
            self::requireShape($campaign, $variantB);

            if ($campaign->isApproved()) {
                throw CampaignRejected::alreadyApproved($campaign);
            }

            if ($campaign->current_revision !== $baseRevision) {
                throw CampaignRejected::staleRevision($campaign, $baseRevision);
            }

            $rule ??= $campaign->segmentRule();
            $audience = $this->audiences->forRule($rule);
            $check = $this->checker->check($draft, $audience);
            $checkB = $variantB === null ? null : $this->checker->check($variantB, $audience);

            if (! $check->isValid() || ($checkB !== null && ! $checkB->isValid())) {
                throw CampaignRejected::invalidDraft($campaign, $check, $checkB);
            }

            $latest = $campaign->currentRevision();

            if ($latest->rule == $rule->toArray() && $latest->content() == $draft && $latest->variantB() == $variantB) {
                return [$campaign, false];
            }

            $campaign->current_revision = $baseRevision + 1;
            $campaign->rule = $rule->toArray();
            $campaign->save();
            $this->addRevision($campaign, $campaign->current_revision, $rule, $draft, $variantB, RevisionSource::Edited);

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

            $texts = $campaign->currentRevision();
            $draft = $texts->content();
            $variantB = $texts->variantB();
            $check = $this->checker->check($draft, $audience);
            $checkB = $variantB === null ? null : $this->checker->check($variantB, $audience);
            $blockers = self::blockers($campaign, $audience->counts(), $check, $checkB);

            if (in_array(self::BLOCKED_INVALID, $blockers, true)) {
                throw CampaignRejected::invalidDraft($campaign, $check, $checkB);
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
            $this->scheduler->schedule($campaign, $audience, $draft, $scheduledFor ?? $campaign->approved_at, $variantB);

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
     * Why the campaign's latest revision cannot be approved right now; empty when it can. `$checkB` is the check of
     * variant B in an A/B campaign: both variants must pass.
     *
     * @return list<self::BLOCKED_*>
     */
    public static function blockers(Campaign $campaign, AudienceCount $counts, ContentCheck $check, ?ContentCheck $checkB = null): array
    {
        $blockers = [];

        if ($campaign->isApproved()) {
            $blockers[] = self::BLOCKED_APPROVED;
        }

        if (! $check->isValid() || ($checkB !== null && ! $checkB->isValid())) {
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

    /**
     * An edit names variant B exactly when the campaign is an A/B campaign; the requests check this first (422).
     */
    private static function requireShape(Campaign $campaign, ?Content $variantB): void
    {
        if ($campaign->ab_test !== ($variantB !== null)) {
            throw new InvalidArgumentException($campaign->ab_test
                ? "Campaign {$campaign->id} is an A/B campaign: an edit names both variants."
                : "Campaign {$campaign->id} has one content: an edit names no variant B.");
        }
    }

    private function addRevision(Campaign $campaign, int $number, SegmentRule $rule, Content $draft, ?Content $variantB, RevisionSource $source): void
    {
        $campaign->revisions()->create([
            'number' => $number,
            'rule' => $rule->toArray(),
            'sms_text' => $draft->tr->smsText,
            'email_subject' => $draft->tr->emailSubject,
            'email_body' => $draft->tr->emailBody,
            'en_sms_text' => $draft->en->smsText,
            'en_email_subject' => $draft->en->emailSubject,
            'en_email_body' => $draft->en->emailBody,
            'b_sms_text' => $variantB?->tr->smsText,
            'b_email_subject' => $variantB?->tr->emailSubject,
            'b_email_body' => $variantB?->tr->emailBody,
            'b_en_sms_text' => $variantB?->en->smsText,
            'b_en_email_subject' => $variantB?->en->emailSubject,
            'b_en_email_body' => $variantB?->en->emailBody,
            'source' => $source,
        ]);
    }
}
