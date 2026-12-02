<?php

// Sending approved messages to the provider (DECISIONS.md §17-§19).

return [

    // The mock provider service (docker/mock-provider), reached only over HTTP like a real provider.
    'provider_url' => env('PROVIDER_URL', 'http://mock-provider:8090'),

    // A slow answer is cut off and treated like a lost one: its outcome is checked by key (§18).
    'connect_timeout_seconds' => (float) env('PROVIDER_CONNECT_TIMEOUT', 1),
    'timeout_seconds' => (float) env('PROVIDER_TIMEOUT', 3),

    // Provider calls per message, the first one included (§18).
    'max_attempts' => (int) env('DELIVERY_MAX_ATTEMPTS', 6),

    // Exponential backoff between attempts after a temporary failure, with jitter (§18).
    'backoff_base_seconds' => 1,
    'backoff_max_seconds' => 30,

    // Calls per second and channel, shared by every campaign, worker and retry (R-10, §19). The margin spreads
    // calls slightly further apart, so jitter between taking a slot and the call arriving cannot push the
    // provider over the limit.
    'rate_limit_per_second' => (int) env('DELIVERY_RATE_LIMIT', 100),
    'rate_limit_margin_ms' => (int) env('DELIVERY_RATE_LIMIT_MARGIN_MS', 50),

    // A worker waits for its slot only this long; a later slot sends the job back to the queue instead.
    'max_slot_wait_ms' => 1000,

    // Delivery deadline after approval: MessageSender ends a message still open by then (§18).
    'job_deadline_minutes' => 60,

];
