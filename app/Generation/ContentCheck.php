<?php

namespace App\Generation;

use App\Enums\Language;

/**
 * DraftChecker's outcome for a Content: one DraftCheck per language, each against the people who get that language
 * (DECISIONS.md §26). The content is valid only if every language is. Problems are keyed like the request fields:
 * `sms.text` for Turkish, `en.sms.text` for English.
 *
 * @phpstan-import-type Problem from DraftCheck
 */
final readonly class ContentCheck
{
    public function __construct(
        public DraftCheck $tr,
        public DraftCheck $en,
    ) {}

    public function in(Language $language): DraftCheck
    {
        return match ($language) {
            Language::Tr => $this->tr,
            Language::En => $this->en,
        };
    }

    public function isValid(): bool
    {
        return $this->tr->isValid() && $this->en->isValid();
    }

    /**
     * @return list<Problem> every language's problems, each field named with its language's path
     */
    public function problems(): array
    {
        $problems = [];

        foreach (Language::cases() as $language) {
            foreach ($this->in($language)->problems as $problem) {
                $problems[] = ['field' => $language->path($problem['field']), 'message' => $problem['message']];
            }
        }

        return $problems;
    }

    /**
     * @return array<string, list<string>> problems keyed by field, in the shape of Laravel's validation errors
     */
    public function problemsByField(): array
    {
        $byField = [];

        foreach ($this->problems() as $problem) {
            $byField[$problem['field']][] = $problem['message'];
        }

        return $byField;
    }

    /**
     * @return list<string> e.g. "İngilizce SMS: boş olamaz."
     */
    public function labelledProblems(): array
    {
        $labelled = [];

        foreach (Language::cases() as $language) {
            foreach ($this->in($language)->problems as $problem) {
                $labelled[] = $language->label().' '.(DraftChecker::LABELS[$problem['field']] ?? $problem['field']).': '.$problem['message'];
            }
        }

        return $labelled;
    }

    /**
     * Turkish lengths and missing values at the top, English ones under `en`, like the content itself.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'problems' => $this->problems(),
            'lengths' => $this->tr->lengths,
            'missing_values' => $this->tr->missingValues,
            'sms_segments' => $this->tr->smsSegments,
            'en' => ['lengths' => $this->en->lengths, 'missing_values' => $this->en->missingValues, 'sms_segments' => $this->en->smsSegments],
        ];
    }
}
