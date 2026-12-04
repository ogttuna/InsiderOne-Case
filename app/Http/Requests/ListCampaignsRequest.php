<?php

namespace App\Http\Requests;

use App\Enums\CampaignStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** GET /api/campaigns?page=N&status=draft|approved: one page of the campaigns, newest first. */
class ListCampaignsRequest extends FormRequest
{
    public const int PER_PAGE = 20;

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'page' => ['sometimes', 'integer', 'min:1', 'max:1000000'],
            'status' => ['sometimes', Rule::enum(CampaignStatus::class)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'page.integer' => 'Sayfa numarası bir tam sayı olmalı.',
            'page.min' => 'Sayfa numarası en az :min olmalı.',
            'page.max' => 'Sayfa numarası en fazla :max olabilir.',
            'status.enum' => 'Durum draft ya da approved olmalı.',
        ];
    }

    public function page(): int
    {
        return (int) $this->validated('page', 1);
    }

    public function status(): ?CampaignStatus
    {
        $status = $this->validated('status');

        return is_string($status) ? CampaignStatus::from($status) : null;
    }
}
