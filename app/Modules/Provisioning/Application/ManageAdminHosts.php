<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Application;

use App\Modules\Identity\Application\AssertCatalogManagementAccess;
use App\Modules\Provisioning\Infrastructure\Remnawave\RemnawaveApiClientFactory;
use App\Support\CriticalOperationLog;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Throwable;
use UnexpectedValueException;

/**
 * HOST-01: narrow existing Remnawave Hosts API boundary. A Host is a client
 * connection entry, NOT a VPS or proof of a live endpoint.
 */
final readonly class ManageAdminHosts
{
    public const int REMARK_MAX_LENGTH = 120;

    public const array REMARK_COUNTRIES = [
        'TR' => '🇹🇷',
        'FI' => '🇫🇮',
        'DE' => '🇩🇪',
        'NL' => '🇳🇱',
        'FR' => '🇫🇷',
    ];

    public function __construct(
        private AssertCatalogManagementAccess $access,
        private RemnawaveApiClientFactory $factory,
        private ManageAdminNodes $nodes,
    ) {}

    /**
     * @return list<array{uuid:string,remark:string,address:string,port:int,disabled:bool|null,profileUuid:string|null,inboundUuid:string|null}>
     */
    public function all(int $actorId): array
    {
        $this->access->handle($actorId);
        $result = $this->factory->make()->call('HostsController_getHosts');
        $hosts = is_array($result) ? ($result['response'] ?? null) : null;
        if (! is_array($hosts) || ! array_is_list($hosts) || count($hosts) > 300) {
            throw new UnexpectedValueException('Invalid Hosts list.');
        }

        $safe = [];
        $seen = [];
        foreach ($hosts as $host) {
            $row = self::safeHost($host);
            if (isset($seen[$row['uuid']])) {
                throw new UnexpectedValueException('Duplicate Host identifier.');
            }
            $seen[$row['uuid']] = true;
            $safe[] = $row;
        }

        return $safe;
    }

    /**
     * @return array{uuid:string,remark:string,address:string,port:int,disabled:bool|null,profileUuid:string|null,inboundUuid:string|null}
     */
    public function one(int $actorId, string $uuid): array
    {
        $this->access->handle($actorId);
        $uuid = self::uuid($uuid);
        $result = $this->factory->make()->call('HostsController_getOneHost', pathParameters: ['uuid' => $uuid]);
        $host = is_array($result) ? ($result['response'] ?? null) : null;
        $safe = self::safeHost($host);
        if ($safe['uuid'] !== $uuid) {
            throw new UnexpectedValueException('Host identifier changed.');
        }

        return $safe;
    }

    /**
     * Return the complete bounded Host inventory with normalized Node membership.
     * Empty membership is preserved so replacement can use inbound/address evidence
     * or fail closed; it must never silently omit a potentially affected Host.
     *
     * For a specific replacement, peers only contribute collision evidence.
     *
     * @return list<array{uuid:string,address:string,nodes:list<string>,remark?:string,port?:int,disabled?:bool|null,profileUuid?:string|null,inboundUuid?:string|null}>
     */
    public function replacementInventory(int $actorId, ?string $targetNode = null): array
    {
        $this->access->handle($actorId);
        $result = $this->factory->make()->call('HostsController_getHosts');
        $remoteHosts = is_array($result) ? ($result['response'] ?? null) : null;
        if (! is_array($remoteHosts) || ! array_is_list($remoteHosts) || count($remoteHosts) > 300) {
            throw new UnexpectedValueException('Invalid Hosts inventory for Node replacement.');
        }

        $inventory = [];
        $seen = [];
        foreach ($remoteHosts as $remote) {
            if (! is_array($remote)) {
                throw new UnexpectedValueException('Malformed Host in Node replacement inventory.');
            }
            $members = $remote['nodes'] ?? null;
            if (! is_array($members) || ! array_is_list($members) || count($members) > 500) {
                throw new UnexpectedValueException('Host Node membership is unavailable; replacement stopped.');
            }

            $normalized = [];
            foreach ($members as $member) {
                if (! self::uuidValid($member)) {
                    throw new UnexpectedValueException('Invalid Host Node membership.');
                }
                $normalized[] = strtolower($member);
            }
            if (count(array_unique($normalized)) !== count($normalized)) {
                throw new UnexpectedValueException('Duplicate Host Node membership.');
            }
            sort($normalized, SORT_STRING);

            if ($targetNode !== null && $normalized !== [] && ! in_array($targetNode, $normalized, true)) {
                $address = $remote['address'] ?? null;
                if (! is_string($address) || ! self::label($address, 253) || trim($address) !== $address) {
                    throw new UnexpectedValueException('Invalid peer Host address.');
                }
                $host = ['uuid' => self::uuid($remote['uuid'] ?? ''), 'address' => $address];
            } else {
                $host = self::safeHost($remote);
            }
            if (isset($seen[$host['uuid']])) {
                throw new UnexpectedValueException('Duplicate Host in Node replacement inventory.');
            }
            $seen[$host['uuid']] = true;
            $inventory[] = [...$host, 'nodes' => $normalized];
        }

        usort($inventory, static fn (array $a, array $b): int => strcmp($a['uuid'], $b['uuid']));

        return $inventory;
    }

    /**
     * Return Hosts explicitly associated with the selected Node UUID.
     *
     * @return list<array{uuid:string,remark:string,address:string,port:int,disabled:bool|null,profileUuid:string|null,inboundUuid:string|null,nodes:list<string>}>
     */
    public function assignedToNode(int $actorId, string $nodeUuid): array
    {
        $nodeUuid = self::uuid($nodeUuid);

        return array_values(array_filter(
            $this->replacementInventory($actorId),
            static fn (array $host): bool => in_array($nodeUuid, $host['nodes'], true),
        ));
    }

    /**
     * Change only a direct-IP Host address while preserving its UUID and every
     * other provider field. Domain Hosts are moved through their A records.
     *
     * @param  array<string,mixed>  $expected
     */
    public function updateReplacementAddress(int $actorId, array $expected, string $address, bool $addressOnly = false, ?Closure $beforeChange = null): void
    {
        $this->authorizeWrite($actorId);
        $uuid = self::uuid($expected['uuid'] ?? '');
        if (filter_var($expected['address'] ?? null, FILTER_VALIDATE_IP) === false
            || filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            throw ValidationException::withMessages(['host' => 'Only a direct-IP Host can be moved by address.']);
        }
        // This is an address-only update: the existing remark is not being
        // renamed, so do not apply the new-Host remark limit here.
        if (! is_int($expected['port'] ?? null) || $expected['port'] < 1 || $expected['port'] > 65535) {
            throw ValidationException::withMessages(['host' => 'Invalid Host port.']);
        }

        Cache::lock('hosts:mutation', 60)->block(1, function () use ($actorId, $uuid, $expected, $address, $addressOnly, $beforeChange): void {
            $current = $this->one($actorId, $uuid);
            $identity = array_intersect_key($expected, array_flip([
                'uuid', 'remark', 'address', 'port', 'disabled', 'profileUuid', 'inboundUuid',
            ]));
            if ($addressOnly ? $current['address'] !== $expected['address'] : $current !== $identity) {
                throw ValidationException::withMessages(['host' => 'Host changed since replacement preview.']);
            }
            $this->authorizeWrite($actorId);
            $beforeChange?->__invoke();
            $response = $this->factory->make()->call('HostsController_updateHost', body: [
                'uuid' => $uuid,
                'address' => $address,
            ]);
            $updatedUuid = is_array($response) ? ($response['response']['uuid'] ?? null) : null;
            if (! is_string($updatedUuid) || strtolower($updatedUuid) !== $uuid) {
                throw new UnexpectedValueException('Host address update identity could not be verified.');
            }
            $updated = $this->one($actorId, $uuid);
            if ($updated['address'] !== $address
                || (! $addressOnly && ($updated['remark'] !== $current['remark']
                    || $updated['port'] !== $current['port']
                    || $updated['disabled'] !== $current['disabled']
                    || $updated['profileUuid'] !== $current['profileUuid']
                    || $updated['inboundUuid'] !== $current['inboundUuid']))) {
                throw new UnexpectedValueException('Host address update changed protected configuration.');
            }
        });
    }

    /**
     * Replace only the country prefix of an existing DenaGate remark.
     * Unrecognized formats require explicit manual input.
     */
    public static function remarkForCountry(string $remark, string $country): string
    {
        if (! isset(self::REMARK_COUNTRIES[$country])
            || preg_match('/\A(?:[\x{1F1E6}-\x{1F1FF}]{2} )?[A-Z]{2}(-[0-9]+ · .+)\z/uD', $remark, $matches) !== 1) {
            throw ValidationException::withMessages(['remark' => 'Unsupported country or Host remark format.']);
        }

        $updated = self::REMARK_COUNTRIES[$country].' '.$country.$matches[1];
        self::validateRemark($updated);

        return $updated;
    }

    public static function validateRemark(string $remark): void
    {
        if (! self::label($remark, self::REMARK_MAX_LENGTH)) {
            throw ValidationException::withMessages(['remark' => 'Invalid Host remark.']);
        }
    }

    /**
     * Apply only the reviewed remark. Unrelated Host changes are not a conflict.
     */
    public function updateRemark(int $actorId, string $uuid, string $expectedRemark, string $remark): void
    {
        $this->authorizeWrite($actorId);
        $uuid = self::uuid($uuid);
        self::validateRemark($remark);

        Cache::lock('hosts:mutation', 60)->block(1, function () use ($actorId, $uuid, $expectedRemark, $remark): void {
            $current = $this->one($actorId, $uuid);
            if ($current['remark'] === $remark) {
                return;
            }
            if ($current['remark'] !== $expectedRemark) {
                throw ValidationException::withMessages(['remark' => 'Host remark changed since confirmation.']);
            }

            $this->authorizeWrite($actorId);
            try {
                $this->factory->make()->call('HostsController_updateHost', body: [
                    'uuid' => $uuid,
                    'remark' => $remark,
                ]);

                $updated = $this->one($actorId, $uuid);
                if ($updated['remark'] !== $remark) {
                    throw new UnexpectedValueException('Host remark update could not be verified.');
                }
            } catch (Throwable $exception) {
                CriticalOperationLog::failure('host_operation', 'remark', [], $exception, $uuid);

                throw $exception;
            }
        });
    }

    /**
     * Apply the reviewed country changes only to Hosts still exclusively assigned
     * to this Node. Do not compare unrelated inventory or endpoint fields.
     *
     * @param  list<array{uuid:string,remark:string,newRemark:string}>  $changes
     * @return array<string,string>
     */
    public function updateNodeRemarks(int $actorId, string $nodeUuid, array $changes): array
    {
        $this->authorizeWrite($actorId);
        $nodeUuid = self::uuid($nodeUuid);
        $owned = [];
        foreach ($this->assignedToNode($actorId, $nodeUuid) as $host) {
            if ($host['nodes'] === [$nodeUuid]) {
                $owned[$host['uuid']] = true;
            }
        }

        $results = [];
        $stopped = false;
        foreach ($changes as $change) {
            $uuid = $change['uuid'];
            if ($stopped) {
                $results[$uuid] = 'not_attempted';

                continue;
            }
            if (! isset($owned[$uuid])) {
                $results[$uuid] = 'skipped';

                continue;
            }
            try {
                $this->updateRemark($actorId, $uuid, $change['remark'], $change['newRemark']);
                $results[$uuid] = 'verified';
            } catch (ValidationException) {
                $results[$uuid] = 'skipped';
            } catch (Throwable) {
                $results[$uuid] = 'unverified';
                $stopped = true;
            }
        }

        return $results;
    }

    public function validateIdentity(int $actorId, string $remark, string $address, int $port): void
    {
        $this->access->handle($actorId);
        if (! self::label($remark, self::REMARK_MAX_LENGTH)
            || strlen($address) > 253 || trim($address) !== $address
            || (filter_var($address, FILTER_VALIDATE_IP) === false
                && filter_var($address, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false)
            || $port < 1 || $port > 65535) {
            throw ValidationException::withMessages(['host' => 'Invalid Host name, address, or port.']);
        }
    }

    public function create(
        int $actorId,
        string $remark,
        string $address,
        int $port,
        string $profileUuid,
        string $inboundUuid,
    ): string {
        $this->validateIdentity($actorId, $remark, $address, $port);
        $profileUuid = self::uuid($profileUuid);
        $inboundUuid = self::uuid($inboundUuid);
        $this->authorizeWrite($actorId);

        // Current remote membership and write authorization must be checked
        // together with the single POST; no parallel Host creation under this lock.
        return Cache::lock('hosts:mutation', 60)->block(1, function () use (
            $actorId, $remark, $address, $port, $profileUuid, $inboundUuid
        ): string {
            $profiles = $this->nodes->profiles($actorId);
            if (! in_array($profileUuid, array_column($profiles, 'uuid'), true)) {
                throw ValidationException::withMessages(['host' => 'Profile no longer exists.']);
            }
            $inbounds = $this->nodes->inbounds($actorId, $profileUuid);
            if (! in_array($inboundUuid, array_column($inbounds, 'uuid'), true)) {
                throw ValidationException::withMessages(['host' => 'Inbound no longer belongs to this profile.']);
            }
            $this->authorizeWrite($actorId);

            // Created disabled so it cannot silently appear in live customer
            // subscriptions before the operator completes HOST-02 and checks it.
            try {
                $response = $this->factory->make()->call('HostsController_createHost', body: [
                    'inbound' => [
                        'configProfileUuid' => $profileUuid,
                        'configProfileInboundUuid' => $inboundUuid,
                    ],
                    'remark' => $remark,
                    'address' => $address,
                    'port' => $port,
                    'isDisabled' => true,
                ]);

                $created = is_array($response) ? ($response['response'] ?? null) : null;
                if (! is_array($created) || ! self::uuidValid($created['uuid'] ?? null)) {
                    // Do not retry. An ambiguous POST response may mean it succeeded.
                    throw new UnexpectedValueException('Host creation outcome could not be verified.');
                }

                return strtolower($created['uuid']);
            } catch (Throwable $exception) {
                CriticalOperationLog::failure('host_operation', 'create', [], $exception);

                throw $exception;
            }
        });
    }

    /**
     * HOST-02: one verified remote action, serialized with HOST-01 creation.
     * The confirmation holds the exact safe Host snapshot reviewed by the root.
     *
     * @param  array{uuid:string,remark:string,address:string,port:int,disabled:bool|null,profileUuid:string|null,inboundUuid:string|null}  $expected
     * @param  array<string, mixed>  $fields
     */
    public function change(int $actorId, string $uuid, string $mode, array $expected, array $fields = []): void
    {
        $this->authorizeWrite($actorId);
        $uuid = self::uuid($uuid);
        if (! in_array($mode, ['edit', 'enable', 'disable', 'delete'], true)) {
            throw ValidationException::withMessages(['host' => 'Unsupported Host action.']);
        }
        if ($mode === 'edit') {
            if (array_keys($fields) !== ['remark', 'address', 'port']
                || ! is_string($fields['remark']) || ! is_string($fields['address'])
                || ! is_int($fields['port'])) {
                throw ValidationException::withMessages(['host' => 'Invalid Host edit fields.']);
            }
            $this->validateIdentity($actorId, $fields['remark'], $fields['address'], $fields['port']);
        } elseif ($fields !== []) {
            throw ValidationException::withMessages(['host' => 'Unexpected Host fields.']);
        }

        Cache::lock('hosts:mutation', 60)->block(1, function () use ($actorId, $uuid, $mode, $expected, $fields): void {
            $current = $this->one($actorId, $uuid);
            if ($expected !== $current) {
                throw ValidationException::withMessages(['host' => 'Host changed since confirmation.']);
            }
            if ($mode === 'delete' && $current['disabled'] !== true) {
                throw ValidationException::withMessages(['host' => 'Disable Host before deleting.']);
            }
            if ($mode === 'enable' && $current['disabled'] !== true) {
                throw ValidationException::withMessages(['host' => 'Host is not confirmed disabled.']);
            }
            if ($mode === 'disable' && $current['disabled'] !== false) {
                throw ValidationException::withMessages(['host' => 'Host is not confirmed enabled.']);
            }
            if ($mode === 'edit' && $fields['remark'] === $current['remark']
                && $fields['address'] === $current['address'] && $fields['port'] === $current['port']) {
                throw ValidationException::withMessages(['host' => 'No Host fields changed.']);
            }
            $this->authorizeWrite($actorId);
            $api = $this->factory->make();
            try {
                match ($mode) {
                    'edit' => $api->call('HostsController_updateHost', body: ['uuid' => $uuid, ...$fields]),
                    'enable' => $api->call('HostsBulkActionsController_enableHosts', body: ['uuids' => [$uuid]]),
                    'disable' => $api->call('HostsBulkActionsController_disableHosts', body: ['uuids' => [$uuid]]),
                    'delete' => $api->call('HostsController_deleteHost', pathParameters: ['uuid' => $uuid]),
                };
            } catch (Throwable $exception) {
                CriticalOperationLog::failure('host_operation', $mode, [], $exception, $uuid);

                throw $exception;
            }
            // Transport acknowledgement is not proof of client connectivity.
        });
    }

    /**
     * Batch actions deliberately exclude DELETE and UPDATE: the MVP only
     * supports safely confirmed enable/disable of up to 20 selected Hosts.
     *
     * @param  list<array{uuid:string,remark:string,address:string,port:int,disabled:bool|null,profileUuid:string|null,inboundUuid:string|null}>  $expected
     */
    public function batch(int $actorId, string $mode, array $expected): void
    {
        $this->authorizeWrite($actorId);
        if (! in_array($mode, ['enable', 'disable'], true) || $expected === [] || count($expected) > 20
        ) {
            throw ValidationException::withMessages(['host' => 'Invalid batch selection.']);
        }
        $uuids = [];
        foreach ($expected as $host) {
            $uuid = self::uuid($host['uuid']);
            if (in_array($uuid, $uuids, true)) {
                throw ValidationException::withMessages(['host' => 'Duplicate selected Host.']);
            }
            $uuids[] = $uuid;
        }

        Cache::lock('hosts:mutation', 60)->block(1, function () use ($actorId, $mode, $expected, $uuids): void {
            // One fresh inventory read also protects against removed Hosts.
            $current = $this->all($actorId);
            $indexed = array_column($current, null, 'uuid');
            foreach ($expected as $host) {
                if (($indexed[$host['uuid']] ?? null) !== $host || $host['disabled'] !== ($mode === 'enable')) {
                    throw ValidationException::withMessages(['host' => 'One of the selected Hosts changed.']);
                }
            }
            $this->authorizeWrite($actorId);
            $operation = $mode === 'enable'
                ? 'HostsBulkActionsController_enableHosts'
                : 'HostsBulkActionsController_disableHosts';
            try {
                $this->factory->make()->call($operation, body: ['uuids' => $uuids]);
            } catch (Throwable $exception) {
                CriticalOperationLog::failure('host_operation', 'batch', [], $exception);

                throw $exception;
            }
        });
    }

    private function authorizeWrite(int $actorId): void
    {
        $this->access->handle($actorId);
        if (config('services.remnawave.writes_enabled') !== true) {
            throw ValidationException::withMessages(['host' => 'Host writes are disabled.']);
        }
    }

    /**
     * @return array{uuid:string,remark:string,address:string,port:int,disabled:bool|null,profileUuid:string|null,inboundUuid:string|null}
     */
    private static function safeHost(mixed $data): array
    {
        if (! is_array($data) || ! self::uuidValid($data['uuid'] ?? null)
            || ! self::label($data['remark'] ?? null, self::REMARK_MAX_LENGTH)
            || ! is_string($data['address'] ?? null) || ! self::label($data['address'], 253)
            || ! is_int($data['port'] ?? null) || $data['port'] < 1 || $data['port'] > 65535
            || (array_key_exists('isDisabled', $data) && ! is_bool($data['isDisabled']))) {
            throw new UnexpectedValueException('Malformed Host identity.');
        }

        $inbound = $data['inbound'] ?? null;
        $profileUuid = null;
        $inboundUuid = null;
        if ($inbound !== null) {
            if (! is_array($inbound)) {
                throw new UnexpectedValueException('Malformed Host inbound.');
            }
            $profile = $inbound['configProfileUuid'] ?? null;
            $selected = $inbound['configProfileInboundUuid'] ?? null;
            if ($profile !== null || $selected !== null) {
                if (! self::uuidValid($profile) || ! self::uuidValid($selected)) {
                    throw new UnexpectedValueException('Incomplete Host inbound identity.');
                }
                $profileUuid = strtolower($profile);
                $inboundUuid = strtolower($selected);
            }
        }

        return [
            'uuid' => strtolower($data['uuid']),
            'remark' => $data['remark'],
            'address' => $data['address'],
            'port' => $data['port'],
            'disabled' => $data['isDisabled'] ?? null,
            'profileUuid' => $profileUuid,
            'inboundUuid' => $inboundUuid,
        ];
    }

    private static function uuid(string $uuid): string
    {
        if (! self::uuidValid($uuid)) {
            throw ValidationException::withMessages(['host' => 'Invalid provider identifier.']);
        }

        return strtolower($uuid);
    }

    private static function uuidValid(mixed $uuid): bool
    {
        return is_string($uuid) && preg_match(
            '/\A[0-9a-fA-F]{8}(?:-[0-9a-fA-F]{4}){3}-[0-9a-fA-F]{12}\z/D',
            $uuid,
        ) === 1;
    }

    private static function label(mixed $value, int $max): bool
    {
        return is_string($value) && trim($value) !== ''
            && mb_strlen($value) <= $max
            && preg_match('/[\x00-\x1F\x7F]/u', $value) !== 1;
    }
}
