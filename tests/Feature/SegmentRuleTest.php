<?php

namespace Tests\Feature;

use App\Audience\ActivityCondition;
use App\Audience\CityCondition;
use App\Audience\SegmentRule;
use App\Enums\RecipientEventType;
use Database\Seeders\ReferenceAudienceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ExampleBrief;
use Tests\TestCase;

/**
 * Rule validation: what is accepted, and that anything invalid or unsupported rejects the whole rule.
 */
class SegmentRuleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // City values are checked against the cities recipients live in (İstanbul and Ankara here).
        $this->seed(ReferenceAudienceSeeder::class);
    }

    public function test_the_example_brief_rule_is_accepted(): void
    {
        $rule = SegmentRule::fromArray(ExampleBrief::rule());

        $this->assertEquals([
            new CityCondition('İstanbul'),
            new ActivityCondition(RecipientEventType::CartAdd, happened: true, withinDays: 30),
            new ActivityCondition(RecipientEventType::Purchase, happened: false, withinDays: 30),
        ], $rule->conditions);
    }

    #[DataProvider('invalidRules')]
    public function test_an_invalid_or_unsupported_part_rejects_the_whole_rule(
        mixed $rule,
        string $errorKey,
        ?string $messageContains = null,
    ): void {
        try {
            SegmentRule::fromArray($rule);
            $this->fail('The rule should have been rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($errorKey, $exception->errors());
            if ($messageContains !== null) {
                $this->assertStringContainsString($messageContains, $exception->errors()[$errorKey][0]);
            }
        }
    }

    /**
     * Each broken condition sits next to a valid one: the rule is rejected, not applied without it.
     *
     * @return iterable<string, array{0: mixed, 1: string, 2?: string}>
     */
    public static function invalidRules(): iterable
    {
        $city = ['type' => 'city', 'equals' => 'İstanbul'];
        $purchased = ['type' => 'activity', 'event' => 'purchase', 'happened' => true, 'within_days' => 7];
        $with = fn (array $broken): array => ['conditions' => [$city, $broken]];

        yield 'no rule' => [null, 'rule'];
        yield 'empty rule' => [[], 'rule'];
        yield 'no conditions' => [['conditions' => []], 'rule.conditions'];
        yield 'conditions not a list' => [['conditions' => ['first' => $city]], 'rule.conditions'];
        yield 'more than 10 conditions' => [['conditions' => array_fill(0, 11, $city)], 'rule.conditions'];
        yield 'unsupported top-level key' => [['conditions' => [$city], 'match' => 'any'], 'rule', 'desteklenmeyen alan içeriyor: match'];
        yield 'unknown condition type' => [$with(['type' => 'age', 'min' => 30]), 'rule.conditions.1.type'];
        yield 'unsupported key in a condition' => [$with([...$city, 'negate' => true]), 'rule.conditions.1', 'desteklenmeyen alan içeriyor: negate'];
        yield 'city missing' => [$with(['type' => 'city']), 'rule.conditions.1.equals', 'Şehir eksik.'];
        yield 'city nobody lives in (typo)' => [$with(['type' => 'city', 'equals' => 'Istanbul']), 'rule.conditions.1.equals'];
        yield 'unknown event' => [$with([...$purchased, 'event' => 'page_view']), 'rule.conditions.1.event'];
        yield 'happened not a boolean' => [$with([...$purchased, 'happened' => 'yes']), 'rule.conditions.1.happened'];
        yield 'days missing' => [$with(['type' => 'activity', 'event' => 'purchase', 'happened' => true]), 'rule.conditions.1.within_days', 'Gün sayısı eksik.'];
        yield 'zero days' => [$with([...$purchased, 'within_days' => 0]), 'rule.conditions.1.within_days', 'Gün sayısı en az 1 olmalı.'];
        yield 'more than 365 days' => [$with([...$purchased, 'within_days' => 366]), 'rule.conditions.1.within_days', 'Gün sayısı en fazla 365 olabilir.'];
        yield 'days as a string' => [$with([...$purchased, 'within_days' => '7']), 'rule.conditions.1.within_days', 'Gün sayısı tam sayı olmalı.'];
        yield 'fractional days' => [$with([...$purchased, 'within_days' => 7.5]), 'rule.conditions.1.within_days', 'Gün sayısı tam sayı olmalı.'];
    }

    public function test_a_refused_rule_is_explained_in_turkish(): void
    {
        try {
            SegmentRule::fromArray(['conditions' => [['type' => 'activity', 'event' => 'visit', 'happened' => 'yes', 'within_days' => 3]], 'limit' => 5]);
            $this->fail('The rule was accepted.');
        } catch (ValidationException $exception) {
            $this->assertSame([
                'rule' => ['Kitle kuralı desteklenmeyen alan içeriyor: limit. İzin verilenler: conditions.'],
                'rule.conditions.0.event' => ['Hareket desteklenmeyen bir değer.'],
                'rule.conditions.0.happened' => ['Gerçekleşme bilgisi true ya da false olmalı.'],
            ], $exception->errors());
        }
    }
}
