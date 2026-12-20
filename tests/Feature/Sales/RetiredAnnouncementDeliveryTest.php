<?php

declare(strict_types=1);

use App\Interfaces\Telegram\Notifications\CrmCampaign;
use App\Interfaces\Telegram\Notifications\DispatchTelegramNotification;
use App\Interfaces\Telegram\Notifications\TelegramNotificationSender;
use App\Modules\Identity\Infrastructure\Models\TelegramAccount;
use App\Modules\Identity\Infrastructure\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('telegram_notifications.enabled', true);
    config()->set('telegram.sales.enabled', true);
    config()->set('nutgram.token', '123:admin_test');
    config()->set('telegram.sales.token', '456:sales_test');
    Role::findOrCreate('reseller', 'web');
    Http::preventStrayRequests();
    Http::fake();
    Queue::fake();
});

/** @return array{notice: int, user: int} */
function retiredAnnouncementFixture(): array
{
    $user = User::factory()->create();
    $user->syncRoles(['reseller']);
    TelegramAccount::query()->create(['user_id' => $user->id, 'telegram_user_id' => 995101]);
    DB::table('telegram_bot_contacts')->insert([
        'user_id' => $user->id,
        'bot_key' => 'sales',
        'chat_id' => 995101,
        'delivery_status' => 'reachable',
        'last_seen_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $notice = DB::table('announcements')->insertGetId([
        'title' => 'خبر قدیمی',
        'body' => 'متن قدیمی',
        'status' => 'reseller_sent',
        'created_by' => 1,
        'revision' => 1,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return ['notice' => (int) $notice, 'user' => $user->id];
}

/** @param array{notice: int, user: int} $fixture */
function retiredAnnouncementDelivery(array $fixture, string $state, array $overrides = []): int
{
    return (int) DB::table('telegram_notification_deliveries')->insertGetId(array_replace([
        'event_key' => "reseller:ann:{$fixture['notice']}:user:{$fixture['user']}",
        'event_type' => 'ResellerAnnouncement',
        'recipient_user_id' => $fixture['user'],
        'bot_key' => 'sales',
        'state' => $state,
        'attempts' => 1,
        'available_at' => now()->subMinute(),
        'created_at' => now(),
        'updated_at' => now(),
    ], $overrides));
}

it('terminalizes stale announcement jobs without contacting Telegram or changing historical content', function (string $state): void {
    $fixture = retiredAnnouncementFixture();
    $id = retiredAnnouncementDelivery($fixture, $state, [
        'leased_until' => $state === 'processing' ? now()->subMinute() : null,
    ]);
    $notice = DB::table('announcements')->where('id', $fixture['notice'])->first();

    $job = new DispatchTelegramNotification($id);
    $job->handle(app(TelegramNotificationSender::class));
    $row = DB::table('telegram_notification_deliveries')->where('id', $id)->first();
    expect($row->state)->toBe('unavailable')
        ->and($row->last_failure)->toBe('announcement_retired')
        ->and($row->leased_until)->toBeNull()
        ->and($row->sent_at)->toBeNull();

    $job->handle(app(TelegramNotificationSender::class));
    $this->artisan('telegram:notifications:dispatch', ['--retry-id' => (string) $id])->assertFailed();
    $this->artisan('telegram:notifications:dispatch')->assertSuccessful();
    expect(DB::table('telegram_notification_deliveries')->where('id', $id)->first())->toEqual($row)
        ->and(DB::table('announcements')->where('id', $fixture['notice'])->first())->toEqual($notice);
    Queue::assertNotPushed(DispatchTelegramNotification::class);
    Http::assertNothingSent();
})->with(['pending', 'processing']);

it('never changes or replays historical sent, uncertain or already-terminal announcement evidence', function (string $state): void {
    $fixture = retiredAnnouncementFixture();
    $id = retiredAnnouncementDelivery($fixture, $state, [
        'sent_at' => $state === 'sent' ? now()->subMinute() : null,
        'last_failure' => $state === 'dead' ? 'delivery_uncertain' : null,
    ]);
    $before = DB::table('telegram_notification_deliveries')->where('id', $id)->first();

    (new DispatchTelegramNotification($id))->handle(app(TelegramNotificationSender::class));
    $this->artisan('telegram:notifications:dispatch', ['--retry-id' => (string) $id])->assertFailed();
    $this->artisan('telegram:notifications:dispatch')->assertSuccessful();
    expect(DB::table('telegram_notification_deliveries')->where('id', $id)->first())->toEqual($before);
    Queue::assertNotPushed(DispatchTelegramNotification::class);
    Http::assertNothingSent();
})->with(['sent', 'sending', 'dead', 'unavailable']);

it('recovers a due retired event independently of CRM campaign delivery', function (): void {
    $fixture = retiredAnnouncementFixture();
    $id = retiredAnnouncementDelivery($fixture, 'pending');
    $crm = retiredAnnouncementDelivery($fixture, 'pending', [
        'event_key' => "crm:1:user:{$fixture['user']}",
        'event_type' => CrmCampaign::EVENT,
    ]);
    $this->artisan('telegram:notifications:dispatch')->assertSuccessful();
    Queue::assertPushed(DispatchTelegramNotification::class, 2);
    Queue::assertPushed(DispatchTelegramNotification::class, fn (DispatchTelegramNotification $job): bool => $job->deliveryId === $id);
    Queue::assertPushed(DispatchTelegramNotification::class, fn (DispatchTelegramNotification $job): bool => $job->deliveryId === $crm);

    $before = DB::table('telegram_notification_deliveries')->where('id', $crm)->first();
    (new DispatchTelegramNotification($id))->handle(app(TelegramNotificationSender::class));
    expect(DB::table('telegram_notification_deliveries')->where('id', $crm)->first())->toEqual($before)
        ->and(DB::table('telegram_notification_deliveries')->where('id', $id)->value('last_failure'))->toBe('announcement_retired');
    Http::assertNothingSent();
});
