<?php

namespace App\Http\Controllers;

use App\Campaigns\CampaignDetails;
use App\Campaigns\CampaignReview;
use App\Http\Requests\SaveRevisionRequest;
use App\Models\Campaign;
use Illuminate\Http\JsonResponse;

/**
 * POST /api/campaigns/{id}/revisions {"base_revision": n, "sms": {...}, "email": {...}, "b"?: {...}}: saves an edit
 * (in an A/B campaign both variants) as revision
 * n + 1 (201), or nothing when the texts did not change (200). Conflicts are 409, invalid texts 422.
 */
class CampaignRevisionController extends Controller
{
    public function __invoke(SaveRevisionRequest $request, Campaign $campaign, CampaignReview $review, CampaignDetails $details): JsonResponse
    {
        [$campaign, $created] = $review->saveRevision($campaign, $request->baseRevision(), $request->draft(), $request->variantB(), $request->ruleFor($campaign));

        return response()->json(['data' => $details->toArray($campaign)], $created ? 201 : 200);
    }
}
