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
        $abTest = $request->abTest();

        return response()->stream(function () use ($generator, $brief, $abTest): void {
            foreach ($generator->events($brief, $abTest) as $event) {
                // A blank line (the model is working, nothing to show yet) is skipped by the reader.
                echo $event === null ? '' : json_encode($event, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), "\n";

                // When the browser has gone (cancelled or replaced by a newer generation), PHP stops the script
                // at this flush, which also closes the connection to Claude.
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
