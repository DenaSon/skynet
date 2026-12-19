<?php

declare(strict_types=1);

namespace App\Interfaces\Telegram\Jobs;

use App\Modules\AI\Application\AskAssistant;
use App\Modules\AI\Application\DenizSupportProfile;
use App\Modules\Identity\Application\ResolveTelegramActor;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Throwable;

/** One explicitly requested, synthetic support test; never sends to customers. */
final class TestDenizSupportProfile implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 40;

    public bool $failOnTimeout = true;

    public const QUESTION = 'سلام، اینترنت گوشی من متصل نمی‌شود. چطور مشکل را بررسی کنم؟';

    public function __construct(
        public readonly int $actorId,
        public readonly int $telegramId,
        public readonly string $token,
    ) {
        $this->onQueue('ai');
    }

    public static function resultKey(int $actorId, string $token): string
    {
        return 'admin:deniz-profile:test:'.$actorId.':'.$token;
    }

    public function handle(ResolveTelegramActor $actors, DenizSupportProfile $profiles, AskAssistant $ask): void
    {
        $actor = $actors->handle($this->telegramId);
        if ($actor === null || $actor->userId !== $this->actorId || ! $actor->canManageRoles()
            || config('denagate_ai.enabled') !== true) {
            return;
        }

        $cache = config('cache.default');
        if (! is_string($cache) || ! in_array(config('cache.stores.'.$cache.'.driver'), ['database', 'redis'], true)) {
            return;
        }

        $key = self::resultKey($this->actorId, $this->token);
        $draft = Cache::get(DenizSupportProfile::draftKey($this->actorId));
        if (! is_array($draft) || ($draft['token'] ?? null) !== $this->token
            || Cache::get($key) !== ['status' => 'pending']
            || ! Cache::add($key.':attempt', true, now()->addDay())) {
            return;
        }

        try {
            /** @var array{model:string,guidance:string} $next */
            $next = $draft['next'];
            $profile = $profiles->effective($next);
            $result = $ask->handle(self::QUESTION, $profile['model'], customerSupport: true, supportGuidance: $profile['guidance']);
            $actor = $actors->handle($this->telegramId);
            $currentDraft = Cache::get(DenizSupportProfile::draftKey($this->actorId));
            if ($actor === null || $actor->userId !== $this->actorId || ! $actor->canManageRoles()
                || ! is_array($currentDraft) || ($currentDraft['token'] ?? null) !== $this->token
                || config('denagate_ai.enabled') !== true) {
                return;
            }

            Cache::put($key, ['status' => 'ready', 'text' => mb_substr($result->text, 0, 2500)], now()->addMinutes(3));
        } catch (Throwable) {
            // No raw provider error, prompt, credentials, or customer data.
            Cache::put($key, ['status' => 'failed'], now()->addMinutes(3));
        }
    }
}
