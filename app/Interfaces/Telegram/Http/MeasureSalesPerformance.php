<?php

declare(strict_types=1);

namespace App\Interfaces\Telegram\Http;

use App\Interfaces\Telegram\Support\ReplyMenuLabels;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/** Opt-in, request-local Sales timings. Never retain update contents or identity. */
final class MeasureSalesPerformance
{
    private const COUNTER = 'denagate_sales.performance_counter';

    public function handle(Request $request, Closure $next): Response
    {
        if (config('telegram.sales.performance_enabled') !== true
            || ($request->input('callback_query.message.chat.type') ?? $request->input('message.chat.type')) !== 'private') {
            return $next($request);
        }

        $start = hrtime(true);
        $request->attributes->set(self::COUNTER, ['count' => 0, 'ms' => 0.0, 'processed' => false]);

        try {
            $response = $next($request);
        } finally {
            /** @var array{count: int, ms: float, processed: bool} $counter */
            $counter = $request->attributes->get(self::COUNTER);
            $request->attributes->remove(self::COUNTER);
        }

        // Only a newly processed, secret-verified update is a sample.
        if (! $counter['processed'] || ! $response->isSuccessful()) {
            return $response;
        }

        try {
            Log::info('denagate_sales.performance', [
                'area' => self::area($request),
                'server_ms' => round((hrtime(true) - $start) / 1_000_000, 2),
                'db_queries' => $counter['count'],
                'db_ms' => round($counter['ms'], 2),
            ]);
        } catch (Throwable) {
            // Diagnostics must not change the webhook response or retry a completed update.
        }

        return $response;
    }

    public static function markProcessed(Request $request): void
    {
        if ($request->attributes->has(self::COUNTER)) {
            /** @var array{count: int, ms: float, processed: bool} $counter */
            $counter = $request->attributes->get(self::COUNTER);
            $counter['processed'] = true;
            $request->attributes->set(self::COUNTER, $counter);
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

        /** @var array{count: int, ms: float, processed: bool} $counter */
        $counter = $request->attributes->get(self::COUNTER);
        $counter['count']++;
        $counter['ms'] += (float) $event->time;
        $request->attributes->set(self::COUNTER, $counter);
    }

    private static function area(Request $request): string
    {
        $callback = $request->input('callback_query.data');
        if (is_string($callback)) {
            // Match fixed route segments; never emit the callback itself or its arguments.
            $parts = explode(':', $callback, 4);
            $route = $parts[0].':'.($parts[1] ?? '');
            $action = $parts[2] ?? '';

            return match ($route) {
                'sales:home', 'menu:home' => 'home',
                'sales:wallet' => 'wallet',
                'sales:walletpay', 'sales:checkout', 'sales:payment' => 'checkout',
                'sales:buy', 'sales:catalog', 'menu:plan-catalog', 'catalog:list', 'catalog:detail' => 'catalog',
                'menu:builder', 'builder:list', 'builder:detail', 'builder:days', 'builder:customdays', 'builder:quote', 'builder:custom', 'builder:cancel' => 'builder',
                'sales:health' => 'service_health',
                'sales:report' => 'report',
                'sales:subs' => match ($action) {
                    'list' => 'services',
                    'search' => 'customer_search',
                    'renew' => 'renewal',
                    'similar', 'similar-buy' => 'catalog',
                    'label', 'phone' => 'customer_edit',
                    default => 'service_detail',
                },
                default => 'other_callback',
            };
        }

        $text = $request->input('message.text');
        if (! is_string($text)) {
            return 'other_message';
        }

        // Only known menu captions/commands are logged as fixed categories.
        return match (trim($text)) {
            '/start', '/menu', '/cancel', ReplyMenuLabels::HOME, '🏠 صفحه اصلی', '❌ انصراف' => 'home',
            '/buy', '/catalog', ReplyMenuLabels::SALES_BUY, ReplyMenuLabels::BUY, ReplyMenuLabels::CATALOG, '🛒 خرید سرویس', '🛒 انتخاب پلن' => 'catalog',
            '/subscriptions', ReplyMenuLabels::SALES_SUBSCRIPTIONS, ReplyMenuLabels::SUBSCRIPTIONS, '📦 اشتراک‌های من' => 'services',
            '/reports', ReplyMenuLabels::SALES_REPORTS, ReplyMenuLabels::PREVIOUS_SALES_REPORTS => 'report',
            '/builder', ReplyMenuLabels::BUILDER, ReplyMenuLabels::PREVIOUS_BUILDER, ReplyMenuLabels::LEGACY_BUILDER, ReplyMenuLabels::OLD_BUILDER_PANEL => 'builder',
            ReplyMenuLabels::SALES_WALLET, ReplyMenuLabels::WALLET, ReplyMenuLabels::LEGACY_WALLET, ReplyMenuLabels::OLD_WALLET_PANEL, '💰 کیف پول', '💼 کیف پول' => 'wallet',
            '/orders' => 'checkout',
            default => 'other_message',
        };
    }
}
