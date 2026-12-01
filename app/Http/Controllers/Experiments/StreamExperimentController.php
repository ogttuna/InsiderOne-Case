<?php

namespace App\Http\Controllers\Experiments;

use App\Experiments\StreamExperiment;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Stage 3 experiment: streams the fake Claude answer to the browser as NDJSON, one event per line.
 */
class StreamExperimentController extends Controller
{
    public function __invoke(Request $request, StreamExperiment $experiment): StreamedResponse
    {
        $scenario = $request->validate(['scenario' => ['required', 'in:normal,drop']])['scenario'];
        $prompt = "İstanbul'da sepetini unutan kullanıcılara kısa bir indirim hatırlatması yaz."
            .($scenario === 'drop' ? ' #drop' : '');

        return response()->stream(function () use ($experiment, $prompt): void {
            foreach ($experiment->events($prompt) as $event) {
                echo json_encode($event, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), "\n";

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
