<?php

declare(strict_types=1);

use App\Interfaces\Telegram\Notifications\DispatchOperationalAlert;
use App\Interfaces\Telegram\Notifications\TelegramNotificationSender;
use App\Support\CriticalOperationLog;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

beforeEach(function (): void {
    config()->set([
        'telegram_notifications.enabled' => true,
        'telegram_notifications.operational_alerts_enabled' => true,
        'filtering.notification_group_chat_id' => '-1001234567890',
        'telegram.bot_username' => 'DenaGateAdminBot',
        'nutgram.token' => 'fake-admin-token',
        'queue.default' => 'sync',
        'cache.default' => 'array',
    ]);
    Http::preventStrayRequests();
});

function radarAlertJob(): DispatchOperationalAlert
{
    return new DispatchOperationalAlert(-1001234567890, 'ipv4_change', [
        'error_id' => 'ERR-1234567890ABCDEF',
        'stage' => 'dns_update',
        'reason_code' => 'provider_unavailable',
        'http_status' => 503,
        'operation_id' => 82,
        'server_id' => 1245,
    ], '2026-12-02 06:45:24');
}

it('queues the same safe error ID that was logged and suppresses only duplicate alerts for fifteen minutes', function (): void {
    Bus::fake([DispatchOperationalAlert::class]);
    Log::spy();
    $first = new RuntimeException('secret body and URL');
    CriticalOperationLog::failure('ipv4_change', 'dns_update', ['operation_id' => 82, 'telegram_id' => 99999], $first);
    CriticalOperationLog::failure('ipv4_change', 'dns_update', ['operation_id' => 82], $first);
    CriticalOperationLog::failure('ipv4_change', 'dns_update', ['operation_id' => 82], new RuntimeException('second'));
    CriticalOperationLog::failure('ipv4_change', 'dns_update', ['operation_id' => 83], new RuntimeException('different operation'));

    Bus::assertDispatchedTimes(DispatchOperationalAlert::class, 2);
    $jobs = Bus::dispatched(DispatchOperationalAlert::class);
    $job = $jobs->first();
    // Even a sync default must dispatch an operational alert asynchronously.

    expect($job->connection)->toBe('database')
        ->and($job->context['error_id'])->toMatch('/^ERR-[A-F0-9]{16}$/D')
        ->and($job->context)->not->toHaveKey('telegram_id')
        ->and($job->context['error_id'])->not->toBe($jobs->last()->context['error_id']);
    Log::shouldHaveReceived('error')->with('denagate.operation.ipv4_change', $job->context)->once();
    Log::shouldHaveReceived('error')->times(3);
    Http::assertNothingSent();

    $this->travel(16)->minutes();
    CriticalOperationLog::failure('ipv4_change', 'dns_update', ['operation_id' => 82], new RuntimeException('after cooldown'));
    Bus::assertDispatchedTimes(DispatchOperationalAlert::class, 3);
    $this->travelBack();
});

it('queues every declared critical event without enabling ordinary Laravel log forwarding', function (): void {
    Bus::fake([DispatchOperationalAlert::class]);
    Log::spy();
    foreach (array_keys(CriticalOperationLog::EVENTS) as $event) {
        CriticalOperationLog::failure($event, 'preflight', ['order_id' => 82], new RuntimeException('private data'));
    }
    Log::error('unrelated application error');
    Bus::assertDispatchedTimes(DispatchOperationalAlert::class, count(CriticalOperationLog::EVENTS));
});

it('preserves the original financial error if enqueue infrastructure fails', function (): void {
    Log::spy();
    Cache::shouldReceive('add')->once()->andThrow(new RuntimeException('cache secret'));
    $error = new RuntimeException('original');
    try {
        CriticalOperationLog::financial('wallet_topup', 'credit', ['topup_id' => 9], static fn () => throw $error);
        test()->fail('The original exception must propagate.');
    } catch (RuntimeException $exception) {
        expect($exception)->toBe($error)->and(CriticalOperationLog::reported($exception))->toBeTrue();
    }
    Log::shouldHaveReceived('warning')->once()->withArgs(
        static fn (string $message, array $context): bool => $message === 'Operational Radar alert unavailable.'
            && $context['reason_code'] === 'enqueue_failed'
            && ! str_contains(json_encode($context, JSON_THROW_ON_ERROR), 'cache secret'),
    );
    Http::assertNothingSent();
});

it('does not enqueue while disabled or the Radar group is invalid', function (): void {
    Bus::fake([DispatchOperationalAlert::class]);
    Log::spy();
    config()->set('telegram_notifications.operational_alerts_enabled', false);
    CriticalOperationLog::failure('activation', 'provider_create', ['order_id' => 1], new RuntimeException('disabled'));
    config()->set('telegram_notifications.operational_alerts_enabled', true);
    config()->set('filtering.notification_group_chat_id', '123456789');
    CriticalOperationLog::failure('activation', 'provider_create', ['order_id' => 2], new RuntimeException('invalid group'));
    Bus::assertNotDispatched(DispatchOperationalAlert::class);
    Log::shouldHaveReceived('error')->twice();
});

it('sends one rich RTL table to the existing Radar group with copy and private detail buttons', function (): void {
    Http::fake(['*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
    $job = radarAlertJob();
    $job->handle(app(TelegramNotificationSender::class));
    $job->handle(app(TelegramNotificationSender::class));

    Http::assertSentCount(1);
    Http::assertSent(static function (Request $request): bool {
        $data = $request->data();
        $html = $data['rich_message']['html'] ?? '';

        return str_ends_with($request->url(), '/sendRichMessage')
            && $data['chat_id'] === -1001234567890
            && $data['rich_message']['is_rtl'] === true
            && str_contains($html, '<table bordered striped compact>')
            && str_contains($html, 'ERR-1234567890ABCDEF')
            && str_contains($html, '#82') && str_contains($html, '#1245')
            && str_contains($html, '503')
            && $data['reply_markup']['inline_keyboard'][0][0]['copy_text']['text'] === 'ERR-1234567890ABCDEF'
            && $data['reply_markup']['inline_keyboard'][1][0]['url'] === 'https://t.me/DenaGateAdminBot?start=ops_ERR-1234567890ABCDEF';
    });
});

it('uses HTML fallback only on a definite Rich rejection', function (): void {
    Http::fake([
        '*/sendRichMessage' => Http::response(['ok' => false, 'error_code' => 400], 400),
        '*/sendMessage' => Http::response(['ok' => true, 'result' => ['message_id' => 1]]),
    ]);
    radarAlertJob()->handle(app(TelegramNotificationSender::class));

    Http::assertSentCount(2);
    Http::assertSent(static fn (Request $request): bool => str_ends_with($request->url(), '/sendMessage')
        && (string) $request['chat_id'] === '-1001234567890'
        && $request['parse_mode'] === 'HTML'
        && str_contains((string) $request['text'], 'ERR-1234567890ABCDEF'));
});

it('does not repeat an ambiguous Rich response or expose its provider details', function (): void {
    Http::fake(['*' => Http::response(['ok' => false, 'description' => 'secret response'], 503)]);
    Log::spy();
    $job = radarAlertJob();
    $job->handle(app(TelegramNotificationSender::class));
    $job->handle(app(TelegramNotificationSender::class));
    Http::assertSentCount(1);
    Log::shouldHaveReceived('warning')->once()->with('Operational Radar alert unavailable.', [
        'error_id' => 'ERR-1234567890ABCDEF',
        'reason_code' => 'delivery_unconfirmed',
    ]);
});

it('does not send a queued alert after group rotation or disablement', function (): void {
    Http::fake();
    config()->set('filtering.notification_group_chat_id', '-1001234567891');
    radarAlertJob()->handle(app(TelegramNotificationSender::class));
    config()->set('filtering.notification_group_chat_id', '-1001234567890');
    config()->set('telegram_notifications.operational_alerts_enabled', false);
    radarAlertJob()->handle(app(TelegramNotificationSender::class));
    Http::assertNothingSent();
});

it('reports a duplicate floating IPv4 as a warning with the same private correlation link', function (): void {
    Bus::fake([DispatchOperationalAlert::class]);
    Log::spy();
    CriticalOperationLog::floatingIpDuplicate(17, 1245);
    CriticalOperationLog::floatingIpDuplicate(17, 1245);

    Bus::assertDispatchedTimes(DispatchOperationalAlert::class, 1);
    $job = Bus::dispatched(DispatchOperationalAlert::class)->first();
    expect($job->event)->toBe('floating_ip_duplicate')
        ->and($job->context['reason_code'])->toBe('floating_ip_duplicate')
        ->and($job->context['error_id'])->toMatch('/^ERR-[A-F0-9]{16}$/D')
        ->and($job->context)->not->toHaveKeys(['exception_type', 'exception_location']);
    Log::shouldHaveReceived('warning')->with('denagate.operation.floating_ip_duplicate', $job->context)->once();
    Log::shouldHaveReceived('warning')->twice();
    Log::shouldNotHaveReceived('error');

    Http::fake(['*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
    $job->handle(app(TelegramNotificationSender::class));
    Http::assertSentCount(1);
    Http::assertSent(static function (Request $request) use ($job): bool {
        $data = $request->data();
        $html = $data['rich_message']['html'] ?? '';

        return str_contains($html, '🟠 هشدار عملیاتی')
            && str_contains($html, 'آی‌پی تکراری دریافت شد')
            && str_contains($html, 'تخصیص متوقف شد')
            && ! str_contains($html, 'خطای غیرمنتظره')
            && $data['reply_markup']['inline_keyboard'][1][0]['url'] === 'https://t.me/DenaGateAdminBot?start=ops_'.$job->context['error_id'];
    });
});
