<?php

declare(strict_types=1);

namespace App\Interfaces\Telegram\Jobs;

use App\Interfaces\Telegram\Processing\DenixGroupAccess;
use App\Interfaces\Telegram\Processing\DenixMessageSender;
use App\Modules\AI\Application\AskAssistant;
use App\Modules\AI\Application\PrepareDenizExecutiveAnalysis;
use App\Modules\Identity\Application\SuperAdminTrust;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/** One approved nightly inference and delivery attempt; no cached financial data. */
final class SendDenizNightlyDigest implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 40;

    public bool $failOnTimeout = true;

    public function __construct(public readonly string $reportDate)
    {
        $this->onQueue('ai');
    }

    public static function dispatchDue(): void
    {
        $target = self::target();
        if ($target === null) {
            if (config('denagate_ai.nightly_digest.enabled') === true) {
                Log::warning('Deniz nightly digest dispatch skipped.', ['state' => 'invalid_target']);
            }

            return;
        }
        if (! self::runtimeReady()
            || self::trustedReader($target['chatId'], app(DenixGroupAccess::class)) === null) {
            Log::warning('Deniz nightly digest dispatch skipped.', ['state' => 'not_ready']);

            return;
        }

        self::dispatch(Carbon::now('Asia/Tehran')->subDay()->toDateString());
    }

    public function handle(
        DenixGroupAccess $access,
        PrepareDenizExecutiveAnalysis $prepare,
        AskAssistant $ask,
        DenixMessageSender $sender,
    ): void {
        $target = self::target();
        if ($target === null || ! self::runtimeReady()
            || $this->reportDate !== Carbon::now('Asia/Tehran')->subDay()->toDateString()
            || ($reader = self::trustedReader($target['chatId'], $access)) === null) {
            Log::info('Deniz nightly digest skipped.', ['state' => 'not_ready_or_not_due']);

            return;
        }

        $key = 'deniz:nightly:'.$target['chatId'].':'.$this->reportDate;
        // Atomic shared claim survives job timeouts and ambiguous delivery.
        // Never clear it to automatically replay a potentially paid/sent report.
        if (! Cache::add($key, 'started', now()->addDays(35))) {
            return;
        }

        $phase = 'read';
        try {
            $report = $prepare->nightly($reader, $this->reportDate);
            if (! $this->stillAllowed($target, $reader, $access)) {
                $this->record($key, 'revoked');

                return;
            }

            // A scheduled group report belongs to the group, not to any manager's personal quota.
            $groupKey = 'denix:group:'.$target['chatId'];
            if (RateLimiter::tooManyAttempts($groupKey, (int) config('denagate_ai.group_requests_per_day', 250))) {
                $this->record($key, 'quota_exhausted');

                return;
            }
            RateLimiter::hit($groupKey, 86400);

            $phase = 'ai';
            $answer = $ask->handle($report['prompt'], executive: true);
            if (! $this->stillAllowed($target, $reader, $access)) {
                $this->record($key, 'revoked');

                return;
            }
            $phase = 'delivery';
            $sender->send($target['chatId'], null, $target['threadId'],
                mb_substr($report['headline']."\n\n".$answer->text, 0, 3500));
            $this->record($key, 'sent');
        } catch (Throwable $exception) {
            $state = match ($phase) {
                'read' => 'read_failed',
                'ai' => 'ai_failed',
                default => 'delivery_uncertain',
            };
            // Tokens, questions, amounts, generated replies and upstream bodies never enter logs.
            try {
                Cache::put($key, $state, now()->addDays(35));
            } catch (Throwable) {
                // The original claim remains authoritative when outcome recording fails.
            }
            Log::warning('Deniz nightly digest failed.', [
                'report_date' => $this->reportDate,
                'state' => $state,
                'exception_type' => $exception::class,
            ]);
        }
    }

    /**
     * @param  array{chatId:int,threadId:?int}  $target
     *
     * @phpstan-impure
     */
    private function stillAllowed(array $target, int $reader, DenixGroupAccess $access): bool
    {
        return $this->reportDate === Carbon::now('Asia/Tehran')->subDay()->toDateString()
            && self::target() === $target
            && $access->allowed($target['chatId'], $reader);
    }

    private function record(string $key, string $state): void
    {
        Cache::put($key, $state, now()->addDays(35));
        Log::info('Deniz nightly digest outcome.', ['report_date' => $this->reportDate, 'state' => $state]);
    }

    /** @return array{chatId:int,threadId:?int}|null */
    private static function target(): ?array
    {
        if (config('denagate_ai.nightly_digest.enabled') !== true) {
            return null;
        }
        $chatId = filter_var(config('telegram.denix.group_chat_id'), FILTER_VALIDATE_INT);
        $thread = config('denagate_ai.nightly_digest.thread_id');
        $threadId = $thread === null || $thread === '' ? null : filter_var($thread, FILTER_VALIDATE_INT);
        if ($chatId === false || $chatId >= 0
            || $threadId === false || ($threadId !== null && $threadId < 1)) {
            return null;
        }

        return ['chatId' => $chatId, 'threadId' => $threadId];
    }

    // Resolve an existing trusted root solely for the canonical read Actions.
    // No manager is configured, impersonated in a message or charged personal quota.
    private static function trustedReader(int $chatId, DenixGroupAccess $access): ?int
    {
        foreach (app(SuperAdminTrust::class)->allowedTelegramIds() as $configuredId) {
            $telegramId = filter_var($configuredId, FILTER_VALIDATE_INT);
            if ($telegramId !== false && $access->allowed($chatId, $telegramId)) {
                return $telegramId;
            }
        }

        return null;
    }

    private static function runtimeReady(): bool
    {
        $queue = config('queue.default');
        $queueDriver = is_string($queue) ? config('queue.connections.'.$queue.'.driver') : null;
        $retryAfter = is_string($queue) ? config('queue.connections.'.$queue.'.retry_after') : null;
        $cache = config('cache.default');
        $cacheDriver = is_string($cache) ? config('cache.stores.'.$cache.'.driver') : null;

        return in_array($queueDriver, ['redis', 'database'], true)
            && is_numeric($retryAfter) && (int) $retryAfter > 45
            && in_array($cacheDriver, ['redis', 'database'], true);
    }
}
