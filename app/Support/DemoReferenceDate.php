<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The demo reference date: fixed on first use (the start of that day, UTC) and stored in `demo_settings`.
 *
 * Sample shopping events are generated relative to it, and audience time windows such as "the last 30 days" are
 * evaluated against it, so the demo finds the same audience whenever it is opened. Everything else (queue, retries,
 * rate limits, timestamps, consent changes) uses the real clock. See DECISIONS.md §12.
 */
final class DemoReferenceDate
{
    public static function get(): CarbonImmutable
    {
        $now = CarbonImmutable::now('UTC');

        DB::table('demo_settings')->insertOrIgnore([
            'id' => 1,
            'reference_date' => $now->toDateString(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $date = (string) DB::table('demo_settings')->where('id', 1)->value('reference_date');

        return CarbonImmutable::parse($date, 'UTC')->startOfDay();
    }
}
