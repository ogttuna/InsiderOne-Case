<?php

use App\Http\Controllers\AudienceCountController;
use App\Http\Controllers\Experiments\StreamExperimentController;
use Illuminate\Support\Facades\Route;

// JSON API consumed by the Vue SPA. Served from the same origin under the `/api` prefix
// (stateless `api` middleware group). Campaign endpoints are added in the upcoming steps.

Route::post('audience/count', AudienceCountController::class);

// Stage 3 streaming experiment: local and testing environments only, and it only talks to the fake Claude API.
if (app()->environment('local', 'testing')) {
    Route::post('experiments/stream', StreamExperimentController::class);
}
