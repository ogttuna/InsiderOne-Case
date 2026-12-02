<?php

use App\Http\Controllers\AudienceCountController;
use App\Http\Controllers\GenerationController;
use Illuminate\Support\Facades\Route;

// JSON API consumed by the Vue SPA. Served from the same origin under the `/api` prefix
// (stateless `api` middleware group). Campaign endpoints are added in the upcoming steps.

Route::post('audience/count', AudienceCountController::class);

// Brief → audience → drafts, streamed as NDJSON (DECISIONS.md §15).
Route::post('generations', GenerationController::class);
