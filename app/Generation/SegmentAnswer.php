<?php

namespace App\Generation;

/**
 * The model's answer to the audience question (first call):
 *
 *     {"status": "ok", "rule": {"conditions": [...]}}
 *     {"status": "unsupported", "unsupported": [{"request": "30 yaş üstü", "reason": "Yaş bilgisi tutulmuyor"}]}
 *
 * The rule is only carried here; it is validated by SegmentRule. An "unsupported" answer never carries a rule, so
 * an unsupported request can never turn into a changed rule (DECISIONS.md §14, §15).
 */
final readonly class SegmentAnswer
{
    /**
     * @param  list<array{request: string, reason: string}>  $unsupported
     */
    private function __construct(
        public mixed $rule,
        public array $unsupported,
    ) {}

    /**
     * @throws GenerationFailed
     */
    public static function fromModelText(string $text): self
    {
        $data = ModelJson::decodeObject($text, 'segment');
        $problems = [];

        $answer = match ($data['status'] ?? null) {
            'ok' => ModelJson::keysMatch($data, '', ['status', 'rule'], $problems)
                ? new self($data['rule'], [])
                : null,
            'unsupported' => ModelJson::keysMatch($data, '', ['status', 'unsupported'], $problems)
                ? self::unsupportedAnswer($data['unsupported'], $problems)
                : null,
            default => null,
        };

        if (! in_array($data['status'] ?? null, ['ok', 'unsupported'], true)) {
            $problems[] = '`status` "ok" ya da "unsupported" olmalı.';
        }

        if ($answer === null || $problems !== []) {
            throw GenerationFailed::invalidOutput('segment', $problems);
        }

        return $answer;
    }

    public function isSupported(): bool
    {
        return $this->unsupported === [];
    }

    /**
     * @param  list<string>  $problems
     */
    private static function unsupportedAnswer(mixed $items, array &$problems): ?self
    {
        if (! is_array($items) || $items === [] || ! array_is_list($items)) {
            $problems[] = '`unsupported` boş olmayan bir liste olmalı.';

            return null;
        }

        $unsupported = [];

        foreach ($items as $index => $item) {
            $path = "unsupported.{$index}";

            if (ModelJson::hasExactly($item, $path, ['request', 'reason'], $problems)
                && ModelJson::isText($item['request'], "{$path}.request", $problems)
                && ModelJson::isText($item['reason'], "{$path}.reason", $problems)) {
                $unsupported[] = ['request' => $item['request'], 'reason' => $item['reason']];
            }
        }

        return $problems === [] ? new self(null, $unsupported) : null;
    }
}
