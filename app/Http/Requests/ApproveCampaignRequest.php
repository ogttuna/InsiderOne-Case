<?php

namespace App\Http\Requests;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

class ApproveCampaignRequest extends FormRequest
{
    /**
     * An absolute time: a date, a time to the minute or second, and its offset from UTC (or Z). A time without a zone
     * would leave the server guessing whose clock it was read on (DECISIONS.md §24).
     */
    private const string ABSOLUTE_TIME = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d{1,6})?)?(Z|[+-]\d{2}:\d{2})$/';

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'revision' => ['required', 'integer', 'min:1'],
            'audience_version' => ['required', 'string', 'size:64'],
            'scheduled_for' => ['nullable', 'string', 'regex:'.self::ABSOLUTE_TIME, $this->withinScheduleWindow(...)],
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
            'scheduled_for.string' => 'Gönderim zamanı (scheduled_for) saat dilimiyle birlikte bir tarih-saat olmalı.',
            'scheduled_for.regex' => 'Gönderim zamanı (scheduled_for) saat dilimiyle birlikte bir tarih-saat olmalı, örneğin 2026-12-05T09:30:00+03:00.',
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

    /**
     * The time the delivery was scheduled for, in UTC; null when it is sent at approval.
     */
    public function scheduledFor(): ?CarbonImmutable
    {
        $value = $this->validated('scheduled_for');

        return is_string($value) ? CarbonImmutable::parse($value)->utc() : null;
    }

    private function withinScheduleWindow(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || preg_match(self::ABSOLUTE_TIME, $value) !== 1) {
            return;
        }

        try {
            $at = CarbonImmutable::parse($value);
        } catch (\Throwable) {
            $fail('Gönderim zamanı (scheduled_for) geçerli bir tarih-saat değil.');

            return;
        }

        $minimum = (int) config('delivery.schedule_min_lead_seconds');
        $days = (int) config('delivery.schedule_max_lead_days');

        if ($at->lessThan(now()->addSeconds($minimum))) {
            $fail("Gönderim zamanı en az {$this->leadText($minimum)} ileride olmalı; geçmiş ya da çok yakın bir zaman seçilemez.");
        } elseif ($at->greaterThan(now()->addDays($days))) {
            $fail("Gönderim zamanı en fazla {$days} gün ileride olabilir.");
        }
    }

    private function leadText(int $seconds): string
    {
        return $seconds % 60 === 0 ? ($seconds / 60).' dakika' : "{$seconds} saniye";
    }
}
