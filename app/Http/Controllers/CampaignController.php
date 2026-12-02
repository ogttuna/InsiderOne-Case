<?php

namespace App\Http\Controllers;

use App\Campaigns\CampaignDetails;
use App\Models\Campaign;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/campaigns (the latest ones) and GET /api/campaigns/{id}[?audience_since=v] (one, as the review screen
 * needs it; with the audience version the screen reviewed, also what changed in the audience since then).
 */
class CampaignController extends Controller
{
    public const int LIST_SIZE = 20;

    public function index(): JsonResponse
    {
        $campaigns = Campaign::query()->latest('id')->limit(self::LIST_SIZE)->get();

        return response()->json(['data' => $campaigns->map(CampaignDetails::summary(...))->values()]);
    }

    public function show(Request $request, Campaign $campaign, CampaignDetails $details): JsonResponse
    {
        $since = $request->query('audience_since');

        return response()->json(['data' => $details->toArray($campaign, is_string($since) ? $since : null)]);
    }
}
