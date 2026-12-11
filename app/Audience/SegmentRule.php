<?php

namespace App\Audience;

use App\Enums\RecipientEventType;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\ValidationException;

/**
 * A validated audience rule: a non-empty list of whitelisted conditions that must all hold.
 *
 *     {"conditions": [
 *         {"type": "city", "equals": "İstanbul"},
 *         {"type": "activity", "event": "cart_add", "happened": true, "within_days": 30},
 *         {"type": "activity", "event": "purchase", "happened": false, "within_days": 30}
 *     ]}
 *
 * Anything invalid or unsupported rejects the whole rule; no condition is skipped, and an empty rule never means
 * "everyone". Rule values only ever reach SQL as bound parameters. See DECISIONS.md §13.
 */
final readonly class SegmentRule
{
    public const int MAX_CONDITIONS = 10;

    public const int MAX_DAYS = 365;

    /**
     * Readable messages for the rules below (Ö-28): shown to the marketer when a rule (from the model or a request)
     * is refused. Labels are readable; error keys keep their paths for field mapping and model corrections.
     */
    private const array MESSAGES = [
        'required' => ':attribute eksik.',
        'array' => ':attribute bir nesne olmalı.',
        'list' => ':attribute bir liste olmalı.',
        'string' => ':attribute metin olmalı.',
        'boolean' => ':attribute true ya da false olmalı.',
        'integer' => ':attribute tam sayı olmalı.',
        'in' => ':attribute desteklenmeyen bir değer.',
        Enum::class => ':attribute desteklenmeyen bir değer.',
        'exists' => ':attribute için veride karşılık yok.',
        'min' => [
            'numeric' => ':attribute en az :min olmalı.',
            'array' => ':attribute en az :min öğe içermeli.',
            'string' => ':attribute en az :min karakter olmalı.',
        ],
        'max' => [
            'numeric' => ':attribute en fazla :max olabilir.',
            'array' => ':attribute en fazla :max öğe içerebilir.',
            'string' => ':attribute en fazla :max karakter olabilir.',
        ],
    ];

    // Specific fields precede the condition wildcard, which also matches nested field paths.
    private const array ATTRIBUTES = [
        'rule' => 'Kitle kuralı',
        'rule.conditions' => 'Koşullar',
        'rule.conditions.*.type' => 'Koşul türü',
        'rule.conditions.*.equals' => 'Şehir',
        'rule.conditions.*.event' => 'Hareket',
        'rule.conditions.*.happened' => 'Gerçekleşme bilgisi',
        'rule.conditions.*.within_days' => 'Gün sayısı',
        'rule.conditions.*' => 'Koşul',
    ];

    /**
     * @param  non-empty-list<CityCondition|ActivityCondition>  $conditions
     */
    private function __construct(public array $conditions) {}

    /**
     * Validates the input (from an HTTP request or from the model) and builds the rule.
     *
     * @throws ValidationException with error keys under `rule.`
     */
    public static function fromArray(mixed $input): self
    {
        return self::parse($input, true);
    }

    /** Stored rules retain their meaning even if the last person in a city moves or is removed. */
    public static function fromStoredArray(mixed $input): self
    {
        return self::parse($input, false);
    }

    private static function parse(mixed $input, bool $requireExistingCity): self
    {
        /** @var array{rule: array{conditions: non-empty-list<array<string, mixed>>}} $validated */
        $validated = Validator::make(
            ['rule' => $input],
            self::rules($input, $requireExistingCity),
            self::MESSAGES,
            self::ATTRIBUTES,
        )->validate();

        $conditions = array_map(
            fn (array $condition): CityCondition|ActivityCondition => $condition['type'] === 'city'
                ? new CityCondition((string) $condition['equals'])
                : new ActivityCondition(
                    RecipientEventType::from((string) $condition['event']),
                    (bool) $condition['happened'],
                    (int) $condition['within_days'],
                ),
            $validated['rule']['conditions'],
        );

        return new self($conditions);
    }

    /**
     * Narrows a query on `recipients` to the people for whom every condition holds.
     */
    public function applyTo(Builder $recipients, CarbonImmutable $reference): Builder
    {
        foreach ($this->conditions as $condition) {
            $condition->applyTo($recipients, $reference);
        }

        return $recipients;
    }

    /**
     * The rule in its input format, with only the validated values.
     *
     * @return array{conditions: list<array<string, mixed>>}
     */
    public function toArray(): array
    {
        return ['conditions' => array_map(
            fn (CityCondition|ActivityCondition $condition): array => $condition->toArray(),
            $this->conditions,
        )];
    }

    /**
     * One readable line per condition, built from the validated rule (not from the model's wording).
     *
     * @return list<string>
     */
    public function describe(): array
    {
        return array_map(
            fn (CityCondition|ActivityCondition $condition): string => $condition->describe(),
            $this->conditions,
        );
    }

    /**
     * Rules depend on each condition's type, so unknown keys can be rejected per type.
     *
     * @return array<string, list<mixed>>
     */
    private static function rules(mixed $input, bool $requireExistingCity): array
    {
        $rules = [
            'rule' => ['required', 'array', self::onlyKeys(['conditions'])],
            'rule.conditions' => ['required', 'list', 'min:1', 'max:'.self::MAX_CONDITIONS],
        ];

        $conditions = is_array($input) && is_array($input['conditions'] ?? null) ? $input['conditions'] : [];

        foreach ($conditions as $index => $condition) {
            $key = "rule.conditions.{$index}";
            $type = is_array($condition) ? ($condition['type'] ?? null) : null;

            $rules += match ($type) {
                'city' => [
                    $key => ['array', self::onlyKeys(['type', 'equals'])],
                    "{$key}.type" => ['required'],
                    "{$key}.equals" => ['required', 'string', 'max:100', ...($requireExistingCity ? [Rule::exists('recipients', 'city')] : [])],
                ],
                'activity' => [
                    $key => ['array', self::onlyKeys(['type', 'event', 'happened', 'within_days'])],
                    "{$key}.type" => ['required'],
                    "{$key}.event" => ['required', Rule::enum(RecipientEventType::class)],
                    "{$key}.happened" => ['required', 'boolean:strict'],
                    "{$key}.within_days" => ['required', 'integer:strict', 'min:1', 'max:'.self::MAX_DAYS],
                ],
                default => [
                    $key => ['array'],
                    "{$key}.type" => ['required', Rule::in(['city', 'activity'])],
                ],
            };
        }

        return $rules;
    }

    /**
     * Rejects keys the rule format does not support, naming them, instead of ignoring them: an ignored key such as
     * "negate" would silently change what the rule means.
     *
     * @param  list<string>  $allowed
     */
    private static function onlyKeys(array $allowed): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($allowed): void {
            if (! is_array($value)) {
                return;
            }

            $unsupported = array_diff(array_map('strval', array_keys($value)), $allowed);

            if ($unsupported !== []) {
                $fail(sprintf(
                    ':attribute desteklenmeyen alan içeriyor: %s. İzin verilenler: %s.',
                    implode(', ', $unsupported),
                    implode(', ', $allowed),
                ));
            }
        };
    }
}
