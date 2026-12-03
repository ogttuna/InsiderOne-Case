<?php

use App\Http\Middleware\SameOriginApi;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prependToGroup('api', SameOriginApi::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // The API's own errors carry readable Turkish messages; these are the framework's (Ö-28, DECISIONS.md §22).
        // Validation errors and refusals with their own answer (CampaignRejected) keep theirs.
        $exceptions->render(function (Throwable $exception, Request $request): ?JsonResponse {
            if (! $request->is('api/*') || $exception instanceof ValidationException) {
                return null;
            }

            $status = $exception instanceof HttpExceptionInterface ? $exception->getStatusCode() : 500;
            [$code, $message] = match (true) {
                $status === 404 => ['not_found', 'Aranan kayıt bulunamadı.'],
                $status === 405 => ['method_not_allowed', 'Bu adres bu istek türünü kabul etmiyor.'],
                $status === 429 => ['too_many_requests', 'Çok fazla istek gönderildi; biraz bekleyip yeniden deneyin.'],
                $status >= 500 => ['server_error', 'Sunucuda beklenmeyen bir hata oluştu. İşlemin sonucu belli değilse sayfayı yenileyip kontrol edin.'],
                default => [null, null],
            };

            if ($message === null) {
                return null;
            }

            // The framework's own message (often English, sometimes internal) only while debugging.
            $debug = config('app.debug') ? ['detail' => $exception->getMessage()] : [];

            return response()->json(['message' => $message, 'code' => $code, ...$debug], $status);
        });
    })->create();
