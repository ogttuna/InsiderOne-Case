<?php

namespace App\Http\Controllers;

use App\Audience\AudienceCounter;
use App\Audience\SegmentRule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * POST /api/audience/count {"rule": {...}}: counts a rule's audience. An invalid rule is answered with 422.
 */
class AudienceCountController extends Controller
{
    public function __invoke(Request $request, AudienceCounter $counter): JsonResponse
    {
        $rule = SegmentRule::fromArray($request->input('rule'));

        return response()->json(['data' => $counter->count($rule)->toArray()]);
    }
}
