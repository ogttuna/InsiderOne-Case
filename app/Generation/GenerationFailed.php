<?php

namespace App\Generation;

use RuntimeException;

/**
 * A generation that ended without a valid result. It becomes the stream's final `error` event; nothing produced
 * before it counts as a draft. See DECISIONS.md §15 and §20 for the codes.
 */
final class GenerationFailed extends RuntimeException
{
    /**
     * @param  'needs_changes'|'invalid_output'|'incomplete'|'unavailable'|'configuration'|'account'|'rate_limited'|'refused'  $kind
     * @param  'segment'|'content'  $stage
     * @param  list<string>  $problems
     * @param  list<array{request: string, reason: string}>  $unsupported
     * @param  list<array{part: 'audience'|'offer', request: string, missing: string}>  $unclear
     */
    private function __construct(
        public readonly string $kind,
        public readonly string $stage,
        string $message,
        public readonly array $problems = [],
        public readonly array $unsupported = [],
        public readonly array $unclear = [],
        public readonly ?int $retryAfter = null,
        public readonly bool $repairable = false,
    ) {
        parent::__construct($message);
    }

    /**
     * The brief cannot be used as it is: it asks for something the rule cannot express, or its audience or offer is
     * too vague to act on without guessing. Nothing is generated; the marketer edits the brief.
     *
     * @param  list<array{request: string, reason: string}>  $unsupported
     * @param  list<array{part: 'audience'|'offer', request: string, missing: string}>  $unclear
     */
    public static function needsChanges(array $unsupported, array $unclear): self
    {
        $parts = array_filter([$unsupported === [] ? null : 'desteklenmeyen', $unclear === [] ? null : 'belirsiz']);

        return new self(
            'needs_changes',
            'segment',
            "Brief'te ".implode(' ve ', $parts)." kısımlar var. Kitle ve içerik üretilmedi; brief'i düzenleyip yeniden deneyin.",
            unsupported: $unsupported,
            unclear: $unclear,
        );
    }

    /**
     * @param  'segment'|'content'  $stage
     * @param  list<string>  $problems
     */
    public static function invalidOutput(string $stage, array $problems, int $corrections = 0, bool $repairable = true): self
    {
        return new self(
            'invalid_output',
            $stage,
            $corrections > 0
                ? "Model yanıtı {$corrections} otomatik düzeltmeden sonra da doğrulanamadı. Hiçbir taslak kaydedilmedi; yeniden deneyebilirsiniz."
                : ($stage === 'segment'
                ? 'Model geçersiz bir kitle kuralı üretti; içerik üretilmedi.'
                : 'Model geçersiz bir taslak üretti; taslak kullanılamaz.'),
            $problems,
            repairable: $repairable,
        );
    }

    /**
     * @param  'segment'|'content'  $stage
     */
    public static function incomplete(string $stage, string $detail): self
    {
        return new self('incomplete', $stage, "Yanıt tamamlanmadı: {$detail}");
    }

    /**
     * @param  'segment'|'content'  $stage
     */
    public static function unavailable(string $stage, ?string $detail = null): self
    {
        $because = $detail === null ? '' : " ({$detail})";

        return new self('unavailable', $stage, "Modele ulaşılamadı{$because}; biraz sonra yeniden deneyin.");
    }

    /**
     * The settings do not work: no key in real mode, a key Claude rejects, a model it does not know.
     *
     * @param  'segment'|'content'  $stage
     */
    public static function configuration(string $stage, string $message): self
    {
        return new self('configuration', $stage, $message);
    }

    /**
     * @param  'segment'|'content'  $stage
     */
    public static function account(string $stage, ?int $status): self
    {
        return new self(
            'account',
            $stage,
            'Claude hesabının kredisi ya da harcama limiti bu isteğe yetmiyor'.($status === null ? '' : " ({$status})")
            .'. Hesabı Claude Console\'dan kontrol edin.',
        );
    }

    /**
     * @param  'segment'|'content'  $stage
     */
    public static function rateLimited(string $stage, ?float $retryAfter): self
    {
        $seconds = $retryAfter === null ? null : (int) ceil($retryAfter);

        return new self(
            'rate_limited',
            $stage,
            'Claude istek sınırına takıldı (429). '.($seconds === null
                ? 'Biraz bekleyip yeniden deneyin.'
                : "{$seconds} sn sonra yeniden deneyin."),
            retryAfter: $seconds,
        );
    }

    /**
     * @param  'segment'|'content'  $stage
     */
    public static function refused(string $stage, ?string $category): self
    {
        return new self(
            'refused',
            $stage,
            'Claude bu isteği güvenlik nedeniyle yanıtlamadı'.($category === null ? '' : " (kategori: {$category})")
            .'. Hiçbir şey kaydedilmedi; brief\'i gözden geçirin.',
        );
    }

    /**
     * @return array{type: 'error', code: string, stage: string, message: string, problems: list<string>, unsupported: list<array{request: string, reason: string}>, unclear: list<array{part: 'audience'|'offer', request: string, missing: string}>, retry_after: int|null}
     */
    public function toEvent(): array
    {
        return [
            'type' => 'error',
            'code' => $this->kind,
            'stage' => $this->stage,
            'message' => $this->getMessage(),
            'problems' => $this->problems,
            'unsupported' => $this->unsupported,
            'unclear' => $this->unclear,
            'retry_after' => $this->retryAfter,
        ];
    }
}
