<?php

declare(strict_types=1);

namespace App\Modules\Identity\Application;

use App\Modules\Billing\Application\ReadAdminCashReceipts;
use App\Modules\Sales\Application\ReadAdminBusinessReport;
use App\Modules\Sales\Application\ReadCrmSales;
use App\Modules\Trial\Application\ReadCrmTrialEvidence;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Bounded, root-only CRM analytics over canonical recorded data. */
final readonly class ReadCrmAnalytics
{
    public function __construct(
        private AssertCatalogManagementAccess $access,
        private ReadCrmDirectory $directory,
        private ReadAdminBusinessReport $business,
        private ReadAdminCashReceipts $cash,
        private AssertBillingAccess $billingAccess,
        private ReadCrmSales $crmSales,
        private ReadCrmTrialEvidence $trials,
    ) {}

    /** @param  array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function handle(int $actorId, array $filters, bool $includeProductRanking = false, ?Carbon $asOf = null): array
    {
        $this->access->handle($actorId);
        $this->billingAccess->financeViewer($actorId);
        $asOf = $asOf?->copy()->timezone('Asia/Tehran') ?? Carbon::now('Asia/Tehran');
        $today = $asOf->copy()->startOfDay();
        $filters = Validator::make($filters, [
            'period' => ['required', Rule::in(['today', '7', '30', '90', 'all', 'custom'])],
            'from' => ['nullable', 'required_if:period,custom', 'date_format:Y-m-d', 'after_or_equal:1970-01-01', 'before_or_equal:'.$today->format('Y-m-d')],
            'until' => ['nullable', 'required_if:period,custom', 'date_format:Y-m-d', 'after_or_equal:from', 'before_or_equal:'.$today->format('Y-m-d')],
            'channel' => ['required', Rule::in(['all', 'direct', 'reseller', 'unknown'])],
            'reseller' => ['nullable', 'integer', 'min:1'],
        ])->validate();

        $resellerId = isset($filters['reseller']) ? (int) $filters['reseller'] : null;
        $channel = $filters['channel'];
        if ($resellerId !== null && (! in_array($channel, ['all', 'reseller'], true)
            || $this->directory->profileAccount($actorId, $resellerId, true) === null)) {
            throw ValidationException::withMessages(['reseller' => 'Invalid reseller filter.']);
        }

        $start = match ($filters['period']) {
            'today' => $today->copy(),
            '7', '30', '90' => $today->copy()->subDays((int) $filters['period'] - 1),
            'custom' => Carbon::parse($filters['from'], 'Asia/Tehran')->startOfDay(),
            default => Carbon::parse('1970-01-01', 'Asia/Tehran'),
        };
        $civilEnd = $filters['period'] === 'custom'
            ? Carbon::parse($filters['until'], 'Asia/Tehran')->startOfDay()->addDay()
            : $today->copy()->addDay();
        $end = $civilEnd->copy()->min($asOf->copy()->addSecond());
        $days = (int) $start->diffInDays($civilEnd);

        return DB::transaction(function () use ($actorId, $filters, $resellerId, $channel, $start, $end, $days, $includeProductRanking): array {
            $from = $start->copy()->utc();
            $until = $end->copy()->utc();
            $sales = DB::query()->fromSub($this->business->crmSettledRows($actorId, $from, $until), 'settled');
            $direct = $this->directory->commercialAccounts($actorId, false)->select('users.created_at')->selectRaw("'direct' as cohort");
            $resellers = $this->directory->commercialAccounts($actorId, true)->select('users.created_at')->selectRaw("'reseller' as cohort");
            $accounts = DB::query()->fromSub($direct->unionAll($resellers), 'commercial')
                ->where('created_at', '>=', $from)->where('created_at', '<', $until);

            $cashRows = null;
            try {
                $cashRows = DB::query()->fromSub($this->cash->incomingRowsBetween($actorId, $from, $until), 'cash');
            } catch (AuthorizationException) {
                // A denied financial read remains unknown, not zero.
            } catch (QueryException $exception) {
                Log::warning('CRM analytics cash source unavailable', [
                    'exception_class' => $exception::class,
                    'sql_state' => $exception->errorInfo[0] ?? null,
                ]);
            }

            // The all-time chart begins at the first recorded event, not at an
            // artificial epoch; its totals still include the entire report window.
            if ($filters['period'] === 'all') {
                $first = [(clone $sales)->min('settled_at'), (clone $accounts)->min('created_at')];
                if ($cashRows !== null) {
                    try {
                        $first[] = (clone $cashRows)->min('occurred_at');
                    } catch (QueryException $exception) {
                        $cashRows = null;
                        Log::warning('CRM analytics cash source unavailable', [
                            'exception_class' => $exception::class,
                            'sql_state' => $exception->errorInfo[0] ?? null,
                        ]);
                    }
                }
                $first = array_values(array_filter($first, 'is_string'));
                $start = $first === []
                    ? $end->copy()->subSecond()->startOfDay()
                    : Carbon::parse(min($first), 'UTC')->timezone('Asia/Tehran')->startOfDay()->max($start);
            }

            $buckets = $this->buckets($start, $end);
            [$salesCase, $salesBindings] = $this->bucketCase('settled_at', $buckets);
            [$accountCase, $accountBindings] = $this->bucketCase('created_at', $buckets);
            $globalTrend = (clone $sales)->selectRaw("$salesCase as bucket, COALESCE(SUM(amount_rials), 0) as revenue", $salesBindings)
                ->groupBy('bucket')->get()->keyBy('bucket');
            $registrations = (clone $accounts)->selectRaw("$accountCase as bucket,
                COUNT(CASE WHEN cohort = 'direct' THEN 1 END) as direct_count,
                COUNT(CASE WHEN cohort = 'reseller' THEN 1 END) as reseller_count", $accountBindings)
                ->groupBy('bucket')->get()->keyBy('bucket');

            $selected = $this->filterPurchases(clone $sales, $channel, $resellerId);
            $selectedTrend = (clone $selected)->selectRaw("$salesCase as bucket,
                COALESCE(SUM(amount_rials), 0) as revenue,
                COUNT(DISTINCT buyer_id) as buyers", $salesBindings)->groupBy('bucket')->get()->keyBy('bucket');
            $totals = (clone $selected)->selectRaw('COALESCE(SUM(amount_rials), 0) as revenue, COUNT(DISTINCT buyer_id) as buyers,
                COUNT(DISTINCT order_id) as orders_count, COUNT(DISTINCT CASE WHEN renewed = 1 THEN order_id END) as renewals')->first();

            $cashTrend = null;
            $priorCash = null;
            $previous = null;
            $previousSelected = null;
            $previousFrom = null;
            $previousUntil = null;
            if ($filters['period'] !== 'all') {
                $previousFrom = $start->copy()->subDays($days)->utc();
                $previousUntil = $end->copy()->subDays($days)->utc();
                $previous = $this->business->settledTotalsBetween($actorId, $previousFrom, $previousUntil)['revenueRials'];
                $previousSelected = $channel === 'all' && $resellerId === null
                    ? $previous
                    : (int) $this->filterPurchases(DB::query()->fromSub($this->business->crmSettledRows($actorId, $previousFrom, $previousUntil), 'settled'), $channel, $resellerId)->sum('amount_rials');
            }
            if ($cashRows !== null) {
                try {
                    [$cashCase, $cashBindings] = $this->bucketCase('occurred_at', $buckets);
                    $cashTrend = $cashRows->selectRaw("$cashCase as bucket, COALESCE(SUM(amount_rials), 0) as amount", $cashBindings)
                        ->groupBy('bucket')->get()->keyBy('bucket');
                    if ($previousFrom !== null) {
                        $priorCash = $this->cash->incomingTotalsBetween($actorId, $previousFrom, $previousUntil)['cashInRials'];
                    }
                } catch (AuthorizationException) {
                    // A denied financial read remains unknown, not zero.
                } catch (QueryException $exception) {
                    Log::warning('CRM analytics cash totals unavailable', [
                        'exception_class' => $exception::class,
                        'sql_state' => $exception->errorInfo[0] ?? null,
                    ]);
                }
            }

            $trend = [];
            foreach ($buckets as $index => $bucket) {
                $trend[] = [
                    'start' => $bucket['start']->format('Y-m-d'),
                    'end' => $bucket['end']->copy()->subSecond()->format('Y-m-d'),
                    'salesRials' => (int) ($globalTrend->get($index)->revenue ?? 0),
                    'cashRials' => $cashTrend === null ? null : (int) ($cashTrend->get($index)->amount ?? 0),
                    'selectedRials' => (int) ($selectedTrend->get($index)->revenue ?? 0),
                    'buyers' => (int) ($selectedTrend->get($index)->buyers ?? 0),
                    'directRegistrations' => (int) ($registrations->get($index)->direct_count ?? 0),
                    'resellerRegistrations' => (int) ($registrations->get($index)->reseller_count ?? 0),
                ];
            }

            $category = "CASE WHEN buyer_category IN ('direct', 'reseller') THEN buyer_category ELSE 'unknown' END";
            $groups = (clone $sales)->selectRaw("$category as channel, COALESCE(SUM(amount_rials), 0) as revenue")
                ->groupByRaw($category)->get()->keyBy('channel');
            $channels = [];
            foreach (['direct', 'reseller', 'unknown'] as $key) {
                $channels[$key] = (int) ($groups->get($key)->revenue ?? 0);
            }

            $top = (clone $sales)->where('buyer_category', 'reseller')
                ->joinSub($this->directory->commercialAccounts($actorId, true), 'accounts', 'accounts.id', '=', 'settled.buyer_id')
                ->select('accounts.id', 'accounts.name')
                ->selectRaw('SUM(amount_rials) as revenue')
                ->groupBy('accounts.id', 'accounts.name')->orderByDesc('revenue')->orderBy('accounts.id')->limit(10)->get();
            $productGroups = (clone $selected)->join('sales_orders as orders', 'orders.id', '=', 'settled.order_id')
                ->select('orders.product_slug', 'orders.product_name')
                ->selectRaw('COUNT(DISTINCT settled.order_id) as purchases')
                ->when($includeProductRanking, static fn (Builder $query) => $query->selectRaw('SUM(settled.amount_rials) as revenue'))
                ->groupBy('orders.product_slug', 'orders.product_name');
            $products = (clone $productGroups)->orderByDesc('purchases')
                ->orderBy('orders.product_slug')->orderBy('orders.product_name')->limit(10)->get();
            // The reversed tie-break keeps the two lists disjoint, even for tied counts.
            $bottomProducts = $includeProductRanking && $products->count() > 3
                ? (clone $productGroups)->orderBy('purchases')->orderByDesc('orders.product_slug')
                    ->orderByDesc('orders.product_name')->limit(min(3, $products->count() - 3))->get()
                : collect();

            $salesRials = array_sum(array_column($trend, 'salesRials'));
            $cashRials = $cashTrend === null ? null : array_sum(array_column($trend, 'cashRials'));
            $renewals = (int) ($totals->renewals ?? 0);
            $orders = (int) ($totals->orders_count ?? 0);
            $buyers = (int) ($totals->buyers ?? 0);
            $repeatBuyers = DB::query()->fromSub(
                (clone $selected)->select('buyer_id')->groupBy('buyer_id')->havingRaw('COUNT(DISTINCT order_id) >= 2'),
                'repeat_buyers',
            )->count();
            $conversion = $this->conversionMetrics($actorId, $from, $until);

            return [
                'trend' => $trend,
                'salesRials' => $salesRials,
                'cashRials' => $cashRials,
                'previousSalesRials' => $previous,
                'previousCashRials' => $priorCash,
                'previousSelectedRials' => $previousSelected,
                'selectedRials' => (int) ($totals->revenue ?? 0),
                'buyers' => $buyers,
                'newPurchases' => $orders - $renewals,
                'renewals' => $renewals,
                'averageOrderRials' => $orders === 0 ? null : (int) round((int) ($totals->revenue ?? 0) / $orders),
                'repeatBuyers' => $repeatBuyers,
                'repeatBuyerPercent' => $buyers === 0 ? null : $repeatBuyers / $buyers * 100.0,
                'conversion' => $conversion,
                'channels' => $channels,
                'top' => $top,
                'products' => $products,
                ...($includeProductRanking ? ['bottomProducts' => $bottomProducts] : []),
                'start' => $start->format('Y-m-d'),
                'end' => $end->copy()->subSecond()->format('Y-m-d'),
            ];
        });
    }

    /** Equal elapsed Tehran windows; bounded current-reseller rankings.
     * @return array<string, mixed>
     */
    public function resellerPerformance(int $actorId, string $period, ?Carbon $asOf = null): array
    {
        $this->access->handle($actorId);
        $this->billingAccess->financeViewer($actorId);
        if (! in_array($period, ['today', '7', '30', '90'], true)) {
            throw ValidationException::withMessages(['period' => 'Unsupported reseller period.']);
        }

        $asOf = $asOf?->copy()->timezone('Asia/Tehran') ?? Carbon::now('Asia/Tehran');
        $days = $period === 'today' ? 1 : (int) $period;
        $start = $asOf->copy()->startOfDay()->subDays($days - 1);
        $end = $asOf->copy()->addSecond()->min($asOf->copy()->startOfDay()->addDay());

        return DB::transaction(function () use ($actorId, $days, $start, $end, $asOf): array {
            $aggregate = function (Carbon $from, Carbon $until) use ($actorId): Builder {
                return DB::query()->fromSub($this->business->crmSettledRows($actorId, $from->copy()->utc(), $until->copy()->utc()), 'settled')
                    ->where('buyer_category', 'reseller')->select('buyer_id')
                    ->selectRaw('SUM(amount_rials) as revenue, COUNT(DISTINCT order_id) as orders_count,
                        COUNT(DISTINCT CASE WHEN renewed = 1 THEN order_id END) as renewals')
                    ->groupBy('buyer_id');
            };
            $previousStart = $start->copy()->subDays($days);
            $previousEnd = $end->copy()->subDays($days);
            $rows = DB::query()->fromSub($this->directory->commercialAccounts($actorId, true), 'accounts')
                ->leftJoinSub($aggregate($start, $end), 'recent', 'recent.buyer_id', '=', 'accounts.id')
                ->leftJoinSub($aggregate($previousStart, $previousEnd), 'previous', 'previous.buyer_id', '=', 'accounts.id')
                ->select('accounts.id', 'accounts.name')
                ->selectRaw('COALESCE(recent.revenue, 0) as revenue, COALESCE(previous.revenue, 0) as previous_revenue,
                    COALESCE(recent.orders_count, 0) as orders_count, COALESCE(recent.renewals, 0) as renewals,
                    COALESCE(recent.revenue, 0) - COALESCE(previous.revenue, 0) as delta');
            $map = static fn (object $row): array => [
                'label' => (string) $row->name,
                'revenueRials' => (int) $row->revenue,
                'previousRials' => (int) $row->previous_revenue,
                'orders' => (int) $row->orders_count,
                'renewals' => (int) $row->renewals,
                'growthPercent' => $row->previous_revenue > 0
                    ? round(100 * ((int) $row->revenue - (int) $row->previous_revenue) / (int) $row->previous_revenue, 1) : null,
            ];

            return [
                'generatedAt' => $asOf->format('Y-m-d H:i'),
                'window' => ['start' => $start->format('Y-m-d H:i:s'), 'until' => $end->format('Y-m-d H:i:s'),
                    'previousStart' => $previousStart->format('Y-m-d H:i:s'), 'previousUntil' => $previousEnd->format('Y-m-d H:i:s')],
                'top' => DB::query()->fromSub(clone $rows, 'ranked')->where('orders_count', '>', 0)
                    ->orderByDesc('revenue')->orderBy('id')->limit(2)->get()->map($map)->all(),
                'growth' => DB::query()->fromSub(clone $rows, 'ranked')->where('delta', '>', 0)
                    ->orderByDesc('delta')->orderBy('id')->limit(2)->get()->map($map)->all(),
                'decline' => DB::query()->fromSub(clone $rows, 'ranked')->where('delta', '<', 0)
                    ->orderBy('delta')->orderBy('id')->limit(2)->get()->map($map)->all(),
            ];
        });
    }

    /**
     * Current direct-account cohorts, independent of the selected purchase channel.
     * First recorded canonical purchase is measured across channels up to the report cutoff.
     *
     * @return array{registered:int,registeredConverted:int,registrationPercent:?float,trialEligible:int,trialConverted:int,trialPercent:?float,averageFirstPurchaseHours:?float}
     */
    private function conversionMetrics(int $actorId, Carbon $from, Carbon $until): array
    {
        $historyStart = $from->copy()->min(Carbon::parse('1970-01-01', 'UTC'));
        $firstPurchases = $this->crmSales->purchaseDates($actorId, $historyStart, $until);
        $activations = $this->trials->activationsBetween($actorId, $from, $until);
        $registered = 'accounts.created_at >= ? AND accounts.created_at < ?';
        $converted = "$registered AND purchases.first_purchase_at >= accounts.created_at";
        // Pre-existing buyers (including same-second evidence) are not trial conversion candidates.
        $eligibleTrial = 'trials.activated_at >= accounts.created_at AND (purchases.first_purchase_at IS NULL OR purchases.first_purchase_at > trials.activated_at)';
        $convertedTrial = "$eligibleTrial AND purchases.first_purchase_at IS NOT NULL";
        $elapsed = DB::connection()->getDriverName() === 'sqlite'
            ? "(strftime('%s', purchases.first_purchase_at) - strftime('%s', accounts.created_at)) / 3600.0"
            : 'TIMESTAMPDIFF(SECOND, accounts.created_at, purchases.first_purchase_at) / 3600.0';

        $row = DB::query()->fromSub($this->directory->commercialAccounts($actorId, false), 'accounts')
            ->leftJoinSub($firstPurchases, 'purchases', 'purchases.buyer_id', '=', 'accounts.id')
            ->leftJoinSub($activations, 'trials', 'trials.user_id', '=', 'accounts.id')
            ->where(static fn (Builder $query) => $query->whereBetween('accounts.created_at', [$from, $until])->orWhereNotNull('trials.activated_at'))
            ->selectRaw("COUNT(CASE WHEN $registered THEN 1 END) as registered,
                COUNT(CASE WHEN $converted THEN 1 END) as registered_converted,
                COUNT(CASE WHEN $eligibleTrial THEN 1 END) as trial_eligible,
                COUNT(CASE WHEN $convertedTrial THEN 1 END) as trial_converted,
                AVG(CASE WHEN $converted THEN $elapsed END) as average_hours",
                [$from, $until, $from, $until, $from, $until])
            ->first();

        $registrationCount = (int) ($row->registered ?? 0);
        $registrationConverted = (int) ($row->registered_converted ?? 0);
        $trialEligible = (int) ($row->trial_eligible ?? 0);
        $trialConverted = (int) ($row->trial_converted ?? 0);

        return [
            'registered' => $registrationCount,
            'registeredConverted' => $registrationConverted,
            'registrationPercent' => $registrationCount === 0 ? null : $registrationConverted / $registrationCount * 100.0,
            'trialEligible' => $trialEligible,
            'trialConverted' => $trialConverted,
            'trialPercent' => $trialEligible === 0 ? null : $trialConverted / $trialEligible * 100.0,
            'averageFirstPurchaseHours' => isset($row->average_hours) ? (float) $row->average_hours : null,
        ];
    }

    private function filterPurchases(Builder $query, string $channel, ?int $resellerId): Builder
    {
        if ($channel === 'unknown') {
            $query->where(static fn (Builder $nested) => $nested->whereNull('settled.buyer_category')->orWhereNotIn('settled.buyer_category', ['direct', 'reseller']));
        } elseif ($channel !== 'all') {
            $query->where('settled.buyer_category', $channel);
        }
        if ($resellerId !== null) {
            $query->where('settled.buyer_category', 'reseller')->where('settled.buyer_id', $resellerId);
        }

        return $query;
    }

    /** @return list<array{start:Carbon,end:Carbon}> */
    private function buckets(Carbon $start, Carbon $end): array
    {
        $days = (int) ceil($start->diffInDays($end));
        $months = max(1, (int) ceil($start->diffInMonths($end)));
        $monthStep = max(1, (int) ceil($months / 59));
        $buckets = [];
        for ($cursor = $start->copy(); $cursor->lessThan($end); $cursor = $next) {
            $next = match (true) {
                $days <= 60 => $cursor->copy()->addDay(),
                $days <= 420 => $cursor->copy()->addWeek(),
                default => $cursor->copy()->addMonthsNoOverflow($monthStep),
            };
            $next = count($buckets) === 59 ? $end->copy() : $next->min($end);
            $buckets[] = ['start' => $cursor->copy(), 'end' => $next->copy()];
        }

        return $buckets;
    }

    /** @param  list<array{start:Carbon,end:Carbon}> $buckets
     * @return array{string,list<Carbon>}
     */
    private function bucketCase(string $column, array $buckets): array
    {
        $last = count($buckets) - 1;
        if ($last <= 0) {
            // A CASE expression avoids positional GROUP BY of the constant.
            return ['CASE WHEN 1 = 1 THEN 0 ELSE 0 END', []];
        }
        $sql = 'CASE';
        $bindings = [];
        foreach ($buckets as $index => $bucket) {
            if ($index === $last) {
                break;
            }
            $sql .= " WHEN $column < ? THEN $index";
            $bindings[] = $bucket['end']->copy()->utc();
        }

        return [$sql." ELSE $last END", $bindings];
    }
}
