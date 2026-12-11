<?php

declare(strict_types=1);

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: fn () => require __DIR__.'/../routes/integrations.php',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->replace(Illuminate\Http\Middleware\TrustProxies::class, App\Modules\Security\ConfiguredProxies::class);
        $middleware->append(App\Modules\Security\ProductionGuard::class);
        $middleware->append(App\Modules\Admin\OperationsSignals::class);
        $middleware->web(append: [App\Modules\Security\SecurityHeaders::class, App\Modules\Manual\ManualReportGuard::class]);
        $middleware->alias([
            'owner' => App\Modules\Admin\Http\Middleware\RequireOwner::class,
            'owner.mfa' => App\Modules\Admin\Http\Middleware\RequireMfa::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $protected = static fn (Request $request): bool => $request->is('report/*', 'overeni/*', 'soukromi', 'soukromi/*', 'admin/*', 'api/integrations/*');
        $exceptions->dontFlash(['email', 'password', 'password_confirmation', 'token', 'recovery_code', 'mfa_code', 'api_key', 'client_summary']);
        $exceptions->report(function (Throwable $exception) use ($protected): ?bool {
            if ($protected(request())) {
                Illuminate\Support\Facades\Log::warning('protected_request_error', [
                    'correlation_id' => (string) Illuminate\Support\Str::uuid(), 'error_type' => class_basename($exception),
                ]);
                return false;
            }
            return null;
        });
        $exceptions->render(function (Throwable $exception, Request $request) use ($protected) {
            if ($protected($request) && !$exception instanceof Symfony\Component\HttpKernel\Exception\HttpExceptionInterface
                && !$exception instanceof Illuminate\Validation\ValidationException && !$exception instanceof Illuminate\Auth\AuthenticationException) {
                return response()->view('errors.500', [], 500);
            }
            return null;
        });
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
