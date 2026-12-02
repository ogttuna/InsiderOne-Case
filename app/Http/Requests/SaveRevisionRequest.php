<?php

namespace App\Http\Requests;

class SaveRevisionRequest extends DraftTextsRequest
{
    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return ['base_revision' => ['required', 'integer', 'min:1'], ...$this->draftRules()];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [...parent::messages(), 'base_revision.*' => 'Düzenlemenin hangi revizyon üzerinde yapıldığı (base_revision) eksik ya da geçersiz.'];
    }

    public function baseRevision(): int
    {
        return (int) $this->validated('base_revision');
    }
}
