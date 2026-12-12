<?php

declare(strict_types=1);

use App\Interfaces\Telegram\Notifications\DispatchTelegramNotification;
use App\Interfaces\Telegram\Notifications\SubscriptionAlertMonitor;
use App\Interfaces\Telegram\Notifications\TelegramNotificationSender;
use App\Interfaces\Telegram\Notifications\TrialEndMonitor;
use App\Modules\Trial\Application\EndFreeTrial;
use App\Modules\Trial\Application\ProvisionFreeTrial;
use App\Modules\Trial\Application\ReadFreeTrial;
use App\Modules\Trial\Application\ReserveFreeTrial;
use App\Settings\OperationalSettings;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\NetworkException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Exception\RequestException as GuzzleRequestException;
use GuzzleHttp\Psr7\Request;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Support\FreeTrialFixtures;

uses(RefreshDatabase::class, FreeTrialFixtures::class);

beforeEach(function (): void {
    $this->configureFreeTrial();
    $this->freezeTime();
});

it('ends on exactly two hours only after a real-source GET and never emits the paid warnings', function (): void {
    $member = $this->trialMember();
    $id = $this->activateFreeTrial($member);
    $this->recordTrialSalesContact($member);
    $monitor = app(TrialEndMonitor::class);
    $this->travel(7199)->seconds();
    expect($monitor->scan())->toBe(0);
    expect(app(SubscriptionAlertMonitor::class)->scan())->toBe(0);
    $this->travel(1)->seconds();
    expect($monitor->scan())->toBe(1)
        ->and(DB::table('trial_claims')->find($id)->end_reason)->toBe('time');
    expect($monitor->scan())->toBe(0);
    expect(DB::table('telegram_notification_deliveries')->where('event_type', 'TrialEnded')->count())->toBe(1)
        ->and(DB::table('telegram_notification_deliveries')->whereIn('event_type', [
            'SubscriptionExpiry24h', 'SubscriptionExpiry1h', 'SubscriptionLowTraffic',
        ])->count())->toBe(0)
        ->and(DB::table('subscription_alert_states')->count())->toBe(0);
});

it('ends early at exactly 250 MiB even before the provider status label catches up', function (string $status): void {
    $member = $this->trialMember();
    $id = $this->activateFreeTrial($member);
    $this->recordTrialSalesContact($member);
    $this->travel(25)->minutes();
    $this->trialRemote['status'] = $status;
    $this->trialRemote['userTraffic']['usedTrafficBytes'] = ProvisionFreeTrial::BYTES;
    expect(app(TrialEndMonitor::class)->scan())->toBe(1)
        ->and(DB::table('trial_claims')->find($id)->end_reason)->toBe('traffic');
    expect(app(EndFreeTrial::class)->handle($member->id, 9210001))->toBeFalse()
        ->and(DB::table('telegram_notification_deliveries')->where('event_type', 'TrialEnded')->count())->toBe(1);
    expect(fn () => app(ReadFreeTrial::class)->connection($member->id, 9210001))->toThrow(RuntimeException::class);
})->with(['ACTIVE', 'LIMITED']);

it('creates only one terminal intent when both time and traffic finish together', function (): void {
    $member = $this->trialMember();
    $this->activateFreeTrial($member);
    $this->recordTrialSalesContact($member);
    $this->travel(2)->hours();
    $this->trialRemote['userTraffic']['usedTrafficBytes'] = ProvisionFreeTrial::BYTES;
    app(TrialEndMonitor::class)->scan();
    app(TrialEndMonitor::class)->scan();
    expect(DB::table('telegram_notification_deliveries')->where('event_type', 'TrialEnded')->count())->toBe(1);
});

it('keeps an unavailable or identity-mismatched provider unknown and later recovers', function (): void {
    $member = $this->trialMember();
    $id = $this->activateFreeTrial($member);
    $this->recordTrialSalesContact($member);
    $this->travel(3)->hours();
    $this->trialProviderStatus = 503;
    expect(app(TrialEndMonitor::class)->scan())->toBe(0)
        ->and(DB::table('trial_claims')->find($id)->state)->toBe('active');
    $this->trialProviderStatus = 200;
    $oldMarker = $this->trialRemote['description'];
    $this->trialRemote['description'] = 'foreign';
    expect(app(TrialEndMonitor::class)->scan())->toBe(0);
    $this->trialRemote['description'] = $oldMarker;
    expect(app(TrialEndMonitor::class)->scan())->toBe(1);
});

it('ends provider-verified trials even when the Sales contact is blocked or missing', function (string $contact, string $reason): void {
    $member = $this->trialMember();
    $id = $this->activateFreeTrial($member);
    if ($contact !== 'missing') {
        $this->recordTrialSalesContact($member);
        DB::table('telegram_bot_contacts')->where('user_id', $member->id)->where('bot_key', 'sales')
            ->update($contact === 'blocked' ? ['delivery_status' => 'blocked'] : ['chat_id' => 9210009]);
    }

    $monitor = app(TrialEndMonitor::class);
    $this->travel(115)->minutes();
    $this->trialRemote['userTraffic']['usedTrafficBytes'] = ProvisionFreeTrial::BYTES - 1;
    expect($monitor->scan())->toBe(0)
        ->and(DB::table('trial_claims')->find($id)->state)->toBe('active')
        ->and(DB::table('telegram_notification_deliveries')->where('event_type', 'TrialLowTraffic')->count())->toBe(0);

    if ($reason === 'time') {
        $this->travel(5)->minutes();
    } else {
        $this->trialRemote['userTraffic']['usedTrafficBytes'] = ProvisionFreeTrial::BYTES;
    }

    $this->trialProviderStatus = 0;
    expect($monitor->scan())->toBe(0)
        ->and(DB::table('trial_claims')->find($id)->state)->toBe('active')
        ->and(DB::table('telegram_notification_deliveries')->where('event_type', 'TrialEnded')->count())->toBe(0);

    $this->trialProviderStatus = 200;
    expect($monitor->scan())->toBe(1)
        ->and($monitor->scan())->toBe(0)
        ->and(DB::table('trial_claims')->find($id)->state)->toBe('ended')
        ->and(DB::table('trial_claims')->find($id)->end_reason)->toBe($reason);

    $delivery = DB::table('telegram_notification_deliveries')->where('event_type', 'TrialEnded')->sole();
    $worker = new DispatchTelegramNotification((int) $delivery->id);
    $worker->handle(app(TelegramNotificationSender::class));
    $worker->handle(app(TelegramNotificationSender::class));

    expect($this->trialTelegramAttempts)->toBe(0)
        ->and(DB::table('telegram_notification_deliveries')->find($delivery->id)->state)->toBe('unavailable')
        ->and(DB::table('trial_claims')->find($id)->end_notice_started_at)->toBeNull()
        ->and(DB::table('trial_claims')->find($id)->end_notice_sent_at)->toBeNull();
    Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'trial-panel.test') && $request->method() === 'PATCH');
    expect(DB::table('provisioning_operations')->count())->toBe(1);
})->with([
    ['blocked', 'time'],
    ['blocked', 'traffic'],
    ['missing', 'time'],
    ['missing', 'traffic'],
    ['mismatched', 'time'],
]);

it('monitors already active trials after new admission is disabled, without premature expiration', function (): void {
    $member = $this->trialMember();
    $id = $this->activateFreeTrial($member);
    $this->recordTrialSalesContact($member);
    $this->trialRemote['status'] = 'DISABLED';
    expect(app(TrialEndMonitor::class)->scan())->toBe(0)
        ->and(DB::table('trial_claims')->find($id)->state)->toBe('active');
    $settings = app(OperationalSettings::class);
    $settings->trial_enabled = false;
    $settings->save();
    $this->travel(3)->hours();
    expect(app(TrialEndMonitor::class)->scan())->toBe(1)
        ->and(DB::table('trial_claims')->find($id)->state)->toBe('ended');
    Http::assertSentCount(4); // CREATE, monitoring GETs and the final provider read for expiry.
});

it('sends one final notice with existing buy and plan callbacks across repeated jobs', function (): void {
    $member = $this->trialMember();
    $id = $this->activateFreeTrial($member);
    $this->recordTrialSalesContact($member);
    $this->travel(2)->hours();
    app(TrialEndMonitor::class)->scan();
    $delivery = DB::table('telegram_notification_deliveries')->where('event_type', 'TrialEnded')->first();
    $worker = new DispatchTelegramNotification((int) $delivery->id);
    $worker->handle(app(TelegramNotificationSender::class));
    $worker->handle(app(TelegramNotificationSender::class));
    expect($this->trialTelegramAttempts)->toBe(1)
        ->and(DB::table('telegram_notification_deliveries')->find($delivery->id)->state)->toBe('sent')
        ->and(DB::table('trial_claims')->find($id)->end_notice_sent_at)->not->toBeNull();
    Http::assertSent(function ($request): bool {
        if (! str_contains($request->url(), '/sendMessage')) {
            return false;
        }
        $buttons = json_decode($request['reply_markup'], true);

        return str_contains($request['text'], 'تست رایگان شما به پایان رسید')
            && isset($buttons['keyboard'])
            && str_contains(json_encode($buttons, JSON_UNESCAPED_UNICODE), 'خرید سرویس')
            && str_contains(json_encode($buttons, JSON_UNESCAPED_UNICODE), 'پلن‌ها و قیمت‌ها')
            && ! str_contains(json_encode($buttons, JSON_UNESCAPED_UNICODE), 'تست رایگان');
    });
    expect(DB::table('sales_orders')->count())->toBe(0)
        ->and(DB::table('billing_journals')->count())->toBe(0)
        ->and(DB::table('referrals')->count())->toBe(0);
});

it('retries a delivery-time provider outage before claiming the terminal send fence', function (): void {
    $member = $this->trialMember();
    $id = $this->activateFreeTrial($member);
    $this->recordTrialSalesContact($member);
    $this->travel(2)->hours();
    app(TrialEndMonitor::class)->scan();
    $delivery = DB::table('telegram_notification_deliveries')->where('event_type', 'TrialEnded')->first();
    $worker = new DispatchTelegramNotification((int) $delivery->id);
    $this->trialProviderStatus = 503;
    $worker->handle(app(TelegramNotificationSender::class));
    expect($this->trialTelegramAttempts)->toBe(0)
        ->and(DB::table('trial_claims')->find($id)->end_notice_started_at)->toBeNull()
        ->and(DB::table('telegram_notification_deliveries')->find($delivery->id)->state)->toBe('pending');
    $this->trialProviderStatus = 200;
    $this->travel(10)->seconds();
    $worker->handle(app(TelegramNotificationSender::class));
    expect($this->trialTelegramAttempts)->toBe(1)
        ->and(DB::table('telegram_notification_deliveries')->find($delivery->id)->state)->toBe('sent');
});

it('blocks blind resend after an ambiguous Telegram send even after manual outbox retry', function (): void {
    $member = $this->trialMember();
    $id = $this->activateFreeTrial($member);
    $this->recordTrialSalesContact($member);
    $this->travel(2)->hours();
    app(TrialEndMonitor::class)->scan();
    $delivery = DB::table('telegram_notification_deliveries')->where('event_type', 'TrialEnded')->first();
    $worker = new DispatchTelegramNotification((int) $delivery->id);
    $this->trialTelegramStatus = 500;
    $worker->handle(app(TelegramNotificationSender::class));
    expect(DB::table('telegram_notification_deliveries')->find($delivery->id)->state)->toBe('unavailable')
        ->and(DB::table('trial_claims')->find($id)->end_notice_started_at)->not->toBeNull();
    $this->trialTelegramStatus = 200;
    $this->artisan('telegram:notifications:dispatch', ['--retry-id' => (string) $delivery->id])->assertSuccessful();
    $worker->handle(app(TelegramNotificationSender::class));
    expect($this->trialTelegramAttempts)->toBe(1)
        ->and(DB::table('trial_claims')->find($id)->end_notice_sent_at)->toBeNull()
        ->and(DB::table('telegram_notification_deliveries')->find($delivery->id)->last_failure)->toBe('trial_already_attempted');
});

it('retries a known Telegram 429 rejection without duplicating an accepted notice', function (): void {
    $member = $this->trialMember();
    $id = $this->activateFreeTrial($member);
    $this->recordTrialSalesContact($member);
    $this->travel(2)->hours();
    app(TrialEndMonitor::class)->scan();
    $delivery = DB::table('telegram_notification_deliveries')->where('event_type', 'TrialEnded')->first();
    $worker = new DispatchTelegramNotification((int) $delivery->id);
    $this->trialTelegramStatus = 429;
    $worker->handle(app(TelegramNotificationSender::class));
    expect(DB::table('trial_claims')->find($id)->end_notice_started_at)->toBeNull()
        ->and(DB::table('telegram_notification_deliveries')->find($delivery->id)->state)->toBe('pending');
    $this->trialTelegramStatus = 200;
    $this->travel(10)->seconds();
    $worker->handle(app(TelegramNotificationSender::class));
    $worker->handle(app(TelegramNotificationSender::class));
    expect($this->trialTelegramAttempts)->toBe(2)
        ->and(DB::table('telegram_notification_deliveries')->find($delivery->id)->state)->toBe('sent');
});

it('ends an existing trial after a role or permission change without granting new trial access', function (string $identity, string $endReason): void {
    $member = $this->trialMember();
    $id = $this->activateFreeTrial($member);
    $this->recordTrialSalesContact($member);
    if ($identity === 'permission') {
        $member->givePermissionTo(Permission::findOrCreate('trial.fixture.extra', 'web'));
    } else {
        $member->syncRoles([Role::findOrCreate($identity, 'web')]);
    }

    $reads = app(ReadFreeTrial::class);
    expect(fn () => app(ReserveFreeTrial::class)->assertEligible($member->id, 9210001))->toThrow(AuthorizationException::class)
        ->and(fn () => $reads->find($member->id, 9210001))->toThrow(AuthorizationException::class)
        ->and(fn () => $reads->connection($member->id, 9210001))->toThrow(AuthorizationException::class);
    expect($reads->monitorStatus($member->id, 9210001)->ended())->toBeFalse();

    if ($endReason === 'time') {
        $this->travel(2)->hours();
    } else {
        $this->trialRemote['userTraffic']['usedTrafficBytes'] = ProvisionFreeTrial::BYTES;
    }

    Log::spy();
    $monitor = app(TrialEndMonitor::class);
    expect($monitor->scan())->toBe(1)
        ->and($monitor->scan())->toBe(0)
        ->and(DB::table('trial_claims')->find($id)->state)->toBe('ended')
        ->and(DB::table('trial_claims')->find($id)->end_reason)->toBe($endReason);
    $delivery = DB::table('telegram_notification_deliveries')->where('event_type', 'TrialEnded')->sole();
    $worker = new DispatchTelegramNotification((int) $delivery->id);
    $worker->handle(app(TelegramNotificationSender::class));
    $worker->handle(app(TelegramNotificationSender::class));
    expect($this->trialTelegramAttempts)->toBe(1)
        ->and(DB::table('telegram_notification_deliveries')->find($delivery->id)->state)->toBe('sent')
        ->and(DB::table('trial_claims')->find($id)->end_notice_sent_at)->not->toBeNull();
    Log::shouldNotHaveReceived('error');
    Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'trial-panel.test') && $request->method() === 'PATCH');
    expect(DB::table('sales_orders')->count())->toBe(0)
        ->and(DB::table('billing_journals')->count())->toBe(0)
        ->and(DB::table('trial_claims')->count())->toBe(1);
})->with([
    ['reseller', 'time'],
    ['reseller', 'traffic'],
    ['admin', 'time'],
    ['super-admin', 'time'],
    ['permission', 'traffic'],
]);

it('still rejects mismatched or inactive existing trial owners before provider reads', function (): void {
    $member = $this->trialMember();
    $id = $this->activateFreeTrial($member);
    $other = $this->trialMember(9210002);
    $this->travel(2)->hours();
    $reads = app(ReadFreeTrial::class);
    expect(fn () => $reads->monitorStatus($member->id, 9210002))->toThrow(AuthorizationException::class)
        ->and(fn () => $reads->monitorStatus($other->id, 9210002))->toThrow(AuthorizationException::class)
        ->and(fn () => app(EndFreeTrial::class)->handle($other->id, 9210001))->toThrow(AuthorizationException::class);
    $member->forceFill(['is_active' => false])->save();
    expect(fn () => $reads->monitorStatus($member->id, 9210001))->toThrow(AuthorizationException::class);
    expect(DB::table('trial_claims')->find($id)->state)->toBe('active')
        ->and(DB::table('telegram_notification_deliveries')->where('event_type', 'TrialEnded')->count())->toBe(0);
    Http::assertSentCount(1);
});

it('logs a failed owner binding separately and never infers completion from a bad provider tuple', function (): void {
    $member = $this->trialMember();
    $id = $this->activateFreeTrial($member);
    $this->recordTrialSalesContact($member);
    $this->travel(2)->hours();
    $this->trialRemote['trafficLimitBytes']++;
    Log::spy();

    expect(app(TrialEndMonitor::class)->scan())->toBe(0)
        ->and(DB::table('trial_claims')->find($id)->state)->toBe('active');
    Log::shouldHaveReceived('error')->with('denagate.operation.trial_monitoring', [
        'stage' => 'provider_read', 'reason_code' => 'trial_provider_unverified',
        'user_id' => $member->id, 'trial_id' => $id,
    ])->once();
    $member->telegramAccount()->update(['telegram_user_id' => 9210009]);
    expect(app(TrialEndMonitor::class)->scan())->toBe(0);
    Log::shouldHaveReceived('error')->with('denagate.operation.trial_monitoring', [
        'stage' => 'provider_read', 'reason_code' => 'trial_owner_unverified',
        'user_id' => $member->id, 'trial_id' => $id,
    ])->once();
    Log::shouldHaveReceived('error')->twice();
    expect(DB::table('telegram_notification_deliveries')->where('event_type', 'TrialEnded')->count())->toBe(0);
});

it('logs only safe trial transport evidence and never infers completion on a connection failure', function (string $prefix, string $kind, ?int $expectedCode, string $transport): void {
    $member = $this->trialMember();
    $id = $this->activateFreeTrial($member);
    $this->recordTrialSalesContact($member);
    $this->travel(2)->hours();
    $request = new Request('GET', 'https://trial-panel.test/private-url', ['Authorization' => 'Bearer private-token']);
    $message = $prefix.' private-provider-response (see https://curl.se/libcurl/c/libcurl-errors.html) for https://trial-panel.test/private-url';
    $cause = match ($kind) {
        'request' => new GuzzleRequestException($message, $request, 0),
        'network' => new NetworkException($message, $request),
        'timeout' => new NetworkTimeoutException($message, $request),
        'generic' => new RuntimeException($message),
        'none' => null,
        default => new ConnectException($message, $request),
    };
    $this->trialConnectionException = new ConnectionException('private-laravel-error', 0, $cause);
    $this->trialProviderStatus = 0;

    $reads = app(ReadFreeTrial::class);
    try {
        $reads->monitorStatus($member->id, 9210001);
        $this->fail('Expected sanitized connection failure.');
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toBe('Trial provider connection failed.')
            ->and($exception->getCode())->toBe($expectedCode ?? 0)
            ->and($exception->getPrevious())->toBeNull();
    }

    Log::spy();
    $attempts = $this->trialProviderAttempts;
    expect(app(TrialEndMonitor::class)->scan())->toBe(0)
        ->and($this->trialProviderAttempts)->toBe($attempts + 1)
        ->and(DB::table('trial_claims')->find($id)->state)->toBe('active')
        ->and(DB::table('telegram_notification_deliveries')->where('event_type', 'TrialEnded')->count())->toBe(0);

    $expected = [
        'stage' => 'provider_read', 'reason_code' => 'provider_connection',
        'transport_error' => $transport, 'user_id' => $member->id, 'trial_id' => $id,
    ];
    if ($expectedCode !== null) {
        $expected['curl_errno'] = $expectedCode;
    }
    Log::shouldHaveReceived('error')->with('denagate.operation.trial_monitoring', $expected)->once();

    $this->trialProviderStatus = 200;
    expect(app(TrialEndMonitor::class)->scan())->toBe(1)
        ->and(DB::table('trial_claims')->find($id)->state)->toBe('ended');
})->with([
    ['cURL error 6:', 'connect', 6, 'dns_resolution'],
    ['cURL error 7:', 'connect', 7, 'connection_failed'],
    ['cURL error 28:', 'timeout', 28, 'timeout'],
    ['cURL error 35:', 'connect', 35, 'tls_handshake'],
    ['cURL error 56:', 'network', 56, 'receive_failed'],
    ['cURL error 60:', 'request', 60, 'certificate_verification'],
    ['cURL error 28:', 'none', null, 'unknown'],
    ['unavailable:', 'connect', null, 'unknown'],
    ['cURL error 028:', 'connect', null, 'unknown'],
    ['cURL error 999:', 'connect', null, 'unknown'],
    ['cURL error 28:', 'generic', null, 'unknown'],
    ['prefix cURL error 28:', 'connect', null, 'unknown'],
]);
