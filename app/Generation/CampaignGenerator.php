<?php

namespace App\Generation;

use App\Audience\AudienceCounter;
use App\Audience\SegmentRule;
use Generator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Turns a brief into stream events (DECISIONS.md §15):
 *
 * 1. Ask the model for the audience rule and validate it. If the brief is unsupported or the rule is invalid, stop:
 *    no content call is made.
 * 2. Count the audience and send it (`audience`).
 * 3. Stream the drafts (`delta`), then check them strictly and send `done`, or `error`.
 *
 * Only `done` means success; every other ending is a final `error` event.
 */
final readonly class CampaignGenerator
{
    public function __construct(
        private Claude $claude,
        private AudienceCounter $counter,
        private DraftChecker $checker,
    ) {}

    /**
     * @return Generator<int, array<string, mixed>>
     */
    public function events(string $brief): Generator
    {
        try {
            $rule = $this->segment($brief);

            yield [
                'type' => 'audience',
                'rule' => $rule->toArray(),
                'summary' => $rule->describe(),
                'counts' => $this->counter->count($rule)->toArray(),
            ];

            $fields = new StreamedJsonFields(Draft::FIELDS);
            $text = '';

            foreach ($this->claude->draftText($brief, $rule->describe()) as $chunk) {
                $text .= $chunk;

                foreach ($fields->feed($chunk) as $piece) {
                    yield ['type' => 'delta', 'field' => $piece['field'], 'text' => $piece['text']];
                }
            }

            $draft = Draft::fromModelText($text);
            $check = $this->checker->check($draft, $rule);

            if ($check->problems !== []) {
                throw GenerationFailed::invalidOutput('content', $check->problems);
            }

            yield ['type' => 'done', 'draft' => $draft->toArray(), 'checks' => $check->toArray()];
        } catch (GenerationFailed $failure) {
            yield $failure->toEvent();
        }
    }

    /**
     * @throws GenerationFailed
     */
    private function segment(string $brief): SegmentRule
    {
        /** @var list<string> $cities */
        $cities = DB::table('recipients')->distinct()->orderBy('city')->pluck('city')->all();
        $answer = SegmentAnswer::fromModelText($this->claude->segmentAnswer($brief, $cities));

        if (! $answer->isSupported()) {
            throw GenerationFailed::unsupported($answer->unsupported);
        }

        try {
            return SegmentRule::fromArray($answer->rule);
        } catch (ValidationException $exception) {
            throw GenerationFailed::invalidOutput('segment', array_values(array_merge(...array_values($exception->errors()))));
        }
    }
}
