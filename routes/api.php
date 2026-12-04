<?php

use App\Http\Controllers\AudienceCountController;
use App\Http\Controllers\CampaignApprovalController;
use App\Http\Controllers\CampaignController;
use App\Http\Controllers\CampaignDeliveryController;
use App\Http\Controllers\CampaignPreviewController;
use App\Http\Controllers\CampaignRevisionController;
use App\Http\Controllers\CampaignScheduleCancellationController;
use App\Http\Controllers\GenerationController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\MetricsController;
use Illuminate\Support\Facades\Route;

// JSON API consumed by the Vue SPA. Served from the same origin under the `/api` prefix (stateless `api`
// middleware group). App\Http\Middleware\SameOriginApi refuses requests from other sites (DECISIONS.md §16).

Route::post('audience/count', AudienceCountController::class);

// Brief → audience → drafts, streamed as NDJSON; a finished draft is saved as a campaign (DECISIONS.md §15, §16).
Route::post('generations', GenerationController::class);

// Review: read, edit (new revision), preview with an audience member, approve (DECISIONS.md §16).
Route::get('campaigns', [CampaignController::class, 'index']);
Route::whereNumber('campaign')->group(function (): void {
    Route::get('campaigns/{campaign}', [CampaignController::class, 'show']);
    Route::post('campaigns/{campaign}/revisions', CampaignRevisionController::class);
    Route::post('campaigns/{campaign}/preview', CampaignPreviewController::class);
    Route::post('campaigns/{campaign}/approval', CampaignApprovalController::class);
    // Live delivery state of an approved campaign (DECISIONS.md §17).
    Route::get('campaigns/{campaign}/delivery', CampaignDeliveryController::class);
    // A scheduled delivery can be cancelled until its time (DECISIONS.md §24).
    Route::post('campaigns/{campaign}/schedule-cancellation', CampaignScheduleCancellationController::class);
});

// Watching delivery across campaigns: metrics and a readiness check (R-15, R-16, DECISIONS.md §21). Liveness is `/up`.
Route::get('metrics', MetricsController::class);
Route::get('health', HealthController::class);
