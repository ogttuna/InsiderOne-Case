<?php

namespace App\Http\Controllers;

use App\Campaigns\CampaignReview;
use App\Delivery\DeliveryReport;
use App\Models\Campaign;
use Illuminate\Http\JsonResponse;

/**
 * POST /api/campaigns/{id}/schedule-cancellation {}: cancels a scheduled delivery before its time; nothing is ever
 * sent (DECISIONS.md §24). Answers with the delivery as the dashboard shows it. Asking again is safe.
 */
class CampaignScheduleCancellationController extends Controller
{
    public function __invoke(Campaign $campaign, CampaignReview $review, DeliveryReport $report): JsonResponse
    {
        return response()->json(['data' => $report->toArray($review->cancelSchedule($campaign))]);
    }
}
