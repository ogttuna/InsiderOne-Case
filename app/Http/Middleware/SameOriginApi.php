<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Only the app's own pages may change anything through the API (DECISIONS.md §16). There is no sign-in, so this is
 * what stops another site, opened in the same browser, from saving or approving a campaign:
 *
 * - The request must be addressed to a trusted host (`config('app.trusted_origins')`), which defeats DNS
 *   rebinding: a hostile name pointed at 127.0.0.1 still sends its own name as Host.
 * - A state-changing request must not come from another origin: browsers send `Sec-Fetch-Site` and `Origin`, and
 *   a cross-origin one is refused. Clients that send neither (curl, tests) are not browsers and cannot carry a
 *   visitor's request.
 * - Its body must be JSON. A plain HTML form cannot send JSON, and a cross-origin `fetch` with a JSON body needs a
 *   CORS preflight, which this app never grants.
 */
class SameOriginApi
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        /** @var list<string> $origins */
        $origins = config('app.trusted_origins');
        $hosts = array_map(fn (string $origin): string => (string) parse_url($origin, PHP_URL_HOST)
            .(parse_url($origin, PHP_URL_PORT) !== null ? ':'.parse_url($origin, PHP_URL_PORT) : ''), $origins);

        if (! in_array($request->getHttpHost(), $hosts, true)) {
            return self::refuse(403, 'untrusted_host', 'Bu adres üzerinden API kullanılamaz.');
        }

        if ($request->isMethodSafe()) {
            return $next($request);
        }

        $site = $request->headers->get('Sec-Fetch-Site');
        $origin = $request->headers->get('Origin');

        if (($site !== null && ! in_array($site, ['same-origin', 'none'], true))
            || ($origin !== null && ! in_array($origin, $origins, true))) {
            return self::refuse(403, 'cross_origin', 'Başka bir siteden gelen istek reddedildi.');
        }

        if (! $request->isJson()) {
            return self::refuse(415, 'json_required', 'İstek gövdesi JSON olmalı (Content-Type: application/json).');
        }

        return $next($request);
    }

    private static function refuse(int $status, string $code, string $message): JsonResponse
    {
        return response()->json(['message' => $message, 'code' => $code], $status);
    }
}
