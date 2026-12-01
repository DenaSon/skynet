<?php

declare(strict_types=1);

namespace App\Interfaces\Telegram\Http;

use App\Interfaces\Telegram\Support\ReplyMenuLabels;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Opt-in timings for claimed Sales updates; no identity, SQL or payload logging. */
final class MeasureSalesPerformance
{
    private const COUNTER = 'denagate_sales.performance_counter';

    public static function start(Request $request): void
    {
        if (config('telegram.sales.performance_enabled') === true) {
            $request->attributes->set(self::COUNTER, ['start' => hrtime(true), 'count' => 0, 'ms' => 0.0]);
        }
    }

    public static function finish(Request $request, bool $completed): void
    {
        if (! $request->attributes->has(self::COUNTER)) {
            return;
        }

        /** @var array{start: int|float, count: int, ms: float} $counter */
        $counter = $request->attributes->get(self::COUNTER);
        $request->attributes->remove(self::COUNTER);

        try {
            Log::info('denagate_sales.performance', [
                'area' => self::area($request),
                'outcome' => $completed ? 'processed' : 'failed',
                'server_ms' => round((hrtime(true) - $counter['start']) / 1_000_000, 2),
                'db_queries' => $counter['count'],
                'db_ms' => round($counter['ms'], 2),
            ]);
        } catch (Throwable) {
            // Diagnostics must not change the business result or receipt state.
        }
    }

    public static function recordQuery(QueryExecuted $event): void
    {
        if (! app()->bound('request')) {
            return;
        }

        $request = app('request');
        if (! $request->attributes->has(self::COUNTER)) {
            return;
        }

        /** @var array{start: int|float, count: int, ms: float} $counter */
        $counter = $request->attributes->get(self::COUNTER);
        $counter['count']++;
        $counter['ms'] += (float) $event->time;
        $request->attributes->set(self::COUNTER, $counter);
    }

    private static function area(Request $request): string
    {
        $callback = $request->input('callback_query.data');
        if (is_string($callback)) {
            return match (true) {
                str_starts_with($callback, 'sales:subs:search:') => 'customer_search',
                str_starts_with($callback, 'sales:subs:renew:') => 'renewal',
                str_starts_with($callback, 'sales:subs:') => 'services',
                str_starts_with($callback, 'sales:health:') => 'service_health',
                str_starts_with($callback, 'sales:report:') => 'reports',
                str_starts_with($callback, 'sales:walletpay:') => 'payment',
                str_starts_with($callback, 'sales:wallet:topup') => 'topup',
                $callback === 'sales:wallet', $callback === 'sales:wallet:simple' => 'wallet',
                str_starts_with($callback, 'sales:checkout:'), str_starts_with($callback, 'sales:payment:') => 'checkout',
                str_starts_with($callback, 'builder:'), $callback === 'menu:builder' => 'builder',
                str_starts_with($callback, 'catalog:'), str_starts_with($callback, 'sales:catalog:'), str_starts_with($callback, 'sales:buy'), $callback === 'menu:plan-catalog' => 'catalog',
                $callback === 'sales:home', str_starts_with($callback, 'sales:home:'), $callback === 'menu:home' => 'home',
                default => 'other_callback',
            };
        }

        return match ($request->input('message.text')) {
            ReplyMenuLabels::SALES_WALLET, ReplyMenuLabels::WALLET, ReplyMenuLabels::OLD_WALLET_PANEL, ReplyMenuLabels::LEGACY_WALLET => 'wallet',
            ReplyMenuLabels::SALES_SUBSCRIPTIONS, ReplyMenuLabels::SUBSCRIPTIONS, '/subscriptions' => 'services',
            ReplyMenuLabels::SALES_REPORTS, ReplyMenuLabels::PREVIOUS_SALES_REPORTS, '/reports' => 'reports',
            ReplyMenuLabels::BUILDER, ReplyMenuLabels::PREVIOUS_BUILDER, ReplyMenuLabels::OLD_BUILDER_PANEL, ReplyMenuLabels::LEGACY_BUILDER, '/builder' => 'builder',
            ReplyMenuLabels::SALES_BUY, ReplyMenuLabels::BUY, ReplyMenuLabels::CATALOG, '/buy', '/catalog' => 'catalog',
            ReplyMenuLabels::HOME, '/start', '/menu' => 'home',
            default => 'other_update',
        };
    }
}
