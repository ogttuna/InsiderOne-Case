<?php

namespace App\Http\Controllers;

use App\Monitoring\Readiness;
use Illuminate\Http\JsonResponse;

/**
 * GET /api/health: readiness, with the database, the queue and delivery checked (R-16, DECISIONS.md §21). 503 when
 * the app cannot work; `degraded` (200) when delivery needs a look. Liveness is `/up`.
 */
class HealthController extends Controller
{
    public function __invoke(Readiness $readiness): JsonResponse
    {
        $result = $readiness->check();

        return response()->json($result, $result['status'] === 'unhealthy' ? 503 : 200);
    }
}
