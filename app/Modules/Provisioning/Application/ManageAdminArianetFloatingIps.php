<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Application;

use App\Modules\Identity\Application\AssertCatalogManagementAccess;
use App\Modules\Provisioning\Infrastructure\Arianet\ArianetCloudReadClient;
use App\Modules\Provisioning\Infrastructure\Arianet\ArianetCloudWriteClient;
use App\Modules\Provisioning\Infrastructure\Arianet\ArianetCloudWriteRejected;
use App\Modules\Provisioning\Infrastructure\NodeSetup\FloatingIpv4Guest;
use App\Support\CriticalOperationLog;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Floating resources may exist without a server. A small independent journal
 * reuses the established durable intent/one-shot dispatch/GET verification pattern.
 */
final readonly class ManageAdminArianetFloatingIps
{
    private const TABLE = 'arianet_cloud_floating_operations';

    public function __construct(
        private AssertCatalogManagementAccess $access,
        private ArianetCloudReadClient $read,
        private ArianetCloudWriteClient $write,
        private ReadAdminArianetCloud $inventory,
        private FloatingIpv4Guest $guest,
    ) {}

    public static function enabled(): bool
    {
        return config('services.arianet_cloud.floating_operations_enabled') === true
            && filled(config('services.arianet_cloud.read_token'));
    }

    public static function guestEnabled(): bool
    {
        return config('services.arianet_cloud.floating_guest_enabled') === true
            && filled(config('services.arianet_cloud.read_token'));
    }

    private static function isGuest(string $operation): bool
    {
        return in_array($operation, ['configure', 'remove'], true);
    }

    /** @return array{id:int,token:string,snapshot:array<string,mixed>} */
    public function prepareGuest(int $actor, int $id, string $operation): array
    {
        $this->access->handle($actor);
        if (! self::guestEnabled() || ! self::isGuest($operation)) {
            throw new RuntimeException('Floating IPv4 guest operations are disabled or invalid.');
        }
        $snapshot = $this->guestSnapshot($id);
        $host = $this->guest->host($snapshot['targetIp']);

        return $this->prepare($actor, $operation, $id, 'ip:'.$id, bin2hex(random_bytes(12)),
            $snapshot + ['knownHost' => $host['knownHost'], 'fingerprint' => $host['fingerprint']]);
    }

    /** @return array{id:int,token:string,snapshot:array<string,mixed>} */
    public function preparePurchase(int $actor, string $datacenter): array
    {
        $this->guard($actor);
        $token = bin2hex(random_bytes(12));
        $quote = $this->inventory->floatingPurchaseQuote($actor, $datacenter);

        return $this->prepare($actor, 'create', null, 'buy:'.$datacenter, $token,
            $quote + ['name' => 'denagate-fip-'.bin2hex(random_bytes(12))]);
    }

    /** @return array{id:int,token:string,snapshot:array<string,mixed>} */
    public function prepareOperation(int $actor, int $id, string $operation, ?int $target = null): array
    {
        $this->guard($actor);
        $snapshot = $this->operationSnapshot($id, $operation, $target);

        return $this->prepare($actor, $operation, $id, 'ip:'.$id, bin2hex(random_bytes(12)), $snapshot);
    }

    /** @return array{items:list<array<string,mixed>>,page:int,pages:int} */
    public function targets(int $actor, int $id, int $page): array
    {
        $this->guard($actor);
        $ip = $this->identity($id);
        $result = $this->read->servers($page, 8);
        $rows = $result['data'] ?? null;
        $meta = $result['meta']['pagination'] ?? null;
        if (! is_array($rows) || ! array_is_list($rows) || count($rows) > 8
            || ! is_int($meta['last_page'] ?? null) || ($meta['page'] ?? null) !== $page
            || $page > max(1, $meta['last_page']) || $meta['last_page'] > 100) {
            throw new RuntimeException('Cloud server list is unverified.');
        }
        $items = [];
        foreach ($rows as $row) {
            if (is_array($row) && is_int($row['id'] ?? null) && $row['id'] > 0
                && ($row['datacenter'] ?? null) === $ip['datacenter'] && $row['id'] !== $ip['serverId']
                && self::publicIpv4($row['ipv4'] ?? null)
                && in_array($row['status'] ?? null, ['running', 'off', 'stopped', 'powered_off', 'poweredoff'], true)
                && ($row['locked'] ?? false) === false) {
                $items[] = ['id' => $row['id'], 'name' => self::label($row['name'] ?? null), 'ipv4' => $row['ipv4']];
            }
        }

        return ['items' => $items, 'page' => $page, 'pages' => max(1, $meta['last_page'])];
    }

    /** @param array<string,mixed> $snapshot
     * @return array{id:int,token:string,snapshot:array<string,mixed>}
     */
    private function prepare(int $actor, string $operation, ?int $id, string $key, string $token, array $snapshot): array
    {
        // Expire only never-dispatched intents; the unique nullable key is the
        // existing database idempotency pattern, not a new cache lock.
        DB::table(self::TABLE)->where('active_key', $key)->where('status', 'prepared')
            ->where('expires_at', '<=', now())->update(['status' => 'expired', 'active_key' => null, 'updated_at' => now()]);
        if ($id !== null && DB::table(self::TABLE)->where('floating_id', $id)->whereNotNull('active_key')->exists()) {
            throw new RuntimeException('A previous Floating IP operation requires review.');
        }
        try {
            $rowId = DB::table(self::TABLE)->insertGetId([
                'actor_user_id' => $actor, 'floating_id' => $id, 'active_key' => $key,
                'operation' => $operation, 'token_hash' => hash('sha256', $token),
                'snapshot' => self::encode($snapshot), 'status' => 'prepared',
                'expires_at' => now()->addMinutes(10), 'created_at' => now(), 'updated_at' => now(),
            ]);
        } catch (QueryException $exception) {
            if (DB::table(self::TABLE)->where('active_key', $key)->exists()) {
                throw new RuntimeException('A previous Floating IP operation requires review.', 0, $exception);
            }

            throw $exception;
        }

        return ['id' => (int) $rowId, 'token' => $token, 'snapshot' => $snapshot];
    }

    public function confirm(int $actor, int $id, string $token): void
    {
        $this->access->handle($actor);
        $row = $this->prepared($actor, $id, $token);
        if (self::isGuest($row->operation)) {
            $this->confirmGuest($actor, $id, $row);

            return;
        }
        $this->guard($actor);
        $snapshot = self::decode($row->snapshot);
        try {
            $fresh = $row->operation === 'create'
                ? $this->inventory->floatingPurchaseQuote($actor, $snapshot['datacenter']) + ['name' => $snapshot['name']]
                : $this->operationSnapshot((int) $row->floating_id, $row->operation, $snapshot['target'] ?? null);
            // MySQL JSON normalizes object key order.
            if ($row->floating_id !== null && DB::table(self::TABLE)->where('floating_id', $row->floating_id)
                ->where('id', '<>', $id)->whereNotNull('active_key')->exists()) {
                throw new RuntimeException('A previous Floating IP operation requires review.');
            }
            ksort($snapshot);
            ksort($fresh);
            if ($snapshot !== $fresh) {
                throw new RuntimeException('Floating IP quote or assignment changed.');
            }
        } catch (Throwable $exception) {
            $this->transition($id, 'prepared', 'expired', true);

            throw $exception;
        }
        $this->guard($actor);
        if (DB::table(self::TABLE)->where('id', $id)->where('actor_user_id', $actor)
            ->where('status', 'prepared')->where('expires_at', '>', now())
            ->update(['status' => 'reserved', 'updated_at' => now()]) !== 1) {
            throw new RuntimeException('Floating IP confirmation expired or consumed.');
        }

        try {
            if ($row->operation === 'create') {
                $receipt = $this->write->createFloatingIpv4($snapshot['datacenter'], $snapshot['name']);
                $floatingId = $receipt['floating_id'];
            } else {
                $floatingId = (int) $row->floating_id;
                $receipt = $this->write->floatingAction($floatingId, $row->operation, $snapshot['target'] ?? null);
            }
            DB::table(self::TABLE)->where('id', $id)->where('status', 'reserved')->update([
                'status' => 'accepted', 'floating_id' => $floatingId,
                'action_id' => $receipt['action_id'], 'updated_at' => now(),
            ]);
        } catch (ArianetCloudWriteRejected $exception) {
            DB::table(self::TABLE)->where('id', $id)->where('status', 'reserved')->update([
                'status' => 'failed', 'active_key' => null, 'failure_code' => $exception->providerCode ?? 'provider_rejected', 'updated_at' => now(),
            ]);
            CriticalOperationLog::failure('cloud_operation', 'cloud_write', ['operation_id' => $id], $exception);
        } catch (Throwable $exception) {
            $this->transition($id, 'reserved', 'uncertain', false);
            CriticalOperationLog::failure('cloud_operation', 'cloud_write', ['operation_id' => $id], $exception);
        }
    }

    private function confirmGuest(int $actor, int $id, object $row): void
    {
        if (! self::guestEnabled()) {
            throw new RuntimeException('Floating IPv4 guest operations are disabled.');
        }
        $snapshot = self::decode($row->snapshot);
        // Reuse the server operation lease; no new lock namespace or queue.
        Cache::lock('arianet:ipv4:'.$snapshot['serverId'], 120)->block(2, function () use ($actor, $id, $row, $snapshot): void {
            try {
                $this->assertGuestTarget($snapshot);
                ManageAdminArianetOperations::assertNoActive($snapshot['serverId']);
                ManageAdminArianetOperations::assertNoHostOperation($snapshot['targetIp']);
                ManageAdminArianetOperations::assertHostAvailable($snapshot['targetIp']);
            } catch (Throwable $exception) {
                $this->transition($id, 'prepared', 'expired', true);

                throw $exception;
            }
            $this->access->handle($actor);
            if (! self::guestEnabled() || DB::table(self::TABLE)->where('id', $id)->where('actor_user_id', $actor)
                ->where('status', 'prepared')->where('expires_at', '>', now())
                ->update(['status' => 'reserved', 'updated_at' => now()]) !== 1) {
                throw new RuntimeException('Floating IPv4 guest confirmation expired or consumed.');
            }

            try {
                $result = $this->guest->run($snapshot['targetIp'], $snapshot['ip'], $snapshot['id'],
                    $snapshot['knownHost'], $snapshot['fingerprint'], $row->operation);
                $this->recordGuestResult($id, 'reserved', $row->operation, $snapshot, $result);
            } catch (Throwable $exception) {
                $this->transition($id, 'reserved', 'uncertain', false);
                CriticalOperationLog::failure('cloud_operation', 'cloud_write', ['operation_id' => $id], $exception);
            }
        });
    }

    /** @return array<string,mixed> */
    private function guestSnapshot(int $id): array
    {
        $ip = $this->identity($id);
        $serverId = $ip['serverId'];
        if ($serverId === null) {
            throw new RuntimeException('Floating IPv4 is not assigned.');
        }
        $this->assertIdleFloating($id);
        $server = $this->read->server($serverId)['data'] ?? null;
        if (! is_array($server) || ($server['id'] ?? null) !== $serverId
            || ($server['datacenter'] ?? null) !== $ip['datacenter']
            || ($server['status'] ?? null) !== 'running' || ($server['locked'] ?? false) !== false
            || ! self::publicIpv4($server['ipv4'] ?? null) || $server['ipv4'] === $ip['ip']) {
            throw new RuntimeException('Assigned server or primary IPv4 is unverified.');
        }

        return $ip + ['targetName' => self::label($server['name'] ?? null), 'targetIp' => $server['ipv4']];
    }

    /** @param array<string,mixed> $snapshot */
    private function assertGuestTarget(array $snapshot): void
    {
        $current = $this->guestSnapshot($snapshot['id']);
        // Only endpoint identity and assignment are relevant, not display name.
        foreach (['id', 'ip', 'datacenter', 'serverId', 'targetIp'] as $key) {
            if ($current[$key] !== $snapshot[$key]) {
                throw new RuntimeException('Floating IPv4 guest assignment changed.');
            }
        }
    }

    /** @param array<string,mixed> $snapshot
     * @param  array{state:string,interface:string,os:string,reachability:string}  $result
     */
    private function recordGuestResult(int $id, string $from, string $operation, array $snapshot, array $result): void
    {
        $snapshot['guestResult'] = $result;
        $matches = $result['state'] === ($operation === 'configure' ? 'managed' : 'absent');
        $values = ['snapshot' => self::encode($snapshot), 'updated_at' => now()];
        if ($matches || $from === 'completed') {
            $values += ['status' => 'completed', 'active_key' => null];
        } else {
            $values['status'] = 'uncertain';
        }
        DB::table(self::TABLE)->where('id', $id)->where('status', $from)->update($values);
    }

    private function reconcileGuest(int $id, object $row): void
    {
        if (! in_array($row->status, ['reserved', 'uncertain', 'completed'], true)) {
            return;
        }
        // Never race the active synchronous SSH dispatch. A reserved receipt
        // may be inspected after the bounded command has had time to exit.
        if ($row->status === 'reserved' && now()->lessThan(Carbon::parse($row->updated_at)->addMinutes(2))) {
            return;
        }
        $snapshot = self::decode($row->snapshot);
        Cache::lock('arianet:ipv4:'.$snapshot['serverId'], 120)->block(2, function () use ($id, $row, $snapshot): void {
            $this->assertGuestTarget($snapshot);
            $result = $this->guest->run($snapshot['targetIp'], $snapshot['ip'], $snapshot['id'],
                $snapshot['knownHost'], $snapshot['fingerprint'], 'inspect');
            $this->recordGuestResult($id, $row->status, $row->operation, $snapshot, $result);
        });
    }

    public function cancel(int $actor, int $id, string $token): void
    {
        $this->access->handle($actor);
        $this->prepared($actor, $id, $token);
        $this->transition($id, 'prepared', 'cancelled', true);
    }

    /** @return list<array<string,mixed>> */
    public function history(int $actor, int $before = 0): array
    {
        $this->access->handle($actor);
        $query = DB::table(self::TABLE);
        if ($before > 0) {
            $query->where('id', '<', $before);
        }

        return $query->orderByDesc('id')->limit(9)->get()->map(fn (object $row): array => $this->projection($row))->all();
    }

    /** @return array<string,mixed> */
    public function status(int $actor, int $id): array
    {
        $this->access->handle($actor);

        return $this->projection($this->journalRow($id));
    }

    public function reconcile(int $actor, int $id): void
    {
        $this->access->handle($actor);
        $row = $this->journalRow($id);
        if ($row->status === 'prepared' && now()->greaterThanOrEqualTo($row->expires_at)) {
            $this->transition($id, 'prepared', 'expired', true);

            return;
        }
        if (self::isGuest($row->operation)) {
            $this->reconcileGuest($id, $row);

            return;
        }
        if ($row->status !== 'accepted' || $row->action_id === null || $row->floating_id === null) {
            return;
        }
        $action = $this->verifiedAction($row);
        if (($action['status'] ?? null) === 'error') {
            $this->transition($id, 'accepted', 'failed', true);
            CriticalOperationLog::failure('cloud_operation', 'cloud_result', ['operation_id' => $id], new RuntimeException('Cloud action reported failure.'));

            return;
        }
        if (($action['status'] ?? null) !== 'success') {
            return;
        }
        $snapshot = self::decode($row->snapshot);
        if ($row->operation === 'delete') {
            $verified = $this->read->floatingIpMissing((int) $row->floating_id);
        } else {
            $ip = $this->identity((int) $row->floating_id);
            $verified = $ip['datacenter'] === $snapshot['datacenter']
                && ($row->operation === 'create'
                    ? $ip['name'] === $snapshot['name'] && $ip['serverId'] === null
                    : $ip['ip'] === $snapshot['ip'] && $ip['serverId'] === ($snapshot['target'] ?? null));
        }
        if ($verified) {
            $this->transition($id, 'accepted', 'completed', true);
        }
    }

    /**
     * Close unresolved outcomes only by explicit operator review, never as
     * success or an automatic retry. No provider write or guessed receipt.
     */
    public function reviewUnknown(int $actor, int $id): void
    {
        $this->access->handle($actor);
        $row = $this->journalRow($id);
        if (! in_array($row->status, ['reserved', 'uncertain', 'accepted'], true)
            || now()->lessThan(Carbon::parse($row->updated_at)->addMinutes(10))) {
            throw new RuntimeException('Floating IP operation is not ready for review.');
        }
        if ($row->action_id !== null && ! in_array($this->verifiedAction($row)['status'] ?? null, ['success', 'error'], true)) {
            throw new RuntimeException('Floating IP action is not terminal.');
        }
        $actions = $this->read->runningFloatingActions($row->floating_id === null ? null : (int) $row->floating_id)['data'] ?? null;
        if (! is_array($actions) || $actions !== []) {
            throw new RuntimeException('Floating IP actions are still active or unknown.');
        }
        $this->access->handle($actor);
        $this->transition($id, $row->status, 'reviewed', true);
    }

    /** @return array<string,mixed> */
    private function verifiedAction(object $row): array
    {
        $action = $this->read->action((int) $row->action_id)['data'] ?? null;
        if (! is_array($action) || ($action['id'] ?? null) !== (int) $row->action_id
            || ($action['resource']['type'] ?? null) !== 'floating_ip'
            || ($action['resource']['id'] ?? null) !== (int) $row->floating_id
            || ($action['command'] ?? null) !== $row->operation) {
            throw new RuntimeException('Floating IP action identity is unverified.');
        }

        return $action;
    }

    /** @return array<string,mixed> */
    private function operationSnapshot(int $id, string $operation, ?int $target): array
    {
        if (! in_array($operation, ['assign', 'unassign', 'delete'], true)
            || ($operation === 'assign' ? ($target === null || $target < 1) : $target !== null)) {
            throw new RuntimeException('Invalid Floating IP operation.');
        }
        $ip = $this->identity($id);
        if (($operation === 'assign' && $ip['serverId'] === $target)
            || ($operation === 'unassign' && $ip['serverId'] === null)
            || ($operation === 'delete' && ($ip['serverId'] !== null || $ip['protected']))) {
            throw new RuntimeException('Floating IP assignment or delete protection prevents this operation.');
        }
        $this->assertIdleFloating($id);
        $serverName = null;
        $serverIp = null;
        if ($target !== null) {
            $server = $this->read->server($target)['data'] ?? null;
            if (! is_array($server) || ($server['id'] ?? null) !== $target
                || ($server['datacenter'] ?? null) !== $ip['datacenter']
                || ! self::publicIpv4($server['ipv4'] ?? null)
                || ! in_array($server['status'] ?? null, ['running', 'off', 'stopped', 'powered_off', 'poweredoff'], true)
                || ($server['locked'] ?? false) !== false) {
                throw new RuntimeException('Floating IP target server is not eligible.');
            }
            $serverName = self::label($server['name'] ?? null);
            $serverIp = $server['ipv4'];
        }

        return $ip + ['target' => $target, 'targetName' => $serverName, 'targetIp' => $serverIp];
    }

    private function assertIdleFloating(int $id): void
    {
        $actions = $this->read->floatingIpActions($id)['data'] ?? null;
        if (! is_array($actions) || ! array_is_list($actions) || count($actions) > 500) {
            throw new RuntimeException('Floating IP action history is unverified.');
        }
        foreach ($actions as $action) {
            if (! is_array($action) || ! in_array($action['status'] ?? null, ['success', 'error'], true)) {
                throw new RuntimeException('Floating IP has an active or unverified action.');
            }
        }
    }

    /** @return array{id:int,name:string,datacenter:string,ip:string,serverId:?int,protected:bool} */
    private function identity(int $id): array
    {
        $ip = $this->read->floatingIp($id)['data'] ?? null;
        if (! is_array($ip) || ($ip['id'] ?? null) !== $id || ($ip['type'] ?? null) !== 'ipv4'
            || ! is_string($ip['datacenter'] ?? null) || preg_match('/\A[a-z][a-z0-9-]{0,31}\z/D', $ip['datacenter']) !== 1
            || ! self::publicIpv4($ip['ip'] ?? null) || ! array_key_exists('server_id', $ip)
            || ($ip['server_id'] !== null && (! is_int($ip['server_id']) || $ip['server_id'] < 1))
            || ! is_bool($ip['protection_delete'] ?? null)) {
            throw new RuntimeException('Floating IPv4 identity is unverified.');
        }

        return ['id' => $id, 'name' => self::label($ip['name'] ?? null), 'datacenter' => $ip['datacenter'],
            'ip' => $ip['ip'], 'serverId' => $ip['server_id'], 'protected' => $ip['protection_delete']];
    }

    private static function publicIpv4(mixed $value): bool
    {
        return is_string($value) && filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE) === $value
            && (int) explode('.', $value)[0] < 224;
    }

    private static function label(mixed $value): string
    {
        return is_string($value) ? mb_substr(trim((string) preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', $value)), 0, 64) : '';
    }

    private function guard(int $actor): void
    {
        $this->access->handle($actor);
        if (! self::enabled()) {
            throw new RuntimeException('Floating IP operations are disabled.');
        }
    }

    private function journalRow(int $id): object
    {
        $row = DB::table(self::TABLE)->where('id', $id)->first();
        if ($row === null) {
            throw new RuntimeException('Floating IP operation does not exist.');
        }

        return $row;
    }

    private function prepared(int $actor, int $id, string $token): object
    {
        $row = $this->journalRow($id);
        if ((int) $row->actor_user_id !== $actor || $row->status !== 'prepared' || preg_match('/\A[a-f0-9]{24}\z/D', $token) !== 1
            || ! hash_equals($row->token_hash, hash('sha256', $token))) {
            throw new RuntimeException('Floating IP confirmation is invalid or consumed.');
        }

        return $row;
    }

    private function transition(int $id, string $from, string $to, bool $terminal): void
    {
        $values = ['status' => $to, 'updated_at' => now()];
        if ($terminal) {
            $values['active_key'] = null;
        }
        DB::table(self::TABLE)->where('id', $id)->where('status', $from)->update($values);
    }

    /** @return array<string,mixed> */
    private function projection(object $row): array
    {
        return ['id' => (int) $row->id, 'operation' => $row->operation, 'status' => $row->status,
            'floatingId' => $row->floating_id === null ? null : (int) $row->floating_id,
            'actionId' => $row->action_id === null ? null : (int) $row->action_id,
            'snapshot' => self::decode($row->snapshot), 'createdAt' => $row->created_at,
            'failureCode' => $row->failure_code];
    }

    /** @param array<string,mixed> $snapshot */
    private static function encode(array $snapshot): string
    {
        return json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    }

    /** @return array<string,mixed> */
    private static function decode(string $snapshot): array
    {
        $data = json_decode($snapshot, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($data) || array_is_list($data)) {
            throw new RuntimeException('Floating IP journal snapshot is invalid.');
        }

        return $data;
    }
}
