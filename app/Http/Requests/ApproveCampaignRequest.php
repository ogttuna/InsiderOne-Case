<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ApproveCampaignRequest extends FormRequest
{
    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'revision' => ['required', 'integer', 'min:1'],
            'audience_version' => ['required', 'string', 'size:64'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'revision.*' => 'Onaylanan revizyonun numarası (revision) eksik ya da geçersiz.',
            'audience_version.*' => 'İncelenen kitlenin sürümü (audience_version) eksik ya da geçersiz.',
        ];
    }

    public function revision(): int
    {
        return (int) $this->validated('revision');
    }

    public function audienceVersion(): string
    {
        return (string) $this->validated('audience_version');
    }
}
