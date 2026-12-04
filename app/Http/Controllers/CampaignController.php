<?php

namespace App\Http\Controllers;

use App\Campaigns\CampaignDetails;
use App\Enums\CampaignStatus;
use App\Http\Requests\ListCampaignsRequest;
use App\Models\Campaign;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/campaigns[?page=N&status=draft|approved] (one page of the campaigns, newest first) and
 * GET /api/campaigns/{id}[?audience_since=v] (one, as the review screen needs it; with the audience version the screen
 * reviewed, also what changed in the audience since then).
 */
class CampaignController extends Controller
{
    /**
     * The page's campaigns in `data`; in `meta` the page, the page count, and how many campaigns there are in all and
     * per status, counted over every campaign (not the page), so the filters can show them. The total and the page
     * count come from those same counts.
     */
    public function index(ListCampaignsRequest $request): JsonResponse
    {
        $status = $request->status();
        $page = $request->page();
        $perPage = ListCampaignsRequest::PER_PAGE;

        $byStatus = Campaign::query()->toBase()->selectRaw('status, count(*) as campaigns')->groupBy('status')->pluck('campaigns', 'status');
        $counts = ['all' => (int) $byStatus->sum()];
        foreach (CampaignStatus::cases() as $case) {
            $counts[$case->value] = (int) ($byStatus[$case->value] ?? 0);
        }
        $total = $status === null ? $counts['all'] : $counts[$status->value];

        $campaigns = Campaign::query()
            ->when($status !== null, fn (Builder $query) => $query->where('status', $status))
            ->orderByDesc('id')
            ->offset(($page - 1) * $perPage)
            ->limit($perPage)
            ->get();

        return response()->json([
            'data' => $campaigns->map(CampaignDetails::summary(...))->values(),
            'meta' => [
                'page' => $page,
                'per_page' => $perPage,
                'pages' => max(1, (int) ceil($total / $perPage)),
                'total' => $total,
                'status' => $status?->value,
                'counts' => $counts,
            ],
        ]);
    }

    public function show(Request $request, Campaign $campaign, CampaignDetails $details): JsonResponse
    {
        $since = $request->query('audience_since');

        return response()->json(['data' => $details->toArray($campaign, is_string($since) ? $since : null)]);
    }
}
