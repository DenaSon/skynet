<?php

declare(strict_types=1);

namespace App\Modules\Filtering\Application;

use App\Modules\Provisioning\Infrastructure\Remnawave\RemnawaveApiClientFactory;
use App\Modules\Provisioning\Infrastructure\Remnawave\RemnawaveReadApi;
use App\Support\PersianCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final readonly class FilteringIncidentNotice
{
    public function __construct(private RemnawaveApiClientFactory $clients) {}

    /** Admin-only, HTML-escaped and fail-closed against tampered/stale intents. */
    public function messageFor(object $delivery): ?string
    {
        $type = (string) $delivery->event_type;
        $kind = match ($type) {
            'FilteringOpened' => 'open',
            'FilteringEscalated' => 'escalate',
            'FilteringRecovered' => 'recover',
            default => null,
        };

        $id = FilteringGroupDestination::incidentId($delivery);
        $chat = FilteringGroupDestination::chatId();
        if ($kind === null || $id === null || $chat === null) {
            return null;
        }
        $row = DB::table('filtering_incidents')->where('id', $id)->first();
        if ($row === null || FilteringFoundation::isAdministrativeClosure($row->affected_modules)
            || ($kind === 'recover' && $row->state !== 'resolved')
            || ($kind !== 'recover' && $row->state === 'resolved')) {
            return null;
        }
        if ($kind !== 'open') {
            // Do not send a recovery/escalation without a previously delivered opening.
            $opening = DB::table('telegram_notification_deliveries')
                ->where('event_key', FilteringGroupDestination::eventKey($id, 'open', $chat))
                ->where('event_type', 'FilteringOpened')->where('state', 'sent')->exists();
            if (! $opening) {
                return null;
            }
        }

        $name = 'نود '.strtoupper(substr((string) $row->node_uuid, 0, 8));
        try {
            $names = Cache::get(FilteringFoundation::NODE_NAME_CACHE_KEY, []);
            $cached = is_array($names) ? ($names[$row->node_uuid] ?? null) : null;
            if (is_string($cached) && $cached !== '' && mb_strlen($cached) <= 80) {
                $name = $cached;
            } else {
                foreach ((new RemnawaveReadApi($this->clients->make()))->nodes() as $node) {
                    if (strtolower($node->uuid) === $row->node_uuid && mb_strlen($node->name) <= 80) {
                        $name = $node->name;
                        break;
                    }
                }
            }
        } catch (Throwable $error) {
            Log::notice('Filtering notification node name unavailable', [
                'incident_id' => $id, 'exception_type' => class_basename($error),
            ]);
        }
        $escaped = htmlspecialchars((string) $name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $heading = match ($kind) {
            'open' => '⚠️ نیازمند بررسی',
            'escalate' => '🚨 اختلال ثبت‌شده',
            default => '✅ پایان هشدار اختلال',
        };

        $eventAt = self::eventTime($row, $delivery);
        $nodeEvidence = self::evidenceAt((string) $row->node_uuid, 'node', $eventAt, 3);
        $causeCodes = $kind === 'recover' ? [] : self::eventCauses($row, $eventAt, $nodeEvidence);
        if ($kind !== 'recover' && $causeCodes === []) {
            return null;
        }
        $causes = [];
        foreach (array_keys($causeCodes) as $cause) {
            $label = match ($cause) {
                'online_zero' => 'کاربران آنلاین صفر',
                'traffic_zero' => 'ترافیک صفر',
                'online_drop' => 'افت غیرعادی کاربران',
                'traffic_drop' => 'افت غیرعادی ترافیک',
                'regional_possible' => 'دسترسی نامطمئن از ایران',
                'regional_likely' => 'اختلال گسترده دسترسی از ایران',
                default => null,
            };
            if ($label !== null) {
                $causes[] = $label;
            }
        }
        $eventTime = $eventAt->toDateTimeString();
        $time = PersianCalendar::utcDateTime((string) $eventTime);
        $localHour = CarbonImmutable::parse((string) $eventTime, 'UTC')->setTimezone('Asia/Tehran')->hour;
        $period = $localHour >= 1 && $localHour < 7
            ? '🌙 هشدار شبانه'
            : '📡 هشدار فعالیت غیرعادی';

        // Use only event-time observations; never substitute later telemetry.
        $metrics = self::activityLines($kind, $causeCodes, $nodeEvidence);

        return '<b>'.$heading.' — '.$escaped.'</b>'
            .($kind === 'recover' || $causes === [] ? ''
                : "\n".$period.' | '.(count($causes) === 1 ? 'نشانه: ' : 'نشانه‌ها: ')
                    .implode('، ', $causes))
            .implode('', array_map(static fn (string $line): string => "\n".$line, $metrics))
            ."\n🕒 ".$time.' (تهران)';
    }

    /** Earlier group notices must finish before a dependent notice is sent. */
    public static function waitsForPredecessor(object $delivery): bool
    {
        $id = FilteringGroupDestination::incidentId($delivery);
        $chat = FilteringGroupDestination::chatId();
        if ($id === null || $chat === null || $delivery->event_type === 'FilteringOpened') {
            return false;
        }
        $live = ['pending', 'processing', 'sending'];
        $opening = DB::table('telegram_notification_deliveries')
            ->where('event_key', FilteringGroupDestination::eventKey($id, 'open', $chat))
            ->where('event_type', 'FilteringOpened')->value('state');
        if (in_array($opening, $live, true)
            && ! ($opening === 'pending' && $delivery->event_type === 'FilteringRecovered')) {
            return true;
        }

        // A pending escalation is obsolete once the incident resolves. Only
        // an in-flight escalation can still overtake a recovery.
        return $delivery->event_type === 'FilteringRecovered' && $opening === 'sent'
            && DB::table('telegram_notification_deliveries')
                ->where('event_key', FilteringGroupDestination::eventKey($id, 'escalate', $chat))
                ->where('event_type', 'FilteringEscalated')
                ->whereIn('state', ['processing', 'sending'])->exists();
    }

    /** Severity of the actual event, not of a later incident observation. */
    public static function eventState(object $incident, object $delivery): ?string
    {
        if ($delivery->event_type === 'FilteringRecovered') {
            return 'resolved';
        }
        $at = self::eventTime($incident, $delivery);
        $node = self::evidenceAt((string) $incident->node_uuid, 'node', $at, 3);
        $causes = self::eventCauses($incident, $at, $node);
        if ($causes === []) {
            return null;
        }

        return isset($causes['online_zero']) || isset($causes['traffic_zero']) || isset($causes['regional_likely'])
            ? 'disrupted' : 'suspicious';
    }

    private static function eventTime(object $incident, object $delivery): CarbonImmutable
    {
        $time = $delivery->event_type === 'FilteringRecovered' ? $incident->resolved_at
            : ($delivery->created_at ?? ($delivery->event_type === 'FilteringOpened'
                ? $incident->opened_at : $incident->last_observed_at));

        return CarbonImmutable::parse((string) $time, 'UTC');
    }

    /**
     * @param  array<string,mixed>  $node
     * @return array<string,true>
     */
    private static function eventCauses(object $incident, CarbonImmutable $at, array $node): array
    {
        $causes = [];
        foreach ([
            'node' => ['online_zero', 'traffic_zero', 'online_drop', 'traffic_drop'],
            'regional' => ['regional_possible', 'regional_likely'],
        ] as $source => $allowed) {
            if (config('filtering.'.$source.'_monitor_enabled', false) !== true
                || config('filtering.'.$source.'_alerts_enabled', false) !== true) {
                continue;
            }
            $evidence = $source === 'node' ? $node
                : self::evidenceAt((string) $incident->node_uuid, 'regional', $at, 12);
            $codes = $evidence['causes'] ?? null;
            if (! is_array($codes)) {
                continue;
            }
            foreach ($codes as $code) {
                if (is_string($code) && in_array($code, $allowed, true)) {
                    $causes[$code] = true;
                }
            }
        }

        return $causes;
    }

    /** @return array<string,mixed> */
    private static function evidenceAt(string $uuid, string $module, CarbonImmutable $eventAt, int $minutes): array
    {
        $check = DB::table('filtering_checks')
            ->where('node_uuid', $uuid)->where('module', $module)
            ->where('observed_at', '<=', $eventAt->toDateTimeString())
            ->where('created_at', '<=', $eventAt->toDateTimeString())
            ->where('observed_at', '>=', $eventAt->subMinutes($minutes)->toDateTimeString())
            ->orderByDesc('observed_at')->orderByDesc('id')
            ->first(['evidence']);
        $data = $check === null ? null : json_decode((string) $check->evidence, true);

        return is_array($data) ? $data : [];
    }

    /**
     * Display only approved numeric evidence. The traffic rate is the larger
     * of interface RX/TX bytes/sec, matching MonitorNodeFiltering's signal.
     *
     * @param  array<string, true>  $causes
     * @param  array<string, mixed>  $evidence
     * @return list<string>
     */
    private static function activityLines(string $kind, array $causes, array $evidence): array
    {
        $online = self::nonNegative($evidence['online_users'] ?? null);
        $onlineText = $online === null ? 'نامشخص' : number_format($online).' نفر';
        if ($kind !== 'recover' && isset($causes['online_drop'])) {
            $reference = self::nonNegative($evidence['online_reference'] ?? null);
            if ($reference !== null && $reference > 0 && $online !== null) {
                $percent = self::dropPercent($reference, $online);
                $onlineText = number_format($reference).' ← '.number_format($online).' نفر ('.$percent.'٪ کاهش)';
            }
        }

        $lines = [];
        if ($kind !== 'recover' && isset($causes['traffic_drop'])) {
            $rx = self::nonNegative($evidence['rx_bytes_per_sec'] ?? null);
            $tx = self::nonNegative($evidence['tx_bytes_per_sec'] ?? null);
            $current = $rx !== null && $tx !== null ? max($rx, $tx) : null;
            $reference = self::nonNegative($evidence['traffic_reference'] ?? null);
            $percent = $reference !== null && $reference > 0 && $current !== null
                ? self::dropPercent($reference, $current).'٪'
                : 'نامشخص';
            $lines[] = '📉 افت ترافیک: '.$percent;
            $lines[] = '📊 نرخ ترافیک: '.self::rate($reference).' ← '.self::rate($current);
        }

        $lines[] = '👥 کاربران آنلاین: '.$onlineText;

        return $lines;
    }

    private static function nonNegative(mixed $value): ?int
    {
        return is_int($value) && $value >= 0 ? $value : null;
    }

    private static function dropPercent(int $baseline, int $current): int
    {
        return max(0, (int) floor(100 * (1 - $current / $baseline)));
    }

    private static function rate(?int $bytesPerSecond): string
    {
        if ($bytesPerSecond === null) {
            return 'نامشخص';
        }
        if ($bytesPerSecond >= 1048576) {
            return number_format($bytesPerSecond / 1048576, 2).' MiB/s';
        }
        if ($bytesPerSecond >= 1024) {
            return number_format($bytesPerSecond / 1024, 1).' KiB/s';
        }

        return number_format($bytesPerSecond).' B/s';
    }
}
