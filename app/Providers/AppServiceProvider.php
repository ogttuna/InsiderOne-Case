<?php

namespace App\Providers;

use App\Delivery\ChannelRateLimiter;
use App\Generation\Claude;
use App\Monitoring\QueueJobErrors;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // The fake Claude service or the Claude API, as ANTHROPIC_MODE says (DECISIONS.md §20).
        $this->app->bind(Claude::class, fn (): Claude => Claude::fromConfig());
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // A rate limit above the brief's ceiling is refused: neither the app nor a worker starts (DECISIONS.md §19).
        ChannelRateLimiter::perSecond();

        // Jobs that throw on every run are remembered, so they can be seen (DECISIONS.md §21).
        Event::listen(JobExceptionOccurred::class, [QueueJobErrors::class, 'failed']);
        Event::listen(JobProcessed::class, [QueueJobErrors::class, 'processed']);
    }
}
