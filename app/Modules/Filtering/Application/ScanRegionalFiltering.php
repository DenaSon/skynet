<?php

declare(strict_types=1);

namespace App\Modules\Filtering\Application;

use App\Modules\Filtering\Infrastructure\CheckHostRegionalProbe;
use App\Modules\Filtering\Jobs\ScanRegionalNodeJob;
use App\Modules\Provisioning\Application\ManageAdminArianetFloatingIps;
use App\Modules\Provisioning\Application\NetworkIpRegistry;
use App\Support\Health\NodeTcpProbe;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/** FLT-03: independently gated, budgeted Iran TCP scans; no operational writes. */
final readonly class ScanRegionalFiltering
{
    private const MAX_TARGETS_PER_TICK = 5;

    private const WINDOW_SECONDS = 720;

    private const MAX_CONTINUITY_WINDOW_SECONDS = 3600;

    private const TARGET_LOCK_SECONDS = 90;

    public function __construct(
        private NodeTcpProbe $targets,
        private CheckHostRegionalProbe $provider,
        private FilteringFoundation $foundation,
        private FilteringIncidentAlerts $alerts,
    ) {}

    /** Run a scheduled ten-minute page or one authorized incident confirmation. */
    public function scan(?string $onlyNodeUuid = null): int
    {
        if (config('filtering.regional_monitor_enabled', false) !== true) {
            return 0;
        }

        try {
            // Strict mode rejects unverified inbound associations, CDN aliases,
            // disabled/disconnected Nodes and every non-public/ambiguous target.
            $targets = $this->targets->targets(true);
        } catch (Throwable $error) {
            Log::warning('Filtering regional target discovery unavailable', ['exception_type' => class_basename($error)]);

            return 0;
        }

        // Each 10-minute tick scans at most five targets. For a larger fleet
        // the same Node is revisited over multiple ticks; the validity window
        // must cover that bounded cycle without increasing provider requests.
        $eligibleTargetCount = count($targets);

        if ($onlyNodeUuid !== null) {
            $targets = array_intersect_key($targets, [strtolower($onlyNodeUuid) => true]);
        } elseif (count($targets) > self::MAX_TARGETS_PER_TICK) {
            // Deterministic round-robin prevents the same five Nodes from
            // monopolizing provider-wide requests as the fleet grows.
            ksort($targets);
            $count = count($targets);
            $cursor = (int) (floor(now()->timestamp / 600) * self::MAX_TARGETS_PER_TICK) % $count;
            $keys = array_keys($targets);
            $selected = [];
            for ($i = 0; $i < self::MAX_TARGETS_PER_TICK; $i++) {
                $key = $keys[($cursor + $i) % $count];
                $selected[$key] = $targets[$key];
            }
            $targets = $selected;
        }
        if ($targets === []) {
            return 0;
        }
        $continuityWindow = self::continuityWindowSeconds($onlyNodeUuid === null
            ? $eligibleTargetCount : 1);

        try {
            $nodes = $this->provider->iranNodes();
        } catch (RuntimeException) {
            // The adapter logs provider failures; deliberate cooldown is quiet.
            $nodes = [];
        } catch (Throwable $error) {
            Log::warning('Filtering regional probe discovery failed', ['exception_type' => class_basename($error)]);
            $nodes = [];
        }

        $checked = 0;
        foreach ($targets as $uuid => $endpoint) {
            try {
                $lock = Cache::lock('filtering:regional:target:'.$uuid, self::TARGET_LOCK_SECONDS);
                if (! $lock->get()) {
                    continue;
                }
            } catch (Throwable $error) {
                Log::warning('Filtering regional target lock unavailable', ['node_uuid' => $uuid, 'exception_type' => class_basename($error)]);

                continue;
            }

            try {
                if ($this->scanTarget($uuid, $endpoint, $nodes, $continuityWindow)) {
                    $checked++;
                }
            } finally {
                $lock->release();
            }
        }

        // Active Nodes retain their original budget and cadence. One spare
        // slot at most is used for alternative addresses. Emergency/manual
        // Node confirmations never initiate standby scans.
        if ($onlyNodeUuid === null && $eligibleTargetCount < self::MAX_TARGETS_PER_TICK
            && count($nodes) >= 4) {
            $this->scanStandby($targets, $nodes);
        }

        return $checked;
    }

    /**
     * @param  array<string,array{ip:string,port:int}>  $active
     * @param  list<array{name:string,asn:string,city:string}>  $nodes
     */
    private function scanStandby(array $active, array $nodes): void
    {
        try {
            if (Cache::get('filtering:regional:checkhost:cooldown') === true) {
                return;
            }
            $targets = app(ManageAdminArianetFloatingIps::class)->standbyProbeTargets($active);
            // Oldest checked first, with a deterministic tie break. Cache is
            // server/Node/address scoped; never use another assignment's result.
            $ranked = [];
            foreach ($targets as $target) {
                $last = StandbyIpv4Observation::latest($target['serverId'], $target['uuid'], $target['ip']);
                $ranked[] = ['target' => $target, 'last' => $last['checkedAt'] ?? 0];
            }
            usort($ranked, static fn (array $a, array $b): int => ($a['last'] <=> $b['last'])
                ?: strcmp($a['target']['ip'], $b['target']['ip']));
            if ($ranked === [] || $ranked[0]['last'] > now()->timestamp - 600) {
                return;
            }
            $target = $ranked[0]['target'];
            $round = 'unknown';
            try {
                $round = RegionalRoundClassifier::classify($this->provider->tcp($target['ip'], $target['port'], $nodes));
            } catch (RuntimeException) {
                // Incomplete provider evidence stays unknown, not blocked.
            }
            $observed = CarbonImmutable::instance(now())->utc();
            StandbyIpv4Observation::record($target, $round, $observed->timestamp);
            // Only already allocated Node-history addresses receive bank health.
            // This does not create membership or alter the Node incident state.
            app(NetworkIpRegistry::class)->recordRegionalObservation($target['ip'], $round, $observed);
        } catch (Throwable $error) {
            Log::warning('Filtering standby IPv4 observation unavailable', ['exception_type' => class_basename($error)]);
        }
    }

    /**
     * @param  array{ip:string,port:int}  $endpoint
     * @param  list<array{name:string,asn:string,city:string}>  $nodes
     */
    private function scanTarget(string $uuid, array $endpoint, array $nodes, int $continuityWindow): bool
    {
        if (DB::table('filtering_checks')->where('module', 'regional')
            ->where('node_uuid', $uuid)->where('observed_at', '>=', now()->subMinutes(2))->exists()) {
            return false;
        }

        $fingerprint = hash_hmac('sha256', $endpoint['ip'].':'.$endpoint['port'], (string) config('app.key'));
        $counts = [];
        $round = 'unknown';
        try {
            if (count($nodes) >= 4) {
                $counts = $this->provider->tcp($endpoint['ip'], $endpoint['port'], $nodes);
                $round = RegionalRoundClassifier::classify($counts);
            }
        } catch (RuntimeException) {
            // Provider failures are already logged by the adapter; cooldown is quiet.
        } catch (Throwable $error) {
            Log::warning('Filtering regional probe failed', ['node_uuid' => $uuid, 'exception_type' => class_basename($error)]);
        }

        $observed = CarbonImmutable::instance(now())->utc()->startOfMinute();
        $previous = DB::table('filtering_checks')
            ->where('node_uuid', $uuid)->where('module', 'regional')
            ->where('observed_at', '<', $observed)
            ->orderByDesc('observed_at')->first(['observed_at', 'outcome', 'evidence']);
        $elapsed = $previous === null ? PHP_INT_MAX
            : $observed->timestamp - CarbonImmutable::parse($previous->observed_at)->timestamp;
        $prior = $previous === null ? 'unknown'
            : RegionalRoundClassifier::classify($this->decode($previous->evidence));
        $previousEvidence = $previous === null ? null : json_decode((string) $previous->evidence, true);
        $consecutive = $elapsed > 0 && $elapsed <= $continuityWindow
            && $previous !== null && $previous->outcome !== 'unknown'
            && is_array($previousEvidence) && ($previousEvidence['endpoint_fingerprint'] ?? null) === $fingerprint;
        $current = $this->foundation->read($uuid)['affected_modules']['regional']['causes'] ?? [];
        $current = is_array($current) ? $current : [];

        $outcome = 'unknown';
        $causes = [];
        if ($round === 'possible' || $round === 'likely') {
            // Preserve a confirmed LIKELY incident through weaker/pending
            // rounds; recovery is only ever two qualified CLEAR rounds.
            if (in_array('regional_likely', $current, true)) {
                $causes = ['regional_likely'];
                $outcome = 'disrupted';
            } else {
                $causes = ['regional_possible'];
                $outcome = 'suspicious';
                if ($round === 'likely' && $consecutive && $prior === 'likely') {
                    try {
                        // A separate control TCP target from the *same Iran
                        // vantage points* distinguishes broad reachability
                        // failures from the Node-specific service issue.
                        $control = $this->provider->tcp('1.1.1.1', 443, $nodes);
                        if (RegionalRoundClassifier::externalControlHealthy($control)) {
                            $causes = ['regional_likely'];
                            $outcome = 'disrupted';
                        } else {
                            Log::notice('Filtering regional control inconclusive', ['node_uuid' => $uuid]);
                            $outcome = 'unknown';
                            $causes = [];
                        }
                    } catch (RuntimeException) {
                        $outcome = 'unknown';
                        $causes = [];
                    } catch (Throwable $error) {
                        Log::warning('Filtering regional control failed', ['node_uuid' => $uuid, 'exception_type' => class_basename($error)]);
                        $outcome = 'unknown';
                        $causes = [];
                    }
                }
            }
        } elseif ($round === 'clear') {
            if ($current === [] || ($consecutive && $prior === 'clear')) {
                $outcome = 'healthy';
            } else {
                // First good round does not resolve a prior incident.
                $causes = $current;
                $outcome = in_array('regional_likely', $causes, true) ? 'disrupted' : 'suspicious';
            }
        }

        $evidence = array_intersect_key($counts, array_fill_keys([
            'completed_probes', 'failed_probes', 'pending_probes', 'asn_count',
            'city_count', 'failed_asn_count', 'failed_city_count',
        ], true));
        $evidence['endpoint_fingerprint'] = $fingerprint;
        if ($causes !== []) {
            $evidence['causes'] = $causes;
        }

        DB::transaction(function () use ($uuid, $outcome, $observed, $evidence, $round, $consecutive, $prior): void {
            $before = $this->foundation->read($uuid);
            $after = $this->foundation->record($uuid, 'regional', $outcome, $observed, $evidence);
            $incident = $after['incident_id'] ?? $before['incident_id'];
            if ($incident !== null && $outcome !== 'unknown') {
                $confirmed = in_array($round, ['possible', 'likely'], true)
                    && $consecutive && in_array($prior, ['possible', 'likely'], true);
                $this->alerts->sync($incident, 'regional', $confirmed);
            }
        }, 3);

        // The per-IP registry must not inherit incidents from an earlier endpoint.
        app(NetworkIpRegistry::class)->recordRegionalObservation($endpoint['ip'], $round, $observed);

        return true;
    }

    /** Emergency confirmation: one per Node / 15 min and one provider-wide / 5 min. */
    public function queueConfirmation(string $nodeUuid): bool
    {
        if (config('filtering.regional_monitor_enabled', false) !== true
            || ! preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/iD', $nodeUuid)) {
            return false;
        }
        try {
            $bucket = (int) floor(now()->timestamp / 300);
            if (! Cache::add('filtering:regional:extra:global:'.$bucket, true, now()->addMinutes(5))) {
                return false;
            }
            if (! Cache::add('filtering:regional:extra:node:'.strtolower($nodeUuid), true, now()->addMinutes(15))) {
                return false;
            }
            DB::afterCommit(static function () use ($nodeUuid): void {
                ScanRegionalNodeJob::dispatch(strtolower($nodeUuid));
            });

            return true;
        } catch (Throwable $error) {
            // A dead cache or queue must not affect Node incident persistence.
            Log::warning('Filtering regional confirmation unavailable', ['exception_type' => class_basename($error)]);

            return false;
        }
    }

    /**
     * Bound eligible consecutive rounds to the rotating scan budget.
     * The 60-minute cap fails closed instead of trusting very stale probes.
     */
    private static function continuityWindowSeconds(int $eligibleTargets): int
    {
        $ticksPerNode = (int) ceil($eligibleTargets / self::MAX_TARGETS_PER_TICK);

        return min(self::MAX_CONTINUITY_WINDOW_SECONDS,
            max(self::WINDOW_SECONDS, $ticksPerNode * 600 + 120));
    }

    /** @return array<string, int> */
    private function decode(?string $raw): array
    {
        $json = $raw === null ? null : json_decode($raw, true);
        if (! is_array($json)) {
            return [];
        }
        $out = [];
        foreach (['completed_probes', 'failed_probes', 'asn_count', 'city_count',
            'failed_asn_count', 'failed_city_count'] as $key) {
            if (is_int($json[$key] ?? null) && $json[$key] >= 0) {
                $out[$key] = $json[$key];
            }
        }

        return $out;
    }
}
