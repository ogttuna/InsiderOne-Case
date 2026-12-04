<?php

namespace App\Http\Requests;

use App\Generation\Draft;
use App\Models\Campaign;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Message texts sent by the screen: {"sms": {"text"}, "email": {"subject", "body"}}, the shape the model's draft
 * has. Only the shape is checked here; blank texts, variables and length limits are DraftChecker's job, so an edit
 * gets the same checks as the model's draft.
 *
 * An A/B campaign's texts also carry variant B in the same shape under `b` (DECISIONS.md §25): required there,
 * refused for a campaign with one content.
 */
abstract class DraftTextsRequest extends FormRequest
{
    /** Far above any limit; only keeps absurd payloads out. */
    public const int TEXT_MAX = 20000;

    private const array FIELDS = ['sms.text', 'email.subject', 'email.body'];

    /**
     * @return array<string, list<string>>
     */
    protected function draftRules(): array
    {
        $field = ['present', 'nullable', 'string', 'max:'.self::TEXT_MAX];
        $rules = array_fill_keys(self::FIELDS, $field);

        if ($this->isAbTest()) {
            $rules['b'] = ['required', 'array'];

            foreach (self::FIELDS as $name) {
                $rules["b.{$name}"] = $field;
            }
        } else {
            $rules['b'] = ['prohibited'];
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $messages = [];

        foreach (self::FIELDS as $field) {
            $messages["{$field}.present"] = 'eksik.';
            $messages["{$field}.string"] = 'metin olmalı.';
            $messages["{$field}.max"] = 'en fazla :max karakter olabilir.';
            $messages["b.{$field}.present"] = 'eksik.';
            $messages["b.{$field}.string"] = 'metin olmalı.';
            $messages["b.{$field}.max"] = 'en fazla :max karakter olabilir.';
        }

        $messages['b.required'] = 'Bu bir A/B kampanyası; B varyantının metinleri de gönderilmeli.';
        $messages['b.array'] = 'B varyantı SMS ve e-posta metinlerinden oluşmalı.';
        $messages['b.prohibited'] = 'Bu kampanyanın tek içeriği var; B varyantı gönderilemez.';

        return $messages;
    }

    /**
     * Empty strings arrive as null (ConvertEmptyStringsToNull); they are blank texts, which the checks report.
     */
    public function draft(): Draft
    {
        return Draft::normalized(
            (string) $this->validated('sms.text'),
            (string) $this->validated('email.subject'),
            (string) $this->validated('email.body'),
        );
    }

    /** Variant B of an A/B campaign; null for a campaign with one content. */
    public function variantB(): ?Draft
    {
        return $this->isAbTest() ? Draft::normalized(
            (string) $this->validated('b.sms.text'),
            (string) $this->validated('b.email.subject'),
            (string) $this->validated('b.email.body'),
        ) : null;
    }

    private function isAbTest(): bool
    {
        $campaign = $this->route('campaign');

        return $campaign instanceof Campaign && $campaign->ab_test;
    }
}
