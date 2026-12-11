<?php

// Sending approved messages to the provider (DECISIONS.md §17-§19).

return [

    // The mock provider service (docker/mock-provider), reached only over HTTP like a real provider.
    'provider_url' => env('PROVIDER_URL', 'http://mock-provider:8090'),

    // A slow answer is cut off and treated like a lost one: its outcome is checked by key (§18).
    'connect_timeout_seconds' => (float) env('PROVIDER_CONNECT_TIMEOUT', 1),
    'timeout_seconds' => (float) env('PROVIDER_TIMEOUT', 3),

    // Counted sends per message, the first one included; durably recorded direct send 429s are excluded (§18).
    'max_attempts' => (int) env('DELIVERY_MAX_ATTEMPTS', 6),

    // Exponential backoff between attempts after a temporary failure, with jitter (§18).
    'backoff_base_seconds' => 1,
    'backoff_max_seconds' => 30,

    // Calls per second and channel, shared by every campaign, worker and retry (R-10, §19). The margin spreads
    // calls slightly further apart, so jitter between taking a slot and the call arriving cannot push the
    // provider over the limit. Only 1 to 100 is accepted: anything else stops the app and the workers at boot
    // (ChannelRateLimiter::perSecond). The safety margin must be non-negative (ChannelRateLimiter::marginMs).
    'rate_limit_per_second' => (int) env('DELIVERY_RATE_LIMIT', 100),
    'rate_limit_margin_ms' => (int) env('DELIVERY_RATE_LIMIT_MARGIN_MS', 50),

    // A worker waits for its slot only this long; a later slot sends the job back to the queue instead.
    'max_slot_wait_ms' => 1000,

    // Delivery deadline after the delivery's start (the approval, or its scheduled time, §24): MessageSender ends a
    // message still open by then (§18).
    'job_deadline_minutes' => 60,

    // A scheduled delivery starts at least this far ahead and at most this far ahead (DECISIONS.md §24).
    'schedule_min_lead_seconds' => 60,
    'schedule_max_lead_days' => 30,

    // Watching delivery (DECISIONS.md §21). A finished campaign is compared with the provider's records again once
    // the last comparison is this old (a call still under way may arrive late), or this soon after a failed one.
    'reconcile_after_seconds' => 300,
    'reconcile_retry_seconds' => 30,

    // A job whose last runs all ended with an exception, this many times in a row, is reported as stuck in a loop;
    // a job due for this long without a worker taking it means the workers are not keeping up (or not running).
    'looping_job_errors' => 3,
    'queue_stall_seconds' => 60,

    // The readiness check (/api/health) answers within about this long however the database fails: a database that
    // does not answer by then counts as unreachable, and each query of the other checks may take this long.
    'readiness_timeout_seconds' => 3,

];
