<?php

namespace App\Http\Requests;

use App\Generation\Draft;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Message texts sent by the screen: {"sms": {"text"}, "email": {"subject", "body"}}, the shape the model's draft
 * has. Only the shape is checked here; blank texts, variables and length limits are DraftChecker's job, so an edit
 * gets the same checks as the model's draft.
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
        return array_fill_keys(self::FIELDS, ['present', 'nullable', 'string', 'max:'.self::TEXT_MAX]);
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
        }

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
}
