<?php

declare(strict_types=1);

namespace App\Modules\Filtering\Application;

use App\Support\Health\NodeTcpProbe;
use Illuminate\Support\Facades\Cache;

/** Advisory regional TCP round for a same-server alternative address. */
final class StandbyIpv4Observation
{
    /** @param array{uuid:string,serverId:int,ip:string,port:int} $target */
    public static function record(array $target, string $round, int $checkedAt): void
    {
        if (! in_array($round, ['clear', 'possible', 'likely', 'unknown'], true)
            || $target['port'] < 1 || $target['port'] > 65535
            || ! NodeTcpProbe::approvedPublicIpv4($target['ip'])) {
            return;
        }

        Cache::put(self::key($target['serverId'], $target['uuid'], $target['ip']), [
            'round' => $round, 'port' => $target['port'], 'checkedAt' => $checkedAt,
        ], now()->addHour());
    }

    /** @return array{round:string,port:int,checkedAt:int}|null */
    public static function latest(int $serverId, string $uuid, string $ip): ?array
    {
        if ($serverId < 1 || ! NodeTcpProbe::approvedPublicIpv4($ip)) {
            return null;
        }
        $row = Cache::get(self::key($serverId, $uuid, $ip));
        if (! is_array($row) || ! in_array($row['round'] ?? null, ['clear', 'possible', 'likely', 'unknown'], true)
            || ! is_int($row['port'] ?? null) || $row['port'] < 1 || $row['port'] > 65535
            || ! is_int($row['checkedAt'] ?? null) || $row['checkedAt'] < now()->timestamp - 3600
            || $row['checkedAt'] > now()->timestamp) {
            return null;
        }

        return ['round' => $row['round'], 'port' => $row['port'], 'checkedAt' => $row['checkedAt']];
    }

    private static function key(int $serverId, string $uuid, string $ip): string
    {
        return 'filtering:regional:standby:'.hash('sha256', $serverId.':'.$uuid.':'.$ip);
    }
}
