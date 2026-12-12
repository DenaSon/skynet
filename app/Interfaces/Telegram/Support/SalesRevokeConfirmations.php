<?php

declare(strict_types=1);

namespace App\Interfaces\Telegram\Support;

use Illuminate\Support\Facades\Cache;

/** Private Sales-only confirmation and short-lived read-only result receipt. */
final class SalesRevokeConfirmations
{
    public function issue(int $actor, int $telegram, int $order, string $cursor, string $version): string
    {
        $token = bin2hex(random_bytes(16));
        Cache::put($this->key($token, $actor, $telegram), [
            'order' => $order,
            'cursor' => $cursor,
            'version' => $version,
            'state' => 'draft',
            'deadline' => now()->addMinutes(3)->timestamp,
        ], now()->addMinutes(3));

        return $token;
    }

    /** @return array{order:int,cursor:string,version:string,state:string,deadline:int}|null */
    public function consume(string $token, int $actor, int $telegram, bool $cancel = false): ?array
    {
        if (! $this->valid($token)) {
            return null;
        }
        $key = $this->key($token, $actor, $telegram);

        return Cache::lock($key.':lock', 10)->block(2, function () use ($key, $cancel): ?array {
            $draft = $this->record($key);
            if ($draft === null || $draft['state'] !== 'draft' || $draft['deadline'] <= now()->timestamp) {
                return null;
            }
            if ($cancel) {
                Cache::forget($key);
            } else {
                $draft['state'] = 'submitted';
                $draft['deadline'] = now()->addMinutes(3)->timestamp;
                Cache::put($key, $draft, now()->addHour());
            }

            return $draft;
        });
    }

    /** @return array{order:int,cursor:string,version:string,state:string,deadline:int}|null */
    public function receipt(string $token, int $actor, int $telegram): ?array
    {
        if (! $this->valid($token)) {
            return null;
        }
        $record = $this->record($this->key($token, $actor, $telegram));

        return $record !== null && $record['state'] === 'submitted' ? $record : null;
    }

    /** @return array{order:int,cursor:string,version:string,state:string,deadline:int}|null */
    private function record(string $key): ?array
    {
        $data = Cache::get($key);
        if (! is_array($data) || ! is_int($data['order'] ?? null) || $data['order'] < 1
            || ! is_string($data['cursor'] ?? null)
            || preg_match('/\As?(?:0|[1-9][0-9]{0,14})\z/D', $data['cursor']) !== 1
            || ! is_string($data['version'] ?? null) || preg_match('/\A[a-f0-9]{64}\z/D', $data['version']) !== 1
            || ! is_string($data['state'] ?? null) || ! in_array($data['state'], ['draft', 'submitted'], true)
            || ! is_int($data['deadline'] ?? null)) {
            return null;
        }

        return [
            'order' => $data['order'], 'cursor' => $data['cursor'], 'version' => $data['version'],
            'state' => $data['state'], 'deadline' => $data['deadline'],
        ];
    }

    private function valid(string $token): bool
    {
        return preg_match('/\A[a-f0-9]{32}\z/D', $token) === 1;
    }

    private function key(string $token, int $actor, int $telegram): string
    {
        return 'telegram:sales:revoke:'.$actor.':'.$telegram.':'.$token;
    }
}
