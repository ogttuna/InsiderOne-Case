<?php

namespace App\Generation;

use App\Audience\AudienceCounter;
use App\Audience\AudienceMembers;
use App\Audience\SegmentRule;
use App\Campaigns\CampaignReview;
use Generator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Turns a brief into stream events (DECISIONS.md §15):
 *
 * 1. Ask the model for the audience rule and validate it. If the brief needs changes (an unsupported request, a
 *    vague audience or offer) or the rule is invalid, stop: no audience is shown and no content call is made.
 * 2. Count the audience and send it (`audience`).
 * 3. Stream the drafts (`delta`), then check them strictly, save them as a new campaign and send `done` with its id;
 *    or send `error`, and save nothing.
 *
 * Only `done` means success; every other ending is a final `error` event.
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
                $pieces = $fields->feed($chunk);

                if ($pieces === []) {
                    yield null;
                }

                foreach ($pieces as $piece) {
                    yield ['type' => 'delta', 'field' => $piece['field'], 'text' => $piece['text']];
                }
            }

            $draft = Draft::fromModelText($text);
            $check = $this->checker->check($draft, $this->members->state($rule));

            if (! $check->isValid()) {
                throw GenerationFailed::invalidOutput('content', $check->labelledProblems());
            }

            // Only a finished, checked draft is saved; it becomes revision 1 of a new campaign (DECISIONS.md §16).
            $campaign = $this->review->create($brief, $rule, $draft);

            yield [
                'type' => 'done',
                'campaign' => ['id' => $campaign->id, 'revision' => $campaign->current_revision],
                'draft' => $draft->toArray(),
                'checks' => $check->toArray(),
            ];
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

        if (! $answer->isUsable()) {
            throw GenerationFailed::needsChanges($answer->unsupported, $answer->unclear);
        }

        try {
            return SegmentRule::fromArray($answer->rule);
        } catch (ValidationException $exception) {
            throw GenerationFailed::invalidOutput('segment', array_values(array_merge(...array_values($exception->errors()))));
        }
    }
}
