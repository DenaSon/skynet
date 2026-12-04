<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Infrastructure\NodeSetup;

use App\Support\Health\NodeTcpProbe;
use RuntimeException;
use Throwable;

/** Fixed guest IPv4 operation; no credentials, arbitrary commands or network restart. */
class FloatingIpv4Guest
{
    public function __construct(private NodeSshPreflight $ssh) {}

    /** @return array{fingerprint:string,knownHost:string} */
    public function host(string $primary): array
    {
        if (! $this->ssh->keyAvailable()) {
            throw new RuntimeException('Dedicated Node SSH key is unavailable.');
        }

        return $this->ssh->scan($primary, 22);
    }

    /** @param list<int> $ports */
    public function assertTcpReady(string $address, array $ports): void
    {
        if (! NodeTcpProbe::approvedPublicIpv4($address) || $ports === [] || count($ports) > 11) {
            throw new RuntimeException('Floating IPv4 service targets are unverified.');
        }
        foreach ($ports as $port) {
            if ($port < 1 || $port > 65535) {
                throw new RuntimeException('Invalid Floating IPv4 service port.');
            }
            $socket = @stream_socket_client('tcp://'.$address.':'.$port, $errno, $error, 2, STREAM_CLIENT_CONNECT);
            if (! is_resource($socket)) {
                throw new RuntimeException('Floating IPv4 service port is not reachable.');
            }
            fclose($socket);
        }
    }

    /** @return array{state:string,interface:string,os:string,reachability:string} */
    public function run(string $primary, string $floating, int $id, string $knownHost, string $fingerprint, string $mode): array
    {
        $output = $this->ssh->floatingIpv4($primary, $floating, $id, $knownHost, $mode);
        $parts = explode('|', $output);
        if (count($parts) !== 3 || ! in_array($parts[0], ['absent', 'managed', 'foreign', 'incomplete'], true)
            || preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9_.-]{0,14}\z/D', $parts[1]) !== 1
            || ! in_array($parts[2], ['ubuntu', 'debian'], true)) {
            throw new RuntimeException('Guest IPv4 result is unverified.');
        }
        $reachable = 'not_checked';
        if ($parts[0] === 'managed') {
            try {
                // A TCP/SSH host-key observation from the app network; not a VPN test.
                $observed = $this->ssh->scan($floating, 22);
                $reachable = hash_equals($fingerprint, $observed['fingerprint']) ? 'verified' : 'different_host';
            } catch (Throwable) {
                $reachable = 'unverified';
            }
        }

        return ['state' => $parts[0], 'interface' => $parts[1], 'os' => $parts[2], 'reachability' => $reachable];
    }
}
