<?php

use App\Http\Middleware\EnforceSessionTimeout;
use App\Http\Middleware\EnsureUserIsAdmin;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\ShareBotHealth;
use App\Http\Middleware\ShareReviewCount;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        then: function (): void {
            Route::middleware('throttle:health')->group(base_path('routes/health.php'));
            Route::middleware('throttle:portal')->group(base_path('routes/portal.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(
            at: ['127.0.0.1', '::1'],
            headers: Request::HEADER_X_FORWARDED_FOR
                | Request::HEADER_X_FORWARDED_HOST
                | Request::HEADER_X_FORWARDED_PORT
                | Request::HEADER_X_FORWARDED_PROTO
                | Request::HEADER_X_FORWARDED_PREFIX,
        );

        $middleware->append(SecurityHeaders::class);

        $middleware->web(append: [
            EnforceSessionTimeout::class,
            HandleInertiaRequests::class,
            ShareReviewCount::class,
            ShareBotHealth::class,
        ]);

        $middleware->alias([
            'admin' => EnsureUserIsAdmin::class,
        ]);

        $middleware->redirectGuestsTo(fn () => route('login'));
        $middleware->redirectUsersTo(fn () => route('beranda'));

        // Webhook Telegram diautentikasi lewat header secret token, bukan sesi/CSRF.
        $middleware->preventRequestForgery(except: ['telegram/webhook']);

        // Pemeriksaan kesehatan tetap dapat dijangkau saat mode pemeliharaan.
        $middleware->preventRequestsDuringMaintenance(except: ['/up']);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->respond(function (
            Response $response,
            Throwable $exception,
            Request $request,
        ): Response {
            return app(SecurityHeaders::class)->apply($request, $response);
        });
    })->create();
