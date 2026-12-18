<?php

declare(strict_types=1);

use App\Interfaces\Telegram\Notifications\DispatchTelegramNotification;
use App\Interfaces\Telegram\Notifications\TelegramNotificationSender;
use App\Modules\Trial\Application\ProvisionFreeTrial;
use App\Modules\Trial\Application\ReadFreeTrial;
use App\Modules\Trial\Application\ReserveFreeTrial;
use App\Modules\Trial\Jobs\ProvisionFreeTrialJob;
use App\Settings\OperationalSettings;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Tests\Support\FreeTrialFixtures;

uses(RefreshDatabase::class, FreeTrialFixtures::class);

beforeEach(function (): void {
    $this->configureFreeTrial();
    $this->freezeTime();
});

it('creates exactly 250 MiB and two worker-time hours independently of commerce', function (): void {
    $member = $this->trialMember();
    $id = app(ReserveFreeTrial::class)->handle($member->id, 9210001, 9210001, '+989123456789');
    $this->travel(40)->minutes();
    $start = now()->startOfSecond();
    app(ProvisionFreeTrial::class)->handle($id);
    $row = DB::table('trial_claims')->find($id);
    expect($row->state)->toBe('active')
        ->and($this->trialRemote['trafficLimitBytes'])->toBe(262144000)
        ->and($this->trialRemote['trafficLimitStrategy'])->toBe('NO_RESET')
        ->and($this->trialRemote['expireAt'])->toBe($start->copy()->addHours(2)->format('Y-m-d\TH:i:s\Z'))
        ->and(DB::table('sales_orders')->count())->toBe(0)
        ->and(DB::table('billing_journals')->count())->toBe(0)
        ->and(DB::table('sales_fulfillment_outbox')->count())->toBe(0)
        ->and(DB::table('provisioning_order_links')->count())->toBe(0);
    app(ProvisionFreeTrial::class)->handle($id);
    (new ProvisionFreeTrialJob($id))->handle(app(ProvisionFreeTrial::class));
    Http::assertSentCount(1);
    expect(DB::table('telegram_notification_deliveries')->where('event_type', 'TrialActivated')->count())->toBe(1);
});

it('does not write when disabled or the exact Squad verification is missing', function (string $key, mixed $value): void {
    $member = $this->trialMember();
    $id = app(ReserveFreeTrial::class)->handle($member->id, 9210001, 9210001, '+989123456789');
    if ($key === 'trial.enabled') {
        $settings = app(OperationalSettings::class);
        $settings->trial_enabled = $value;
        $settings->save();
    } else {
        config()->set($key, $value);
    }
    expect(fn () => app(ProvisionFreeTrial::class)->handle($id))->toThrow(ValidationException::class);
    expect(DB::table('trial_claims')->find($id)->state)->toBe('reserved');
    Http::assertNothingSent();
})->with([
    ['trial.enabled', false], ['services.remnawave.writes_enabled', false],
    ['trial.verified_squad_uuid', ''], ['trial.internal_squad_uuid', 'bad'],
]);

it('rechecks account and paid history at the worker without releasing the claim', function (): void {
    $member = $this->trialMember();
    $id = app(ReserveFreeTrial::class)->handle($member->id, 9210001, 9210001, '+989123456789');
    $member->is_active = false;
    $member->save();
    app(ProvisionFreeTrial::class)->handle($id);
    expect(DB::table('trial_claims')->find($id)->state)->toBe('failed');
    Http::assertNothingSent();
});

it('retains rejected or uncertain CREATE outcomes and never automatically replays them', function (int $status): void {
    $member = $this->trialMember();
    $id = app(ReserveFreeTrial::class)->handle($member->id, 9210001, 9210001, '+989123456789');
    $this->trialProviderStatus = $status;
    Log::spy();
    app(ProvisionFreeTrial::class)->handle($id);
    app(ProvisionFreeTrial::class)->handle($id);
    expect(DB::table('trial_claims')->find($id)->state)->toBe('needs_review')
        ->and(DB::table('provisioning_operations')->value('state'))->toBe('needs_review');
    Http::assertSentCount(1);
    Log::shouldHaveReceived('error')->once()->with('denagate.operation.trial_activation', [
        'stage' => 'provider_create',
        'reason_code' => $status >= 500 ? 'provider_unavailable' : 'provider_rejected',
        'http_status' => $status, 'user_id' => $member->id, 'trial_id' => $id,
    ]);
    $this->artisan('sales:trials:dispatch')->assertSuccessful();
    Queue::assertNotPushed(ProvisionFreeTrialJob::class);
})->with([400, 503]);

it('recovers an untouched reservation and quarantines a crashed claimed job', function (): void {
    $member = $this->trialMember();
    $id = app(ReserveFreeTrial::class)->handle($member->id, 9210001, 9210001, '+989123456789');
    $this->artisan('sales:trials:dispatch')->assertSuccessful();
    Queue::assertPushed(ProvisionFreeTrialJob::class, fn ($job): bool => $job->trialId === $id && $job->connection === 'database');
    DB::table('trial_claims')->where('id', $id)->update(['state' => 'provisioning', 'updated_at' => now()->subMinutes(4)]);
    Queue::fake();
    $this->artisan('sales:trials:dispatch')->assertSuccessful();
    Queue::assertNotPushed(ProvisionFreeTrialJob::class);
    expect(DB::table('trial_claims')->find($id)->state)->toBe('needs_review');
    Http::assertNothingSent();
});

it('reads fresh owner-bound status and denies expired exhausted changed or cross-user credentials', function (): void {
    $member = $this->trialMember();
    $this->activateFreeTrial($member);
    $reads = app(ReadFreeTrial::class);
    expect($reads->status($member->id, 9210001)->remainingSeconds)->toBe(7200)
        ->and($reads->connection($member->id, 9210001))->toBe('https://sub.example.test/private-trial');
    expect(fn () => $reads->connection($member->id, 9299999))->toThrow(AuthorizationException::class);
    $this->trialRemote['userTraffic']['usedTrafficBytes'] = ProvisionFreeTrial::BYTES;
    expect($reads->status($member->id, 9210001)->ended())->toBeTrue();
    expect(fn () => $reads->connection($member->id, 9210001))->toThrow(RuntimeException::class);
    $this->trialRemote['trafficLimitBytes']++;
    expect(fn () => $reads->status($member->id, 9210001))->toThrow(RuntimeException::class);
});

it('reconciles a committed provider CREATE using GET and never a second POST', function (): void {
    $member = $this->trialMember();
    $id = $this->activateFreeTrial($member);
    DB::table('trial_claims')->where('id', $id)->update(['state' => 'needs_review', 'provisioning_subscription_id' => null]);
    DB::table('provisioning_operations')->update(['state' => 'needs_review']);
    DB::table('provisioning_subscriptions')->update(['state' => 'needs_review']);
    config()->set('super_admin.telegram_ids', ['9210091', '9210092']);
    $operator = $this->trialMember(9210091);
    Role::findOrCreate('super-admin', 'web');
    $operator->syncRoles(['super-admin']);
    app(ProvisionFreeTrial::class)->reconcile($id, $operator->id);
    expect(DB::table('trial_claims')->find($id)->state)->toBe('active');
    Http::assertSentCount(2);
    Http::assertSent(fn ($request): bool => $request->method() === 'GET');
    expect(DB::table('provisioning_operations')->count())->toBe(1);
});

it('recovers a verified local completion gap without a second provider call or activation intent', function (): void {
    $member = $this->trialMember();
    $id = $this->activateFreeTrial($member);
    $before = DB::table('trial_claims')->find($id);
    DB::table('telegram_notification_deliveries')->where('trial_claim_id', $id)->delete();
    DB::table('trial_claims')->where('id', $id)->update([
        'state' => 'provisioning', 'provisioning_subscription_id' => null,
        'activated_at' => null, 'updated_at' => now()->subMinutes(4),
    ]);
    Queue::fake();
    $settings = app(OperationalSettings::class);
    $settings->trial_enabled = false;
    $settings->save();
    $this->artisan('sales:trials:dispatch')->assertSuccessful();
    $this->artisan('sales:trials:dispatch')->assertSuccessful();
    $row = DB::table('trial_claims')->find($id);
    expect($row->state)->toBe('active')
        ->and($row->expires_at)->toBe($before->expires_at)
        ->and($row->provisioning_subscription_id)->toBe($before->provisioning_subscription_id)
        ->and(DB::table('telegram_notification_deliveries')->where('event_type', 'TrialActivated')->count())->toBe(1)
        ->and((int) DB::table('trial_admission_days')->sum('activation_count'))->toBe(1);
    Queue::assertNotPushed(ProvisionFreeTrialJob::class);
    Http::assertSentCount(1);
});

it('queues one activation intent with owned QR, complete link and copy action', function (): void {
    $member = $this->trialMember();
    $id = $this->activateFreeTrial($member);
    $this->recordTrialSalesContact($member);
    $url = 'https://sub.example.test/private-trial?a=1&b=2';
    $this->trialRemote['subscriptionUrl'] = $url;
    $delivery = DB::table('telegram_notification_deliveries')->where('trial_claim_id', $id)->where('event_type', 'TrialActivated')->first();
    $worker = new DispatchTelegramNotification((int) $delivery->id);
    $worker->handle(app(TelegramNotificationSender::class));
    $worker->handle(app(TelegramNotificationSender::class));
    expect(DB::table('telegram_notification_deliveries')->find($delivery->id)->state)->toBe('sent');
    Http::assertSentCount(3); // CREATE, ownership GET, one Telegram send.
    Http::assertSent(static function (Request $request) use ($url): bool {
        if (! str_ends_with($request->url(), '/sendPhoto')) {
            return false;
        }
        $fields = $request->data();
        foreach ($fields as $part) {
            if (is_array($part) && isset($part['name']) && is_scalar($part['contents'] ?? null)) {
                $fields[$part['name']] = (string) $part['contents'];
            }
        }
        $keyboard = json_decode($fields['reply_markup'] ?? '{}', true, flags: JSON_THROW_ON_ERROR);

        return (string) ($fields['chat_id'] ?? '') === '9210001'
            && ($fields['parse_mode'] ?? null) === 'HTML'
            && str_contains($fields['caption'] ?? '', 'a=1&amp;b=2')
            && ($keyboard['inline_keyboard'][0][0]['copy_text']['text'] ?? null) === $url
            && str_contains($fields['reply_markup'] ?? '', 'sales:help:apps')
            && str_contains($fields['reply_markup'] ?? '', 'sales:trial:link')
            && ! isset($fields['protect_content'])
            && str_contains((string) $request->body(), "\x89PNG\r\n\x1a\n");
    });
    Http::assertNotSent(static fn (Request $request): bool => str_ends_with($request->url(), '/sendMessage'));
    expect(json_encode(DB::table('telegram_notification_deliveries')->find($delivery->id)))->not->toContain($url);
});

it('uses existing notification backoff for a temporary provider read failure before automatic delivery', function (): void {
    $member = $this->trialMember();
    $id = $this->activateFreeTrial($member);
    $this->recordTrialSalesContact($member);
    $delivery = DB::table('telegram_notification_deliveries')->where('event_key', 'free-trial:'.$id.':activated')->first();
    $worker = new DispatchTelegramNotification((int) $delivery->id);
    $this->trialProviderStatus = 503;
    $worker->handle(app(TelegramNotificationSender::class));
    expect(DB::table('telegram_notification_deliveries')->find($delivery->id)->state)->toBe('pending')
        ->and($this->trialTelegramAttempts)->toBe(0);
    $this->trialProviderStatus = 200;
    $this->travel(10)->seconds();
    $worker->handle(app(TelegramNotificationSender::class));
    expect(DB::table('telegram_notification_deliveries')->find($delivery->id)->state)->toBe('sent')
        ->and($this->trialTelegramAttempts)->toBe(1);
    Http::assertSentCount(4);
});

it('falls back to one complete text link on long URL or explicit photo rejection', function (bool $long): void {
    $member = $this->trialMember();
    $id = $this->activateFreeTrial($member);
    $this->recordTrialSalesContact($member);
    $url = 'https://sub.example.test/'.str_repeat('x', $long ? 1100 : 25);
    $this->trialRemote['subscriptionUrl'] = $url;
    $this->trialTelegramPhotoStatus = $long ? null : 400;
    $deliveryId = (int) DB::table('telegram_notification_deliveries')->where('event_key', 'free-trial:'.$id.':activated')->value('id');
    (new DispatchTelegramNotification($deliveryId))->handle(app(TelegramNotificationSender::class));
    expect(DB::table('telegram_notification_deliveries')->find($deliveryId)->state)->toBe('sent')
        ->and($this->trialTelegramAttempts)->toBe($long ? 1 : 2);
    Http::assertSent(static fn (Request $request): bool => str_ends_with($request->url(), '/sendMessage')
        && str_contains((string) $request['text'], '<code>'.$url.'</code>')
        && str_contains((string) $request['reply_markup'], 'sales:trial:link')
        && ! isset($request['protect_content'])
        && json_decode((string) $request['link_preview_options'], true, flags: JSON_THROW_ON_ERROR)['is_disabled'] === true
        && str_contains((string) $request['reply_markup'], 'copy_text') === ! $long);
})->with([true, false]);

it('does not issue an immediate second Telegram send after an uncertain photo result', function (): void {
    $member = $this->trialMember();
    $id = $this->activateFreeTrial($member);
    $this->recordTrialSalesContact($member);
    $this->trialTelegramPhotoStatus = 500;
    $deliveryId = (int) DB::table('telegram_notification_deliveries')->where('event_key', 'free-trial:'.$id.':activated')->value('id');
    (new DispatchTelegramNotification($deliveryId))->handle(app(TelegramNotificationSender::class));
    expect(DB::table('telegram_notification_deliveries')->find($deliveryId)->state)->toBe('pending')
        ->and($this->trialTelegramAttempts)->toBe(1);
    Http::assertNotSent(static fn (Request $request): bool => str_ends_with($request->url(), '/sendMessage'));
});

it('never delivers trial credentials for invalid ownership or unusable remote state', function (string $condition): void {
    $member = $this->trialMember();
    $id = $this->activateFreeTrial($member);
    $this->recordTrialSalesContact($member);
    if ($condition === 'relinked') {
        DB::table('telegram_accounts')->where('user_id', $member->id)->update(['telegram_user_id' => 9210002]);
        DB::table('telegram_bot_contacts')->where('user_id', $member->id)->update(['chat_id' => 9210002]);
    } elseif ($condition === 'expired') {
        $this->travel(2)->hours();
    } elseif ($condition === 'exhausted') {
        $this->trialRemote['userTraffic']['usedTrafficBytes'] = ProvisionFreeTrial::BYTES;
    } elseif ($condition === 'foreign') {
        $this->trialRemote['description'] = 'unrelated reference';
    } elseif ($condition === 'disabled') {
        $this->trialRemote['status'] = 'DISABLED';
    }
    $deliveryId = (int) DB::table('telegram_notification_deliveries')->where('event_key', 'free-trial:'.$id.':activated')->value('id');
    (new DispatchTelegramNotification($deliveryId))->handle(app(TelegramNotificationSender::class));
    expect(DB::table('telegram_notification_deliveries')->find($deliveryId)->state)->not->toBe('sent')
        ->and($this->trialTelegramAttempts)->toBe(0);
})->with(['relinked', 'expired', 'exhausted', 'foreign', 'disabled']);

it('rechecks paid purchase history between reservation and activation', function (): void {
    $member = $this->trialMember();
    $id = app(ReserveFreeTrial::class)->handle($member->id, 9210001, 9210001, '+989123456789');
    DB::table('sales_orders')->insert([
        'buyer_user_id' => $member->id, 'idempotency_key' => str_repeat('a', 32),
        'product_slug' => 'existing', 'product_name' => 'Paid Plan', 'duration_days' => 30, 'traffic_gb' => 10,
        'public_price_rials' => 1000, 'discount_percent' => 0, 'discount_rials' => 0,
        'total_price_rials' => 1000, 'status' => 'paid', 'created_at' => now(), 'updated_at' => now(),
    ]);
    app(ProvisionFreeTrial::class)->handle($id);
    expect(DB::table('trial_claims')->find($id)->state)->toBe('failed');
    Http::assertNothingSent();
});

it('caps worker-day activations across a backlog admitted on earlier days', function (): void {
    $one = $this->trialMember();
    $two = $this->trialMember(9210002);
    $first = app(ReserveFreeTrial::class)->handle($one->id, 9210001, 9210001, '+989123456789');
    $second = app(ReserveFreeTrial::class)->handle($two->id, 9210002, 9210002, '+989125556677');
    $this->travel(1)->days();
    $settings = app(OperationalSettings::class);
    $settings->trial_daily_limit = 1;
    $settings->save();
    app(ProvisionFreeTrial::class)->handle($first);
    app(ProvisionFreeTrial::class)->handle($second);
    expect(DB::table('trial_claims')->find($second)->state)->toBe('reserved')
        ->and((int) DB::table('trial_admission_days')->sum('activation_count'))->toBe(1);
    Http::assertSentCount(1);
    $this->travel(1)->days();
    app(ProvisionFreeTrial::class)->handle($second);
    expect(DB::table('trial_claims')->find($second)->state)->toBe('active');
    Http::assertSentCount(2);
});

it('recovers a lost CREATE response using only GET and permanent original intent', function (): void {
    $member = $this->trialMember();
    $id = app(ReserveFreeTrial::class)->handle($member->id, 9210001, 9210001, '+989123456789');
    $this->trialProviderStatus = 0;
    app(ProvisionFreeTrial::class)->handle($id);
    app(ProvisionFreeTrial::class)->handle($id);
    expect($this->trialProviderAttempts)->toBe(1)
        ->and(DB::table('trial_claims')->find($id)->state)->toBe('needs_review');
    $this->trialProviderStatus = 200;
    config()->set('super_admin.telegram_ids', ['9210091', '9210092']);
    $operator = $this->trialMember(9210091);
    Role::findOrCreate('super-admin', 'web');
    $operator->syncRoles(['super-admin']);
    app(ProvisionFreeTrial::class)->reconcile($id, $operator->id);
    expect($this->trialProviderAttempts)->toBe(2)
        ->and(DB::table('trial_claims')->find($id)->state)->toBe('active')
        ->and(DB::table('provisioning_operations')->count())->toBe(1);
});
