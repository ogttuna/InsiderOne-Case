<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    // Claude (DECISIONS.md §15, §20). The key is read here only, on the server; it never reaches the browser.
    'anthropic' => [
        // "fake": the local fake Claude service (the mock LLM, no key needed). "real": the Claude API with the key
        // below. Nothing ever switches from one to the other on its own.
        'mode' => env('ANTHROPIC_MODE', 'fake'),
        'api_key' => env('ANTHROPIC_API_KEY'),
        'model' => env('ANTHROPIC_MODEL', 'claude-sonnet-5-5'),
        'effort' => env('ANTHROPIC_EFFORT', 'low'),
        // Ceilings per call, thinking included: a cost limit. A reply cut off by them is never taken as complete.
        'segment_max_tokens' => (int) env('ANTHROPIC_SEGMENT_MAX_TOKENS', 4000),
        'draft_max_tokens' => (int) env('ANTHROPIC_DRAFT_MAX_TOKENS', 8000),
        // Every model call runs at most twice, the first attempt included, and only before its answer started.
        // A retry waits as long as Claude asks; if that does not fit in the call's time budget, the call fails.
        'max_attempts' => 2,
        // Connecting and waiting for the answer to start, all attempts and the waits between them included.
        'call_budget_seconds' => 60,
        'connect_timeout_seconds' => 5,
        // Once the drafts' answer has started: the time it may take to finish, and the longest pause in it.
        'stream_timeout_seconds' => 180,
        'stream_idle_timeout_seconds' => 30,
        // The local fake Claude service, used as the mock LLM (docker/fake-anthropic, DECISIONS.md §15).
        'fake_base_url' => env('ANTHROPIC_FAKE_BASE_URL', 'http://fake-anthropic:8080'),
    ],

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
