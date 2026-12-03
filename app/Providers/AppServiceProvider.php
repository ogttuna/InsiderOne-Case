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
        // The fake Claude service or the Claude API, as ANTHROPIC_MODE says (DECISIONS.md §20).
        $this->app->bind(Claude::class, fn (): Claude => Claude::fromConfig());
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
