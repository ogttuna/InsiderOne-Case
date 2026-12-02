<?php

namespace App\Http\Controllers;

use App\Generation\CampaignGenerator;
use App\Http\Requests\GenerateCampaignRequest;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Streams a generation to the browser as NDJSON, one event per line (DECISIONS.md §5, §15).
 */
class GenerationController extends Controller
{
    public function __invoke(GenerateCampaignRequest $request, CampaignGenerator $generator): StreamedResponse
    {
        $brief = $request->brief();

        return response()->stream(function () use ($generator, $brief): void {
            foreach ($generator->events($brief) as $event) {
                echo json_encode($event, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), "\n";

                // When the browser has gone (cancelled or replaced by a newer generation), PHP stops the script
                // at this flush, so no further model call is made.
                if (ob_get_level() > 0) {
                    ob_flush();
                }
                flush();
            }
        }, 200, [
            'Content-Type' => 'application/x-ndjson',
            'Cache-Control' => 'no-cache, no-transform',
            'X-Accel-Buffering' => 'no',
        ]);
    }
}
