<?php

namespace App\Providers;

use App\Generation\Claude;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Stage 6: generation always talks to the local fake Claude service (the mock LLM), never to the real API.
        // Switching to the real API is Stage 9 (DECISIONS.md §15).
        $this->app->bind(Claude::class, fn (): Claude => Claude::againstFakeService(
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
