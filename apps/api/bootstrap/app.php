<?php

use App\Http\Controllers\ReadinessController;
use App\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            Route::get('/ready', ReadinessController::class);
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->statefulApi();
        $middleware->trimStrings(except: ['theme_settings.accent', 'qr_settings.foreground', 'qr_settings.background']);
        $middleware->redirectGuestsTo(fn (Request $request): ?string => $request->is('api/*') ? null : route('login'));
        $middleware->web(replace: [
            Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class => PreventRequestForgery::class,
        ]);
        $middleware->trustProxies(headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO | Request::HEADER_X_FORWARDED_PORT);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->respond(function (Response $response): Response {
            $walletIssue = request()->is('api/v1/cards/*/wallet/apple');
            if ($walletIssue && in_array('text/html', request()->getAcceptableContentTypes(), true) && ! request()->expectsJson()) {
                $status = $response->getStatusCode();
                $headers = ['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex'];
                $retryAfter = $response->headers->get('Retry-After');
                if ($retryAfter !== null) {
                    $headers['Retry-After'] = $retryAfter;
                }

                return response()->view('wallet-error', [
                    'status' => $status,
                    'frontend' => rtrim(config('app.frontend_url'), '/'),
                ], $status, $headers);
            }

            $cardList = request()->isMethodSafe() && request()->is('api/v1/cards');
            if (request()->is('api/v1/me/billing', 'api/v1/billing/portal', 'api/v1/billing/stripe/webhook') || $walletIssue || $cardList || request()->is('forgot-password', 'reset-password', 'email/*', 'api/v1/me/entitlements', 'api/v1/me/retention-selections', 'api/v1/cards/swap', 'api/v1/cards/*/analytics', 'api/v1/cards/*/archive', 'api/v1/wallet/*', 'api/v1/public/cards/*', 'api/v1/public/wallet/qr', 'api/v1/public/wallet/qr/*')) {
                $response->headers->set('Cache-Control', 'private, no-store');
            }

            return $response;
        });
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
