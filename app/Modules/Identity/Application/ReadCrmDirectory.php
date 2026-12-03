<?php

declare(strict_types=1);

namespace App\Modules\Identity\Application;

use App\Modules\Billing\Application\ReadAdminCashReceipts;
use App\Modules\Billing\Application\ReadAdminWalletSummary;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Provisioning\Application\ReadCrmLocalServices;
use App\Modules\Provisioning\Application\ReadCrmProviderServices;
use App\Modules\Sales\Application\ReadAdminBusinessReport;
use App\Modules\Sales\Application\ReadCrmSales;
use App\Modules\Trial\Application\ReadCrmTrialEvidence;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** CRM-01B: root-only composition of existing identity and Sales read models. */
final readonly class ReadCrmDirectory
{
    public const int EXPORT_LIMIT = 2000;

    // Fixed shortcuts; criteria are also used verbatim for the directory and its exports.
    private const array OPPORTUNITIES = [
        'renewal' => ['period' => 'all', 'purchase' => 'all', 'advancedConditions' => [['field' => 'rw_days_left', 'operator' => 'lte', 'value' => '3']]],
        'low_volume' => ['period' => 'all', 'purchase' => 'all', 'advancedConditions' => [['field' => 'rw_remaining_mb', 'operator' => 'lt', 'value' => '1024']]],
        'trial_conversion' => ['period' => 'all', 'purchase' => 'no', 'advancedConditions' => [['field' => 'trial_state', 'operator' => 'eq', 'value' => 'ended']]],
        'expired' => ['period' => 'all', 'purchase' => 'yes', 'advancedConditions' => [['field' => 'rw_has_active', 'operator' => 'eq', 'value' => '0']]],
        'pending_purchase' => ['period' => 'all', 'purchase' => 'all', 'advancedConditions' => [['field' => 'pending_order', 'operator' => 'eq', 'value' => '1']]],
        'new_customer' => ['period' => 'all', 'purchase' => 'no', 'advancedConditions' => []],
        'inactive' => ['period' => 'all', 'purchase' => 'all', 'advancedConditions' => [['field' => 'last_seen_days', 'operator' => 'gte', 'value' => '30']]],
        'unused_wallet' => ['period' => '30', 'purchase' => 'all', 'advancedConditions' => [
            ['field' => 'wallet', 'operator' => 'gt', 'value' => '0'],
            ['field' => 'orders', 'operator' => 'eq', 'value' => '0'],
        ]],
    ];

    // All four shortcuts use the existing complete-cohort performance evidence.
    private const array RESELLER_OPPORTUNITIES = [
        'low_activity' => ['period' => 'all', 'purchase' => 'all', 'advancedConditions' => [['field' => 'performance_purchases', 'operator' => 'lte', 'value' => '1']]],
        'sales_decline' => ['period' => 'all', 'purchase' => 'all', 'advancedConditions' => [['field' => 'growth_percent', 'operator' => 'lte', 'value' => '-30']]],
        'sales_growth' => ['period' => 'all', 'purchase' => 'all', 'advancedConditions' => [['field' => 'growth_percent', 'operator' => 'gte', 'value' => '30']]],
        'new_reseller' => ['period' => 'all', 'purchase' => 'all', 'advancedConditions' => [['field' => 'performance_state', 'operator' => 'eq', 'value' => 'evaluating']]],
    ];

    private const array DATE_FIELDS = ['last_seen', 'first_purchase', 'last_purchase', 'registered_date', 'trial_activated_date', 'trial_ended_date'];

    private const array TRIAL_FIELDS = ['trial_state', 'trial_end_reason', 'trial_activated_date', 'trial_ended_date', 'trial_ended_days'];

    private const array RESELLER_FIELDS = ['active', 'orders', 'transactions', 'revenue', 'wallet', 'wallet_known', 'first_purchase', 'last_purchase', 'purchased_gb', 'average_purchase', 'last_purchase_days', 'registered_date', 'service_count', 'service_active_count', 'service_review_count', 'phones', 'name_only', 'purchased_phones', 'purchased_name_only', 'sales_rank', 'performance_rank', 'performance_tier', 'performance_state', 'growth_percent', 'performance_purchases', ...ReadCrmProviderServices::SERVICE_FIELDS];

    private const array PERFORMANCE_FIELDS = ['performance_rank', 'performance_tier', 'performance_state', 'growth_percent', 'performance_purchases'];

    private const array CUSTOMER_SEGMENTS = ['valuable', 'loyal', 'new_customer', 'trial_only', 'wallet_positive', 'at_risk', 'old_interaction', 'unknown_interaction'];

    public function __construct(
        private AssertCatalogManagementAccess $access,
        private ReadCrmSales $sales,
        private ReadAdminBusinessReport $business,
        private ReadAdminCashReceipts $cashReceipts,
        private ReadAdminWalletSummary $wallets,
        private ReadCrmTrialEvidence $trials,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function handle(int $actorId, string $section, array $filters, bool $showOpportunities = false): array
    {
        return $this->read($actorId, $section, $filters, 50, $showOpportunities);
    }

    /** @return array{period:string,purchase:string,advancedConditions:list<array{field:string,operator:string,value:string}>,registeredFrom?:string,registeredUntil?:string} */
    public function opportunityCriteria(int $actorId, string $key, string $section = 'customers'): array
    {
        $this->access->handle($actorId);

        return match ($section) {
            'customers' => self::opportunityCriteriaForDay($key, Carbon::now('Asia/Tehran')->startOfDay()),
            'resellers' => self::RESELLER_OPPORTUNITIES[$key] ?? throw ValidationException::withMessages(['opportunity' => 'فرصت انتخاب‌شده معتبر نیست.']),
            default => throw ValidationException::withMessages(['opportunity' => 'فرصت انتخاب‌شده معتبر نیست.']),
        };
    }

    /** @return array{period:string,purchase:string,advancedConditions:list<array{field:string,operator:string,value:string}>,registeredFrom?:string,registeredUntil?:string} */
    private static function opportunityCriteriaForDay(string $key, Carbon $today): array
    {
        $criteria = self::OPPORTUNITIES[$key] ?? throw ValidationException::withMessages(['opportunity' => 'فرصت انتخاب‌شده معتبر نیست.']);

        if ($key === 'new_customer') {
            $criteria['registeredFrom'] = $today->copy()->subDays(6)->toDateString();
            $criteria['registeredUntil'] = $today->toDateString();
        }

        return $criteria;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, \stdClass>
     */
    public function exportRows(int $actorId, string $section, array $filters): LengthAwarePaginator
    {
        $this->access->handle($actorId);
        if (! in_array($section, ['customers', 'resellers', 'contacts'], true)) {
            throw ValidationException::withMessages(['export' => 'این گزارش قابل دریافت نیست.']);
        }
        $rows = $this->read($actorId, $section, [...$filters, 'page' => 1], self::EXPORT_LIMIT + 1)['rows'];
        if ($rows->total() > self::EXPORT_LIMIT || count($rows->items()) > self::EXPORT_LIMIT) {
            throw ValidationException::withMessages(['export' => 'تعداد نتایج بیش از ۲۰۰۰ است؛ فیلترها را محدودتر کنید.']);
        }

        return $rows;
    }

    /**
     * @param  list<int>  $userIds
     * @return array<int, array<string, mixed>>
     */
    public function customerExportEvidence(int $actorId, array $userIds): array
    {
        $this->access->handle($actorId);
        $userIds = array_values(array_unique(array_filter(array_map('intval', $userIds), static fn (int $id): bool => $id > 0)));
        if ($userIds === []) {
            return [];
        }
        $userIds = $this->accounts(false)->whereIn('users.id', $userIds)->pluck('users.id')
            ->map(static fn (mixed $id): int => (int) $id)->all();
        if ($userIds === []) {
            return [];
        }

        $trials = $this->trials->forUsers($actorId, $userIds);
        $contacts = DB::table('telegram_bot_contacts')->where('bot_key', 'sales')->whereIn('user_id', $userIds)
            ->get(['user_id', 'last_seen_at'])->keyBy('user_id');
        $currentStatuses = ReadCrmInteractions::currentContactQuery()
            ->whereIn('telegram_bot_contacts.user_id', $userIds)
            ->pluck('telegram_bot_contacts.delivery_status', 'telegram_bot_contacts.user_id');

        $interactionKnown = ReadCrmInteractions::hasRecordedEvidence();
        $interactionFirstObserved = null;
        $interactions = collect();
        if ($interactionKnown) {
            $interactionFirstObserved = DB::table('sales_bot_interactions')->min('recorded_at');
            $interactions = DB::table('sales_bot_interactions')->whereIn('user_id', $userIds)
                ->selectRaw('user_id, COUNT(*) as recorded_count, MIN(recorded_at) as first_recorded_at, MAX(recorded_at) as last_recorded_at')
                ->groupBy('user_id')->get()->keyBy('user_id');
        }

        $result = [];
        foreach ($userIds as $userId) {
            $trial = $trials[$userId];
            $contact = $contacts->get($userId);
            $status = $currentStatuses->get($userId);
            $interaction = $interactions->get($userId);

            $result[$userId] = [
                'trial_state' => $trial['state'],
                'trial_activated_at_utc' => $trial['activatedAt'],
                'trial_ended_at_utc' => $trial['endedAt'],
                'trial_end_reason' => $trial['endReason'],
                'sales_bot_status' => in_array($status, ['reachable', 'blocked'], true) ? (string) $status : 'unknown',
                'sales_bot_last_seen_at_utc' => isset($contact->last_seen_at) ? (string) $contact->last_seen_at : null,
                'interaction_count' => $interactionKnown ? (int) ($interaction->recorded_count ?? 0) : null,
                'interaction_first_recorded_at_utc' => isset($interaction->first_recorded_at) ? (string) $interaction->first_recorded_at : null,
                'interaction_last_recorded_at_utc' => isset($interaction->last_recorded_at) ? (string) $interaction->last_recorded_at : null,
                'interaction_evidence_since_utc' => $interactionKnown && $interactionFirstObserved !== null ? (string) $interactionFirstObserved : null,
            ];
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function read(int $actorId, string $section, array $filters, int $perPage, bool $showOpportunities = false): array
    {
        $filters = $this->validateFilters($actorId, $section, $filters);

        $showResellerOpportunities = $showOpportunities && $section === 'resellers';
        $showOpportunities = $showOpportunities && $section === 'customers';
        $requiresProvider = array_intersect(array_column($filters['advancedConditions'] ?? [], 'field'), ReadCrmProviderServices::FIELDS) !== [];
        // One on-demand snapshot, outside SQL. Card-only failure must not hide local results.
        $provider = null;
        if ($requiresProvider || $showOpportunities) {
            try {
                $provider = app(ReadCrmProviderServices::class)->snapshot($actorId);
            } catch (ValidationException $exception) {
                if ($requiresProvider) {
                    throw $exception;
                }
            }
        }

        $today = Carbon::now('Asia/Tehran')->startOfDay();
        $from = match ($filters['period']) {
            'today' => $today->copy(),
            'yesterday' => $today->copy()->subDay(),
            '7' => $today->copy()->subDays(6),
            '30' => $today->copy()->subDays(29),
            'custom' => Carbon::parse($filters['from'], 'Asia/Tehran')->startOfDay(),
            default => Carbon::parse('1970-01-01', 'Asia/Tehran'),
        };
        $until = match ($filters['period']) {
            'yesterday' => $today->copy(),
            'custom' => Carbon::parse($filters['until'], 'Asia/Tehran')->startOfDay()->addDay(),
            default => $today->copy()->addDay(),
        };
        $from = $from->utc();
        $until = $until->utc();

        return DB::transaction(function () use ($actorId, $section, $filters, $from, $until, $perPage, $provider, $showOpportunities, $showResellerOpportunities): array {
            if ($section === 'dashboard') {
                return $this->overview($actorId, $from, $until);
            }
            if ($section === 'contacts') {
                return ['rows' => $this->contactPage($actorId, $filters, $from, $until, $perPage)];
            }

            $segments = null;
            $counts = null;
            if ($section === 'customers' && ($filters['segment'] ?? 'off') !== 'off') {
                $segments = $this->customerSegments($actorId);
                $summary = DB::query()->fromSub(clone $segments, 'segment_counts')->selectRaw('COUNT(*) as total');
                foreach (self::CUSTOMER_SEGMENTS as $key) {
                    $summary->selectRaw("COALESCE(SUM($key), 0) as $key");
                }
                $counts = (array) $summary->first();
            }

            $conditions = $filters['advancedConditions'] ?? [];
            $cardIndexes = [];
            if ($showOpportunities) {
                foreach (self::OPPORTUNITIES as $key => $criteria) {
                    foreach ($criteria['advancedConditions'] as $condition) {
                        if (in_array($condition['field'], ReadCrmProviderServices::FIELDS, true)) {
                            $cardIndexes[$key] = count($conditions);
                            $conditions[] = $condition;
                        }
                    }
                }
            }
            $providerMatches = $provider === null ? [] : app(ReadCrmProviderServices::class)
                ->matchingBuyers($actorId, $provider, $conditions, $section === 'resellers');

            // Reuse the same authorized performance snapshot for counts, filters and rows.
            $performance = $section === 'resellers' ? $this->resellerPerformance($actorId, includePreviousRank: false) : null;

            return [
                'rows' => $this->accountPage($actorId, $section === 'resellers', $filters, $from, $until, $segments, $perPage, $providerMatches, $performance),
                'segments' => $counts,
                'providerObservedAt' => $provider['observed_at'] ?? null,
                'opportunities' => $showOpportunities ? $this->opportunityCounts($actorId, $cardIndexes, $providerMatches, $provider !== null) : null,
                'resellerOpportunities' => $showResellerOpportunities ? self::resellerOpportunityCounts($performance) : null,
            ];
        });
    }

    /**
     * Shared validation for directory reads and saved customer criteria.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function validateFilters(int $actorId, string $section, array $filters): array
    {
        $this->access->handle($actorId);
        $filters = Validator::make([...$filters, 'section' => $section], [
            'section' => ['required', Rule::in(['dashboard', 'customers', 'resellers', 'contacts'])],
            'period' => ['required', Rule::in(['today', 'yesterday', '7', '30', 'all', 'custom'])],
            'from' => ['nullable', 'date_format:Y-m-d', 'required_if:period,custom'],
            'until' => ['nullable', 'date_format:Y-m-d', 'required_if:period,custom', 'after_or_equal:from'],
            'registeredFrom' => ['nullable', 'date_format:Y-m-d'],
            'registeredUntil' => ['nullable', 'date_format:Y-m-d', ...(! empty($filters['registeredFrom']) ? ['after_or_equal:registeredFrom'] : [])],
            'search' => ['nullable', 'string', 'max:80'],
            'status' => ['required', Rule::in(['all', 'active', 'inactive'])],
            'telegram' => ['required', Rule::in(['all', 'linked', 'unlinked'])],
            'purchase' => ['required', Rule::in(['all', 'yes', 'no'])],
            'phone' => ['required', Rule::in(['all', 'yes', 'no'])],
            'groupContacts' => ['sometimes', 'boolean'],
            'reseller' => ['nullable', 'integer', 'min:1'],
            'product' => ['nullable', 'string', 'max:80'],
            'orderStatus' => ['required', Rule::in(['all', 'pending_payment', 'paid', 'fulfilled', 'refunded', 'cancelled'])],
            'sort' => ['required', Rule::in(['id', 'name', 'created_at', 'is_active', 'transactions', 'revenue_rials', 'phones', 'name_only', 'order_id', 'performance_rank', ...($section === 'resellers' ? ['sales_rank'] : [])])],
            'direction' => ['required', Rule::in(['asc', 'desc'])],
            'page' => ['required', 'integer', 'min:1', 'max:100000'],
            'segment' => ['sometimes', 'string', Rule::in(['off', 'all', ...self::CUSTOMER_SEGMENTS])],
            'advancedMode' => ['sometimes', 'string', Rule::in(['and', 'or'])],
            'advancedConditions' => ['sometimes', 'array', 'list', 'max:5'],
            'advancedConditions.*' => ['required', 'array:field,operator,value,valueTo'],
            'advancedConditions.*.field' => ['required', 'string', Rule::in($section === 'resellers' ? self::RESELLER_FIELDS : ['active', 'telegram', 'orders', 'transactions', 'revenue', 'wallet', 'wallet_known', 'trial', 'seen', 'last_seen', 'service_count', 'service_active_count', 'service_review_count', 'first_purchase', 'last_purchase', 'purchased_gb', 'average_purchase', 'first_purchase_days', 'last_purchase_days', 'pending_order', 'last_seen_days', 'sales_bot_status', 'interaction_count', ...self::TRIAL_FIELDS, ...ReadCrmProviderServices::FIELDS])],
            'advancedConditions.*.operator' => ['required', 'string', Rule::in(['eq', 'neq', 'gt', 'gte', 'lt', 'lte', 'between'])],
            'advancedConditions.*.value' => ['required'],
            'advancedConditions.*.valueTo' => ['sometimes', 'nullable'],
        ])->validate();

        $conditions = $filters['advancedConditions'] ?? [];
        if (($conditions !== [] && ! in_array($section, ['customers', 'resellers'], true)) || (($filters['segment'] ?? 'off') !== 'off' && $section !== 'customers')) {
            throw ValidationException::withMessages(['advancedConditions' => 'Invalid customer filter scope.']);
        }
        foreach ($conditions as $condition) {
            $binary = in_array($condition['field'], ['active', 'telegram', 'wallet_known', 'trial', 'seen', 'rw_status', 'performance_tier', 'performance_state', 'trial_state', 'trial_end_reason', 'sales_bot_status', 'pending_order', 'rw_has_active'], true);
            $rules = match ($condition['field']) {
                'active', 'telegram', 'wallet_known', 'trial', 'seen', 'pending_order', 'rw_has_active' => ['required', 'integer', 'min:0', 'max:1'],
                'last_seen', 'first_purchase', 'last_purchase', 'registered_date', 'trial_activated_date', 'trial_ended_date' => ['required', 'date_format:Y-m-d'],
                'trial_state' => ['required', 'string', Rule::in(['none', ...ReadCrmTrialEvidence::STATES, 'unknown'])],
                'trial_end_reason' => ['required', 'string', Rule::in(['traffic', 'time', 'unknown'])],
                'sales_bot_status' => ['required', 'string', Rule::in(['reachable', 'blocked', 'unknown'])],
                'rw_status' => ['required', 'string', Rule::in(['ACTIVE', 'EXPIRED', 'DISABLED', 'LIMITED'])],
                'wallet' => ['required', 'integer', 'min:-1000000000000', 'max:1000000000000'],
                'revenue', 'average_purchase' => ['required', 'integer', 'min:0', 'max:1000000000000'],
                'first_purchase_days', 'last_seen_days', 'last_purchase_days', 'trial_ended_days' => ['required', 'integer', 'min:0', 'max:36500'],
                'performance_tier' => ['required', 'string', Rule::in(['diamond', 'gold', 'silver', 'bronze', 'ordinary'])],
                'performance_state' => ['required', 'string', Rule::in(['ranked', 'evaluating', 'inactive', 'unknown'])],
                'growth_percent' => ['required', 'integer', 'min:-100', 'max:1000000000'],
                default => ['required', 'integer', 'min:0', 'max:1000000000'],
            };
            Validator::make($condition, [
                'value' => $rules,
                'operator' => [$binary ? Rule::in(['eq']) : Rule::in(['eq', 'neq', 'gt', 'gte', 'lt', 'lte', 'between'])],
            ])->validate();
            if ($condition['operator'] === 'between') {
                Validator::make($condition, ['valueTo' => $rules])->validate();
                $date = in_array($condition['field'], self::DATE_FIELDS, true);
                $reversed = $date
                    ? (string) $condition['valueTo'] < (string) $condition['value']
                    : (int) $condition['valueTo'] < (int) $condition['value'];
                if ($reversed) {
                    throw ValidationException::withMessages(['advancedConditions' => 'انتهای بازه نباید از ابتدای آن کمتر باشد.']);
                }
            } elseif (isset($condition['valueTo']) && $condition['valueTo'] !== '') {
                throw ValidationException::withMessages(['advancedConditions' => 'مقدار دوم فقط برای عملگر بازه معتبر است.']);
            }
        }

        return $filters;
    }

    /** The profile and directory must classify accounts identically. */
    public function profileAccount(int $actorId, int $subjectId, bool $reseller): ?object
    {
        $this->access->handle($actorId);

        return $this->accounts($reseller)
            ->leftJoin('telegram_accounts as telegram', 'telegram.user_id', '=', 'users.id')
            ->addSelect('telegram.telegram_user_id')->where('users.id', $subjectId)->first();
    }

    /** @return array<string, mixed>|null */
    public function resellerPerformance(int $actorId, bool $includePreviousRank = true): ?array
    {
        $this->access->handle($actorId);
        try {
            return app(ReadCrmResellerPerformance::class)->handle($actorId, $includePreviousRank);
        } catch (AuthorizationException) {
            return null;
        } catch (QueryException $exception) {
            Log::warning('CRM reseller performance unavailable', [
                'exception_class' => $exception::class,
                'sql_state' => $exception->errorInfo[0] ?? null,
            ]);

            return null;
        }
    }

    /** Authorized shared commercial cohort for CRM aggregate reports. */
    public function commercialAccounts(int $actorId, bool $resellers): Builder
    {
        $this->access->handle($actorId);

        return $this->accounts($resellers);
    }

    private function accounts(bool $resellers): Builder
    {
        $query = User::query()
            ->whereHas('roles', static fn ($roles) => $roles->where('name', $resellers ? 'reseller' : 'member'))
            ->whereDoesntHave('roles', static fn ($roles) => $roles->whereIn('name', $resellers ? ['admin', 'super-admin'] : ['admin', 'super-admin', 'reseller']));

        return $query->select('users.id', 'users.name', 'users.is_active', 'users.created_at')->toBase();
    }

    private function rankedAccounts(int $actorId, bool $resellers, Carbon $from, Carbon $until): Builder
    {
        $query = DB::query()->fromSub($this->accounts($resellers), 'accounts')
            ->leftJoinSub($this->sales->purchases($actorId, $from, $until, $resellers), 'purchases', 'purchases.buyer_id', '=', 'accounts.id')
            ->leftJoin('telegram_accounts as telegram', 'telegram.user_id', '=', 'accounts.id')
            ->select('accounts.*')
            ->selectRaw('CASE WHEN telegram.user_id IS NULL THEN 0 ELSE 1 END as telegram_linked, COALESCE(purchases.transactions, 0) as transactions, COALESCE(purchases.order_count, 0) as order_count, COALESCE(purchases.revenue_rials, 0) as revenue_rials');

        if ($resellers) {
            $query->leftJoinSub($this->sales->contactCounts($actorId, $from, $until), 'contacts', 'contacts.buyer_id', '=', 'accounts.id')
                ->selectRaw('COALESCE(contacts.phones, 0) as phones, COALESCE(contacts.name_only, 0) as name_only, COALESCE(contacts.purchased_phones, 0) as purchased_phones, COALESCE(contacts.purchased_name_only, 0) as purchased_name_only');
        }

        return $query;
    }

    /** @return array<string, mixed> */
    private function overview(int $actorId, Carbon $from, Carbon $until): array
    {
        $direct = $this->accounts(false)->where('users.created_at', '>=', $from)->where('users.created_at', '<', $until);
        $resellers = $this->accounts(true)->where('users.created_at', '>=', $from)->where('users.created_at', '<', $until);
        $counts = DB::query()->fromSub($this->sales->contactCounts($actorId, $from, $until), 'counts')
            ->joinSub($this->accounts(true), 'resellers', 'resellers.id', '=', 'counts.buyer_id')
            ->selectRaw('COALESCE(SUM(counts.phones), 0) as phones, COALESCE(SUM(counts.name_only), 0) as name_only, COALESCE(SUM(counts.purchased_phones), 0) as purchased_phones, COALESCE(SUM(counts.purchased_name_only), 0) as purchased_name_only')->first();
        $channels = $this->business->settledChannelBreakdownBetween($actorId, $from, $until)['channels'];

        // The two financial reads are independently authorized and may fail independently.
        $cash = null;
        $wallets = null;
        try {
            $cash = $this->cashReceipts->incomingTotalsBetween($actorId, $from, $until);
        } catch (AuthorizationException) {
            // A denied financial read remains unknown, not zero.
        } catch (QueryException $exception) {
            Log::warning('CRM dashboard cash source unavailable', [
                'exception_class' => $exception::class,
                'sql_state' => $exception->errorInfo[0] ?? null,
            ]);
        }
        try {
            $wallets = $this->wallets->handle($actorId);
        } catch (AuthorizationException) {
            // Preserve the rest of the dashboard when financial access is denied.
        } catch (QueryException $exception) {
            Log::warning('CRM dashboard wallet summary unavailable', [
                'exception_class' => $exception::class,
                'sql_state' => $exception->errorInfo[0] ?? null,
            ]);
        }

        return [
            'cash' => $cash,
            'wallets' => $wallets,
            'customers' => (clone $direct)->count(),
            'resellers' => (clone $resellers)->count(),
            'active' => (clone $direct)->where('users.is_active', true)->count() + (clone $resellers)->where('users.is_active', true)->count(),
            'inactive' => (clone $direct)->where('users.is_active', false)->count() + (clone $resellers)->where('users.is_active', false)->count(),
            'phones' => (int) ($counts->phones ?? 0),
            'nameOnly' => (int) ($counts->name_only ?? 0),
            'purchasedPhones' => (int) ($counts->purchased_phones ?? 0),
            'purchasedNameOnly' => (int) ($counts->purchased_name_only ?? 0),
            'channels' => $channels,
            'trend' => $this->recentTrend($actorId, $from, $until),
            'totalRials' => array_sum(array_column($channels, 'revenueRials')),
            'top' => $this->rankedAccounts($actorId, true, $from, $until)->where('purchases.transactions', '>', 0)
                ->orderByDesc('revenue_rials')->orderBy('accounts.id')->limit(10)->get(),
            'generatedAt' => Carbon::now('Asia/Tehran')->format('Y-m-d H:i'),
        ];
    }

    /**
     * At most seven Tehran civil days inside the selected window, no full ledger materialization.
     *
     * @return list<array{date:string,revenueRials:int,registrations:int,directRegistrations:int,resellerRegistrations:int}>
     */
    private function recentTrend(int $actorId, Carbon $from, Carbon $until): array
    {
        $end = $until->copy()->min(Carbon::now('Asia/Tehran')->startOfDay()->addDay()->utc());
        $start = $from->copy()->max($end->copy()->subDays(7));
        if ($start->greaterThanOrEqualTo($end)) {
            return [];
        }

        $sales = DB::query()->fromSub($this->business->crmSettledRows($actorId, $start, $end), 'settled');
        $accounts = $this->accounts(false)->select('users.created_at')->selectRaw("'direct' as cohort")
            ->unionAll($this->accounts(true)->select('users.created_at')->selectRaw("'reseller' as cohort"));
        $registrations = DB::query()->fromSub($accounts, 'commercial')
            ->where('created_at', '>=', $start)->where('created_at', '<', $end);
        $dates = [];
        for ($day = $start->copy(); $day->lessThan($end); $day->addDay()) {
            $next = $day->copy()->addDay();
            $key = 'day_'.count($dates);
            $dates[$key] = $day->copy()->timezone('Asia/Tehran')->format('Y-m-d');
            $sales->selectRaw("COALESCE(SUM(CASE WHEN settled_at >= ? AND settled_at < ? THEN amount_rials ELSE 0 END), 0) as {$key}", [$day->copy(), $next]);
            $registrations->selectRaw("COUNT(CASE WHEN cohort = 'direct' AND created_at >= ? AND created_at < ? THEN 1 END) as direct_{$key}, COUNT(CASE WHEN cohort = 'reseller' AND created_at >= ? AND created_at < ? THEN 1 END) as reseller_{$key}", [$day->copy(), $next, $day->copy(), $next]);
        }

        $revenue = $sales->first();
        $newAccounts = $registrations->first();
        $rows = [];
        foreach ($dates as $key => $date) {
            $rows[] = [
                'date' => $date,
                'revenueRials' => (int) ($revenue->{$key} ?? 0),
                'registrations' => (int) ($newAccounts->{"direct_{$key}"} ?? 0) + (int) ($newAccounts->{"reseller_{$key}"} ?? 0),
                'directRegistrations' => (int) ($newAccounts->{"direct_{$key}"} ?? 0),
                'resellerRegistrations' => (int) ($newAccounts->{"reseller_{$key}"} ?? 0),
            ];
        }

        return $rows;
    }

    /** @param array<string, mixed> $filters
     * @param  array<int,list<int>>  $providerMatches
     * @param  array<string,mixed>|null  $performance
     * @return LengthAwarePaginator<int, \stdClass>
     */
    private function accountPage(int $actorId, bool $resellers, array $filters, Carbon $from, Carbon $until, ?Builder $segments, int $perPage, array $providerMatches, ?array $performance): LengthAwarePaginator
    {
        if ($resellers && $performance === null && array_intersect(array_column($filters['advancedConditions'] ?? [], 'field'), self::PERFORMANCE_FIELDS) !== []) {
            throw ValidationException::withMessages(['performance' => 'دریافت اطلاعات عملکرد نمایندگان ممکن نشد.']);
        }
        $query = $this->accountQuery($actorId, $resellers, $filters, $from, $until, $segments, $providerMatches, $performance['rows'] ?? []);

        $sorts = ['id' => 'accounts.id', 'name' => 'accounts.name', 'created_at' => 'accounts.created_at', 'is_active' => 'accounts.is_active', 'transactions' => 'transactions', 'revenue_rials' => 'revenue_rials'];
        if ($resellers) {
            $sorts += ['phones' => 'phones', 'name_only' => 'name_only', 'sales_rank' => 'accounts.sales_rank'];
        }

        // Lists and exports show current rank only; the profile retains the previous period.
        if ($resellers && $filters['sort'] === 'performance_rank') {
            $ranks = [];
            foreach ($performance['rows'] ?? [] as $id => $row) {
                if ($row['rank'] !== null) {
                    $ranks[(int) $id] = (int) $row['rank'];
                }
            }
            if ($ranks !== []) {
                // Both values originate from the authorized server-side cohort,
                // never the browser. Keep unranked accounts last in either direction.
                $case = 'CASE accounts.id';
                foreach ($ranks as $id => $rank) {
                    $case .= " WHEN $id THEN $rank";
                }
                $case .= ' ELSE NULL END';
                $direction = $filters['direction'] === 'desc' ? 'DESC' : 'ASC';
                $query->orderByRaw("($case) IS NULL")->orderByRaw("($case) $direction");
            }
        } else {
            $query->orderBy($sorts[$filters['sort']] ?? 'accounts.id', $filters['direction']);
        }
        $page = $query->orderBy('accounts.id')->paginate($perPage, page: (int) $filters['page']);
        if ($resellers) {
            foreach ($page->items() as $row) {
                $row->performance = $performance['rows'][(int) $row->id] ?? null;
            }
        }

        return $page;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  array<int,list<int>>  $providerMatches
     * @param  array<int,array<string,mixed>>  $performanceRows
     */
    private function accountQuery(int $actorId, bool $resellers, array $filters, Carbon $from, Carbon $until, ?Builder $segments, array $providerMatches, array $performanceRows = []): Builder
    {
        $query = $this->rankedAccounts($actorId, $resellers, $from, $until);
        if ($resellers) {
            // Rank the complete cohort before the outer search/status filters.
            $query->selectRaw('DENSE_RANK() OVER (ORDER BY COALESCE(purchases.revenue_rials, 0) DESC) as sales_rank');
            $query = DB::query()->fromSub($query, 'accounts');
        }
        if ($segments !== null) {
            $query->joinSub($segments, 'customer_segment', 'customer_segment.id', '=', 'accounts.id')
                ->addSelect('customer_segment.r_score', 'customer_segment.f_score', 'customer_segment.m_score', 'customer_segment.lifetime_orders', 'customer_segment.lifetime_rials', 'customer_segment.last_purchase_at');
            $segment = $filters['segment'] ?? 'all';
            if (in_array($segment, self::CUSTOMER_SEGMENTS, true)) {
                $query->where('customer_segment.'.$segment, 1);
            }
        }
        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $like = $this->literalLike($search);
            $query->where(static function (Builder $nested) use ($search, $like, $resellers): void {
                $nested->whereRaw("accounts.name LIKE ? ESCAPE '!'", [$like]);
                if (ctype_digit($search) && strlen($search) <= 18) {
                    $nested->orWhere('accounts.id', $search);
                    if (! $resellers) {
                        $nested->orWhere('telegram.telegram_user_id', $search);
                    }
                }
            });
        }
        if ($filters['status'] !== 'all') {
            $query->where('accounts.is_active', $filters['status'] === 'active');
        }
        if (! $resellers) {
            if ($filters['telegram'] !== 'all') {
                $filters['telegram'] === 'linked' ? $query->whereNotNull('telegram.user_id') : $query->whereNull('telegram.user_id');
            }
            if ($filters['purchase'] !== 'all') {
                // Purchase history is all-time, independently of the selected sales window.
                $history = $this->sales->purchases($actorId, Carbon::parse('1970-01-01', 'UTC'), Carbon::now('UTC')->addDay());
                $query->leftJoinSub($history, 'history', 'history.buyer_id', '=', 'accounts.id');
                $filters['purchase'] === 'yes' ? $query->whereNotNull('history.buyer_id') : $query->whereNull('history.buyer_id');
            }
            if (! empty($filters['registeredFrom'])) {
                $query->where('accounts.created_at', '>=', Carbon::parse($filters['registeredFrom'], 'Asia/Tehran')->startOfDay()->utc());
            }
            if (! empty($filters['registeredUntil'])) {
                $query->where('accounts.created_at', '<', Carbon::parse($filters['registeredUntil'], 'Asia/Tehran')->startOfDay()->addDay()->utc());
            }
        }
        if (($filters['advancedConditions'] ?? []) !== []) {
            $this->applyAdvancedConditions($actorId, $query, $filters, $providerMatches, $from, $until, $resellers, $performanceRows);
        }

        return $query;
    }

    /**
     * @param  array<string,int>  $cardIndexes
     * @param  array<int,list<int>>  $providerMatches
     * @return array<string,int|null>
     */
    private function opportunityCounts(int $actorId, array $cardIndexes, array $providerMatches, bool $providerAvailable): array
    {
        $today = Carbon::now('Asia/Tehran')->startOfDay();
        $until = $today->copy()->addDay()->utc();
        $counts = [];
        foreach (array_keys(self::OPPORTUNITIES) as $key) {
            $criteria = self::opportunityCriteriaForDay($key, $today);
            $matches = [];
            if (isset($cardIndexes[$key])) {
                if (! $providerAvailable) {
                    $counts[$key] = null;

                    continue;
                }
                $matches[0] = $providerMatches[$cardIndexes[$key]] ?? [];
            }
            $from = $criteria['period'] === '30' ? $today->copy()->subDays(29)->utc() : Carbon::parse('1970-01-01', 'Asia/Tehran')->utc();
            $filters = [...$criteria, 'status' => 'active', 'telegram' => 'all', 'advancedMode' => 'and'];
            $counts[$key] = $this->accountQuery($actorId, false, $filters, $from, $until, null, $matches)->count('accounts.id');
        }

        return $counts;
    }

    /**
     * @param  array<string,mixed>|null  $performance
     * @return array<string,int|null>
     */
    private static function resellerOpportunityCounts(?array $performance): array
    {
        $counts = [];
        foreach (self::RESELLER_OPPORTUNITIES as $key => $criteria) {
            // The performance action only supplies purchase/growth evidence for active
            // ranked accounts; evaluating also explicitly excludes inactive accounts.
            $counts[$key] = $performance === null
                ? null
                : count(self::performanceMatches($performance['rows'], $criteria['advancedConditions'][0]));
        }

        return $counts;
    }

    /** @param array<string, mixed> $filters
     * @return LengthAwarePaginator<int, \stdClass>
     */
    private function contactPage(int $actorId, array $filters, Carbon $from, Carbon $until, int $perPage): LengthAwarePaginator
    {
        $query = $this->sales->contacts($actorId, $from, $until)
            ->joinSub($this->accounts(true), 'resellers', 'resellers.id', '=', 'orders.buyer_user_id')
            ->leftJoinSub($this->sales->settledOrderIds($actorId, Carbon::parse('1970-01-01', 'UTC'), Carbon::now('UTC')->addDay()), 'settled', 'settled.order_id', '=', 'orders.id')
            ->select('orders.id as order_id', 'orders.id as id', 'orders.product_name', 'orders.status', 'orders.created_at', 'resellers.name as reseller_name', 'resellers.id as reseller_id', 'labels.label', 'labels.phone')
            ->selectRaw('CASE WHEN settled.order_id IS NULL THEN 0 ELSE 1 END as purchased');
        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $like = $this->literalLike($search);
            $query->where(static fn (Builder $nested) => $nested->whereRaw("labels.label LIKE ? ESCAPE '!'", [$like])->orWhereRaw("labels.phone LIKE ? ESCAPE '!'", [$like]));
        }
        if (! empty($filters['reseller'])) {
            $query->where('resellers.id', $filters['reseller']);
        }
        if (! empty($filters['product'])) {
            $query->whereRaw("orders.product_name LIKE ? ESCAPE '!'", [$this->literalLike($filters['product'])]);
        }
        if ($filters['phone'] === 'yes') {
            $query->whereNotNull('labels.phone')->where('labels.phone', '!=', '');
        } elseif ($filters['phone'] === 'no') {
            $query->where(static fn (Builder $nested) => $nested->whereNull('labels.phone')->orWhere('labels.phone', ''));
        }
        if ($filters['orderStatus'] !== 'all') {
            $query->where('orders.status', $filters['orderStatus']);
        }
        if ($filters['purchase'] !== 'all') {
            $filters['purchase'] === 'yes' ? $query->whereNotNull('settled.order_id') : $query->whereNull('settled.order_id');
        }
        if ($filters['groupContacts'] ?? false) {
            // A normalized phone is only unique within its owning reseller.
            // A record with no phone remains independent, keyed by order.
            $group = DB::query()->fromSub($query, 'records')
                ->select('reseller_id', 'reseller_name')
                ->selectRaw("NULLIF(phone, '') as phone, MAX(order_id) as id, MAX(order_id) as order_id, MAX(created_at) as created_at,
                    COUNT(*) as records_count, SUM(purchased) as purchased_count,
                    CASE WHEN COUNT(*) = 1 THEN MIN(label) ELSE NULL END as label")
                ->groupBy('reseller_id', 'reseller_name')
                ->groupByRaw("NULLIF(phone, ''), CASE WHEN NULLIF(phone, '') IS NULL THEN order_id ELSE NULL END");
            $sort = ['order_id' => 'order_id', 'created_at' => 'created_at'][$filters['sort']] ?? 'order_id';

            return $group->orderBy($sort, $filters['direction'])->orderBy('order_id')->paginate($perPage, page: (int) $filters['page']);
        }

        $sort = ['order_id' => 'orders.id', 'created_at' => 'orders.created_at', 'name' => 'labels.label'][$filters['sort']] ?? 'orders.id';

        return $query->orderBy($sort, $filters['direction'])->orderBy('orders.id')->paginate($perPage, page: (int) $filters['page']);
    }

    /**
     * All-time canonical purchase evidence for the current direct cohort.
     * Opportunity flags overlap and require an active account; no score without a purchase.
     */
    private function customerSegments(int $actorId): Builder
    {
        $today = Carbon::now('Asia/Tehran')->startOfDay();
        $now = Carbon::now('UTC');
        $cutoff = static fn (int $days): Carbon => $today->copy()->subDays($days - 1)->utc();
        $history = $this->sales->purchases($actorId, Carbon::parse('1970-01-01', 'UTC'), $now->copy()->addSecond());
        $metrics = DB::query()->fromSub($this->accounts(false), 'cohort')
            ->leftJoinSub($history, 'lifetime', 'lifetime.buyer_id', '=', 'cohort.id')
            ->leftJoinSub(ReadAdminWalletSummary::walletRankingsQuery(), 'segment_wallet', 'segment_wallet.user_id', '=', 'cohort.id')
            ->leftJoin('telegram_bot_contacts as sales_contact', static function ($join): void {
                $join->on('sales_contact.user_id', '=', 'cohort.id')->where('sales_contact.bot_key', 'sales');
            })
            ->select('cohort.id', 'cohort.is_active', 'cohort.created_at', 'lifetime.last_purchase_at', 'sales_contact.last_seen_at', 'segment_wallet.balance_rials')
            ->selectRaw('COALESCE(lifetime.order_count, 0) as lifetime_orders, COALESCE(lifetime.revenue_rials, 0) as lifetime_rials')
            ->selectRaw('CASE WHEN EXISTS (SELECT 1 FROM trial_claims WHERE trial_claims.user_id = cohort.id AND trial_claims.activated_at IS NOT NULL) THEN 1 ELSE 0 END as trial_activated')
            ->selectRaw('CASE WHEN lifetime.last_purchase_at IS NULL THEN NULL WHEN lifetime.last_purchase_at >= ? THEN 5 WHEN lifetime.last_purchase_at >= ? THEN 4 WHEN lifetime.last_purchase_at >= ? THEN 3 WHEN lifetime.last_purchase_at >= ? THEN 2 ELSE 1 END as r_score', [$cutoff(7), $cutoff(14), $cutoff(30), $cutoff(60)])
            ->selectRaw('CASE WHEN lifetime.order_count IS NULL THEN NULL WHEN lifetime.order_count >= 5 THEN 5 ELSE lifetime.order_count END as f_score')
            ->selectRaw('CASE WHEN lifetime.order_count IS NULL THEN NULL WHEN lifetime.revenue_rials >= 10000000 THEN 5 WHEN lifetime.revenue_rials >= 6000000 THEN 4 WHEN lifetime.revenue_rials >= 3000000 THEN 3 WHEN lifetime.revenue_rials >= 1000000 THEN 2 ELSE 1 END as m_score');

        return DB::query()->fromSub($metrics, 'metrics')->select('metrics.*')
            ->selectRaw('CASE WHEN is_active = 1 AND r_score >= 3 AND f_score >= 3 AND m_score >= 4 THEN 1 ELSE 0 END as valuable')
            ->selectRaw('CASE WHEN is_active = 1 AND lifetime_orders >= 3 THEN 1 ELSE 0 END as loyal')
            ->selectRaw('CASE WHEN is_active = 1 AND created_at >= ? AND created_at <= ? THEN 1 ELSE 0 END as new_customer', [$cutoff(7), $now])
            ->selectRaw('CASE WHEN is_active = 1 AND trial_activated = 1 AND lifetime_orders = 0 THEN 1 ELSE 0 END as trial_only')
            ->selectRaw('CASE WHEN is_active = 1 AND balance_rials > 0 THEN 1 ELSE 0 END as wallet_positive')
            ->selectRaw('CASE WHEN is_active = 1 AND last_purchase_at < ? THEN 1 ELSE 0 END as at_risk', [$cutoff(30)])
            ->selectRaw('CASE WHEN is_active = 1 AND last_seen_at < ? THEN 1 ELSE 0 END as old_interaction', [$cutoff(30)])
            ->selectRaw('CASE WHEN is_active = 1 AND last_seen_at IS NULL THEN 1 ELSE 0 END as unknown_interaction');
    }

    /** @param array<string, mixed> $filters
     * @param  array<int,list<int>>  $providerMatches
     * @param  array<int,array<string,mixed>>  $performanceRows
     */
    private function applyAdvancedConditions(int $actorId, Builder $query, array $filters, array $providerMatches, Carbon $from, Carbon $until, bool $resellers, array $performanceRows): void
    {
        $conditions = $filters['advancedConditions'];
        if (array_intersect(array_column($conditions, 'field'), ['wallet', 'wallet_known']) !== []) {
            $query->leftJoinSub(ReadAdminWalletSummary::walletRankingsQuery(), 'advanced_wallet', 'advanced_wallet.user_id', '=', 'accounts.id');
        }

        if (array_intersect(array_column($conditions, 'field'), ['service_count', 'service_active_count', 'service_review_count']) !== []) {
            $query->leftJoinSub(app(ReadCrmLocalServices::class)->evidence($actorId, $resellers), 'advanced_services', 'advanced_services.buyer_user_id', '=', 'accounts.id');
        }

        $now = Carbon::now('UTC');
        if (array_intersect(array_column($conditions, 'field'), ['first_purchase', 'last_purchase', 'first_purchase_days', 'last_purchase_days']) !== []) {
            $lifetime = $this->sales->purchaseDates($actorId, Carbon::parse('1970-01-01', 'UTC'), $now->copy()->addSecond(), $resellers);
            $query->leftJoinSub($lifetime, 'advanced_purchase_dates', 'advanced_purchase_dates.buyer_id', '=', 'accounts.id');
        }
        if (in_array('purchased_gb', array_column($conditions, 'field'), true)) {
            $query->leftJoinSub($this->sales->purchasedVolume($actorId, $from, $until, $resellers), 'advanced_volume', 'advanced_volume.buyer_id', '=', 'accounts.id');
        }

        // Only pay for the extra aggregation if the new criterion is selected.
        $interactionKnown = false;
        if (in_array('interaction_count', array_column($conditions, 'field'), true)) {
            $interactionKnown = ReadCrmInteractions::hasRecordedEvidence();
            if ($interactionKnown) {
                $query->leftJoinSub(DB::table('sales_bot_interactions')->selectRaw('user_id, COUNT(*) as recorded_count')
                    ->groupBy('user_id'), 'advanced_interactions', 'advanced_interactions.user_id', '=', 'accounts.id');
            }
        }

        // Keep every OR inside this group; existing cohort and basic filters are mandatory.
        $query->where(static function (Builder $group) use ($conditions, $filters, $providerMatches, $now, $resellers, $performanceRows, $interactionKnown): void {
            foreach ($conditions as $index => $condition) {
                $apply = static function (Builder $item) use ($condition, $index, $providerMatches, $now, $resellers, $performanceRows, $interactionKnown): void {
                    $field = $condition['field'];
                    if (in_array($field, ReadCrmProviderServices::FIELDS, true)) {
                        $item->whereIntegerInRaw('accounts.id', $providerMatches[$index] ?? []);

                        return;
                    }
                    $value = (int) $condition['value'];

                    if (in_array($field, self::PERFORMANCE_FIELDS, true)) {
                        $item->whereIntegerInRaw('accounts.id', self::performanceMatches($performanceRows, $condition));
                    } elseif ($field === 'registered_date') {
                        self::applyDateCriterion($item, 'accounts.created_at', $condition);
                    } elseif ($field === 'last_purchase_days') {
                        $item->where('advanced_purchase_dates.last_purchase_at', '<=', $now);
                        self::applyNumericCriterion($item, self::elapsedDays('advanced_purchase_dates.last_purchase_at', '?'), $condition, [$now]);
                    } elseif ($field === 'active') {
                        $item->where('accounts.is_active', $value === 1);
                    } elseif ($field === 'telegram' || $field === 'wallet_known') {
                        $column = $field === 'telegram' ? 'telegram.user_id' : 'advanced_wallet.user_id';
                        $value === 1 ? $item->whereNotNull($column) : $item->whereNull($column);
                    } elseif ($field === 'trial') {
                        $item->whereExists(static fn (Builder $trial) => $trial->selectRaw('1')
                            ->from('trial_claims')->whereColumn('trial_claims.user_id', 'accounts.id')
                            ->whereNotNull('activated_at'), 'and', $value === 0);
                    } elseif ($field === 'pending_order') {
                        $item->whereExists(static fn (Builder $order) => $order->selectRaw('1')
                            ->from('sales_orders')->whereColumn('sales_orders.buyer_user_id', 'accounts.id')
                            ->where('status', 'pending_payment'), 'and', $value === 0);
                    } elseif (in_array($field, self::TRIAL_FIELDS, true)) {
                        self::applyTrialCriterion($item, $condition, $now);
                    } elseif ($field === 'sales_bot_status') {
                        $status = (string) $condition['value'];
                        $contact = ReadCrmInteractions::currentContactQuery()
                            ->selectRaw('1')->whereColumn('telegram_bot_contacts.user_id', 'accounts.id');
                        if ($status === 'unknown') {
                            $item->whereNotExists($contact->whereIn('telegram_bot_contacts.delivery_status', ['reachable', 'blocked']));
                        } else {
                            $item->whereExists($contact->where('telegram_bot_contacts.delivery_status', $status));
                        }
                    } elseif ($field === 'interaction_count') {
                        if ($interactionKnown) {
                            self::applyNumericCriterion($item, 'COALESCE(advanced_interactions.recorded_count, 0)', $condition);
                        } else {
                            // No observed dataset is unknown, not zero.
                            $item->whereRaw('1 = 0');
                        }
                    } elseif (in_array($field, ['seen', 'last_seen', 'last_seen_days'], true)) {
                        $item->whereExists(static function (Builder $contact) use ($field, $condition, $now): void {
                            $contact->selectRaw('1')->from('telegram_bot_contacts')
                                ->whereColumn('telegram_bot_contacts.user_id', 'accounts.id')
                                ->where('bot_key', 'sales')->whereNotNull('last_seen_at');
                            if ($field === 'last_seen') {
                                self::applyDateCriterion($contact, 'last_seen_at', $condition);
                            } elseif ($field === 'last_seen_days') {
                                $contact->where('last_seen_at', '<=', $now);
                                self::applyNumericCriterion($contact, self::elapsedDays('last_seen_at', '?'), $condition, [$now]);
                            }
                        }, 'and', $field === 'seen' && $value === 0);
                    } elseif (in_array($field, ['first_purchase', 'last_purchase'], true)) {
                        $column = $field === 'first_purchase' ? 'advanced_purchase_dates.first_purchase_at' : 'advanced_purchase_dates.last_purchase_at';
                        self::applyDateCriterion($item, $column, $condition);
                    } elseif ($field === 'first_purchase_days') {
                        $item->whereColumn('advanced_purchase_dates.first_purchase_at', '>=', 'accounts.created_at');
                        self::applyNumericCriterion($item, self::elapsedDays('accounts.created_at', 'advanced_purchase_dates.first_purchase_at'), $condition);
                    } elseif ($field === 'average_purchase') {
                        $orders = $resellers ? 'accounts.order_count' : 'purchases.order_count';
                        $revenue = $resellers ? 'accounts.revenue_rials' : 'purchases.revenue_rials';
                        $item->where($orders, '>', 0);
                        // Compare the exact average in rials without floating point or SQL division.
                        if ($condition['operator'] === 'between') {
                            $item->whereRaw("$revenue >= ? * $orders", [$value * 10])
                                ->whereRaw("$revenue <= ? * $orders", [(int) $condition['valueTo'] * 10]);
                        } else {
                            $operator = self::comparisonOperator($condition['operator']);
                            $item->whereRaw("$revenue $operator ? * $orders", [$value * 10]);
                        }
                    } else {
                        $column = match ($field) {
                            'orders' => $resellers ? 'accounts.order_count' : 'COALESCE(purchases.order_count, 0)',
                            'transactions' => $resellers ? 'accounts.transactions' : 'COALESCE(purchases.transactions, 0)',
                            'revenue' => $resellers ? 'accounts.revenue_rials' : 'COALESCE(purchases.revenue_rials, 0)',
                            'phones' => 'accounts.phones',
                            'name_only' => 'accounts.name_only',
                            'purchased_phones' => 'accounts.purchased_phones',
                            'purchased_name_only' => 'accounts.purchased_name_only',
                            'sales_rank' => 'accounts.sales_rank',
                            'wallet' => 'advanced_wallet.balance_rials',
                            'service_count' => 'COALESCE(advanced_services.service_count, 0)',
                            'service_active_count' => 'COALESCE(advanced_services.service_active_count, 0)',
                            'service_review_count' => 'COALESCE(advanced_services.service_review_count, 0)',
                            'purchased_gb' => 'COALESCE(advanced_volume.purchased_gb, 0)',
                            default => throw new \LogicException('Unexpected CRM filter field.'),
                        };
                        self::applyNumericCriterion($item, $column, $condition, scale: in_array($field, ['revenue', 'wallet'], true) ? 10 : 1);
                    }
                };
                if ($index > 0 && ($filters['advancedMode'] ?? 'and') === 'or') {
                    $group->orWhere($apply);
                } else {
                    $group->where($apply);
                }
            }
        });
    }

    /** @param array<string, mixed> $condition */
    private static function applyTrialCriterion(Builder $item, array $condition, Carbon $now): void
    {
        $trial = DB::table('trial_claims')->selectRaw('1')->whereColumn('trial_claims.user_id', 'accounts.id');
        $field = $condition['field'];
        $value = (string) $condition['value'];
        if ($field === 'trial_state') {
            if ($value === 'none') {
                $item->whereNotExists($trial);

                return;
            }
            if ($value === 'unknown') {
                $trial->whereNotIn('state', ReadCrmTrialEvidence::STATES);
            } else {
                $trial->where('state', $value);
            }
        } elseif ($field === 'trial_end_reason') {
            $trial->whereNotNull('ended_at');
            if ($value === 'unknown') {
                $trial->where(static fn (Builder $reason) => $reason->whereNull('end_reason')->orWhereNotIn('end_reason', ['traffic', 'time']));
            } else {
                $trial->where('end_reason', $value);
            }
        } elseif ($field === 'trial_ended_days') {
            $trial->whereNotNull('ended_at')->where('ended_at', '<=', $now);
            self::applyNumericCriterion($trial, self::elapsedDays('ended_at', '?'), $condition, [$now]);
        } else {
            self::applyDateCriterion($trial, $field === 'trial_activated_date' ? 'activated_at' : 'ended_at', $condition);
        }

        $item->whereExists($trial);
    }

    /**
     * @param  array<int,array<string,mixed>>  $rows
     * @param  array<string,mixed>  $condition
     * @return list<int>
     */
    private static function performanceMatches(array $rows, array $condition): array
    {
        $key = match ($condition['field']) {
            'performance_rank' => 'rank',
            'performance_tier' => 'tier',
            'performance_state' => 'state',
            'growth_percent' => 'growthPercent',
            'performance_purchases' => 'purchases',
            default => throw new \LogicException('Unexpected performance field.'),
        };
        $ids = [];
        foreach ($rows as $id => $row) {
            $actual = $row[$key] ?? null;
            if ($actual === null) {
                continue;
            }
            if (in_array($key, ['tier', 'state'], true)) {
                $matched = $actual === $condition['value'];
            } else {
                $actual = (float) $actual;
                $value = (float) $condition['value'];
                $matched = match ($condition['operator']) {
                    'eq' => $actual === $value,
                    'neq' => $actual !== $value,
                    'gt' => $actual > $value,
                    'gte' => $actual >= $value,
                    'lt' => $actual < $value,
                    'lte' => $actual <= $value,
                    'between' => $actual >= $value && $actual <= (float) $condition['valueTo'],
                    default => false,
                };
            }
            if ($matched) {
                $ids[] = (int) $id;
            }
        }

        return $ids;
    }

    private static function comparisonOperator(string $operator): string
    {
        return match ($operator) {
            'eq' => '=',
            'neq' => '<>',
            'gt' => '>',
            'gte' => '>=',
            'lt' => '<',
            'lte' => '<=',
            default => throw new \LogicException('Unexpected CRM comparison.'),
        };
    }

    /** @param array<string, mixed> $condition
     * @param  list<mixed>  $bindings
     */
    private static function applyNumericCriterion(Builder $query, string $column, array $condition, array $bindings = [], int $scale = 1): void
    {
        $value = (int) $condition['value'] * $scale;
        if ($condition['operator'] === 'between') {
            $query->whereRaw("$column BETWEEN ? AND ?", [...$bindings, $value, (int) $condition['valueTo'] * $scale]);

            return;
        }
        $operator = self::comparisonOperator($condition['operator']);
        $query->whereRaw("$column $operator ?", [...$bindings, $value]);
    }

    /** @param array<string, mixed> $condition */
    private static function applyDateCriterion(Builder $query, string $column, array $condition): void
    {
        $day = Carbon::parse((string) $condition['value'], 'Asia/Tehran')->startOfDay();
        $start = $day->copy()->utc();
        $end = $day->copy()->addDay()->utc();
        $query->whereNotNull($column);
        match ($condition['operator']) {
            'eq' => $query->where($column, '>=', $start)->where($column, '<', $end),
            'neq' => $query->where(static fn (Builder $outside) => $outside->where($column, '<', $start)->orWhere($column, '>=', $end)),
            'gt' => $query->where($column, '>=', $end),
            'gte' => $query->where($column, '>=', $start),
            'lt' => $query->where($column, '<', $start),
            'lte' => $query->where($column, '<', $end),
            'between' => $query->where($column, '>=', $start)->where($column, '<', Carbon::parse((string) $condition['valueTo'], 'Asia/Tehran')->startOfDay()->addDay()->utc()),
            default => throw new \LogicException('Unexpected CRM date comparison.'),
        };
    }

    // Only fixed, internal SQL expressions are passed; callers exclude negative or unknown intervals.
    private static function elapsedDays(string $start, string $end): string
    {
        return DB::connection()->getDriverName() === 'sqlite'
            ? "CAST((strftime('%s', $end) - strftime('%s', $start)) / 86400 AS INTEGER)"
            : "TIMESTAMPDIFF(DAY, $start, $end)";
    }

    private function literalLike(string $value): string
    {
        return '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value).'%';
    }
}
