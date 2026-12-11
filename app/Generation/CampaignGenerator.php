<?php

namespace App\Generation;

use App\Audience\AudienceCounter;
use App\Audience\AudienceMembers;
use App\Audience\SegmentRule;
use App\Campaigns\CampaignReview;
use App\Enums\Language;
use Generator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Turns a brief into stream events (DECISIONS.md §15):
 *
 * 1. Ask the model for the audience rule and validate it. If the brief needs changes (an unsupported request, a
 *    vague audience or offer), stop: no audience is shown and no content call is made.
 * 2. Count the audience and send it (`audience`).
 * 3. Stream the drafts (`delta`), then check them strictly, save them as a new campaign and send `done` with its id;
 *    or send `error`, and save nothing.
 *
 * The content call writes every language (DECISIONS.md §26): Turkish, then English. Every `delta` names the
 * language besides the field, and every language gets every check.
 *
 * An A/B generation (DECISIONS.md §25) asks the same content call for two variants. Its `delta` events name the
 * variant (`a` or `b`) as well, both variants get every check, and `done` carries B as `draft_b`.
 *
 * Only `done` means success; every other ending is a final `error` event.
 * A completed but invalid model answer may be corrected at most twice across both stages. Each correction resets
 * its streamed fields (`repairing`); transport errors, cut-off answers and unsupported briefs are not corrected.
 */
final readonly class CampaignGenerator
{
    public function __construct(
        private Claude $claude,
        private AudienceCounter $counter,
        private DraftChecker $checker,
        private AudienceMembers $members,
        private CampaignReview $review,
    ) {}

    /**
     * Events, and `null` where the model is still working but there is nothing to show: the caller writes a blank
     * line for it, so a browser that went away (cancelled, or another page opened) is noticed (DECISIONS.md §20).
     *
     * @return Generator<int, array<string, mixed>|null>
     */
    public function events(string $brief, bool $abTest = false): Generator
    {
        $repairs = 0;

        try {
            $rule = yield from $this->segment($brief, $repairs);

            yield [
                'type' => 'audience',
                'rule' => $rule->toArray(),
                'summary' => $rule->describe(),
                'counts' => $this->counter->count($rule)->toArray(),
            ];

            $correction = null;
            while (true) {
                $fields = new StreamedJsonFields($abTest ? Content::VARIANT_FIELDS : Content::FIELDS);
                $text = '';

                // A transport/stream failure escapes this loop: only a fully received answer may be corrected.
                foreach ($this->claude->draftText($brief, $rule->describe(), $abTest, $correction) as $chunk) {
                    $text .= $chunk;
                    $pieces = $fields->feed($chunk);

                    if ($pieces === []) {
                        yield null;
                    }

                    foreach ($pieces as $piece) {
                        yield self::delta($piece['field'], $piece['text'], $abTest);
                    }
                }

                try {
                    [$draft, $variantB] = $abTest ? Content::variantsFromModelText($text) : [Content::fromModelText($text), null];
                    $audience = $this->members->state($rule);
                    $check = $this->checker->check($draft, $audience);
                    $checkB = $variantB === null ? null : $this->checker->check($variantB, $audience);

                    if (! $check->isValid() || ($checkB !== null && ! $checkB->isValid())) {
                        throw GenerationFailed::invalidOutput('content', $checkB === null ? $check->labelledProblems() : [
                            ...array_map(fn (string $problem): string => "A varyantı · {$problem}", $check->labelledProblems()),
                            ...array_map(fn (string $problem): string => "B varyantı · {$problem}", $checkB->labelledProblems()),
                        ]);
                    }

                    break;
                } catch (GenerationFailed $failure) {
                    $correction = self::correction($failure, $text, $repairs);
                    yield $correction->event('content');
                }
            }

            // Only a finished, checked draft is saved; it becomes revision 1 of a new campaign (DECISIONS.md §16).
            $campaign = $this->review->create($brief, $rule, $draft, $variantB);

            yield [
                'type' => 'done',
                'repairs' => $repairs,
                'campaign' => ['id' => $campaign->id, 'revision' => $campaign->current_revision],
                'draft' => $draft->toArray(),
                'checks' => $check->toArray(),
                ...($variantB === null ? [] : ['draft_b' => $variantB->toArray(), 'checks_b' => $checkB?->toArray()]),
            ];
        } catch (GenerationFailed $failure) {
            yield [...$failure->toEvent(), 'repairs' => $repairs];
        }
    }

    /**
     * A streamed piece of a field (`a.en.sms.text`) as a `delta` event: its variant (A/B only), language and field.
     *
     * @return array<string, string>
     */
    private static function delta(string $path, string $text, bool $abTest): array
    {
        $variant = null;

        if ($abTest) {
            [$variant, $path] = explode('.', $path, 2);
        }

        [$language, $field] = str_starts_with($path, 'en.') ? [Language::En, substr($path, 3)] : [Language::Tr, $path];

        return [
            'type' => 'delta',
            ...($variant === null ? [] : ['variant' => $variant]),
            'language' => $language->value,
            'field' => $field,
            'text' => $text,
        ];
    }

    /**
     * @return Generator<int, array<string, mixed>, mixed, SegmentRule>
     *
     * @throws GenerationFailed
     */
    private function segment(string $brief, int &$repairs): Generator
    {
        /** @var list<string> $cities */
        $cities = DB::table('recipients')->distinct()->orderBy('city')->pluck('city')->all();
        $correction = null;
        while (true) {
            $text = $this->claude->segmentAnswer($brief, $cities, $correction);

            try {
                $answer = SegmentAnswer::fromModelText($text);
                if (! $answer->isUsable()) {
                    throw GenerationFailed::needsChanges($answer->unsupported, $answer->unclear);
                }

                try {
                    return SegmentRule::fromArray($answer->rule);
                } catch (ValidationException $exception) {
                    $problems = [];
                    foreach ($exception->errors() as $path => $messages) {
                        foreach ($messages as $message) {
                            $problems[] = "{$path}: {$message}";
                        }
                    }
                    throw GenerationFailed::invalidOutput('segment', $problems);
                }
            } catch (GenerationFailed $failure) {
                $correction = self::correction($failure, $text, $repairs);
                yield $correction->event('segment');
            }
        }
    }

    private static function correction(GenerationFailed $failure, string $answer, int &$repairs): ModelCorrection
    {
        if ($failure->kind !== 'invalid_output' || ! $failure->repairable) {
            throw $failure;
        }
        if ($repairs >= ModelCorrection::MAX_REPAIRS) {
            throw GenerationFailed::invalidOutput($failure->stage, $failure->problems, $repairs);
        }

        return new ModelCorrection(++$repairs, $answer, $failure->problems);
    }
}
