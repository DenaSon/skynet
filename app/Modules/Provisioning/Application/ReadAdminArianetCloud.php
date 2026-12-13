<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Application;

use App\Modules\Identity\Application\AssertCatalogManagementAccess;
use App\Modules\Provisioning\Infrastructure\Arianet\ArianetCloudReadClient;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * ARI-02A: trusted-root read projections of Cloud data.
 * Never pass provider envelopes, authentication or arbitrary errors to Telegram.
 * No persistence, write client, scheduler or provider mutations.
 */
final readonly class ReadAdminArianetCloud
{
    private const SERVER_PAGE_SIZE = 8;

    private const ACTION_PAGE_SIZE = 5;

    private const PLAN_PAGE_SIZE = 5;

    public function __construct(
        private AssertCatalogManagementAccess $access,
        private ArianetCloudReadClient $cloud,
    ) {}

    /** @return array<string, mixed> */
    public function browse(int $actorId, int $page): array
    {
        $this->access->handle($actorId);
        $this->pageNumber($page);
        $result = $this->page($this->cloud->servers($page, self::SERVER_PAGE_SIZE), $page, self::SERVER_PAGE_SIZE);
        $items = array_map(fn (array $row): array => $this->serverSummary($row), $result['items']);
        $monthly = null;

        // A single-server account can show its complete estimate with one
        // additional GET; never fan out N per-server cost reads on a list page.
        if ($result['pages'] === 1 && count($items) === 1) {
            try {
                $cost = $this->costs($actorId, $items[0]['id']);
                $monthly = $cost['monthlyRials'];
            } catch (Throwable) {
                // Unknown is safer than an incomplete or guessed aggregate.
            }
        }

        return ['items' => $items, 'page' => $page, 'pages' => $result['pages'],
            'total' => $result['total'], 'monthlyRials' => $monthly];
    }

    /** @return array{items:list<array<string,mixed>>,page:int,pages:int,total:?int} */
    public function floatingIps(int $actorId, int $page): array
    {
        $this->access->handle($actorId);
        $this->pageNumber($page);
        $result = $this->page($this->cloud->floatingIps($page, self::SERVER_PAGE_SIZE), $page, self::SERVER_PAGE_SIZE);

        return [
            'items' => array_map(fn (array $row): array => $this->floatingSummary($row), $result['items']),
            'page' => $page,
            'pages' => $result['pages'],
            'total' => $result['total'],
        ];
    }

    /** Bounded account inventory for exact same-server address matching.
     *
     * @return array{servers:list<array<string,mixed>>,floating:list<array<string,mixed>>}
     */
    public function floatingSwitchInventory(int $actorId): array
    {
        $this->access->handle($actorId);

        return $this->floatingSwitchInventoryForMonitoring();
    }

    /**
     * Internal scheduled read-only discovery; never a Telegram/API entry point.
     *
     * @return array{servers:list<array<string,mixed>>,floating:list<array<string,mixed>>}
     */
    public function floatingSwitchInventoryForMonitoring(): array
    {
        $servers = [];
        $floating = [];
        foreach (['servers', 'floatingIps'] as $kind) {
            $rows = [];
            $pages = 1;
            for ($page = 1; $page <= $pages; $page++) {
                $envelope = $kind === 'servers' ? $this->cloud->servers($page, 100) : $this->cloud->floatingIps($page, 100);
                $result = $this->page($envelope, $page, 100);
                if ($page === 1) {
                    $pages = $result['pages'];
                    if ($pages > 5) {
                        throw new RuntimeException('Cloud address inventory exceeds the bounded switch view.');
                    }
                } elseif ($result['pages'] !== $pages) {
                    throw new RuntimeException('Cloud address inventory changed during discovery.');
                }
                foreach ($result['items'] as $item) {
                    $row = $kind === 'servers' ? $this->serverSummary($item) : $this->floatingSummary($item);
                    if (isset($rows[$row['id']])) {
                        throw new RuntimeException('Duplicate Cloud address inventory ID.');
                    }
                    $rows[$row['id']] = $row;
                }
            }
            if ($kind === 'servers') {
                $servers = array_values($rows);
            } else {
                $floating = array_values($rows);
            }
        }

        return ['servers' => $servers, 'floating' => $floating];
    }

    public function assertIdleFloating(int $id): void
    {
        $actions = $this->cloud->floatingIpActions($id)['data'] ?? null;
        if (! is_array($actions) || ! array_is_list($actions) || count($actions) > 500) {
            throw new RuntimeException('Floating IP action history is unverified.');
        }
        foreach ($actions as $action) {
            if (! is_array($action) || ! in_array($action['status'] ?? null, ['success', 'error'], true)) {
                throw new RuntimeException('Floating IP has an active or unverified action.');
            }
        }
    }

    /**
     * Prove only the addresses being moved. Never infer ownership from a past allocation.
     *
     * @param  list<string>  $addresses
     * @return array{serverId:int,primary:string,allocations:array<string,int>}
     */
    public function replacementSource(int $actorId, array $addresses): array
    {
        $inventory = $this->floatingSwitchInventory($actorId);
        $owners = [];
        $servers = [];
        foreach ($inventory['servers'] as $server) {
            $servers[$server['id']] = $server;
            $owners[$server['ipv4']][] = ['serverId' => $server['id'], 'id' => 0];
        }
        foreach ($inventory['floating'] as $row) {
            if ($row['type'] === 'ipv4') {
                $owners[$row['ip']][] = $row;
            }
        }

        $source = null;
        $allocations = [];
        foreach (array_unique($addresses) as $address) {
            $matches = $owners[$address] ?? [];
            if (count($matches) !== 1 || filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE) === false) {
                throw new RuntimeException('Replacement source ownership is unverified.');
            }
            $match = $matches[0];
            $server = $servers[$match['serverId']] ?? null;
            if ($server === null || ($source !== null && $source['id'] !== $server['id'])
                || ($match['id'] !== 0 && ($match['status'] !== 'active' || $match['datacenter'] !== $server['datacenter']))) {
                throw new RuntimeException('Replacement source ownership is unverified.');
            }
            $source = $server;
            $allocations[$address] = $match['id'];
        }
        if ($source === null) {
            throw new RuntimeException('Replacement source ownership is unverified.');
        }
        foreach ($allocations as $id) {
            if ($id !== 0) {
                $this->assertIdleFloating($id);
            }
        }
        ksort($allocations);

        return ['serverId' => $source['id'], 'primary' => $source['ipv4'], 'allocations' => $allocations];
    }

    /** @return array<string,mixed> */
    public function floatingIp(int $actorId, int $id): array
    {
        $this->access->handle($actorId);
        $row = $this->object($this->cloud->floatingIp($this->positiveId($id)), $id);
        $summary = $this->floatingSummary($row);
        $price = null;
        try {
            $price = $this->floatingPrices()[$summary['datacenter']][$summary['type']] ?? null;
        } catch (Throwable) {
            // The verified address and assignment remain visible if pricing is unavailable.
        }

        return $summary + [
            'createdAt' => self::short($row['created_at'] ?? null, 40),
            'ptr' => self::short($row['dns_ptr'] ?? null, 100),
            'protected' => is_bool($row['protection_delete'] ?? null) ? $row['protection_delete'] : null,
            'price' => $price,
        ];
    }

    /** @return array{items:list<array<string,mixed>>,page:int,pages:int} */
    public function floatingCatalog(int $actorId, int $page): array
    {
        $this->access->handle($actorId);
        $this->pageNumber($page);
        $items = $this->floatingCatalogRows();
        $pages = max(1, (int) ceil(count($items) / self::PLAN_PAGE_SIZE));
        if ($page > $pages) {
            throw new InvalidArgumentException('Cloud catalog page out of range.');
        }

        return ['items' => array_slice(array_values($items), ($page - 1) * self::PLAN_PAGE_SIZE, self::PLAN_PAGE_SIZE),
            'page' => $page, 'pages' => $pages];
    }

    /** @return array{datacenter:string,hourly:float|int,monthly:float|int} */
    public function floatingPurchaseQuote(int $actorId, string $datacenter): array
    {
        $this->access->handle($actorId);
        $dc = self::floatingDatacenter($datacenter);
        $row = $this->floatingCatalogRows()[$dc] ?? null;
        if ($row === null || $row['supported'] !== true) {
            throw new RuntimeException('Floating IPv4 support is unavailable or unverified.');
        }
        if ($row['ipv4'] === null) {
            throw new RuntimeException('Floating IPv4 price cannot be verified.');
        }
        if ($row['used'] === null || $row['limit'] === null) {
            throw new RuntimeException('Floating IPv4 quota cannot be verified.');
        }
        if ($row['used'] >= $row['limit']) {
            throw new RuntimeException('Floating IPv4 quota is exhausted.');
        }

        return ['datacenter' => $dc, 'hourly' => $row['ipv4']['hourly'], 'monthly' => $row['ipv4']['monthly']];
    }

    /** @return array<string,array{datacenter:string,name:string,supported:?bool,used:?int,limit:?int,ipv4:array{hourly:float|int,monthly:float|int}|null,ipv6:array{hourly:float|int,monthly:float|int}|null}> */
    private function floatingCatalogRows(): array
    {
        $datacenters = $this->listData($this->cloud->datacenters(), 'datacenters');
        if (count($datacenters) > 30) {
            throw new RuntimeException('Cloud datacenter catalog exceeds the bounded view.');
        }
        $prices = $this->floatingPrices();
        $limits = $this->listData($this->cloud->limits(), 'limits');
        $quotas = [];
        foreach ($limits as $row) {
            if (! is_array($row) || ! is_array($row['limits'] ?? null)) {
                throw new RuntimeException('Invalid Cloud limit catalog.');
            }
            $dc = self::floatingDatacenter($row['datacenter'] ?? null);
            foreach ($row['limits'] as $limit) {
                if (! is_array($limit) || ($limit['resource'] ?? null) !== 'floating_ips') {
                    continue;
                }
                if (isset($quotas[$dc])) {
                    throw new RuntimeException('Duplicate Cloud Floating IP quota.');
                }
                $quotas[$dc] = [
                    'used' => self::nonnegative($limit['used'] ?? null),
                    'limit' => self::nonnegative($limit['limit'] ?? null),
                ];
            }
        }

        $items = [];
        foreach ($datacenters as $row) {
            $dc = self::floatingDatacenter(is_array($row) ? ($row['code'] ?? null) : $row);
            $features = is_array($row) ? ($row['features'] ?? null) : null;
            if (isset($items[$dc])) {
                throw new RuntimeException('Duplicate Cloud datacenter.');
            }
            $items[$dc] = [
                'datacenter' => $dc,
                'name' => self::short(is_array($row) ? ($row['name'] ?? $dc) : $dc, 35),
                'supported' => is_array($features) ? in_array('floating_ips', $features, true) : null,
                'used' => $quotas[$dc]['used'] ?? null,
                'limit' => $quotas[$dc]['limit'] ?? null,
                'ipv4' => $prices[$dc]['ipv4'] ?? null,
                'ipv6' => $prices[$dc]['ipv6'] ?? null,
            ];
        }

        return $items;
    }

    /** @param array<string,mixed> $row
     * @return array{id:int,name:string,datacenter:string,type:string,ip:?string,serverId:?int,status:string}
     */
    private function floatingSummary(array $row): array
    {
        $id = self::positive($row['id'] ?? null);
        $type = $row['type'] ?? null;
        if ($id === null || ! in_array($type, ['ipv4', 'ipv6'], true)
            || ! array_key_exists('server_id', $row)
            || ($row['server_id'] !== null && self::positive($row['server_id']) === null)) {
            throw new RuntimeException('Invalid Floating IP identity or assignment.');
        }

        return [
            'id' => $id,
            'name' => self::short($row['name'] ?? null, 48),
            'datacenter' => self::floatingDatacenter($row['datacenter'] ?? null),
            'type' => $type,
            'ip' => self::ip($row['ip'] ?? null, $type === 'ipv4' ? FILTER_FLAG_IPV4 : FILTER_FLAG_IPV6),
            'serverId' => self::positive($row['server_id']),
            'status' => self::short($row['status'] ?? null, 25),
        ];
    }

    /** @return array<string,array<string,array{hourly:float|int,monthly:float|int}>> */
    private function floatingPrices(): array
    {
        $rows = $this->listData($this->cloud->pricing(), 'pricing');
        $prices = [];
        foreach ($rows as $row) {
            if (! is_array($row) || ! in_array($row['sku'] ?? null, ['floating_ipv4', 'floating_ipv6'], true)
                || ($row['is_active'] ?? null) !== true || ($row['currency'] ?? null) !== 'IRR'
                || ($row['unit'] ?? null) !== 'hour') {
                continue;
            }
            $dc = self::floatingDatacenter($row['datacenter'] ?? null);
            $type = $row['sku'] === 'floating_ipv4' ? 'ipv4' : 'ipv6';
            $hourly = $row['hourly_price'] ?? null;
            $monthly = $row['monthly_price'] ?? null;
            if ((! is_int($hourly) && ! is_float($hourly)) || (! is_int($monthly) && ! is_float($monthly))
                || ! is_finite((float) $hourly) || ! is_finite((float) $monthly)
                || $hourly < 0 || $monthly < 0 || isset($prices[$dc][$type])) {
                throw new RuntimeException('Cloud Floating IP price cannot be verified.');
            }
            $prices[$dc][$type] = ['hourly' => $hourly, 'monthly' => $monthly];
        }

        return $prices;
    }

    private static function floatingDatacenter(mixed $value): string
    {
        if (! is_string($value) || preg_match('/^[a-z][a-z0-9-]{0,31}$/D', $value) !== 1) {
            throw new RuntimeException('Invalid Cloud datacenter code.');
        }

        return $value;
    }

    /** @return array<string, mixed> */
    public function detail(int $actorId, int $serverId): array
    {
        $this->access->handle($actorId);
        $row = $this->object($this->cloud->server($this->positiveId($serverId)), $serverId);
        $summary = $this->serverSummary($row);
        $change = $row['ip_change'] ?? null;
        if (! is_array($change) || array_is_list($change)) {
            $change = [];
        }

        return $summary + [
            'ipv6' => self::ip($row['ipv6'] ?? null, FILTER_FLAG_IPV6),
            'diskGb' => self::nonnegative($row['disk_gb'] ?? null),
            'planId' => self::positive($row['plan_id'] ?? null),
            'pending' => is_bool($change['pending'] ?? null) ? $change['pending'] : null,
        ];
    }

    /** @return array<string, mixed> */
    public function costs(int $actorId, int $serverId): array
    {
        $this->access->handle($actorId);
        $data = $this->object($this->cloud->costs($this->positiveId($serverId)), $serverId, 'server_id');
        $totals = $data['totals'] ?? null;
        if (! is_array($totals) || ! array_is_list($totals) || count($totals) > 10) {
            throw new RuntimeException('Invalid Cloud cost totals.');
        }
        $hourly = null;
        $monthly = null;
        foreach ($totals as $total) {
            if (! is_array($total) || array_is_list($total)) {
                throw new RuntimeException('Invalid Cloud cost currency.');
            }
            if (($total['currency'] ?? null) === 'IRR') {
                $hourly = self::nonnegative($total['hourly_price'] ?? null);
                $monthly = self::nonnegative($total['monthly_price'] ?? null);
            }
        }

        $lines = $data['lines'] ?? null;
        if (! is_array($lines) || ! array_is_list($lines) || count($lines) > 50) {
            throw new RuntimeException('Invalid Cloud cost line items.');
        }
        $items = [];
        foreach (array_slice($lines, 0, 8) as $line) {
            if (! is_array($line) || array_is_list($line)) {
                throw new RuntimeException('Invalid Cloud cost line.');
            }
            if (($line['currency'] ?? null) !== 'IRR') {
                continue;
            }
            $items[] = [
                'name' => self::short($line['name'] ?? null, 40),
                'type' => self::short($line['type'] ?? null, 24),
                'monthlyRials' => self::nonnegative($line['monthly_price'] ?? null),
            ];
        }

        return [
            'serverId' => $serverId,
            'hourlyRials' => $hourly,
            'monthlyRials' => $monthly,
            'hoursPerMonth' => self::positive($data['hours_per_month'] ?? null),
            'lines' => $items,
            'additionalLines' => max(0, count($lines) - 8),
            'snapshots' => self::nonnegative($data['snapshots']['count'] ?? null),
            'backups' => self::nonnegative($data['kept_backups']['count'] ?? null),
        ];
    }

    /** @return array<string, mixed> */
    public function history(int $actorId, int $serverId, int $page): array
    {
        $this->access->handle($actorId);
        $this->positiveId($serverId);
        $this->pageNumber($page);
        $response = $this->cloud->serverActions($serverId, $page, self::ACTION_PAGE_SIZE);
        if (array_key_exists('meta', $response)) {
            // Preserve strict provider pagination validation when metadata exists.
            $result = $this->page($response, $page, self::ACTION_PAGE_SIZE);
        } else {
            // Live Cloud server action history returns a flat data list without
            // meta.pagination, despite page/per_page query parameters.
            // Paginate only the received list locally; never invent totals.
            $all = $this->listData($response, 'items');
            $pages = max(1, (int) ceil(count($all) / self::ACTION_PAGE_SIZE));
            if ($pages > 100 || $page > $pages) {
                throw new RuntimeException('Cloud action history page is not available.');
            }
            $result = [
                'items' => array_slice($all, ($page - 1) * self::ACTION_PAGE_SIZE, self::ACTION_PAGE_SIZE),
                'pages' => $pages,
            ];
        }
        $items = [];
        foreach ($result['items'] as $row) {
            $id = self::positive($row['id'] ?? null);
            if ($id === null) {
                throw new RuntimeException('Invalid Cloud action ID.');
            }
            $items[] = [
                'id' => $id,
                'command' => self::short($row['command'] ?? null, 30),
                'status' => self::short($row['status'] ?? null, 20),
                'startedAt' => self::short($row['started_at'] ?? null, 50),
            ];
        }

        return ['items' => $items, 'page' => $page, 'pages' => $result['pages']];
    }

    /** @return array<string, mixed> */
    public function plans(int $actorId, string $datacenter, int $page): array
    {
        $this->access->handle($actorId);
        $this->pageNumber($page);
        if (preg_match('/^[a-z][a-z0-9-]{0,31}$/D', $datacenter) !== 1) {
            throw new InvalidArgumentException('Invalid Cloud datacenter code.');
        }
        $list = $this->listData($this->cloud->plans($datacenter), 'plans');
        if (count($list) > 200) {
            throw new RuntimeException('Cloud plan catalog exceeds the bounded view.');
        }
        $pages = max(1, (int) ceil(count($list) / self::PLAN_PAGE_SIZE));
        if ($page > $pages) {
            throw new InvalidArgumentException('Cloud plan page out of range.');
        }
        $items = [];
        foreach (array_slice($list, ($page - 1) * self::PLAN_PAGE_SIZE, self::PLAN_PAGE_SIZE) as $row) {
            if (! is_array($row) || array_is_list($row)) {
                throw new RuntimeException('Invalid Cloud plan.');
            }
            $id = self::positive($row['id'] ?? null);
            if ($id === null) {
                throw new RuntimeException('Invalid Cloud plan ID.');
            }
            $items[] = [
                'id' => $id,
                'name' => self::short($row['name'] ?? null, 35),
                // Live Cloud /plans uses vcpu and ram_mb. Keep the older
                // fixture keys as a harmless fallback for compatible payloads.
                'cores' => self::positive($row['vcpu'] ?? $row['cores'] ?? null),
                'memoryMb' => self::nonnegative($row['ram_mb'] ?? $row['memory_mb'] ?? null),
                'diskGb' => self::nonnegative($row['disk_gb'] ?? null),
                'hourlyRials' => self::planPrice($row, $datacenter, 'hourly'),
                'monthlyRials' => self::planPrice($row, $datacenter, 'monthly'),
            ];
        }

        return ['items' => $items, 'page' => $page, 'pages' => $pages, 'datacenter' => $datacenter];
    }

    /** @return array{items:list<array<string,mixed>>,pages:int,total:int|null} */
    private function page(array $envelope, int $requested, int $size): array
    {
        $items = $this->listData($envelope, 'items');
        $meta = $envelope['meta']['pagination'] ?? null;
        if (! is_array($meta) || ! is_int($meta['page'] ?? null) || $meta['page'] !== $requested
            || ! is_int($meta['last_page'] ?? null) || $meta['last_page'] < 0
            || $meta['last_page'] > 100 || count($items) > $size) {
            throw new RuntimeException('Invalid Cloud pagination.');
        }
        $pages = max(1, $meta['last_page']);
        if ($requested > $pages) {
            throw new RuntimeException('Cloud page is not available.');
        }
        $out = [];
        foreach ($items as $row) {
            if (! is_array($row) || array_is_list($row)) {
                throw new RuntimeException('Invalid Cloud list item.');
            }
            $out[] = $row;
        }

        return ['items' => $out, 'pages' => $pages, 'total' => self::nonnegative($meta['total'] ?? null)];
    }

    /** @return list<mixed> */
    private function listData(array $envelope, string $key): array
    {
        $data = $envelope['data'] ?? null;
        if (! is_array($data)) {
            throw new RuntimeException('Invalid Cloud list.');
        }
        $list = array_is_list($data) ? $data : ($data[$key] ?? null);
        if (! is_array($list) || ! array_is_list($list)) {
            throw new RuntimeException('Invalid Cloud list shape.');
        }

        return $list;
    }

    /** @return array<string, mixed> */
    private function object(array $envelope, int $id, string $idField = 'id'): array
    {
        $data = $envelope['data'] ?? null;
        if (! is_array($data) || array_is_list($data) || ($data[$idField] ?? null) !== $id) {
            throw new RuntimeException('Invalid Cloud resource identity.');
        }

        return $data;
    }

    /** @param array<string,mixed> $row
     * @return array{id:int,name:string,status:string,datacenter:string,ipv4:string|null}
     */
    private function serverSummary(array $row): array
    {
        $id = self::positive($row['id'] ?? null);
        if ($id === null) {
            throw new RuntimeException('Invalid Cloud server ID.');
        }

        return [
            'id' => $id,
            'name' => self::short($row['name'] ?? null, 48),
            'status' => self::short($row['status'] ?? null, 25),
            'datacenter' => self::short($row['datacenter'] ?? null, 32),
            'ipv4' => self::ip($row['ipv4'] ?? null, FILTER_FLAG_IPV4),
        ];
    }

    private function positiveId(int $id): int
    {
        if ($id < 1) {
            throw new InvalidArgumentException('Cloud ID must be positive.');
        }

        return $id;
    }

    private function pageNumber(int $page): void
    {
        if ($page < 1 || $page > 100) {
            throw new InvalidArgumentException('Cloud page out of range.');
        }
    }

    private static function positive(mixed $value): ?int
    {
        return is_int($value) && $value > 0 ? $value : null;
    }

    private static function nonnegative(mixed $value): ?int
    {
        return is_int($value) && $value >= 0 ? $value : null;
    }

    private static function ip(mixed $value, int $flag): ?string
    {
        return is_string($value) && filter_var($value, FILTER_VALIDATE_IP, $flag) !== false ? $value : null;
    }

    private static function short(mixed $value, int $limit): string
    {
        if (! is_string($value) || trim($value) === '') {
            return 'نامشخص';
        }
        $clean = trim((string) preg_replace('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]+/u', ' ', $value));

        return mb_substr($clean, 0, $limit);
    }

    /** @param array<string,mixed> $plan */
    private static function planPrice(array $plan, string $datacenter, string $period): ?int
    {
        $name = $period === 'hourly' ? 'price_hourly' : 'price_monthly';
        // Verified live /plans returns flat hourly_price/monthly_price in IRR.
        // Do not display a number as tomans unless the currency is explicit.
        $liveKey = $period === 'hourly' ? 'hourly_price' : 'monthly_price';
        $livePrice = $plan[$liveKey] ?? null;
        if (is_int($livePrice) && $livePrice >= 0 && ($plan['currency'] ?? null) === 'IRR') {
            return $livePrice;
        }
        $plain = $plan[$name] ?? null;
        if (is_int($plain) && $plain >= 0 && ($plan['currency'] ?? null) === 'IRR') {
            return $plain;
        }
        $prices = $plan['prices'] ?? null;
        if (is_array($prices) && array_is_list($prices)) {
            foreach ($prices as $price) {
                if (! is_array($price) || ($price['location'] ?? null) !== $datacenter) {
                    continue;
                }
                $value = $price[$name] ?? null;
                if (is_array($value) && ($value['currency'] ?? null) === 'IRR') {
                    return self::nonnegative($value['net'] ?? null);
                }
            }
        }

        return null;
    }
}
