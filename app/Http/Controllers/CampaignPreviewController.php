<?php

namespace App\Http\Controllers;

use App\Campaigns\CampaignAudiences;
use App\Generation\DraftChecker;
use App\Generation\MessageTemplate;
use App\Http\Requests\PreviewRequest;
use App\Models\Campaign;
use App\Support\TextLength;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

/**
 * POST /api/campaigns/{id}/preview {"recipient_id": n, "sms": {...}, "email": {...}}: the texts on screen (saved or
 * not) checked against the campaign's audience, and filled in with one audience member's values by the same code
 * that will fill them in for sending. Saves no texts. The answer names the audience version it was computed with,
 * so the screen notices when the audience changed under it.
 */
class CampaignPreviewController extends Controller
{
    public function __invoke(PreviewRequest $request, Campaign $campaign, DraftChecker $checker, CampaignAudiences $audiences): JsonResponse
    {
        $audience = $audiences->now($campaign);
        $audiences->record($campaign, $audience);
        $draft = $request->draft();
        $recipient = null;
        $rendered = null;

        if ($request->recipientId() !== null) {
            $recipient = array_column($audience->members, null, 'id')[$request->recipientId()] ?? null;

            if ($recipient === null) {
                throw ValidationException::withMessages(['recipient_id' => 'Bu alıcı kampanyanın kitlesinde değil.']);
            }

            $values = ['first_name' => $recipient['first_name'], 'last_name' => $recipient['last_name'], 'city' => $recipient['city']];
            $sms = MessageTemplate::render($draft->smsText, $values);
            $subject = MessageTemplate::render($draft->emailSubject, $values);

            $rendered = [
                'sms' => ['text' => $sms, 'length' => TextLength::of($sms), 'limit' => DraftChecker::SMS_LIMIT],
                'email' => [
                    'subject' => $subject,
                    'subject_length' => TextLength::of($subject),
                    'subject_limit' => DraftChecker::SUBJECT_LIMIT,
                    'body' => MessageTemplate::render($draft->emailBody, $values),
                ],
            ];
        }

        return response()->json(['data' => [
            'audience_version' => $audience->version,
            'checks' => $checker->check($draft, $audience)->toArray(),
            'recipient' => $recipient,
            'rendered' => $rendered,
        ]]);
    }
}
