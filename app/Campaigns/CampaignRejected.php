<?php

namespace App\Campaigns;

use App\Generation\ContentCheck;
use App\Models\Campaign;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * A save or an approval that the campaign's current state does not allow (DECISIONS.md §16). The answer always
 * carries the campaign as it now is, so the screen can show the latest saved version instead of its own stale one;
 * when the audience changed, also what changed since the state the approval named.
 */
final class CampaignRejected extends RuntimeException
{
    /**
     * @param  array<string, list<string>>  $errors
     */
    private function __construct(
        public readonly int $status,
        public readonly string $reason,
        string $message,
        public readonly Campaign $campaign,
        public readonly array $errors = [],
        public readonly ?string $audienceSince = null,
    ) {
        parent::__construct($message);
    }

    public static function alreadyApproved(Campaign $campaign): self
    {
        return new self(409, 'already_approved', sprintf(
            'Bu kampanya zaten onaylandı (revizyon %d); artık değiştirilemez ve yeniden onaylanmaz.',
            (int) $campaign->approved_revision,
        ), $campaign);
    }

    public static function staleRevision(Campaign $campaign, int $seen): self
    {
        return new self(409, 'stale_revision', sprintf(
            'Bu kampanya siz revizyon %d üzerindeyken başka bir yerde güncellendi; son kaydedilen revizyon %d. '
            .'Güncel hali gözden geçirin.',
            $seen,
            $campaign->current_revision,
        ), $campaign);
    }

    public static function audienceChanged(Campaign $campaign, string $reviewed): self
    {
        return new self(409, 'audience_changed', 'Kitle siz incelerken değişti: alıcılar, kanalları ya da mesajlara '
            .'yerleşen bilgileri artık farklı. Değişiklikleri ve güncel kitleyi inceleyip yeniden onaylayın.', $campaign, [], $reviewed);
    }

    /**
     * Problems are keyed like the request fields: `sms.text`, `en.sms.text` (§26); variant B's (A/B campaigns, §25)
     * under `b`: `b.sms.text`, `b.en.sms.text`, …
     */
    public static function invalidDraft(Campaign $campaign, ContentCheck $check, ?ContentCheck $checkB = null): self
    {
        $errors = $check->problemsByField();

        foreach ($checkB?->problemsByField() ?? [] as $field => $messages) {
            $errors["b.{$field}"] = $messages;
        }

        return new self(422, 'invalid_draft', 'Taslak kontrolden geçmiyor; alanlardaki hataları düzeltin.', $campaign, $errors);
    }

    public static function noReachableRecipients(Campaign $campaign): self
    {
        return new self(422, 'no_reachable_recipients', 'Kitlede SMS ya da e-postayla ulaşılabilen kimse yok; kampanya onaylanamaz.', $campaign);
    }

    public static function notScheduled(Campaign $campaign): self
    {
        return new self(409, 'not_scheduled', 'Bu kampanyanın planlanmış bir gönderimi yok; iptal edilecek bir plan bulunmuyor.', $campaign);
    }

    public static function sendingStarted(Campaign $campaign): self
    {
        return new self(409, 'sending_started', 'Planlanan saat geldi ve gönderim başladı; artık iptal edilemez.', $campaign);
    }

    public function render(): JsonResponse
    {
        $body = ['message' => $this->getMessage(), 'code' => $this->reason];

        if ($this->errors !== []) {
            $body['errors'] = $this->errors;
        }

        $body['campaign'] = app(CampaignDetails::class)->toArray($this->campaign->fresh() ?? $this->campaign, $this->audienceSince);

        return response()->json($body, $this->status);
    }
}
