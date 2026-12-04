<?php

namespace App\Http\Controllers;

use App\Campaigns\CampaignAudiences;
use App\Delivery\VariantSplit;
use App\Generation\Draft;
use App\Generation\DraftChecker;
use App\Generation\MessageTemplate;
use App\Http\Requests\PreviewRequest;
use App\Models\Campaign;
use App\Models\Message;
use App\Support\TextLength;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

/**
 * POST /api/campaigns/{id}/preview {"recipient_id": n, "sms": {...}, "email": {...}}: the texts on screen (saved or
 * not) checked against the campaign's audience, and filled in with one audience member's values by the same code
 * that will fill them in for sending. Saves no texts. The answer names the audience version it was computed with,
 * so the screen notices when the audience changed under it.
 *
 * An A/B campaign's preview (DECISIONS.md §25) carries variant B as well (`b`, answered with `checks_b` and
 * `rendered_b`), and says which variant the member gets (`recipient_variant`): the one stored on their messages once
 * approved, before that the one the split of the current audience deals them.
 */
class CampaignPreviewController extends Controller
{
    public function __invoke(PreviewRequest $request, Campaign $campaign, DraftChecker $checker, CampaignAudiences $audiences): JsonResponse
    {
        $audience = $audiences->now($campaign);
        $audiences->record($campaign, $audience);
        $draft = $request->draft();
        $variantB = $request->variantB();
        $recipient = null;
        $values = null;

        if ($request->recipientId() !== null) {
            $recipient = array_column($audience->members, null, 'id')[$request->recipientId()] ?? null;

            if ($recipient === null) {
                throw ValidationException::withMessages(['recipient_id' => 'Bu alıcı kampanyanın kitlesinde değil.']);
            }

            $values = ['first_name' => $recipient['first_name'], 'last_name' => $recipient['last_name'], 'city' => $recipient['city']];
        }

        return response()->json(['data' => [
            'audience_version' => $audience->version,
            'checks' => $checker->check($draft, $audience)->toArray(),
            'recipient' => $recipient,
            'rendered' => $values === null ? null : self::render($draft, $values),
            ...($variantB === null ? [] : [
                'checks_b' => $checker->check($variantB, $audience)->toArray(),
                'rendered_b' => $values === null ? null : self::render($variantB, $values),
                'recipient_variant' => $recipient === null ? null : ($campaign->isApproved()
                    ? Message::query()->where('campaign_id', $campaign->id)->where('recipient_id', $recipient['id'])->value('variant')
                    : VariantSplit::assign($campaign->id, $audience)[$recipient['id']] ?? null),
            ]),
        ]]);
    }

    /**
     * @param  array<string, string|null>  $values
     * @return array<string, mixed>
     */
    private static function render(Draft $draft, array $values): array
    {
        $sms = MessageTemplate::render($draft->smsText, $values);
        $subject = MessageTemplate::render($draft->emailSubject, $values);

        return [
            'sms' => ['text' => $sms, 'length' => TextLength::of($sms), 'limit' => DraftChecker::SMS_LIMIT],
            'email' => [
                'subject' => $subject,
                'subject_length' => TextLength::of($subject),
                'subject_limit' => DraftChecker::SUBJECT_LIMIT,
                'body' => MessageTemplate::render($draft->emailBody, $values),
            ],
        ];
    }
}
