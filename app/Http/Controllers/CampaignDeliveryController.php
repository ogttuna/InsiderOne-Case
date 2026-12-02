<?php

namespace App\Http\Controllers;

use App\Delivery\DeliveryReport;
use App\Models\Campaign;
use Illuminate\Http\JsonResponse;

/**
 * GET /api/campaigns/{id}/delivery: the campaign's live delivery state, for the dashboard (R-14, DECISIONS.md §17).
 */
class CampaignDeliveryController extends Controller
{
    public function __invoke(Campaign $campaign, DeliveryReport $report): JsonResponse
    {
        return response()->json(['data' => $report->toArray($campaign)]);
    }
}
