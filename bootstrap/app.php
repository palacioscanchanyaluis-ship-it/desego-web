<?php

use App\Http\Middleware\CorrelacionApi;
use App\Http\Middleware\DesegoHeaders;
use App\Services\Compartido\ApiRespuesta;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            Route::middleware(['api', CorrelacionApi::class])->prefix('api/v1')->group(base_path('routes/api_v1.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {

        // Configuración HTTPS exclusiva para Render.
        if (getenv('RENDER') === 'true') {
            $middleware->trustProxies(
                at: '*',
                headers: Request::HEADER_X_FORWARDED_PROTO
            );
        }

        $middleware->validateCsrfTokens(except: [
            'api/v1/*',
            'api/mobile/dining/tts',
            'dining/payments/*/return',
            'pagos/niubiz/*/retorno',
            'reservas/pagos/niubiz/*/return',
        ]);
        $middleware->web(append: [
            AddLinkHeadersForPreloadedAssets::class,
            DesegoHeaders::class,
            CorrelacionApi::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request): bool => $request->is('api/*') || $request->expectsJson(),
        );
        $exceptions->render(function (ValidationException $excepcion, Request $request) {
            if (! $request->is('api/v1/*')) {
                return null;
            }

            return ApiRespuesta::error(422, 'validacion_fallida', $excepcion->getMessage(), $excepcion->errors());
        });
        $exceptions->render(function (AuthenticationException $excepcion, Request $request) {
            if (! $request->is('api/v1/*')) {
                return null;
            }

            return ApiRespuesta::error(401, 'no_autenticado', 'Debes iniciar sesión para continuar.');
        });
        $exceptions->render(function (ThrottleRequestsException $excepcion, Request $request) {
            if (! $request->is('api/v1/*')) {
                return null;
            }

            return ApiRespuesta::error(429, 'limite_excedido', 'Demasiadas solicitudes. Intenta nuevamente en unos segundos.');
        });
        $exceptions->render(function (HttpExceptionInterface $excepcion, Request $request) {
            if (! $request->is('api/v1/*')) {
                return null;
            }
            $estado = $excepcion->getStatusCode();
            $codigo = match ($estado) {
                400 => 'peticion_malformada',
                401 => 'no_autenticado',
                403 => 'no_autorizado',
                404 => 'no_encontrado',
                409 => 'conflicto_estado',
                429 => 'limite_excedido',
                default => 'error_servidor',
            };
            $mensaje = $excepcion->getMessage() !== '' ? $excepcion->getMessage() : match ($estado) {
                401 => 'Debes iniciar sesión para continuar.',
                403 => 'No tienes permiso para realizar esta operación.',
                404 => 'El recurso solicitado no existe o no está disponible.',
                409 => 'La operación entra en conflicto con el estado actual del recurso.',
                default => 'No se pudo completar la operación.',
            };

            return ApiRespuesta::error($estado, $codigo, $mensaje);
        });
    })->create();