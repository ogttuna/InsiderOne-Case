<?php

namespace App\Generation;

use RuntimeException;

/**
 * A generation that ended without a valid result. It becomes the stream's final `error` event; nothing produced
 * before it counts as a draft. See DECISIONS.md §15 for the codes.
 */
final class GenerationFailed extends RuntimeException
{
    /**
     * @param  'unsupported'|'invalid_output'|'incomplete'|'unavailable'  $kind
     * @param  'segment'|'content'  $stage
     * @param  list<string>  $problems
     * @param  list<array{request: string, reason: string}>  $unsupported
     */
    private function __construct(
        public readonly string $kind,
        public readonly string $stage,
        string $message,
        public readonly array $problems = [],
        public readonly array $unsupported = [],
    ) {
        parent::__construct($message);
    }

    /**
     * @param  list<array{request: string, reason: string}>  $items
     */
    public static function unsupported(array $items): self
    {
        return new self(
            'unsupported',
            'segment',
            "Brief'te desteklenmeyen istekler var. Kural ve içerik üretilmedi; brief'i düzenleyip yeniden deneyin.",
            unsupported: $items,
        );
    }

    /**
     * @param  'segment'|'content'  $stage
     * @param  list<string>  $problems
     */
    public static function invalidOutput(string $stage, array $problems): self
    {
        return new self(
            'invalid_output',
            $stage,
            $stage === 'segment'
                ? 'Model geçersiz bir kitle kuralı üretti; içerik üretilmedi.'
                : 'Model geçersiz bir taslak üretti; taslak kullanılamaz.',
            $problems,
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
    public static function unavailable(string $stage): self
    {
        return new self('unavailable', $stage, 'Modele ulaşılamadı; biraz sonra yeniden deneyin.');
    }

    /**
     * @return array{type: 'error', code: string, stage: string, message: string, problems: list<string>, unsupported: list<array{request: string, reason: string}>}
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
        ];
    }
}
