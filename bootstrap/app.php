<?php

use App\Interfaces\Web\CRM\EnsureCrmScheme;
use App\Interfaces\Web\Live\MeasureLivePerformance;
use App\Modules\Identity\Presentation\Middleware\EnsureActiveUser;
use App\Support\CriticalOperationLog;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Apply HTTPS and secure-session policy only to the dedicated CRM host.
        $middleware->prependToGroup('web', EnsureCrmScheme::class);
        $middleware->prependToGroup('web', MeasureLivePerformance::class);
        $middleware->alias(['identity.active' => EnsureActiveUser::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash('cf-turnstile-response');
        $exceptions->report(static fn (Throwable $exception) => CriticalOperationLog::reported($exception) ? false : null);

        $exceptions->respond(function (Response $response): Response {
            $request = request();

            if (strcasecmp($request->getHost(), (string) config('denagate_crm.host')) === 0) {
                $response->headers->set('X-Robots-Tag', 'noindex, nofollow, noarchive, nosnippet');
            }

            $status = $response->getStatusCode();
            if ($request->getHost() !== config('denagate_live.host')
                || config('denagate_live.enabled') !== true
                || ! in_array($status, [401, 403, 419, 422, 429, 503], true)) {
                return $response;
            }

            $headers = [
                'Cache-Control' => 'no-store, private',
                'Referrer-Policy' => 'no-referrer',
                'X-Content-Type-Options' => 'nosniff',
            ];
            if ($response->headers->has('Retry-After')) {
                $headers['Retry-After'] = (string) $response->headers->get('Retry-After');
            }
            if ($request->expectsJson() || $request->hasHeader('X-Livewire')) {
                return response()->json(['message' => 'امکان ادامه نیست. پنل را دوباره از بات فروش باز کنید.'], $status, $headers);
            }

            return response()->view('live.recovery', ['statusCode' => $status], $status, $headers);
        });

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
