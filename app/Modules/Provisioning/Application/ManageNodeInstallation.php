<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Application;

use App\Jobs\InstallRemnawaveNode;
use App\Modules\Identity\Application\AssertCatalogManagementAccess;
use App\Modules\Provisioning\Infrastructure\NodeSetup\NodeSshInstaller;
use App\Modules\Provisioning\Infrastructure\Remnawave\RemnawaveApiClientFactory;
use App\Modules\Provisioning\Infrastructure\Remnawave\RemnawaveNodesApi;
use App\Support\CriticalOperationLog;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use RuntimeException;
use Throwable;

/**
 * NW-02: reserve a verified VPS, enqueue only an opaque ID and expose safe status.
 * Existing Remnawave Node/Host writes are strictly out of scope.
 */
final readonly class ManageNodeInstallation
{
    private const HOST_RESERVATION_TTL_MINUTES = 5;

    public function __construct(
        private AssertCatalogManagementAccess $access,
        private RemnawaveApiClientFactory $factory,
        private ManageAdminNodes $nodes,
        private NodeSshInstaller $installer,
        private PurchaseAdminArianetCloud $purchases,
    ) {}

    /** @param array<string, mixed> $ready */
    public function enqueue(int $actorId, array $ready): string
    {
        $this->access->handle($actorId);
        $this->guard();
        if (config('queue.default') === 'sync') {
            throw new RuntimeException('Asynchronous queue is required.');
        }

        $ip = $ready['ip'] ?? null;
        $authMode = $ready['authMode'] ?? 'password';
        if (! is_string($ip) || ($ready['username'] ?? null) !== 'root'
            || ! in_array($authMode, ['password', 'key'], true)
            || ($authMode === 'password' && ! is_string($ready['secret'] ?? null))
            || ($authMode === 'key' && array_key_exists('secret', $ready))
            || ! is_string($ready['host']['knownHost'] ?? null)) {
            throw new RuntimeException('Invalid verified root SSH session.');
        }
        $replacement = $ready['replacement'] ?? null;
        if ($replacement !== null) {
            $uuid = is_array($replacement) ? ($replacement['uuid'] ?? null) : null;
            $oldAddress = is_array($replacement) ? ($replacement['address'] ?? null) : null;
            $replacementName = is_array($replacement) ? ($replacement['name'] ?? null) : null;
            $profileUuid = is_array($replacement) ? ($replacement['profileUuid'] ?? null) : null;
            $inbounds = is_array($replacement) ? ($replacement['inboundUuids'] ?? null) : null;
            if (! is_string($uuid) || preg_match('/\\A[0-9a-fA-F]{8}-(?:[0-9a-fA-F]{4}-){3}[0-9a-fA-F]{12}\\z/D', $uuid) !== 1
                || ! is_string($oldAddress) || ! is_string($replacementName)
                || $replacementName !== ($ready['name'] ?? null)
                || ! is_string($profileUuid) || preg_match('/\\A[0-9a-fA-F]{8}-(?:[0-9a-fA-F]{4}-){3}[0-9a-fA-F]{12}\\z/D', $profileUuid) !== 1
                || ! is_array($inbounds) || ! array_is_list($inbounds) || $inbounds === [] || count($inbounds) > 30
                || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false
                || $ip === $oldAddress) {
                throw new RuntimeException('Invalid existing Node replacement target.');
            }
            foreach ($inbounds as $inboundUuid) {
                if (! is_string($inboundUuid) || preg_match('/\\A[0-9a-fA-F]{8}-(?:[0-9a-fA-F]{4}-){3}[0-9a-fA-F]{12}\\z/D', $inboundUuid) !== 1) {
                    throw new RuntimeException('Invalid existing Node inbound snapshot.');
                }
            }
        } elseif (! is_array($ready['profile'] ?? null) || ! is_string($ready['profile']['uuid'] ?? null)
            || ! is_array($ready['inbound'] ?? null) || ! is_string($ready['inbound']['uuid'] ?? null)) {
            throw new RuntimeException('Node profile selection is required.');
        }

        $cloudPurchaseId = $ready['cloudPurchaseId'] ?? null;
        if ($cloudPurchaseId !== null) {
            if (! is_int($cloudPurchaseId) || ! is_array($replacement) || $authMode !== 'key'
                || ($ready['port'] ?? null) !== 22) {
                throw new RuntimeException('Invalid Cloud replacement handoff.');
            }
            $this->purchases->assertReadyTarget($actorId, $cloudPurchaseId, $ip);
        }

        $dnsMetadata = [];
        $dnsKeys = ['dnsName', 'dnsZone', 'dnsZoneId'];
        $hasDnsMetadata = count(array_filter(
            $dnsKeys,
            static fn (string $key): bool => array_key_exists($key, $ready),
        )) > 0;

        if ($hasDnsMetadata) {
            $dnsName = $ready['dnsName'] ?? null;
            $dnsZone = $ready['dnsZone'] ?? null;
            $dnsZoneId = $ready['dnsZoneId'] ?? null;
            if (! is_string($dnsName) || ! is_string($dnsZone) || ! is_string($dnsZoneId)
                || $dnsName !== strtolower($dnsName) || $dnsZone !== strtolower($dnsZone)
                || $dnsName === $dnsZone || ! str_ends_with($dnsName, '.'.$dnsZone)
                || filter_var($dnsZone, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false
                || filter_var($dnsName, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false
                || preg_match('/\A[a-f0-9]{32}\z/D', $dnsZoneId) !== 1) {
                throw new RuntimeException('Invalid Cloudflare DNS selection.');
            }
            $dnsMetadata = [
                'dnsName' => $dnsName,
                'dnsZone' => $dnsZone,
                'dnsZoneId' => $dnsZoneId,
            ];

            if (array_key_exists('dnsRecordExpected', $ready)) {
                $record = $ready['dnsRecordExpected'];
                $recordId = is_array($record) ? ($record['id'] ?? null) : null;
                $recordName = is_array($record) ? ($record['name'] ?? null) : null;
                $recordIp = is_array($record) ? ($record['content'] ?? null) : null;
                $proxied = is_array($record) ? ($record['proxied'] ?? null) : null;
                $proxiable = is_array($record) ? ($record['proxiable'] ?? null) : null;
                $modified = is_array($record) ? ($record['modified'] ?? null) : null;
                if (! is_string($recordId) || preg_match('/\A[a-f0-9]{32}\z/D', $recordId) !== 1
                    || $recordName !== $dnsName || ($record['type'] ?? null) !== 'A'
                    || ! is_string($recordIp)
                    || filter_var($recordIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false
                    || ! is_bool($proxied) || ! is_bool($proxiable)
                    || ($record['editable'] ?? null) !== true
                    || ($modified !== null && ! is_string($modified))) {
                    throw new RuntimeException('Invalid selected Cloudflare A record snapshot.');
                }
                $dnsMetadata['dnsRecordExpected'] = [
                    'id' => $recordId,
                    'name' => $recordName,
                    'type' => 'A',
                    'content' => $recordIp,
                    'proxied' => $proxied,
                    'proxiable' => $proxiable,
                    'editable' => true,
                    'modified' => $modified,
                ];
            }
        } elseif (array_key_exists('dnsRecordExpected', $ready)) {
            throw new RuntimeException('A DNS record cannot be selected without its zone and hostname.');
        }

        return Cache::lock(ManageAdminArianetOperations::hostLock($ip), 90)->block(2, function () use ($actorId, $ready, $ip, $authMode, $replacement, $cloudPurchaseId, $dnsMetadata): string {
            if ($replacement === null) {
                ManageAdminArianetOperations::assertNoHostOperation($ip);
            }
            ManageAdminArianetOperations::assertHostAvailable($ip);
            if ($cloudPurchaseId !== null) {
                $this->purchases->assertReadyTarget($actorId, $cloudPurchaseId, $ip);
            }

            return $this->reserve($actorId, $ready, $ip, $authMode, $replacement, $cloudPurchaseId, $dnsMetadata);
        });
    }

    /**
     * @param  array<string,mixed>  $ready
     * @param  array<string,mixed>|null  $replacement
     * @param  array<string,mixed>  $dnsMetadata
     */
    private function reserve(int $actorId, array $ready, string $ip, string $authMode, ?array $replacement, ?int $cloudPurchaseId, array $dnsMetadata): string
    {
        $identifier = bin2hex(random_bytes(16));
        $reservation = 'nw02:host:'.$ip;
        // Short admission lease only; the remote bootstrap atomically serializes
        // its preflight and rejects existing installation markers before writing.
        if (! Cache::add($reservation, $identifier, now()->addMinutes(self::HOST_RESERVATION_TTL_MINUTES))) {
            throw new RuntimeException('VPS installation already reserved.');
        }
        try {
            $access = [
                'owner' => $actorId,
                'ip' => $ip,
                'port' => $ready['port'],
                'username' => $ready['username'],
                'authMode' => $authMode,
                'secret' => $authMode === 'password' ? $ready['secret'] : null,
                'knownHost' => $ready['host']['knownHost'],
            ];
            Cache::put('nw02:access:'.$identifier, Crypt::encryptString(json_encode($access, JSON_THROW_ON_ERROR)), now()->addHours(2));
            $status = [
                'owner' => $actorId,
                'ip' => $ip,
                'name' => $ready['name'],
                'state' => 'queued',
                'remoteStatusBound' => true,
                ...$dnsMetadata,
            ];
            if ($cloudPurchaseId !== null) {
                $status['cloudPurchaseId'] = $cloudPurchaseId;
            }
            if (is_array($replacement)) {
                $status['replacement'] = $replacement;
                $status['profileUuid'] = $replacement['profileUuid'];
                $status['inboundUuid'] = $replacement['inboundUuids'][0];
            } else {
                $status['profileUuid'] = $ready['profile']['uuid'];
                $status['inboundUuid'] = $ready['inbound']['uuid'];
            }
            $this->persist($identifier, $status);
            InstallRemnawaveNode::dispatch($identifier);
            // Non-secret pointer for returning to the latest setup from Node management.
            Cache::put('nw02:last:'.$actorId, $identifier, now()->addHours(3));
        } catch (Throwable $exception) {
            Cache::forget('nw02:access:'.$identifier);
            Cache::forget('nw02:status:'.$identifier);
            Cache::forget('nw02:active-host:'.$ip);
            Cache::forget($reservation);
            $failure = new RuntimeException('Could not enqueue Node setup.', 0, $exception);
            CriticalOperationLog::failure('node_installation', 'queue_dispatch', [], $failure);

            throw $failure;
        }

        return $identifier;
    }

    /**
     * Create a credential-free checkpoint for an already-installed Remnawave Node.
     * This path performs no queue dispatch, key generation, SSH write or VPS mutation.
     *
     * @param  array<string,mixed>  $ready
     */
    public function prepareReadyReplacement(int $actorId, array $ready): string
    {
        $this->access->handle($actorId);
        $this->guard();
        if (config('services.remnawave.writes_enabled') !== true) {
            throw new RuntimeException('Node replacement writes are disabled.');
        }

        $ip = $ready['ip'] ?? null;
        $name = $ready['name'] ?? null;
        $port = $ready['port'] ?? null;
        $username = $ready['username'] ?? null;
        $host = $ready['host'] ?? null;
        $knownHost = is_array($host) ? ($host['knownHost'] ?? null) : null;
        $replacement = $ready['replacement'] ?? null;

        if (! is_string($ip)
            || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false
            || ! is_string($name) || trim($name) === '' || strlen($name) > 64
            || ! is_int($port) || $port < 1 || $port > 65535
            || $username !== 'root'
            || ! is_string($knownHost) || strlen($knownHost) > 1024
            || preg_match('/[\r\n]/', $knownHost) === 1
            || ! is_array($replacement) || ! is_string($replacement['uuid'] ?? null)) {
            throw new RuntimeException('Invalid prepared Node replacement checkpoint.');
        }

        $knownHostPrefix = ($port === 22 ? $ip : '['.$ip.']:'.$port).' ssh-ed25519 ';
        if (! str_starts_with($knownHost, $knownHostPrefix)
            || preg_match('/\A[A-Za-z0-9+\/=]{32,8192}\z/D', substr($knownHost, strlen($knownHostPrefix))) !== 1) {
            throw new RuntimeException('The verified SSH host identity does not match the replacement target.');
        }

        $current = $this->nodes->replacementSnapshot($actorId, $replacement['uuid']);
        $inboundUuid = $current['inboundUuids'][0] ?? null;
        if ($this->replacementIdentity($current) !== $this->replacementIdentity($replacement)
            || $current['name'] !== $name
            || $current['disabled']
            || ! is_string($inboundUuid)) {
            throw new RuntimeException('The existing Node changed before prepared-server handoff.');
        }

        return Cache::lock(ManageAdminArianetOperations::hostLock($ip), 90)->block(2, function () use (
            $actorId, $ip, $name, $current, $inboundUuid,
        ): string {
            ManageAdminArianetOperations::assertHostAvailable($ip);

            $identifier = bin2hex(random_bytes(16));
            $status = [
                'owner' => $actorId,
                'ip' => $ip,
                'name' => $name,
                'state' => 'running',
                'preparedNode' => true,
                'replacement' => $current,
                'profileUuid' => $current['profileUuid'],
                'inboundUuid' => $inboundUuid,
            ];
            $this->persist($identifier, $status);
            Cache::put('nw02:last:'.$actorId, $identifier, now()->addHours(3));

            return $identifier;
        });
    }

    /** Called once by a single-attempt queue job. Never retry uncertain remote starts. */
    public function launch(string $identifier): void
    {
        $state = $this->meta($identifier);
        if (($state['state'] ?? null) !== 'queued') {
            return;
        }
        $stage = 'preflight';
        try {
            $this->guard();
            $access = $this->credentials($identifier);
            $this->access->handle($state['owner']);
            if (! isset($state['replacement'])) {
                ManageAdminArianetOperations::assertNoHostOperation($access['ip']);
            }
            if (isset($state['cloudPurchaseId'])) {
                $this->purchases->assertReadyTarget($state['owner'], $state['cloudPurchaseId'], $access['ip']);
            }
            $state['state'] = 'launching';
            $this->persist($identifier, $state);
            $stage = 'key_generation';
            $response = $this->factory->make()->call('KeygenController_generateKey');
            $secret = is_array($response) ? ($response['response']['secretKey'] ?? null) : null;
            if (! is_string($secret)) {
                throw new RuntimeException('Invalid keygen API response.');
            }
            $stage = 'ssh_start';
            $this->installer->start(
                $access['ip'], $access['port'], $access['username'],
                $this->credential($access), $access['knownHost'], $secret, $identifier,
                $access['authMode'] ?? 'password',
            );
            $stage = 'local_completion';
            $state['state'] = 'started';
            $this->persist($identifier, $state);
        } catch (Throwable $exception) {
            // SSH might have started the detached task despite a lost response.
            // Never enqueue the same operation automatically a second time.
            $state['state'] = 'uncertain';
            $this->persist($identifier, $state);
            if (! CriticalOperationLog::expected($exception)) {
                CriticalOperationLog::failure('node_installation', $stage, [], $exception);
            }
        }
    }

    /** @return array<string,mixed> */
    public function status(int $actorId, string $identifier): array
    {
        $this->access->handle($actorId);
        $state = $this->meta($identifier);
        if ($state['owner'] !== $actorId) {
            throw new RuntimeException('Installation belongs to another operator.');
        }
        if (in_array($state['state'], ['launching', 'started', 'installing', 'starting', 'pending', 'uncertain'], true)) {
            try {
                $access = $this->credentials($identifier);
                $remote = $this->installer->status(
                    $access['ip'], $access['port'], $access['username'],
                    $this->credential($access), $access['knownHost'],
                    ($state['remoteStatusBound'] ?? false) === true ? $identifier : null,
                    $access['authMode'] ?? 'password',
                );
                if ($remote !== 'unknown') {
                    $reason = NodeSshInstaller::failureReason($remote);
                    $state['state'] = $reason !== null ? 'failed' : $remote;
                    if ($reason !== null) {
                        $state['failureReason'] = $reason;
                    }
                    $this->persist($identifier, $state);
                    if ($state['state'] === 'failed') {
                        $message = $reason !== null ? 'Node installation failed: '.$reason : 'Node installation reported failure.';
                        CriticalOperationLog::failure('node_installation', 'install_result', [], new RuntimeException($message));
                    }
                    if ($remote === 'running') {
                        Cache::forget('nw02:access:'.$identifier);
                    }
                }
            } catch (Throwable) {
                // Keep the previous status. A failed poll is not an install failure.
            }
        }

        return [
            'id' => $identifier,
            'name' => $state['name'],
            'state' => $state['state'],
        ] + (isset($state['failureReason']) ? ['failureReason' => $state['failureReason']] : []);
    }

    /**
     * NW-04: one recoverable recent installation link, without secret material,
     * remote calls or extending the three-hour NW-02 checkpoint lifetime.
     */
    public function recent(int $actorId): ?string
    {
        $this->access->handle($actorId);
        $identifier = Cache::get('nw02:last:'.$actorId);
        if (! is_string($identifier)) {
            return null;
        }

        try {
            $state = $this->meta($identifier);
            if ($state['owner'] === $actorId) {
                // Hide stale bookmarks from replacements completed before cleanup
                // was deployed, without hiding an unfinished or uncertain transfer.
                if (isset($state['replacement'])) {
                    $replacement = Cache::get('nw05:state:'.$identifier);
                    if (is_array($replacement) && ($replacement['owner'] ?? null) === $actorId
                        && ($replacement['stage'] ?? null) === 'completed') {
                        $this->closeRecent($actorId, $identifier);

                        return null;
                    }
                }

                // A ready Node may have been registered by the separate manual wizard.
                if ($this->matchesConnectedReadyNode($state)) {
                    $this->closeRecent($actorId, $identifier);

                    return null;
                }

                return $identifier;
            }
        } catch (Throwable) {
            // An expired or malformed bookmark is not a resumable setup.
        }

        Cache::forget('nw02:last:'.$actorId);

        return null;
    }

    /**
     * Read-only reconciliation for a Node registered through the independent
     * ready-Node wizard. Never assume completion from an installation state.
     */
    public function matchingConnectedNode(int $actorId, string $identifier): bool
    {
        $this->access->handle($actorId);
        $state = $this->meta($identifier);
        if ($state['owner'] !== $actorId) {
            throw new RuntimeException('Installation belongs to another operator.');
        }

        return $this->matchesConnectedReadyNode($state);
    }

    /**
     * Close only the owner's exact recent bookmark. Preserve the installation
     * checkpoint, history and any in-flight job; never mutate VPS or Provider.
     */
    public function closeRecent(int $actorId, string $identifier): bool
    {
        $this->access->handle($actorId);
        $state = $this->meta($identifier);
        if ($state['owner'] !== $actorId
            || Cache::get('nw02:last:'.$actorId) !== $identifier) {
            return false;
        }

        Cache::forget('nw02:last:'.$actorId);

        return true;
    }

    /** @param array<string,mixed> $state */
    private function matchesConnectedReadyNode(array $state): bool
    {
        if (($state['state'] ?? null) !== 'running'
            || isset($state['replacement'])
            || isset($state['nodeStage'])
            || ! is_string($state['name'] ?? null)
            || ! is_string($state['ip'] ?? null)) {
            return false;
        }

        try {
            foreach ((new RemnawaveNodesApi($this->factory->make()))->all() as $node) {
                if (($node['name'] ?? null) === $state['name']
                    && ($node['address'] ?? null) === $state['ip']
                    && ($node['port'] ?? null) === 2222
                    && ($node['isConnected'] ?? null) === true
                    && ($node['isDisabled'] ?? null) === false) {
                    return true;
                }
            }
        } catch (Throwable) {
            // An unavailable or incomplete Provider response must not hide setup.
        }

        return false;
    }

    /** @return array<string,mixed>|null */
    public function replacementTarget(int $actorId, string $identifier): ?array
    {
        $this->access->handle($actorId);
        $state = $this->meta($identifier);
        if ($state['owner'] !== $actorId) {
            throw new RuntimeException('Installation belongs to another operator.');
        }

        $target = $state['replacement'] ?? null;

        return is_array($target) ? $target : null;
    }

    /**
     * NW-03: non-secret installation snapshot for the existing Node/Host actions.
     * Only a currently trusted operator can access their own completed setup.
     *
     * @return array<string,mixed>
     */
    public function context(int $actorId, string $identifier): array
    {
        $this->access->handle($actorId);
        $state = $this->meta($identifier);
        if ($state['owner'] !== $actorId || $state['state'] !== 'running') {
            throw new RuntimeException('Installation is not verified as running or is not owned by actor.');
        }

        return $state;
    }

    /**
     * NW-03: update only the non-secret setup checkpoint under a separate
     * per-installation lock used by the registration coordinator.
     *
     * @param  array<string,mixed>  $changes
     */
    public function checkpoint(int $actorId, string $identifier, array $changes): void
    {
        $state = $this->context($actorId, $identifier);
        foreach ($changes as $key => $value) {
            if (! in_array($key, ['nodeStage', 'nodeUuid', 'hostStage', 'hostUuid', 'dnsStage', 'dnsRecordExpected'], true)
                || ($key === 'dnsStage' && ! in_array($value, ['uncertain', 'verified'], true))) {
                throw new RuntimeException('Unsupported setup checkpoint field.');
            }
            if ($key === 'dnsRecordExpected') {
                $record = $value;
                if (! is_array($record) || ($record['id'] ?? null) !== ($state['dnsRecordExpected']['id'] ?? null)
                    || ($record['name'] ?? null) !== ($state['dnsName'] ?? null)
                    || ($record['type'] ?? null) !== 'A'
                    || ! is_string($record['content'] ?? null)
                    || filter_var($record['content'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false
                    || ! is_bool($record['proxied'] ?? null) || ! is_bool($record['proxiable'] ?? null)
                    || ($record['editable'] ?? null) !== true
                    || (($record['modified'] ?? null) !== null && ! is_string($record['modified']))) {
                    throw new RuntimeException('Invalid DNS record checkpoint.');
                }
            }
            $state[$key] = $value;
        }
        $this->persist($identifier, $state);
    }

    /** @param array<string,mixed> $node
     * @return array<string,mixed>
     */
    private function replacementIdentity(array $node): array
    {
        return [
            'uuid' => $node['uuid'] ?? null,
            'name' => $node['name'] ?? null,
            'address' => $node['address'] ?? null,
            'port' => $node['port'] ?? null,
            'disabled' => $node['disabled'] ?? null,
            'profileUuid' => $node['profileUuid'] ?? null,
            'inboundUuids' => $node['inboundUuids'] ?? null,
        ];
    }

    /** @return array<string,mixed> */
    private function meta(string $id): array
    {
        if (preg_match('/\A[a-f0-9]{32}\z/D', $id) !== 1) {
            throw new RuntimeException('Invalid installation ID.');
        }
        $state = Cache::get('nw02:status:'.$id);
        if (! is_array($state) || ! is_int($state['owner'] ?? null)) {
            throw new RuntimeException('Installation status expired.');
        }

        return $state;
    }

    /** @return array<string,mixed> */
    private function credentials(string $id): array
    {
        $ciphertext = Cache::get('nw02:access:'.$id);
        if (! is_string($ciphertext)) {
            throw new RuntimeException('Installation credential expired.');
        }
        $credentials = json_decode(Crypt::decryptString($ciphertext), true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($credentials)) {
            throw new RuntimeException('Invalid installation credential.');
        }

        return $credentials;
    }

    /** Legacy queued jobs without authMode keep their original password behavior. */
    private function credential(array $access): string
    {
        $mode = $access['authMode'] ?? 'password';
        if ($mode === 'key') {
            if (($access['secret'] ?? null) !== null) {
                throw new RuntimeException('Key-based installation has unexpected credentials.');
            }

            return '';
        }
        if ($mode !== 'password' || ! is_string($access['secret'] ?? null)) {
            throw new RuntimeException('Invalid installation credentials.');
        }

        return Crypt::decryptString($access['secret']);
    }

    /** @param array<string,mixed> $state */
    private function persist(string $id, array $state): void
    {
        $expires = now()->addHours(3);
        Cache::put('nw02:status:'.$id, $state, $expires);
        // Preserve the original five-minute admission lease. This separate
        // pointer protects Cloud operations while the existing setup is active.
        $key = 'nw02:active-host:'.$state['ip'];
        $owner = Cache::get($key);
        if (in_array($state['state'], ['queued', 'launching', 'started', 'installing', 'starting', 'pending', 'uncertain'], true)) {
            if ($owner === $id || ($owner === null && Cache::get('nw02:host:'.$state['ip']) === $id)) {
                Cache::put($key, $id, $expires);
            }
        } elseif ($owner === $id) {
            Cache::forget($key);
        }
    }

    private function guard(): void
    {
        if (config('services.remnawave.node_ssh_setup_enabled') !== true
            || config('services.remnawave.node_ssh_install_enabled') !== true) {
            throw new RuntimeException('Automated Node installation is disabled.');
        }
    }
}
