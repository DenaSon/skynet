<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Application;

use App\Modules\Identity\Application\AssertCatalogManagementAccess;
use App\Modules\Provisioning\Infrastructure\Remnawave\RemnawaveApiClientFactory;
use App\Modules\Provisioning\Infrastructure\Remnawave\RemnawaveUsersApi;
use DateTimeImmutable;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Credential-free, bounded, on-demand provider snapshot for CRM only.
 *
 * @phpstan-type Service array{username:string,marker:string,status:string,expires:int,limit:int,used:int}
 * @phpstan-type Snapshot array{observed_at:int,services:array<int,Service>}
 */
final readonly class ReadCrmProviderServices
{
    public const array SERVICE_FIELDS = ['rw_status', 'rw_days_left', 'rw_remaining_mb'];

    public const array ACCOUNT_FIELDS = ['rw_has_active', 'rw_active_count', 'rw_expired_count'];

    public const array FIELDS = [...self::SERVICE_FIELDS, ...self::ACCOUNT_FIELDS];

    private const int TTL = 120;

    private const int PAGE_SIZE = 500;

    private const int LIMIT = 2000;

    public function __construct(
        private AssertCatalogManagementAccess $access,
        private RemnawaveApiClientFactory $factory,
        private ReadCrmLocalServices $local,
    ) {}

    /** @return Snapshot */
    public function snapshot(int $actorId): array
    {
        $this->access->handle($actorId);

        try {
            $api = new RemnawaveUsersApi($this->factory->make(timeoutCap: 5));
            $key = 'crm:rw:inventory:v1:'.hash('sha256', (string) config('services.remnawave.url').'|'.(string) config('services.remnawave.token'));
            $cache = Cache::store('redis');
            if (! $cache instanceof Repository) {
                throw new RuntimeException('Provider snapshot cache unavailable.');
            }
            $store = $cache->getStore();
            if (! $store instanceof LockProvider) {
                throw new RuntimeException('Provider snapshot cache lock unavailable.');
            }

            $cached = $cache->get($key);
            if ($this->fresh($cached)) {
                return $cached;
            }

            // Do not wait on another worker or start a second scan.
            $result = $store->lock($key.':lock', 45)->get(function () use ($cache, $key, $api): array {
                $cached = $cache->get($key);
                if ($this->fresh($cached)) {
                    return $cached;
                }
                if ($cache->has($key.':failed')) {
                    throw new RuntimeException('Provider snapshot temporarily unavailable.');
                }

                try {
                    $snapshot = $this->collect($api);
                    if (! $cache->put($key, $snapshot, self::TTL)) {
                        throw new RuntimeException('Provider snapshot cache unavailable.');
                    }

                    return $snapshot;
                } catch (Throwable $exception) {
                    $cache->put($key.':failed', true, 15);

                    throw $exception;
                }
            });

            if ($this->fresh($result)) {
                return $result;
            }
        } catch (Throwable $exception) {
            // Provider exceptions may contain credentials or response bodies.
            Log::warning('CRM provider inventory unavailable', [
                'exception_class' => $exception::class,
            ]);
        }

        throw ValidationException::withMessages(['provider' => 'دریافت اطلاعات اشتراک ممکن نشد؛ کمی بعد دوباره تلاش کنید.']);
    }

    /** @phpstan-assert-if-true Snapshot $snapshot */
    private function fresh(mixed $snapshot): bool
    {
        return is_array($snapshot)
            && is_int($snapshot['observed_at'] ?? null)
            && is_array($snapshot['services'] ?? null)
            && $snapshot['observed_at'] <= now()->timestamp
            && $snapshot['observed_at'] > now()->timestamp - self::TTL;
    }

    /** @return Snapshot */
    private function collect(RemnawaveUsersApi $api): array
    {
        $observed = now()->timestamp;
        $total = null;
        $offset = 0;
        $seen = [];
        $services = [];

        do {
            $batch = $api->list($offset, self::PAGE_SIZE);
            $total ??= $batch['total'];
            if ($total > self::LIMIT
                || $batch['total'] !== $total
                || count($batch['users']) !== min(self::PAGE_SIZE, $total - $offset)) {
                throw new RuntimeException('Incomplete provider inventory.');
            }

            foreach ($batch['users'] as $remote) {
                if (isset($seen[$remote->id])) {
                    throw new RuntimeException('Duplicate provider identity.');
                }
                $seen[$remote->id] = true;

                // Only canonical markers, never arbitrary descriptions or credentials.
                if (! preg_match('/^sk_[a-f0-9]{24}$/D', $remote->username)
                    || $remote->description === null
                    || ! preg_match('/^SkyNetwork ref:[a-f0-9]{64}$/D', $remote->description)) {
                    continue;
                }

                if (! preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/D', $remote->expireAt)) {
                    throw new RuntimeException('Invalid provider expiry.');
                }
                $expiry = new DateTimeImmutable($remote->expireAt);
                if (DateTimeImmutable::getLastErrors() !== false) {
                    throw new RuntimeException('Invalid provider expiry.');
                }

                $services[$remote->id] = [
                    'username' => $remote->username,
                    'marker' => $remote->description,
                    'status' => $remote->status,
                    'expires' => $expiry->getTimestamp(),
                    'limit' => $remote->trafficLimitBytes,
                    'used' => $remote->usedTrafficBytes,
                ];
            }
            $offset += count($batch['users']);
        } while ($offset < $total);

        return ['observed_at' => $observed, 'services' => $services];
    }

    /**
     * Service criteria retain their existential semantics; account criteria use
     * verified paid subscription evidence from the same snapshot.
     *
     * @param  Snapshot  $snapshot
     * @param  list<array{field:string,operator:string,value:mixed,valueTo?:mixed}>  $conditions
     * @return array<int,list<int>>
     */
    public function matchingBuyers(int $actorId, array $snapshot, array $conditions, bool $resellerOnly = false): array
    {
        $this->access->handle($actorId);
        $matches = [];
        foreach ($conditions as $index => $condition) {
            if (in_array($condition['field'], self::FIELDS, true)) {
                $matches[$index] = [];
            }
        }

        $accountIndexes = array_filter(array_keys($matches), static fn (int $index): bool => in_array($conditions[$index]['field'], self::ACCOUNT_FIELDS, true));
        $serviceIndexes = array_diff(array_keys($matches), $accountIndexes);
        $bindings = $accountIndexes === []
            ? $this->local->providerBindings($actorId, array_keys($snapshot['services']), $resellerOnly)
            : $this->local->providerAccountBindings($actorId);
        $accounts = [];

        foreach ($bindings->cursor() as $binding) {
            $buyer = (int) $binding->buyer_user_id;
            if ($accountIndexes !== []) {
                $accounts[$buyer] ??= ['active' => 0, 'expired' => 0, 'complete' => true];
            }
            $service = $snapshot['services'][(int) $binding->remote_user_id] ?? null;
            $reference = 'sales-order:'.$binding->order_id;
            if ($service === null || ($accountIndexes !== [] && $binding->state !== 'active')
                || $binding->reference !== $reference
                || $binding->remote_username !== $service['username']
                || ! RemnawaveSubscriptionLifecycle::matchesIdentity($reference, $service['username'], $service['marker'])) {
                if ($accountIndexes !== []) {
                    $accounts[$buyer]['complete'] = false;
                }

                continue;
            }

            foreach ($serviceIndexes as $index) {
                if ($this->matches($service, $snapshot['observed_at'], $conditions[$index])) {
                    $matches[$index][$buyer] = $buyer;
                }
            }

            if ($accountIndexes !== []) {
                if (! in_array($service['status'], ['ACTIVE', 'EXPIRED', 'DISABLED', 'LIMITED'], true)) {
                    $accounts[$buyer]['complete'] = false;

                    continue;
                }
                if ($service['status'] === 'EXPIRED' || $service['expires'] <= $snapshot['observed_at']) {
                    $accounts[$buyer]['expired']++;
                } elseif ($service['status'] === 'ACTIVE' && ($service['limit'] === 0 || $service['used'] < $service['limit'])) {
                    $accounts[$buyer]['active']++;
                }
            }
        }

        foreach ($accountIndexes as $index) {
            $condition = $conditions[$index];
            foreach ($accounts as $buyer => $account) {
                if ($condition['field'] === 'rw_has_active' && $account['active'] > 0) {
                    if ((int) $condition['value'] === 1) {
                        $matches[$index][$buyer] = $buyer;
                    }

                    continue;
                }
                // A missing binding or unverified state is not a zero count.
                if (! $account['complete']) {
                    continue;
                }
                $actual = match ($condition['field']) {
                    'rw_has_active' => 0,
                    'rw_active_count' => $account['active'],
                    'rw_expired_count' => $account['expired'],
                    default => throw new \LogicException('Unexpected CRM account subscription criterion.'),
                };
                if (self::matchesNumber($actual, $condition)) {
                    $matches[$index][$buyer] = $buyer;
                }
            }
        }

        return array_map(static fn (array $ids): array => array_values($ids), $matches);
    }

    /**
     * @param  Service  $service
     * @param  array{field:string,operator:string,value:mixed,valueTo?:mixed}  $condition
     */
    private function matches(array $service, int $observed, array $condition): bool
    {
        if ($condition['field'] === 'rw_status') {
            return $service['status'] === $condition['value'];
        }
        if (! in_array($service['status'], ['ACTIVE', 'LIMITED'], true) || $service['expires'] <= $observed) {
            return false;
        }
        if ($condition['field'] === 'rw_remaining_mb' && $service['limit'] === 0) {
            return false; // unlimited is not zero
        }

        $actual = $condition['field'] === 'rw_days_left'
            ? intdiv($service['expires'] - $observed + 86399, 86400)
            : intdiv(max(0, $service['limit'] - $service['used']), 1048576);

        return self::matchesNumber($actual, $condition);
    }

    /** @param array{field:string,operator:string,value:mixed,valueTo?:mixed} $condition */
    private static function matchesNumber(int $actual, array $condition): bool
    {
        $value = (int) $condition['value'];

        return match ($condition['operator']) {
            'neq' => $actual !== $value,
            'gt' => $actual > $value,
            'gte' => $actual >= $value,
            'lt' => $actual < $value,
            'between' => $actual >= $value && $actual <= (int) $condition['valueTo'],
            'lte' => $actual <= $value,
            default => $actual === $value,
        };
    }
}
