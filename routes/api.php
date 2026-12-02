<?php

use App\Http\Controllers\AudienceCountController;
use App\Http\Controllers\CampaignApprovalController;
use App\Http\Controllers\CampaignController;
use App\Http\Controllers\CampaignDeliveryController;
use App\Http\Controllers\CampaignPreviewController;
use App\Http\Controllers\CampaignRevisionController;
use App\Http\Controllers\GenerationController;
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
});
