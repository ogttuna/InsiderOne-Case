<?php

namespace App\Providers;

use App\Experiments\StreamExperiment;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Stage 3 experiment: always wired to the local fake Claude API, never to the real one.
        $this->app->bind(StreamExperiment::class, fn (): StreamExperiment => StreamExperiment::againstFakeClaude(
            (string) config('services.anthropic.fake_base_url'),
            (string) config('services.anthropic.model'),
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
