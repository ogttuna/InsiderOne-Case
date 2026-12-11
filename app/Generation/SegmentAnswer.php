<?php

namespace App\Generation;

/**
 * The model's answer to the audience question (first call). It always has the same four fields (the response
 * schema in Claude):
 *
 *     {"status": "ok", "rule": {"conditions": [...]}, "unsupported": [], "unclear": []}
 *     {"status": "needs_changes", "rule": null,
 *      "unsupported": [{"request": "30 yaş üstü", "reason": "Yaş bilgisi tutulmuyor"}],
 *      "unclear": [{"part": "offer", "request": "bir şeyler gönder", "missing": "Mesajın neyi duyurduğu"}]}
 *
 * The rule is only carried here; it is validated by SegmentRule. An answer that needs changes never carries a rule,
 * and an "ok" answer never carries problems, so an unsupported or unclear request can never turn into a changed or
 * invented rule (DECISIONS.md §14, §15, §20).
 */
final readonly class SegmentAnswer
{
    private const array KEYS = ['status', 'rule', 'unsupported', 'unclear'];

    /**
     * @param  list<array{request: string, reason: string}>  $unsupported
     * @param  list<array{part: 'audience'|'offer', request: string, missing: string}>  $unclear
     */
    private function __construct(
        public mixed $rule,
        public array $unsupported,
        public array $unclear,
    ) {}

    /**
     * @throws GenerationFailed
     */
    public static function fromModelText(string $text): self
    {
        $data = ModelJson::decodeObject($text, 'segment');
        $problems = [];
        // Even an inconsistent answer must not be "fixed" by dropping a stated unsupported/unclear condition.
        $repairable = ($data['status'] ?? null) !== 'needs_changes'
            && empty($data['unsupported']) && empty($data['unclear']);

        if (! ModelJson::keysMatch($data, '', self::KEYS, $problems)) {
            throw GenerationFailed::invalidOutput('segment', $problems, repairable: $repairable);
        }

        /** @var list<array{request: string, reason: string}> $unsupported */
        $unsupported = self::items($data['unsupported'], 'unsupported', ['request', 'reason'], $problems);
        $unclear = self::items($data['unclear'], 'unclear', ['part', 'request', 'missing'], $problems);

        foreach ($unclear as $index => $item) {
            if (! in_array($item['part'], ['audience', 'offer'], true)) {
                $problems[] = "`unclear.{$index}.part` \"audience\" ya da \"offer\" olmalı.";
            }
        }

        match ($data['status']) {
            'ok' => self::expect($data['rule'] !== null && $unsupported === [] && $unclear === [], $problems,
                '"ok" yanıtında `rule` dolu, `unsupported` ve `unclear` boş olmalı.'),
            'needs_changes' => self::expect($data['rule'] === null && ($unsupported !== [] || $unclear !== []), $problems,
                '"needs_changes" yanıtında `rule` null olmalı ve en az bir sorun listelenmeli.'),
            default => $problems[] = '`status` "ok" ya da "needs_changes" olmalı.',
        };

        if ($problems !== []) {
            throw GenerationFailed::invalidOutput('segment', $problems, repairable: $repairable);
        }

        /** @var list<array{part: 'audience'|'offer', request: string, missing: string}> $unclear */
        return new self($data['status'] === 'ok' ? $data['rule'] : null, $unsupported, $unclear);
    }

    public function isUsable(): bool
    {
        return $this->unsupported === [] && $this->unclear === [];
    }

    /**
     * @param  list<string>  $problems
     */
    private static function expect(bool $holds, array &$problems, string $problem): void
    {
        if (! $holds) {
            $problems[] = $problem;
        }
    }

    /**
     * @template K of string
     *
     * @param  list<K>  $keys
     * @param  list<string>  $problems
     * @return list<array<K, string>>
     */
    private static function items(mixed $items, string $path, array $keys, array &$problems): array
    {
        if (! is_array($items) || ! array_is_list($items)) {
            $problems[] = "`{$path}` bir liste olmalı.";

            return [];
        }

        $valid = [];

        foreach ($items as $index => $item) {
            $itemPath = "{$path}.{$index}";
            $ok = ModelJson::hasExactly($item, $itemPath, $keys, $problems);

            foreach ($ok ? $keys : [] as $key) {
                $ok = ModelJson::isText($item[$key], "{$itemPath}.{$key}", $problems) && $ok;
            }

            if ($ok) {
                $valid[] = array_combine($keys, array_map(fn (string $key): string => $item[$key], $keys));
            }
        }

        return $valid;
    }
}
