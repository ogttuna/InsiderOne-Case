<?php

namespace App\Http\Requests;

class PreviewRequest extends DraftTextsRequest
{
    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'recipient_id' => ['nullable', 'integer'],
            'base_revision' => ['required_with:rule', 'integer', 'min:1'],
            ...$this->draftRules(),
        ];
    }

    public function recipientId(): ?int
    {
        $id = $this->validated('recipient_id');

        return $id === null ? null : (int) $id;
    }
}
