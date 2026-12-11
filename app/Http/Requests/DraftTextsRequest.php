<?php

namespace App\Http\Requests;

use App\Audience\SegmentRule;
use App\Generation\Content;
use App\Generation\Draft;
use App\Models\Campaign;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Message texts sent by the screen, in the shape the model's answer has: Turkish at the top, English under `en`
 * (DECISIONS.md §26):
 *
 *     {"sms": {"text"}, "email": {"subject", "body"}, "en": {"sms": {"text"}, "email": {"subject", "body"}}}
 *
 * Only the shape is checked here; blank texts, variables and length limits are DraftChecker's job, so an edit gets
 * the same checks as the model's draft. Both languages are always sent.
 *
 * An A/B campaign's texts also carry variant B in the same shape under `b` (DECISIONS.md §25): required there,
 * refused for a campaign with one content.
 */
abstract class DraftTextsRequest extends FormRequest
{
    /** Omission keeps the saved rule for older API clients; a supplied rule is never ignored. */
    public function ruleFor(Campaign $campaign): SegmentRule
    {
        $stored = $campaign->segmentRule();
        if (! array_key_exists('rule', $this->all())) {
            return $stored;
        }

        // Strictly validate types before comparing canonical values. Object key order does not change a rule;
        // loose array comparison would wrongly allow strings such as "30" to bypass the input contract.
        $candidate = SegmentRule::fromStoredArray($this->input('rule'));

        return $candidate->toArray() === $stored->toArray() ? $stored : SegmentRule::fromArray($candidate->toArray());
    }

    /** Far above any limit; only keeps absurd payloads out. */
    public const int TEXT_MAX = 20000;

    private const array FIELDS = ['sms.text', 'email.subject', 'email.body'];

    /** Where each language's texts are: Turkish at the top, English under `en`. */
    private const array LANGUAGES = ['', 'en.'];

    /**
     * @return array<string, list<string>>
     */
    protected function draftRules(): array
    {
        $rules = $this->contentRules('');

        if ($this->isAbTest()) {
            $rules['b'] = ['required', 'array'];
            $rules = [...$rules, ...$this->contentRules('b.')];
        } else {
            $rules['b'] = ['prohibited'];
        }

        return $rules;
    }

    /**
     * @return array<string, list<string>>
     */
    private function contentRules(string $variant): array
    {
        $field = ['present', 'nullable', 'string', 'max:'.self::TEXT_MAX];
        $rules = ["{$variant}en" => ['required', 'array']];

        foreach (self::LANGUAGES as $language) {
            foreach (self::FIELDS as $name) {
                $rules["{$variant}{$language}{$name}"] = $field;
            }
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $messages = [];

        foreach (['', 'b.'] as $variant) {
            foreach (self::LANGUAGES as $language) {
                foreach (self::FIELDS as $field) {
                    $messages["{$variant}{$language}{$field}.present"] = 'eksik.';
                    $messages["{$variant}{$language}{$field}.string"] = 'metin olmalı.';
                    $messages["{$variant}{$language}{$field}.max"] = 'en fazla :max karakter olabilir.';
                }
            }
            $messages["{$variant}en.required"] = 'İngilizce metinler (en) de gönderilmeli; her kampanya iki dilde yazılır.';
            $messages["{$variant}en.array"] = 'İngilizce metinler SMS ve e-posta metinlerinden oluşmalı.';
        }

        $messages['b.required'] = 'Bu bir A/B kampanyası; B varyantının metinleri de gönderilmeli.';
        $messages['b.array'] = 'B varyantı SMS ve e-posta metinlerinden oluşmalı.';
        $messages['b.prohibited'] = 'Bu kampanyanın tek içeriği var; B varyantı gönderilemez.';

        return $messages;
    }

    /** The texts in every language; in an A/B campaign, variant A. */
    public function draft(): Content
    {
        return $this->content('');
    }

    /** Variant B of an A/B campaign; null for a campaign with one content. */
    public function variantB(): ?Content
    {
        return $this->isAbTest() ? $this->content('b.') : null;
    }

    /**
     * Empty strings arrive as null (ConvertEmptyStringsToNull); they are blank texts, which the checks report.
     */
    private function content(string $variant): Content
    {
        $draft = fn (string $at): Draft => Draft::normalized(
            (string) $this->validated("{$at}sms.text"),
            (string) $this->validated("{$at}email.subject"),
            (string) $this->validated("{$at}email.body"),
        );

        return new Content($draft($variant), $draft("{$variant}en."));
    }

    private function isAbTest(): bool
    {
        $campaign = $this->route('campaign');

        return $campaign instanceof Campaign && $campaign->ab_test;
    }
}
