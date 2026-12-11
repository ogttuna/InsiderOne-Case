<?php

namespace App\Http\Controllers;

use App\Audience\AudienceState;
use App\Campaigns\CampaignAudiences;
use App\Campaigns\CampaignDetails;
use App\Campaigns\CampaignRejected;
use App\Delivery\VariantSplit;
use App\Enums\Language;
use App\Generation\Content;
use App\Generation\DraftChecker;
use App\Generation\MessageTemplate;
use App\Http\Requests\PreviewRequest;
use App\Models\Campaign;
use App\Models\Message;
use App\Support\SmsSegments;
use App\Support\TextLength;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

/**
 * POST /api/campaigns/{id}/preview: the texts and candidate rule on screen, with their base revision and optional
 * recipient_id. Texts are checked against the candidate audience and filled in by the same code used for sending.
 * Saves neither texts nor candidate rules. The answer names its base revision, audience and audience version so
 * the screen can show the candidate's counts and ignore answers from an older edit.
 *
 * The texts carry every language (DECISIONS.md §26). The member's messages are filled in in the language they get:
 * `language` names it, with the stored locale and whether Turkish is used only because that locale is blank or not
 * supported. For an approved campaign that is the language of the approved audience, the one the messages were
 * written in.
 *
 * An A/B campaign's preview (DECISIONS.md §25) carries variant B as well (`b`, answered with `checks_b` and
 * `rendered_b`), and says which variant the member gets (`recipient_variant`): the one stored on their messages once
 * approved, before that the one the split of the current audience deals them.
 */
class CampaignPreviewController extends Controller
{
    public function __invoke(PreviewRequest $request, Campaign $campaign, DraftChecker $checker, CampaignAudiences $audiences): JsonResponse
    {
        $base = $request->validated('base_revision');
        if ($base !== null && (int) $base !== $campaign->current_revision) {
            throw CampaignRejected::staleRevision($campaign, (int) $base);
        }
        $rule = $request->ruleFor($campaign);
        $changed = $rule->toArray() !== $campaign->segmentRule()->toArray();
        if ($changed && $campaign->isApproved()) {
            throw CampaignRejected::alreadyApproved($campaign);
        }
        $audience = $changed ? $audiences->forRule($rule) : $audiences->now($campaign);
        if (! $changed) {
            $audiences->record($campaign, $audience);
        }
        $draft = $request->draft();
        $variantB = $request->variantB();
        $person = null;

        if ($request->recipientId() !== null) {
            $recipient = array_column($audience->members, null, 'id')[$request->recipientId()] ?? null;

            if ($recipient === null) {
                throw ValidationException::withMessages(['recipient_id' => 'Bu alıcı kampanyanın kitlesinde değil.']);
            }

            $person = [
                'member' => $recipient,
                'values' => ['first_name' => $recipient['first_name'], 'last_name' => $recipient['last_name'], 'city' => $recipient['city']],
                'language' => Language::from($recipient['language']),
            ];
        }

        return response()->json(['data' => [
            'base_revision' => $campaign->current_revision,
            'audience' => CampaignDetails::audience($rule, $audience),
            'samples' => $audience->sample(CampaignDetails::SAMPLE_SIZE),
            'split' => ! $campaign->ab_test ? null : ($campaign->isApproved()
                ? CampaignDetails::approvedSplit($campaign)
                : VariantSplit::counts(VariantSplit::assign($campaign->id, $audience), $audience)),
            'audience_version' => $audience->version,
            'checks' => $checker->check($draft, $audience)->toArray(),
            'recipient' => $person['member'] ?? null,
            'language' => $person === null ? null : [
                'code' => $person['language']->value,
                'label' => $person['language']->label(),
                'locale' => $person['member']['locale'],
                'fallback' => AudienceState::isFallback($person['member']),
            ],
            'rendered' => $person === null ? null : self::render($draft, $person['language'], $person['values']),
            ...($variantB === null ? [] : [
                'checks_b' => $checker->check($variantB, $audience)->toArray(),
                'rendered_b' => $person === null ? null : self::render($variantB, $person['language'], $person['values']),
                'recipient_variant' => $person === null ? null : ($campaign->isApproved()
                    ? Message::query()->where('campaign_id', $campaign->id)->where('recipient_id', $person['member']['id'])->value('variant')
                    : VariantSplit::assign($campaign->id, $audience)[$person['member']['id']] ?? null),
            ]),
        ]]);
    }

    /**
     * @param  array<string, string|null>  $values
     * @return array<string, mixed>
     */
    private static function render(Content $content, Language $language, array $values): array
    {
        $draft = $content->in($language);
        $sms = MessageTemplate::render($draft->smsText, $values);
        $subject = MessageTemplate::render($draft->emailSubject, $values);

        return [
            'sms' => ['text' => $sms, 'length' => TextLength::of($sms), 'limit' => DraftChecker::SMS_LIMIT, 'transport' => SmsSegments::measure($sms)],
            'email' => [
                'subject' => $subject,
                'subject_length' => TextLength::of($subject),
                'subject_limit' => DraftChecker::SUBJECT_LIMIT,
                'body' => MessageTemplate::render($draft->emailBody, $values),
            ],
        ];
    }
}
