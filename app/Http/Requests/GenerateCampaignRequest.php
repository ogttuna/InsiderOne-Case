<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class GenerateCampaignRequest extends FormRequest
{
    public const int BRIEF_MAX = 2000;

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return ['brief' => ['required', 'string', 'max:'.self::BRIEF_MAX], 'ab_test' => ['sometimes', 'boolean']];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'brief.required' => 'Brief boş olamaz.',
            'brief.string' => 'Brief metin olmalı.',
            'brief.max' => 'Brief en fazla :max karakter olabilir.',
            'ab_test.boolean' => 'A/B seçimi true ya da false olmalı.',
        ];
    }

    /** Two variants, A and B, instead of one content (DECISIONS.md §25). */
    public function abTest(): bool
    {
        return (bool) $this->validated('ab_test', false);
    }

    public function brief(): string
    {
        return (string) $this->validated('brief');
    }
}
