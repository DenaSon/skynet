<?php

declare(strict_types=1);

use App\Support\Health\QueueHealthRadarAlert;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Spatie\Health\Checks\Checks\QueueCheck;

beforeEach(function (): void {
    config()->set([
        'denagate_health.enabled' => true,
        'telegram_notifications.enabled' => true,
        'telegram_notifications.operational_alerts_enabled' => true,
        'filtering.notification_group_chat_id' => '-1001234567890',
        'nutgram.token' => 'fake-admin-token',
        'queue.default' => 'redis',
        'queue.connections.redis.queue' => 'default',
        'cache.default' => 'array',
    ]);
    Http::preventStrayRequests();
    Bus::fake();
});

function queueRadarHeartbeat(int $minutesAgo = 0): void
{
    Cache::put(QueueCheck::new()->getHeartbeatCacheKey('default'), now()->subMinutes($minutesAgo)->timestamp);
}

it('sends an urgent alert directly without a queue, once per outage, and reports recovery', function (): void {
    Http::fake(['*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
    $monitor = app(QueueHealthRadarAlert::class);
    queueRadarHeartbeat();
    $monitor->check();
    Http::assertNothingSent();

    queueRadarHeartbeat(6);
    $monitor->check();
    $monitor->check();
    Http::assertSentCount(1);
    Http::assertSent(static fn (Request $request): bool => str_ends_with($request->url(), '/sendRichMessage')
        && $request->data()['chat_id'] === -1001234567890
        && str_contains((string) ($request->data()['rich_message']['html'] ?? ''), 'اخطار مهم'));

    queueRadarHeartbeat();
    $monitor->check();
    $monitor->check();
    Http::assertSentCount(2);
    Http::assertSent(static fn (Request $request): bool => str_contains((string) ($request->data()['rich_message']['html'] ?? ''), 'رفع اختلال'));

    queueRadarHeartbeat(6);
    $monitor->check();
    Http::assertSentCount(3);
    Bus::assertNothingDispatched();
});

it('allows a cold-start grace period without suppressing a sustained missing heartbeat', function (): void {
    Http::fake(['*' => Http::response(['ok' => true])]);
    $monitor = app(QueueHealthRadarAlert::class);
    $monitor->check();
    $this->travel(4)->minutes();
    $monitor->check();
    Http::assertNothingSent();
    $this->travel(2)->minutes();
    $monitor->check();
    Http::assertSentCount(1);
    $this->travelBack();
});

it('suppresses repeat sends on an ambiguous transport failure and logs only a fixed reason', function (): void {
    Http::fake(['*' => Http::response(['ok' => false, 'description' => 'private response'], 503)]);
    Log::spy();
    queueRadarHeartbeat(6);
    $monitor = app(QueueHealthRadarAlert::class);
    $monitor->check();
    $monitor->check();
    Http::assertSentCount(1);
    Log::shouldHaveReceived('warning')->once()->with('Queue health Radar alert unavailable.', ['reason_code' => 'delivery_unconfirmed']);
    Bus::assertNothingDispatched();
});

it('backs off after a definitive rate limit and tries again only if still unhealthy', function (): void {
    Http::fake(['*' => Http::sequence()->push(['ok' => false], 429)->push(['ok' => true])]);
    queueRadarHeartbeat(6);
    $monitor = app(QueueHealthRadarAlert::class);
    $monitor->check();
    $monitor->check();
    $this->travel(9)->minutes();
    $monitor->check();
    Http::assertSentCount(1);
    $this->travel(2)->minutes();
    $monitor->check();
    $monitor->check();
    Http::assertSentCount(2);
    $this->travelBack();
});

it('never sends a recovery for an explicitly rejected outage alert', function (): void {
    Http::fake(['*' => Http::response(['ok' => false], 403)]);
    queueRadarHeartbeat(6);
    $monitor = app(QueueHealthRadarAlert::class);
    $monitor->check();
    queueRadarHeartbeat();
    $monitor->check();
    Http::assertSentCount(1);
});

it('respects health, notification and operational gates and rejects a private destination', function (): void {
    Http::fake();
    queueRadarHeartbeat(6);
    $monitor = app(QueueHealthRadarAlert::class);
    foreach (['denagate_health.enabled', 'telegram_notifications.enabled', 'telegram_notifications.operational_alerts_enabled'] as $gate) {
        config()->set($gate, false);
        $monitor->check();
        config()->set($gate, true);
    }
    config()->set('filtering.notification_group_chat_id', '123456789');
    $monitor->check();
    Http::assertNothingSent();
    Bus::assertNothingDispatched();
});

it('does not send while another scheduler holds the shared incident lock', function (): void {
    Http::fake();
    queueRadarHeartbeat(6);
    $lock = Cache::lock('ops-alert:queue-health:-1001234567890:lock', 60);
    expect($lock->get())->toBeTrue();
    try {
        app(QueueHealthRadarAlert::class)->check();
        Http::assertNothingSent();
    } finally {
        $lock->release();
    }
});

it('uses the existing HTML fallback without an empty keyboard on explicit Rich rejection', function (): void {
    Http::fake([
        '*/sendRichMessage' => Http::response(['ok' => false], 400),
        '*/sendMessage' => Http::response(['ok' => true]),
    ]);
    queueRadarHeartbeat(6);
    app(QueueHealthRadarAlert::class)->check();
    Http::assertSentCount(2);
    Http::assertSent(static fn (Request $request): bool => str_ends_with($request->url(), '/sendMessage')
        && (string) $request['chat_id'] === '-1001234567890'
        && str_contains((string) $request['text'], 'اخطار مهم')
        && ! array_key_exists('reply_markup', $request->data()));
});
