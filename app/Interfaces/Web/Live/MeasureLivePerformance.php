<?php

declare(strict_types=1);

namespace App\Interfaces\Web\Live;

use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Opt-in timing only. Never retain SQL, bindings, request/response contents or identity.
 */
final class MeasureLivePerformance
{
    private const COUNTER = 'denagate_live.performance_counter';

    private const ACTIONS = [
        'showSection',
        'getNetworkStatus',
        'selectReportDays',
        'searchServices',
        'clearServiceSearch',
        'nextServices',
        'firstServices',
        'checkServiceExpiries',
        'openService',
        'backToServices',
        'refreshServiceUsage',
        'prepareServiceStatus',
        'confirmServiceStatus',
        'cancelServiceStatus',
        'revealServiceConnection',
        'hideServiceConnection',
        'editServiceLabel',
        'saveServiceLabel',
        'cancelServiceLabel',
        'previewServiceRenewal',
        'createServiceRenewal',
        'prepareRenewalPayment',
        'confirmRenewalPayment',
        'cancelRenewal',
        'nextRecentOrders',
        'previousRecentOrders',
        'buySimilarService',
        'selectPlan',
        'chooseBuilderVolume',
        'chooseBuilderDays',
        'backToBuilderVolume',
        'backToBuilderDays',
        'previewQuote',
        'confirmOrder',
        'openOrder',
        'refreshOrderStatus',
        'prepareWalletPayment',
        'confirmWalletPayment',
        'cancelWalletPayment',
        'backToPlans',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $dashboard = $request->isMethod('GET') && $request->is('dashboard');
        $update = $request->isMethod('POST') && $request->hasHeader('X-Livewire')
            && $request->is('livewire-*/update', 'livewire/update');

        if (config('denagate_live.performance_enabled') !== true
            || config('denagate_live.enabled') !== true
            || $request->getHost() !== config('denagate_live.host')
            || (! $dashboard && ! $update)) {
            return $next($request);
        }

        $start = hrtime(true);
        $request->attributes->set(self::COUNTER, ['count' => 0, 'ms' => 0.0]);

        try {
            $response = $next($request);
        } finally {
            /** @var array{count: int, ms: float} $counter */
            $counter = $request->attributes->get(self::COUNTER);
            $request->attributes->remove(self::COUNTER);
        }

        // Do not log anonymous/denied requests. Existing authorization is untouched.
        if (! $response->isSuccessful() || ! $request->hasSession()
            || ! is_int($request->session()->get('denagate_live.user_id'))) {
            return $response;
        }

        try {
            $duration = round((hrtime(true) - $start) / 1_000_000, 2);
            $trace = Str::random(16);
            $incoming = $request->getContent();
            $outgoing = $response->getContent();

            Log::info('denagate_live.performance', [
                'trace' => $trace,
                'kind' => $dashboard ? 'dashboard' : 'update',
                'requested_actions' => $update ? self::actions($request) : [],
                'server_ms' => $duration,
                'db_queries' => $counter['count'],
                'db_ms' => round($counter['ms'], 2),
                'request_bytes' => is_string($incoming) ? strlen($incoming) : null,
                'response_bytes' => is_string($outgoing) ? strlen($outgoing) : null,
            ]);

            $response->headers->set('Server-Timing', 'live;dur='.$duration, false);
            $response->headers->set('X-DenaGate-Perf-Id', $trace);
        } catch (Throwable) {
            // Diagnostics must never change the success or failure of a business operation.
        }

        return $response;
    }

    public static function recordQuery(QueryExecuted $event): void
    {
        if (! app()->bound('request')) {
            return;
        }

        $request = app('request');
        if (! $request instanceof Request || ! $request->attributes->has(self::COUNTER)) {
            return;
        }

        /** @var array{count: int, ms: float} $counter */
        $counter = $request->attributes->get(self::COUNTER);
        $counter['count']++;
        $counter['ms'] += (float) $event->time;
        $request->attributes->set(self::COUNTER, $counter);
    }

    /** @return list<string> */
    private static function actions(Request $request): array
    {
        $components = $request->input('components');
        if (! is_array($components)) {
            return [];
        }

        $actions = [];
        foreach (array_slice($components, 0, 4) as $component) {
            if (! is_array($component) || ! is_array($component['calls'] ?? null)) {
                continue;
            }

            foreach (array_slice($component['calls'], 0, 8) as $call) {
                if (! is_array($call)) {
                    continue;
                }

                $method = $call['method'] ?? null;
                if (! is_string($method) || ! in_array($method, self::ACTIONS, true)) {
                    $actions[] = 'other';

                    continue;
                }

                $params = $call['params'] ?? [];
                if ($method === 'showSection' && is_array($params)
                    && in_array($params[0] ?? null, ['overview', 'services', 'credit', 'reports', 'shop'], true)) {
                    $method .= ':'.$params[0];
                }

                $actions[] = $method;
            }
        }

        return array_values(array_unique($actions));
    }
}
