<?php

namespace App\Http\Controllers;

use App\Campaigns\CampaignDetails;
use App\Campaigns\CampaignReview;
use App\Http\Requests\ApproveCampaignRequest;
use App\Models\Campaign;
use Illuminate\Http\JsonResponse;

/**
 * POST /api/campaigns/{id}/approval {"revision": n, "audience_version": v, "scheduled_for": t|null}: approves revision
 * n for the audience state v, if n is still the latest saved revision and the audience is still exactly v
 * (DECISIONS.md §16). Delivery starts at once, or at the absolute time t (§24).
 */
class CampaignApprovalController extends Controller
{
    public function __invoke(ApproveCampaignRequest $request, Campaign $campaign, CampaignReview $review, CampaignDetails $details): JsonResponse
    {
        $campaign = $review->approve($campaign, $request->revision(), $request->audienceVersion(), $request->scheduledFor());

        return response()->json(['data' => $details->toArray($campaign)]);
    }
}
