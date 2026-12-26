<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Jobs;

use App\Modules\Provisioning\Application\ManageResellerWhiteLabel;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Throwable;

/** An explicit, short-lived, encrypted Sales request. No automatic provider retry. */
final class SaveResellerWhiteLabelJob implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 55;

    public function __construct(
        public int $actorId,
        public int $telegramId,
        public ?string $title,
        public ?string $supportUrl,
        public string $version,
        public string $token,
        public int $deadline,
    ) {
        $this->onConnection(ProviderQueueConnection::name());
    }

    public static function receiptKey(int $actorId): string
    {
        return 'telegram:sales:wl:receipt:'.$actorId;
    }

    public function handle(ManageResellerWhiteLabel $branding): void
    {
        $key = self::receiptKey($this->actorId);
        $receipt = Cache::get($key);
        if (! is_array($receipt) || ($receipt['token'] ?? null) !== $this->token || ($receipt['status'] ?? null) !== 'queued') {
            return;
        }

        $status = 'failed';
        try {
            if (now()->timestamp < $this->deadline) {
                $branding->saveForTelegram($this->telegramId, $this->actorId, $this->title, $this->supportUrl, $this->version);
                $status = 'saved';
            }
        } catch (Throwable) {
            // The foundation keeps uncertain provider operations durably reserved.
            // Never log the exception, title, URL or provider response to the queue.
        }

        Cache::lock($key.':lock', 10)->block(2, function () use ($key, $status): void {
            $current = Cache::get($key);
            if (is_array($current) && ($current['token'] ?? null) === $this->token) {
                Cache::put($key, ['token' => $this->token, 'status' => $status], now()->addMinutes(10));
            }
        });
    }
}
