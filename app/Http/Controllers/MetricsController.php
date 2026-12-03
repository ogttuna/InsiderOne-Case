<?php

namespace App\Http\Controllers;

use App\Monitoring\DeliveryMetrics;
use Illuminate\Http\JsonResponse;

/**
 * GET /api/metrics: delivery metrics across all campaigns (R-15, DECISIONS.md §21).
 */
class MetricsController extends Controller
{
    public function __invoke(DeliveryMetrics $metrics): JsonResponse
    {
        return response()->json(['data' => $metrics->toArray()]);
    }
}
