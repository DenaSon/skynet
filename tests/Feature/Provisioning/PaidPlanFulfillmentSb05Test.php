<?php

declare(strict_types=1);

use App\Interfaces\Telegram\Notifications\DispatchTelegramNotification;
use App\Interfaces\Telegram\Notifications\NotificationUnavailable;
use App\Interfaces\Telegram\Notifications\TelegramNotificationSender;
use App\Modules\Billing\Application\ReadAdminAccountingReport;
use App\Modules\Billing\Application\ReadAdminCashReceipts;
use App\Modules\Billing\Application\RequestTopup;
use App\Modules\Billing\Application\ReverseDirectBankReceipt;
use App\Modules\Billing\Application\ReviewTopup;
use App\Modules\Billing\Application\SubmitTopupPhoto;
use App\Modules\Billing\Application\ViewWallet;
use App\Modules\Identity\Application\AssertCatalogManagementAccess;
use App\Modules\Identity\Application\SubscriptionViewer;
use App\Modules\Identity\Infrastructure\Models\TelegramAccount;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Provisioning\Application\FulfillPaidPlanOrder;
use App\Modules\Provisioning\Application\GetMySubscription;
use App\Modules\Provisioning\Application\ManageFulfilledSubscriptionStatus;
use App\Modules\Provisioning\Application\RecoverPaidPlanOrder;
use App\Modules\Provisioning\Application\ReviewPaidFulfillment;
use App\Modules\Provisioning\Jobs\ChangeFulfilledSubscriptionStatusJob;
use App\Modules\Provisioning\Jobs\FulfillPaidPlanOrderJob;
use App\Modules\Provisioning\Jobs\RecoverPaidPlanOrderJob;
use App\Modules\Referral\Application\GrantReferralReward;
use App\Modules\Sales\Application\CalculatePlanQuote;
use App\Modules\Sales\Application\ConfigureProduct;
use App\Modules\Sales\Application\CreatePendingPlanOrder;
use App\Modules\Sales\Application\ManagePlanPricing;
use App\Modules\Sales\Application\ManagePlans;
use App\Modules\Sales\Application\ManageResellerServiceLabels;
use App\Modules\Sales\Application\ManualBankPayments;
use App\Modules\Sales\Application\PlanDefinition;
use App\Modules\Sales\Application\PlanPricingDefinition;
use App\Modules\Sales\Application\ReferralRewardOutbox;
use App\Modules\Sales\Application\SettleWalletOrder;
use GuzzleHttp\Psr7\Request as NutgramRequest;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Bus\UniqueLock;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ChatType;
use SergiX44\Nutgram\Telegram\Types\Chat\Chat;
use SergiX44\Nutgram\Telegram\Types\User\User as TelegramUser;
use SergiX44\Nutgram\Testing\FakeNutgram;
use Spatie\Permission\Models\Role;
use Tests\Support\ReferralRewardFixture;

function sb05VerifiedRials(int $claimId): int
{
    return (int) DB::table('sales_bank_payment_claims as c')
        ->join('sales_orders as o', 'o.id', '=', 'c.sales_order_id')
        ->where('c.id', $claimId)
        ->value('o.total_price_rials');
}

uses(RefreshDatabase::class);

const SB05_SQUAD = '123e4567-e89b-12d3-a456-426614174000';
const SB05_EXTERNAL = '550e8400-e29b-41d4-a716-446655440000';
const SB05_OTHER_EXTERNAL = '550e8400-e29b-41d4-a716-446655440001';

beforeEach(function (): void {
    Role::findOrCreate('reseller', 'web');
    config()->set('super_admin.telegram_ids', ['975001', '975002']);
    config()->set('services.remnawave.url', 'https://remna.test');
    config()->set('services.remnawave.token', 'fake-token');
    config()->set('services.remnawave.writes_enabled', false);
    config()->set('services.remnawave.squad_bindings_live_verified', false);
    config()->set('sales.manual_bank_review_enabled', false);
    config()->set('sales.auto_fulfillment_enabled', false);
    config()->set('telegram_notifications.enabled', false);
    Http::preventStrayRequests();
});

/** @return array{buyer: User, root: User, order: int, plan: int} */
function sb05Order(bool $time = false, bool $pay = true, bool $reseller = false): array
{
    app(ConfigureProduct::class)->handle('vpn-sb05', 'آزمایش VPN');
    $root = User::factory()->create();
    $root->syncRoles(['super-admin']);
    TelegramAccount::query()->create(['user_id' => $root->id, 'telegram_user_id' => 975001]);
    $buyer = User::factory()->create();
    if ($reseller) {
        $buyer->syncRoles(['reseller']);
    }
    TelegramAccount::query()->create(['user_id' => $buyer->id, 'telegram_user_id' => 975099]);

    $definition = new PlanDefinition(
        'vpn-sb05', $time ? 'sb05-time' : 'sb05-hybrid', 'آزمایش پلن',
        $time ? 'time' : 'hybrid', 'preset', 'both',
        $time ? null : 20, 30, $time ? null : 1, $time ? null : 100, 15, 90,
    );
    $plans = app(ManagePlans::class);
    $plan = $plans->create($root->id, $definition);
    $plans->confirmChange($root->id, $plans->requestChange($root->id, $plan->id, 1, 'activate'));

    $pricing = app(ManagePlanPricing::class);
    $revision = $pricing->configure($root->id, $plan->id, 2, 0,
        new PlanPricingDefinition('fixed', 1_000_000, 0, 0, 0, 0, 100_000));
    $pricing->confirmChange($root->id, $pricing->requestChange($root->id, $plan->id, 2, $revision, 'activate'));

    DB::table('sales_plan_internal_squad_bindings')->insert([
        'plan_id' => $plan->id, 'plan_revision' => 2, 'internal_squad_uuid' => SB05_SQUAD,
        'verified_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    config()->set('services.remnawave.squad_bindings_live_verified', true);
    $quote = app(CalculatePlanQuote::class)->handle($buyer->id, $plan->id, 30, $time ? null : 20);
    $order = app(CreatePendingPlanOrder::class)->handle($buyer->id, $quote, bin2hex(random_bytes(16)))->id;

    if ($reseller) {
        app(ManageResellerServiceLabels::class)->savePending($buyer->id, $order, 'مشتری نمونه');
        app(ManageResellerServiceLabels::class)->savePendingPhone($buyer->id, $order, '09123456789');
    }

    if ($pay) {
        config()->set('sales.manual_bank_review_enabled', true);
        $bank = app(ManualBankPayments::class);
        $claim = $bank->submit(SubscriptionViewer::telegram(975099), $order,
            'receipt-file-sb05-'.$order, 'receipt-unique-sb05-'.$order, 500 + $order, 'sales');
        $bank->review($root->id, $claim, true, 'SB05BANK'.$order.'VERIFIED', sb05VerifiedRials($claim));
        config()->set('sales.manual_bank_review_enabled', false);
    }

    return ['buyer' => $buyer, 'root' => $root, 'order' => $order, 'plan' => $plan->id];
}

/** @return array<string, mixed> */
function sb05Remote(int $orderId, string $expire, int $bytes): array
{
    $reference = 'sales-order:'.$orderId;

    return [
        'id' => 52, 'shortUuid' => 'sb05-safe-short',
        'username' => 'sk_'.substr(hash('sha256', $reference), 0, 24),
        'status' => 'ACTIVE',
        'expireAt' => $expire, 'trafficLimitBytes' => $bytes,
        'trafficLimitStrategy' => 'NO_RESET',
        'description' => 'SkyNetwork ref:'.hash('sha256', $reference),
        'subscriptionUrl' => 'https://not-displayed.example.test/secret',
        'activeInternalSquads' => [['uuid' => SB05_SQUAD, 'name' => 'Staging']],
        'userTraffic' => ['usedTrafficBytes' => 0, 'lifetimeUsedTrafficBytes' => 0],
    ];
}

function sb05FakeCreate(int $orderId): void
{
    Http::fake(['https://remna.test/api/users' => static function (Request $request) use ($orderId) {
        return Http::response(['response' => sb05Remote(
            $orderId, (string) $request['expireAt'], (int) $request['trafficLimitBytes'],
        )], 201);
    }]);
}

/** @return array{buyer: User, root: User, order: int, plan: int} */
function sb05WalletOrder(bool $reseller = false): array
{
    $data = sb05Order(pay: false, reseller: $reseller);
    config()->set('billing.topups_enabled', true);
    $topup = app(RequestTopup::class)->handle($data['buyer']->id, 1_500_000, 'patch02:wallet:credit');
    app(SubmitTopupPhoto::class)->handle($data['buyer']->id, $topup, 975099, 'patch02-wallet-file', 'patch02-wallet-unique', 9200);
    app(ReviewTopup::class)->handle($data['root']->id, $topup, true, 'PATCH02WALLET100', (int) DB::table('billing_topups')->where('id', $topup)->value('amount_rials'));
    config()->set('sales.wallet_settlement_enabled', true);
    config()->set('sales.auto_fulfillment_enabled', true);
    config()->set('services.remnawave.writes_enabled', true);
    config()->set('telegram_notifications.enabled', true);
    config()->set('telegram.sales.enabled', true);
    config()->set('telegram.sales.token', '54321:sales_test');
    config()->set('nutgram.token', '12345:admin_test');
    Queue::fake();
    app(SettleWalletOrder::class)->handle(SubscriptionViewer::telegram(975099), $data['order']);

    return $data;
}

/** @return array{order:int,reviewer:User} */
function sb05DelegatedBankOrder(): array
{
    $data = sb05Order(pay: false);
    $reviewer = User::factory()->create();
    TelegramAccount::query()->create(['user_id' => $reviewer->id, 'telegram_user_id' => 975010]);
    $reviewer->givePermissionTo(['purchases.view', 'purchases.review']);
    config()->set('sales.manual_bank_review_enabled', true);
    $bank = app(ManualBankPayments::class);
    $claim = $bank->submit(SubscriptionViewer::telegram(975099), $data['order'],
        'delegated-receipt', 'delegated-unique', 9010, 'sales');
    // No initial enqueue. The real review still commits both the payment and the intent.
    $bank->review($reviewer->id, $claim, true, 'DELEGATEDBANK9010', sb05VerifiedRials($claim));
    config()->set('sales.auto_fulfillment_enabled', true);
    config()->set('services.remnawave.writes_enabled', true);

    return ['order' => $data['order'], 'reviewer' => $reviewer];
}

/** @return array<string,mixed> */
function sb05TelegramPayload(NutgramRequest $request): array
{
    $payload = FakeNutgram::getActualData($request);
    if (is_string($payload['reply_markup'] ?? null)) {
        $payload['reply_markup'] = json_decode($payload['reply_markup'], true, 512, JSON_THROW_ON_ERROR);
    }

    return $payload;
}

/** @param array<string,mixed> $payload */
function sb05TelegramRich(array $payload): string
{
    $rich = is_string($payload['rich_message'] ?? null)
        ? json_decode($payload['rich_message'], true, 512, JSON_THROW_ON_ERROR)
        : ($payload['rich_message'] ?? []);

    return ($rich['is_rtl'] ?? null) === true ? (string) ($rich['html'] ?? '') : '';
}

it('routes both provider jobs to the configured safe async connection', function (string $connection, string $driver, string $expected): void {
    config()->set('queue.default', $connection);
    config()->set('queue.connections.'.$connection.'.driver', $driver);
    $create = new FulfillPaidPlanOrderJob(42);
    $status = new ChangeFulfilledSubscriptionStatusJob(42, 1, 'disable');

    expect($create->connection)->toBe($expected)
        ->and($status->connection)->toBe($expected)
        ->and($create->tries)->toBe(1)->and($status->tries)->toBe(1)
        ->and($create->timeout)->toBe(55)->and($status->timeout)->toBe(55);
    Http::assertNothingSent();
})->with([
    ['database', 'database', 'database'],
    ['redis', 'redis', 'redis'],
    ['custom-redis', 'redis', 'custom-redis'],
    ['sync', 'sync', 'database'],
    ['null', 'null', 'database'],
    ['deferred', 'deferred', 'database'],
    ['background', 'background', 'database'],
    ['failover', 'failover', 'database'],
    ['unknown', 'unsupported', 'database'],
]);

it('fails closed if even the database fallback is configured to run inline', function (): void {
    config()->set('queue.default', 'sync');
    config()->set('queue.connections.database.driver', 'sync');
    expect(fn () => new FulfillPaidPlanOrderJob(42))->toThrow(RuntimeException::class)
        ->and(fn () => new ChangeFulfilledSubscriptionStatusJob(42, 1, 'disable'))->toThrow(RuntimeException::class);
    Http::assertNothingSent();
});

it('keeps the existing fulfillment outbox dormant when provider writes are disabled', function (): void {
    $data = sb05Order();
    Http::fake();
    $action = app(FulfillPaidPlanOrder::class);

    expect(fn () => $action->handle($data['order']))->toThrow(RuntimeException::class, 'disabled');
    expect(DB::table('sales_fulfillment_outbox')->where('sales_order_id', $data['order'])->value('state'))->toBe('pending')
        ->and(DB::table('provisioning_subscriptions')->count())->toBe(0)
        ->and(DB::table('provisioning_order_links')->count())->toBe(0);
    Http::assertNothingSent();
});

it('requires a genuine settled managed-plan order and does not trust a forged paid flag', function (): void {
    $data = sb05Order(pay: false);
    config()->set('services.remnawave.writes_enabled', true);
    Http::fake();
    $action = app(FulfillPaidPlanOrder::class);

    expect(fn () => $action->handle($data['order']))->toThrow(RuntimeException::class);
    DB::table('sales_orders')->where('id', $data['order'])->update(['status' => 'paid']);
    DB::table('sales_fulfillment_outbox')->insert([
        'sales_order_id' => $data['order'], 'event_key' => 'sales-order:'.$data['order'].':create',
        'state' => 'pending', 'attempts' => 0, 'created_at' => now(), 'updated_at' => now(),
    ]);
    expect(fn () => $action->handle($data['order']))->toThrow(RuntimeException::class, 'settlement');
    expect(DB::table('provisioning_subscriptions')->count())->toBe(0);
    Http::assertNothingSent();
});

it('makes one verified provider CREATE and links exactly one subscription to its owner', function (): void {
    $data = sb05Order();
    config()->set('services.remnawave.writes_enabled', true);
    sb05FakeCreate($data['order']);
    $action = app(FulfillPaidPlanOrder::class);

    expect($action->handle($data['order']))->toBe(52);
    Http::assertSentCount(1);
    Http::assertSent(static fn (Request $r): bool => $r->method() === 'POST'
        && $r->url() === 'https://remna.test/api/users'
        && $r['trafficLimitBytes'] === 20 * 1073741824
        && $r['activeInternalSquads'] === [SB05_SQUAD]
        && $r->hasHeader('Authorization', 'Bearer fake-token'));

    expect(DB::table('sales_orders')->where('id', $data['order'])->value('status'))->toBe('fulfilled')
        ->and(DB::table('sales_fulfillment_outbox')->value('state'))->toBe('completed')
        ->and(DB::table('sales_fulfillment_outbox')->value('attempts'))->toBe(1)
        ->and(DB::table('provisioning_order_links')->count())->toBe(1)
        ->and(DB::table('provisioning_operations')->where('state', 'completed')->count())->toBe(1)
        ->and(app(GetMySubscription::class)->handle(SubscriptionViewer::telegram(975099), $data['order'])->summary->status)->toBe('active');

    $other = User::factory()->create();
    TelegramAccount::query()->create(['user_id' => $other->id, 'telegram_user_id' => 975098]);
    expect(fn () => app(GetMySubscription::class)->handle(SubscriptionViewer::telegram(975098), $data['order']))
        ->toThrow(ValidationException::class);
    expect(fn () => $action->handle($data['order']))->toThrow(RuntimeException::class, 'already claimed');
    Http::assertSentCount(1);
});

/** @return array<string, mixed> */
function sb05ExternalMapping(User $buyer, string $uuid = SB05_EXTERNAL, string $state = 'ready', ?string $title = 'برند نماینده'): array
{
    $name = 'dg-wl-'.substr($uuid, -12);
    DB::table('provisioning_reseller_external_squads')->insert([
        'reseller_user_id' => $buyer->id, 'remote_name' => $name, 'remote_uuid' => $uuid,
        'title' => $title, 'state' => $state, 'created_at' => now(), 'updated_at' => now(),
    ]);

    return [
        'uuid' => $uuid, 'name' => $name,
        'responseHeadersAdd' => $title === null ? [] : ['profile-title' => 'base64:'.base64_encode($title)],
        'responseHeadersRemove' => ['support-url'],
    ];
}

it('assigns the verified external squad in the original paid reseller CREATE only', function (): void {
    $data = sb05WalletOrder(reseller: true);
    $other = User::factory()->create();
    $other->syncRoles(['reseller']);
    sb05ExternalMapping($other, SB05_OTHER_EXTERNAL);
    $mapping = sb05ExternalMapping($data['buyer']);
    $journals = DB::table('billing_journals')->count();
    Http::fake([
        'https://remna.test/api/external-squads/'.SB05_EXTERNAL => Http::response(['response' => $mapping]),
        'https://remna.test/api/users' => static fn (Request $request) => Http::response(['response' => [
            ...sb05Remote($data['order'], (string) $request['expireAt'], (int) $request['trafficLimitBytes']),
            'externalSquadUuid' => SB05_EXTERNAL,
        ]], 201),
    ]);

    expect(DB::table('sales_orders')->where('id', $data['order'])->value('buyer_category'))->toBe('reseller');
    expect(app(FulfillPaidPlanOrder::class)->handle($data['order']))->toBe(52)
        ->and(DB::table('sales_orders')->where('id', $data['order'])->value('status'))->toBe('fulfilled')
        ->and(DB::table('billing_journals')->count())->toBe($journals)
        ->and(DB::table('provisioning_order_links')->count())->toBe(1);
    $expected = json_decode(DB::table('provisioning_operations')->value('expected_payload'), true, 512, JSON_THROW_ON_ERROR);
    expect($expected['externalSquadUuid'])->toBe(SB05_EXTERNAL);
    Http::assertSentCount(2);
    Http::assertSent(static fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === 'https://remna.test/api/users'
        && $request['externalSquadUuid'] === SB05_EXTERNAL
        && $request['activeInternalSquads'] === [SB05_SQUAD]
        && $request['trafficLimitBytes'] === 20 * 1073741824);
    Http::assertNotSent(static fn (Request $request): bool => str_contains($request->url(), SB05_OTHER_EXTERNAL));
    expect(fn () => app(FulfillPaidPlanOrder::class)->handle($data['order']))->toThrow(RuntimeException::class, 'already claimed');
    Http::assertSentCount(2);
});

it('keeps new unbranded purchases neutral without delaying paid delivery', function (string $scenario): void {
    $data = sb05WalletOrder(reseller: $scenario !== 'direct');
    if ($scenario === 'direct') {
        // Current roles must never reclassify an immutable direct order.
        $data['buyer']->syncRoles(['reseller']);
        sb05ExternalMapping($data['buyer']);
    } elseif ($scenario === 'reset') {
        sb05ExternalMapping($data['buyer'], title: null);
    } elseif ($scenario === 'pending') {
        sb05ExternalMapping($data['buyer'], state: 'needs_review');
    } elseif ($scenario === 'mismatch') {
        $mapping = sb05ExternalMapping($data['buyer']);
        $mapping['responseHeadersAdd'] = ['profile-title' => 'foreign-title'];
        Http::fake(['https://remna.test/api/external-squads/'.SB05_EXTERNAL => Http::response(['response' => $mapping])]);
    } elseif ($scenario === 'foreign') {
        sb05ExternalMapping(User::factory()->create(), SB05_OTHER_EXTERNAL);
    } elseif ($scenario === 'unavailable') {
        sb05ExternalMapping($data['buyer']);
        Http::fake(['https://remna.test/api/external-squads/'.SB05_EXTERNAL => Http::response([], 404)]);
    }
    sb05FakeCreate($data['order']);

    expect(app(FulfillPaidPlanOrder::class)->handle($data['order']))->toBe(52)
        ->and(DB::table('sales_orders')->value('status'))->toBe('fulfilled');
    Http::assertSentCount(in_array($scenario, ['mismatch', 'unavailable'], true) ? 2 : 1);
    Http::assertSent(static fn (Request $request): bool => $request->method() === 'POST'
        && ! array_key_exists('externalSquadUuid', $request->data()));
})->with(['direct', 'no_mapping', 'reset', 'pending', 'mismatch', 'foreign', 'unavailable']);

it('does not complete or replay a branded CREATE when external membership is missing or different', function (?string $wrong): void {
    $data = sb05WalletOrder(reseller: true);
    $mapping = sb05ExternalMapping($data['buyer']);
    Http::fake([
        'https://remna.test/api/external-squads/'.SB05_EXTERNAL => Http::response(['response' => $mapping]),
        'https://remna.test/api/users' => static function (Request $request) use ($data, $wrong) {
            $remote = sb05Remote($data['order'], (string) $request['expireAt'], (int) $request['trafficLimitBytes']);
            if ($wrong !== null) {
                $remote['externalSquadUuid'] = $wrong;
            }

            return Http::response(['response' => $remote], 201);
        },
    ]);

    $action = app(FulfillPaidPlanOrder::class);
    expect(fn () => $action->handle($data['order']))->toThrow(RuntimeException::class, 'reconciliation')
        ->and(DB::table('sales_orders')->value('status'))->toBe('paid')
        ->and(DB::table('provisioning_order_links')->count())->toBe(0);
    $expected = json_decode(DB::table('provisioning_operations')->value('expected_payload'), true, 512, JSON_THROW_ON_ERROR);
    expect($expected['externalSquadUuid'])->toBe(SB05_EXTERNAL);
    expect(fn () => $action->handle($data['order']))->toThrow(RuntimeException::class, 'already claimed');
    Http::assertSentCount(2);

    Http::swap(new Factory);
    Http::preventStrayRequests();
    $remote = sb05Remote($data['order'], $expected['expireAt'], $expected['trafficLimitBytes']);
    Http::fake(['https://remna.test/api/users/by-username/*' => Http::sequence()
        ->push(['response' => [...$remote, 'externalSquadUuid' => SB05_OTHER_EXTERNAL]])
        ->push(['response' => [...$remote, 'externalSquadUuid' => SB05_EXTERNAL]])]);
    expect(fn () => $action->reconcile($data['order']))->toThrow(RuntimeException::class)
        ->and(DB::table('sales_orders')->value('status'))->toBe('paid');
    expect($action->reconcile($data['order']))->toBe(52)
        ->and(DB::table('sales_orders')->value('status'))->toBe('fulfilled');
    Http::assertSentCount(2);
    Http::assertNotSent(static fn (Request $request): bool => $request->method() !== 'GET');
})->with([[null], [SB05_OTHER_EXTERNAL]]);

it('preserves the original branded intent for separately authorized emergency CREATE recovery', function (): void {
    $data = sb05WalletOrder(reseller: true);
    $mapping = sb05ExternalMapping($data['buyer']);
    Http::fake([
        'https://remna.test/api/external-squads/'.SB05_EXTERNAL => Http::response(['response' => $mapping]),
        'https://remna.test/api/users' => Http::response([], 503),
    ]);
    expect(fn () => app(FulfillPaidPlanOrder::class)->handle($data['order']))
        ->toThrow(RuntimeException::class, 'reconciliation');

    Http::swap(new Factory);
    Http::preventStrayRequests();
    config()->set('services.remnawave.recovery_create_enabled', true);
    $action = app(RecoverPaidPlanOrder::class);
    DB::table('provisioning_reseller_external_squads')->where('reseller_user_id', $data['buyer']->id)
        ->update(['remote_uuid' => SB05_OTHER_EXTERNAL]);
    Http::fake();
    expect(fn () => $action->handle($data['root']->id, $data['order']))
        ->toThrow(RuntimeException::class, 'Original external squad');
    Http::assertNothingSent();

    DB::table('provisioning_reseller_external_squads')->where('reseller_user_id', $data['buyer']->id)
        ->update(['remote_uuid' => SB05_EXTERNAL]);
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake(static function (Request $request) use ($data, $mapping) {
        if (str_ends_with($request->url(), '/external-squads/'.SB05_EXTERNAL)) {
            return Http::response(['response' => $mapping]);
        }
        if (str_contains($request->url(), '/by-username/')) {
            return Http::response([], 404);
        }
        if ($request->method() === 'GET') {
            return Http::response(['response' => ['users' => [], 'total' => 0]]);
        }

        return Http::response(['response' => [
            ...sb05Remote($data['order'], (string) $request['expireAt'], (int) $request['trafficLimitBytes']),
            'externalSquadUuid' => SB05_EXTERNAL,
        ]], 201);
    });

    expect($action->handle($data['root']->id, $data['order']))->toBe(52)
        ->and(DB::table('sales_orders')->value('status'))->toBe('fulfilled')
        ->and(DB::table('provisioning_operations')->count())->toBe(2);
    Http::assertSentCount(6);
    Http::assertSent(static fn (Request $request): bool => $request->method() === 'POST'
        && $request['externalSquadUuid'] === SB05_EXTERNAL);
});

it('holds a paid order with revoked squad verification before any provider attempt', function (): void {
    $data = sb05Order();
    config()->set('services.remnawave.writes_enabled', true);
    Http::fake();
    DB::table('sales_plan_internal_squad_bindings')->where('plan_id', $data['plan'])
        ->update(['verified_at' => null]);
    $rollbacks = 0;
    Event::listen(TransactionRolledBack::class, static function () use (&$rollbacks): void {
        $rollbacks++;
    });
    expect(fn () => app(FulfillPaidPlanOrder::class)->handle($data['order']))
        ->toThrow(RuntimeException::class, 'Squad');
    expect(DB::table('sales_fulfillment_outbox')->value('state'))->toBe('needs_review')
        ->and(DB::table('sales_fulfillment_outbox')->value('attempts'))->toBe(0)
        // No rollback may release readiness locks before committing the hold.
        ->and($rollbacks)->toBe(0);
    Http::assertNothingSent();
});

it('refuses a tampered bank claim without touching the provider', function (): void {
    $data = sb05Order();
    config()->set('services.remnawave.writes_enabled', true);
    Http::fake();
    DB::table('sales_bank_payment_claims')->where('sales_order_id', $data['order'])
        ->update(['status' => 'rejected']);
    expect(fn () => app(FulfillPaidPlanOrder::class)->handle($data['order']))
        ->toThrow(RuntimeException::class, 'settlement');
    expect(DB::table('sales_fulfillment_outbox')->value('state'))->toBe('pending');
    Http::assertNothingSent();
});

it('leaves stale managed bank receipts unapproved and preserves their original order', function (string $change): void {
    $data = sb05Order(pay: false);
    config()->set('sales.manual_bank_review_enabled', true);
    Http::fake();
    $bank = app(ManualBankPayments::class);
    $claim = $bank->submit(SubscriptionViewer::telegram(975099), $data['order'],
        'patch01-file-100', 'patch01-unique-100', 9100, 'sales');
    $snapshot = DB::table('sales_orders')->where('id', $data['order'])->first();

    match ($change) {
        'revision' => DB::table('sales_plans')->where('id', $data['plan'])->increment('revision'),
        'inactive' => DB::table('sales_plans')->where('id', $data['plan'])->update(['status' => 'inactive']),
        'squad' => DB::table('sales_plan_internal_squad_bindings')->where('plan_id', $data['plan'])
            ->update(['internal_squad_uuid' => '123e4567-e89b-12d3-a456-426614174001']),
        'unverified' => DB::table('sales_plan_internal_squad_bindings')->where('plan_id', $data['plan'])
            ->update(['verified_at' => null]),
    };

    expect(fn () => $bank->review($data['root']->id, $claim, true, 'PATCH01BANK100', sb05VerifiedRials($claim)))
        ->toThrow(ValidationException::class)
        ->and(DB::table('sales_orders')->where('id', $data['order'])->first())->toEqual($snapshot)
        ->and(DB::table('sales_bank_payment_claims')->where('id', $claim)->value('status'))->toBe('submitted')
        ->and(DB::table('sales_bank_settlements')->count())->toBe(0)
        ->and(DB::table('billing_journals')->count())->toBe(0)
        ->and(DB::table('sales_fulfillment_outbox')->count())->toBe(0);
    // A catalog change must never prevent a human from rejecting the receipt.
    expect($bank->review($data['root']->id, $claim, false)->approved)->toBeFalse();
    Http::assertNothingSent();
})->with(['revision', 'inactive', 'squad', 'unverified']);

it('holds a changed paid plan once and alerts only a freshly authorized root', function (): void {
    $data = sb05Order();
    config()->set('services.remnawave.writes_enabled', true);
    config()->set('telegram_notifications.enabled', true);
    config()->set('nutgram.token', '12345:admin_test');
    Queue::fake();
    Http::fake(['https://api.telegram.org/bot12345:admin_test/sendMessage' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
    DB::table('sales_plans')->where('id', $data['plan'])->increment('revision');
    $snapshot = DB::table('sales_orders')->where('id', $data['order'])->first();

    expect(fn () => app(FulfillPaidPlanOrder::class)->handle($data['order']))->toThrow(RuntimeException::class, 'operator review')
        ->and(DB::table('sales_orders')->where('id', $data['order'])->first())->toEqual($snapshot)
        ->and(DB::table('sales_fulfillment_outbox')->value('state'))->toBe('needs_review')
        ->and(DB::table('sales_fulfillment_outbox')->value('attempts'))->toBe(0)
        ->and(DB::table('provisioning_operations')->count())->toBe(0);
    $notice = DB::table('telegram_notification_deliveries')->where('event_type', 'FulfillmentPlanBlocked')->first();
    expect($notice)->not->toBeNull()
        ->and((int) $notice->recipient_user_id)->toBe($data['root']->id)
        ->and($notice->bot_key)->toBe('admin');
    expect(fn () => app(FulfillPaidPlanOrder::class)->handle($data['order']))->toThrow(RuntimeException::class);
    expect(DB::table('telegram_notification_deliveries')->where('event_type', 'FulfillmentPlanBlocked')->count())->toBe(1);
    Http::assertNothingSent();

    $bot = Nutgram::fake();
    require base_path('app/Interfaces/Telegram/routes/admin.php');
    $bot->setCommonUser(TelegramUser::make(975001, false, 'Root'));
    $bot->setCommonChat(Chat::make(975001, ChatType::PRIVATE));
    $bot->hearCallbackQueryData('full:view:'.$data['order'])->reply()->assertRaw(
        static fn (NutgramRequest $request): bool => str_contains((string) $request->getBody(), 'full:prepare:') === false,
        index: 1,
    );
    expect(fn () => app(ReviewPaidFulfillment::class)->authorizeRequest($data['root']->id, $data['order'], true))
        ->toThrow(ValidationException::class);

    app(TelegramNotificationSender::class)->send($notice);
    Http::assertSentCount(1);
    Http::assertSent(static fn (Request $request): bool => str_contains((string) $request['text'], 'پیش از ساخت اشتراک')
        && str_contains((string) $request['reply_markup'], 'full:view:'.$data['order']));
    $data['root']->syncRoles(['admin']);
    expect(fn () => app(TelegramNotificationSender::class)->send($notice))->toThrow(NotificationUnavailable::class);
    Http::assertSentCount(1);
});

it('fulfills a ready customer wallet order once through the existing provider job', function (): void {
    $data = sb05Order(pay: false);
    config()->set('billing.topups_enabled', true);
    $topup = app(RequestTopup::class)->handle($data['buyer']->id, 1_500_000, 'patch01:wallet:credit');
    app(SubmitTopupPhoto::class)->handle($data['buyer']->id, $topup, 975099, 'patch01-wallet-file', 'patch01-wallet-unique', 9200);
    app(ReviewTopup::class)->handle($data['root']->id, $topup, true, 'PATCH01WALLET100', (int) DB::table('billing_topups')->where('id', $topup)->value('amount_rials'));
    config()->set('sales.wallet_settlement_enabled', true);
    config()->set('sales.auto_fulfillment_enabled', true);
    config()->set('services.remnawave.writes_enabled', true);
    config()->set('telegram_notifications.enabled', true);
    config()->set('telegram.sales.enabled', true);
    config()->set('telegram.sales.token', '54321:sales_test');
    config()->set('nutgram.token', '12345:admin_test');
    Queue::fake();
    sb05FakeCreate($data['order']);
    $viewer = SubscriptionViewer::telegram(975099);
    app(SettleWalletOrder::class)->handle($viewer, $data['order']);
    Queue::assertPushed(FulfillPaidPlanOrderJob::class,
        static fn (FulfillPaidPlanOrderJob $job): bool => $job->orderId === $data['order'] && $job->actorId === 0);

    // An already paid replay remains read-only even if payment gates close.
    config()->set('services.remnawave.writes_enabled', false);
    app(SettleWalletOrder::class)->handle($viewer, $data['order']);
    config()->set('services.remnawave.writes_enabled', true);
    $job = new FulfillPaidPlanOrderJob($data['order']);
    $job->handle(app(FulfillPaidPlanOrder::class), app(AssertCatalogManagementAccess::class));
    $job->handle(app(FulfillPaidPlanOrder::class), app(AssertCatalogManagementAccess::class));

    expect(DB::table('sales_orders')->where('id', $data['order'])->value('status'))->toBe('fulfilled')
        ->and(app(ViewWallet::class)->handle($data['buyer']->id)->balanceRials)->toBe(500_000)
        ->and(DB::table('billing_journals')->where('kind', 'purchase')->count())->toBe(1)
        ->and(DB::table('provisioning_order_links')->count())->toBe(1);
    Http::assertSentCount(1);
});

it('never repeats a provider POST after an uncertain outcome and reconciles with GET only', function (): void {
    $data = sb05Order();
    config()->set('services.remnawave.writes_enabled', true);
    Http::fake(['https://remna.test/api/users' => Http::response(['message' => 'unavailable'], 503)]);
    $action = app(FulfillPaidPlanOrder::class);

    expect(fn () => $action->handle($data['order']))->toThrow(RuntimeException::class, 'reconciliation');
    expect(DB::table('sales_fulfillment_outbox')->value('state'))->toBe('needs_review')
        ->and(DB::table('provisioning_subscriptions')->value('state'))->toBe('needs_review')
        ->and(DB::table('provisioning_order_links')->count())->toBe(0);
    Http::assertSentCount(1);
    expect(fn () => $action->handle($data['order']))->toThrow(RuntimeException::class, 'already claimed');
    Http::assertSentCount(1);

    $expected = json_decode((string) DB::table('provisioning_operations')->value('expected_payload'), true, 512, JSON_THROW_ON_ERROR);
    config()->set('services.remnawave.writes_enabled', false);
    Http::fake(['https://remna.test/api/users/by-username/*' => Http::response([
        'response' => sb05Remote($data['order'], $expected['expireAt'], $expected['trafficLimitBytes']),
    ], 200)]);
    expect($action->reconcile($data['order']))->toBe(52);
    expect(DB::table('sales_fulfillment_outbox')->value('state'))->toBe('completed')
        ->and(DB::table('provisioning_order_links')->count())->toBe(1)
        ->and(DB::table('sales_orders')->where('id', $data['order'])->value('status'))->toBe('fulfilled');
    Http::assertSentCount(1);
    Http::assertSent(static fn (Request $r): bool => $r->method() === 'GET');
});

it('rejects foreign ownership markers during recovery and keeps the paid order blocked', function (): void {
    $data = sb05Order();
    config()->set('services.remnawave.writes_enabled', true);
    Http::fake(['https://remna.test/api/users' => Http::response('', 504)]);
    try {
        app(FulfillPaidPlanOrder::class)->handle($data['order']);
    } catch (RuntimeException) {
        // The provider may have applied the create: never retry it.
    }

    $expected = json_decode((string) DB::table('provisioning_operations')->value('expected_payload'), true, 512, JSON_THROW_ON_ERROR);
    $remote = sb05Remote($data['order'], $expected['expireAt'], $expected['trafficLimitBytes']);
    $remote['description'] = 'foreign-owned';
    Http::fake(['https://remna.test/api/users/by-username/*' => Http::response(['response' => $remote], 200)]);
    expect(fn () => app(FulfillPaidPlanOrder::class)->reconcile($data['order']))->toThrow(RuntimeException::class);
    expect(DB::table('provisioning_order_links')->count())->toBe(0)
        ->and(DB::table('sales_fulfillment_outbox')->value('state'))->toBe('needs_review');
    Http::assertSentCount(1);
});

it('converts an unlimited time plan into zero bytes without modifying the source order', function (): void {
    $data = sb05Order(time: true);
    config()->set('services.remnawave.writes_enabled', true);
    sb05FakeCreate($data['order']);
    expect(app(FulfillPaidPlanOrder::class)->handle($data['order']))->toBe(52);
    Http::assertSent(static fn (Request $r): bool => $r['trafficLimitBytes'] === 0);
    expect(DB::table('sales_orders')->where('id', $data['order'])->value('traffic_gb'))->toBeNull();
});

it('registers an explicit one-order operator command without a background dispatcher', function (): void {
    $data = sb05Order();
    Http::fake();
    $this->artisan('sales:fulfillment:run', ['order' => $data['order']])->assertFailed();
    expect(DB::table('sales_fulfillment_outbox')->value('state'))->toBe('pending');
    Http::assertNothingSent();
});

it('keeps Admin-only fulfilled order directory read-only with genuine paid and outbox scopes', function (): void {
    $data = sb05Order();
    $guest = User::factory()->create();
    Http::fake();

    $reader = app(ReviewPaidFulfillment::class);
    expect($reader->pending($data['root']->id))->toHaveCount(1)
        ->and($reader->pending($data['root']->id)[0]->id)->toBe($data['order']);

    expect(fn () => $reader->pending($guest->id))
        ->toThrow(AuthorizationException::class);
    DB::table('sales_orders')->where('id', $data['order'])->update(['status' => 'pending_payment']);
    expect(fn () => $reader->detail($data['root']->id, $data['order']))
        ->toThrow(ValidationException::class);
    Http::assertNothingSent();
});

it('does not enqueue a fulfillment from Admin while provider writes are disabled', function (): void {
    $data = sb05Order();
    Queue::fake();
    Http::fake();
    $reviews = app(ReviewPaidFulfillment::class);

    expect(fn () => $reviews->authorizeRequest($data['root']->id, $data['order'], false))
        ->toThrow(ValidationException::class);
    expect($reviews->detail($data['root']->id, $data['order'])->intent_state)->toBe('pending');
    Queue::assertNothingPushed();
    Http::assertNothingSent();
});

it('delivers no remote write during Admin confirmation and queues only the trusted paid order', function (): void {
    $data = sb05Order();
    config()->set('services.remnawave.writes_enabled', true);
    config()->set('services.remnawave.squad_bindings_live_verified', true);
    Queue::fake();
    Http::fake();
    $bot = Nutgram::fake();
    require base_path('app/Interfaces/Telegram/routes/admin.php');
    $bot->setCommonUser(TelegramUser::make(975001, false, 'Root'));
    $bot->setCommonChat(Chat::make(975001, ChatType::PRIVATE));

    $bot->hearText('/fulfillment')->reply()->assertRaw(static function (NutgramRequest $request) use ($data): bool {
        $p = sb05TelegramPayload($request);
        $html = sb05TelegramRich($p);
        $buttons = json_encode($p['reply_markup'] ?? null, JSON_THROW_ON_ERROR);

        return str_contains($html, '<h2>🔌 فعال‌سازی اشتراک‌ها</h2>')
            && str_contains($html, '<table bordered striped compact>')
            && str_contains($html, 'سفارش #'.$data['order'])
            && str_contains($html, '<footer>')
            && str_contains($buttons, 'full:view:'.$data['order'])
            && str_contains($buttons, 'full:completed');
    });
    $bot->hearCallbackQueryData('full:prepare:'.$data['order'].':start')->reply()
        ->assertCalled('editMessageText');
    // The old manual CREATE confirmation is gone, even for a paid
    // pending order. Only automatic dispatch or explicit GET reconciliation
    // is allowed in the new Admin UX.
    $bot->hearCallbackQueryData('full:view:'.$data['order'])->reply()->assertRaw(
        static function (NutgramRequest $request) use ($data): bool {
            $p = sb05TelegramPayload($request);
            $html = sb05TelegramRich($p);
            $buttons = json_encode($p['reply_markup'] ?? null, JSON_THROW_ON_ERROR);

            return str_contains($html, '<table bordered striped compact>')
                && str_contains($html, '<h2>📋 سفارش #'.$data['order'].'</h2>')
                && str_contains($html, 'آماده بررسی')
                && str_contains($html, 'درخواست فعال‌سازی خودکار ثبت شده است.')
                && str_contains($buttons, 'full:list')
                && ! str_contains($buttons, ':start');
        }, index: 1,
    );
    expect(DB::table('sales_fulfillment_outbox')->value('state'))->toBe('pending')
        ->and(DB::table('provisioning_subscriptions')->count())->toBe(0);
    Queue::assertNothingPushed();
    Http::assertNothingSent();
});

it('does not replay uncertain provider writes from a queued job', function (): void {
    $data = sb05Order();
    config()->set('sales.auto_fulfillment_enabled', true);
    config()->set('services.remnawave.writes_enabled', true);
    Http::fake(['https://remna.test/api/users' => Http::response('provider timeout', 503)]);
    Log::spy();
    $job = new FulfillPaidPlanOrderJob($data['order'], false, $data['root']->id);

    expect($job->tries)->toBe(1)
        ->and($job->uniqueId())->toBe('parsa:fulfillment:'.$data['order']);
    $job->handle(app(FulfillPaidPlanOrder::class), app(AssertCatalogManagementAccess::class));
    expect(DB::table('sales_fulfillment_outbox')->value('state'))->toBe('needs_review');
    Http::assertSentCount(1);

    $job->handle(app(FulfillPaidPlanOrder::class), app(AssertCatalogManagementAccess::class));
    Http::assertSentCount(1);
    Log::shouldHaveReceived('error')->once()->with('denagate.operation.activation', [
        'stage' => 'provider_create', 'reason_code' => 'provider_unavailable',
        'http_status' => 503, 'order_id' => $data['order'],
    ]);
    Log::shouldHaveReceived('error')->once();
});

it('pauses an already queued create at execution time and resumes without settling again', function (string $payment): void {
    $data = $payment === 'wallet' ? sb05WalletOrder() : sb05Order();
    config()->set('sales.auto_fulfillment_enabled', true);
    config()->set('services.remnawave.writes_enabled', true);
    $job = new FulfillPaidPlanOrderJob($data['order'], false, $payment === 'wallet' ? 0 : $data['root']->id);
    // Preserve the existing queue payload: the flag changes AFTER enqueue.
    $queued = unserialize(serialize($job), ['allowed_classes' => [FulfillPaidPlanOrderJob::class]]);
    $order = DB::table('sales_orders')->where('id', $data['order'])->first();
    $intent = DB::table('sales_fulfillment_outbox')->where('sales_order_id', $data['order'])->first();
    $journals = DB::table('billing_journals')->orderBy('id')->get()->all();
    $postings = DB::table('billing_postings')->orderBy('id')->get()->all();
    $bank = DB::table('sales_bank_settlements')->get()->all();
    $wallet = DB::table('sales_order_settlements')->get()->all();
    $notices = DB::table('telegram_notification_deliveries')->get()->all();
    sb05FakeCreate($data['order']);

    config()->set('sales.auto_fulfillment_enabled', false);
    $queued->handle(app(FulfillPaidPlanOrder::class), app(AssertCatalogManagementAccess::class));

    expect(DB::table('sales_orders')->where('id', $data['order'])->first())->toEqual($order)
        ->and(DB::table('sales_fulfillment_outbox')->where('sales_order_id', $data['order'])->first())->toEqual($intent)
        ->and(DB::table('provisioning_subscriptions')->count())->toBe(0)
        ->and(DB::table('provisioning_operations')->count())->toBe(0)
        ->and(DB::table('provisioning_order_links')->count())->toBe(0)
        ->and(DB::table('telegram_notification_deliveries')->get()->all())->toEqual($notices);
    Http::assertNothingSent();

    // The untouched pending intent can use the existing recovery job once ON.
    config()->set('sales.auto_fulfillment_enabled', true);
    $queued->handle(app(FulfillPaidPlanOrder::class), app(AssertCatalogManagementAccess::class));
    expect(DB::table('sales_orders')->where('id', $data['order'])->value('status'))->toBe('fulfilled')
        ->and(DB::table('sales_fulfillment_outbox')->value('state'))->toBe('completed')
        ->and(DB::table('provisioning_operations')->count())->toBe(1)
        ->and(DB::table('provisioning_order_links')->count())->toBe(1)
        ->and(DB::table('billing_journals')->orderBy('id')->get()->all())->toEqual($journals)
        ->and(DB::table('billing_postings')->orderBy('id')->get()->all())->toEqual($postings)
        ->and(DB::table('sales_bank_settlements')->get()->all())->toEqual($bank)
        ->and(DB::table('sales_order_settlements')->get()->all())->toEqual($wallet);
    Http::assertSentCount(1);
    Http::assertSent(static fn (Request $request): bool => $request->method() === 'POST');
})->with(['bank', 'wallet']);

it('allows authorized queued GET reconciliation while automatic activation and provider writes are off', function (string $payment): void {
    $data = $payment === 'wallet' ? sb05WalletOrder() : sb05Order();
    config()->set('services.remnawave.writes_enabled', true);
    Http::fake(['https://remna.test/api/users' => Http::response(['message' => 'lost response'], 503)]);
    expect(fn () => app(FulfillPaidPlanOrder::class)->handle($data['order']))->toThrow(RuntimeException::class);
    $expected = json_decode((string) DB::table('provisioning_operations')->value('expected_payload'), true, 512, JSON_THROW_ON_ERROR);
    $postings = DB::table('billing_postings')->orderBy('id')->get()->all();
    $journals = DB::table('billing_journals')->orderBy('id')->get()->all();

    config()->set('sales.auto_fulfillment_enabled', false);
    config()->set('services.remnawave.writes_enabled', false);
    Http::fake(['https://remna.test/api/users/by-username/*' => Http::response([
        'response' => sb05Remote($data['order'], $expected['expireAt'], $expected['trafficLimitBytes']),
    ], 200)]);
    $job = new FulfillPaidPlanOrderJob($data['order'], true, $data['root']->id);

    // GET recovery retains the same fresh root authorization checks.
    $data['root']->syncRoles(['member']);
    $job->handle(app(FulfillPaidPlanOrder::class), app(AssertCatalogManagementAccess::class));
    expect(DB::table('sales_fulfillment_outbox')->value('state'))->toBe('needs_review');
    Http::assertNothingSent();

    $data['root']->syncRoles(['super-admin']);
    $job->handle(app(FulfillPaidPlanOrder::class), app(AssertCatalogManagementAccess::class));
    expect(DB::table('sales_orders')->where('id', $data['order'])->value('status'))->toBe('fulfilled')
        ->and(DB::table('sales_fulfillment_outbox')->value('state'))->toBe('completed')
        ->and(DB::table('provisioning_operations')->count())->toBe(1)
        ->and(DB::table('provisioning_operations')->value('state'))->toBe('completed')
        ->and(DB::table('provisioning_order_links')->count())->toBe(1)
        ->and(DB::table('billing_journals')->orderBy('id')->get()->all())->toEqual($journals)
        ->and(DB::table('billing_postings')->orderBy('id')->get()->all())->toEqual($postings);
    Http::assertSentCount(1);
    Http::assertSent(static fn (Request $request): bool => $request->method() === 'GET');
    Http::assertNotSent(static fn (Request $request): bool => $request->method() !== 'GET');
})->with(['bank', 'wallet']);

it('never authorizes an unapproved or unavailable fulfillment state', function (): void {
    $data = sb05Order();
    config()->set('services.remnawave.writes_enabled', true);
    $reader = app(ReviewPaidFulfillment::class);
    expect(fn () => $reader->authorizeRequest($data['root']->id, $data['order'], true))
        ->toThrow(ValidationException::class);
    expect(fn () => $reader->authorizeRequest($data['buyer']->id, $data['order'], false))
        ->toThrow(AuthorizationException::class);

    DB::table('sales_fulfillment_outbox')->where('sales_order_id', $data['order'])
        ->update(['state' => 'needs_review']);
    expect(fn () => $reader->authorizeRequest($data['root']->id, $data['order'], true))
        ->toThrow(ValidationException::class);
    // Only a genuinely recorded uncertain CREATE offers GET reconciliation.
    DB::table('sales_fulfillment_outbox')->where('sales_order_id', $data['order'])
        ->update(['state' => 'pending']);
    Http::fake(['https://remna.test/api/users' => Http::response('provider timeout', 503)]);
    expect(fn () => app(FulfillPaidPlanOrder::class)->handle($data['order']))->toThrow(RuntimeException::class);
    expect($reader->authorizeRequest($data['root']->id, $data['order'], true)->id)->toBe($data['order']);
    expect(fn () => $reader->authorizeRequest($data['root']->id, $data['order'], false))
        ->toThrow(ValidationException::class);
});

it('keeps completed orders visible to the root after a genuine locally recorded activation', function (): void {
    $data = sb05Order();
    config()->set('services.remnawave.writes_enabled', true);
    sb05FakeCreate($data['order']);
    app(FulfillPaidPlanOrder::class)->handle($data['order']);
    Http::assertSentCount(1);

    config()->set('services.remnawave.writes_enabled', false);
    Http::fake();
    Queue::fake();

    $reader = app(ReviewPaidFulfillment::class);
    expect($reader->pending($data['root']->id))->toBeEmpty()
        ->and($reader->completed($data['root']->id))->toHaveCount(1)
        ->and($reader->completed($data['root']->id)[0]->id)->toBe($data['order'])
        ->and($reader->detail($data['root']->id, $data['order'])->intent_state)->toBe('completed')
        ->and($reader->detail($data['root']->id, $data['order'])->order_status)->toBe('fulfilled');

    expect(fn () => $reader->authorizeRequest($data['root']->id, $data['order'], false))
        ->toThrow(ValidationException::class);
    expect(fn () => $reader->authorizeRequest($data['root']->id, $data['order'], true))
        ->toThrow(ValidationException::class);
    expect(fn () => $reader->completed($data['buyer']->id))
        ->toThrow(AuthorizationException::class);
    Queue::assertNothingPushed();
    Http::assertNothingSent();
});

it('keeps processing and uncertain orders in the original Admin queue without false success', function (): void {
    $data = sb05Order();
    Http::fake();
    $reader = app(ReviewPaidFulfillment::class);

    foreach (['processing', 'needs_review'] as $state) {
        DB::table('sales_fulfillment_outbox')->where('sales_order_id', $data['order'])
            ->update(['state' => $state]);
        expect($reader->pending($data['root']->id))->toHaveCount(1)
            ->and($reader->completed($data['root']->id))->toBeEmpty()
            ->and($reader->detail($data['root']->id, $data['order'])->intent_state)->toBe($state);
    }

    Http::assertNothingSent();
});

it('does not display incomplete or forged fulfillment state as completed', function (): void {
    $data = sb05Order();
    Http::fake();
    DB::table('sales_fulfillment_outbox')->where('sales_order_id', $data['order'])
        ->update(['state' => 'completed']);
    $reader = app(ReviewPaidFulfillment::class);

    expect($reader->pending($data['root']->id))->toBeEmpty()
        ->and($reader->completed($data['root']->id))->toBeEmpty();
    expect(fn () => $reader->detail($data['root']->id, $data['order']))
        ->toThrow(ValidationException::class);
    Http::assertNothingSent();
});

it('opens completed Admin results and order details with existing root-only navigation', function (): void {
    $data = sb05Order();
    config()->set('services.remnawave.writes_enabled', true);
    sb05FakeCreate($data['order']);
    app(FulfillPaidPlanOrder::class)->handle($data['order']);
    Http::fake();
    Queue::fake();

    $bot = Nutgram::fake();
    require base_path('app/Interfaces/Telegram/routes/admin.php');
    $bot->setCommonUser(TelegramUser::make(975001, false, 'Root'));
    $bot->setCommonChat(Chat::make(975001, ChatType::PRIVATE));

    $bot->hearCallbackQueryData('full:completed')->reply()->assertRaw(
        static function (NutgramRequest $request) use ($data): bool {
            $p = sb05TelegramPayload($request);
            $html = sb05TelegramRich($p);

            return str_contains($html, '<h2>✅ فعال‌سازی‌های انجام‌شده</h2>')
                && str_contains($html, 'سفارش #'.$data['order'])
                && str_contains($html, '<footer>')
                && str_contains(json_encode($p['reply_markup'], JSON_THROW_ON_ERROR), 'full:list');
        }, index: 1,
    );
    $bot->hearCallbackQueryData('full:view:'.$data['order'])->reply()->assertRaw(
        static function (NutgramRequest $request): bool {
            $p = sb05TelegramPayload($request);
            $html = sb05TelegramRich($p);

            return str_contains($html, '<table bordered striped compact>')
                && str_contains($html, '✅ فعال‌سازی ثبت شد')
                && str_contains(json_encode($p['reply_markup'], JSON_THROW_ON_ERROR), 'full:service:view:');
        }, index: 1,
    );
    $bot->hearCallbackQueryData('full:list')->reply()->assertCalled('editMessageText');

    Queue::assertNothingPushed();
    Http::assertNothingSent();
});

it('blocks untrusted or disabled provider status changes without a network write', function (): void {
    $data = sb05Order();
    config()->set('services.remnawave.writes_enabled', true);
    sb05FakeCreate($data['order']);
    app(FulfillPaidPlanOrder::class)->handle($data['order']);
    config()->set('services.remnawave.writes_enabled', false);
    Http::fake();

    $status = app(ManageFulfilledSubscriptionStatus::class);
    expect(fn () => $status->authorizeChange($data['root']->id, $data['order'], 'disable'))
        ->toThrow(ValidationException::class);
    expect(fn () => $status->status($data['buyer']->id, $data['order']))
        ->toThrow(AuthorizationException::class);
    Http::assertNothingSent();
});

it('changes only a fulfilled, owned provider subscription and blocks repeat clicks', function (): void {
    $data = sb05Order();
    config()->set('services.remnawave.writes_enabled', true);
    $current = 'ACTIVE';
    $expiry = '';
    $bytes = 0;
    Http::fake(static function (Request $request) use ($data, &$current, &$expiry, &$bytes) {
        if ($request->method() === 'POST') {
            $expiry = (string) $request['expireAt'];
            $bytes = (int) $request['trafficLimitBytes'];
        }
        if ($request->method() === 'PATCH' && $request->url() === 'https://remna.test/api/users') {
            $current = (string) $request['status'];
        }

        return Http::response(['response' => [
            ...sb05Remote($data['order'], $expiry, $bytes),
            'status' => $current,
        ]], $request->method() === 'POST' ? 201 : 200);
    });
    app(FulfillPaidPlanOrder::class)->handle($data['order']);

    $status = app(ManageFulfilledSubscriptionStatus::class);
    expect($status->status($data['root']->id, $data['order']))->toBe('active');
    $disable = 'mvp04:'.$data['order'].':'.str_repeat('a', 32);
    $status->change($data['root']->id, $data['order'], 'disable', $disable);
    expect($status->status($data['root']->id, $data['order']))->toBe('disabled');
    expect(fn () => $status->change($data['root']->id, $data['order'], 'disable', $disable))
        ->toThrow(ValidationException::class);
    $status->change($data['root']->id, $data['order'], 'enable',
        'mvp04:'.$data['order'].':'.str_repeat('b', 32));
    expect($status->status($data['root']->id, $data['order']))->toBe('active');
    expect(DB::table('provisioning_operations')->whereIn('kind', ['disable', 'enable'])
        ->where('state', 'completed')->count())->toBe(2);
    Http::assertSent(static fn (Request $req): bool => $req->method() === 'PATCH'
        && $req->url() === 'https://remna.test/api/users'
        && (int) $req['id'] === 52 && count($req->data()) === 2
        && $req['status'] === 'DISABLED');
    Http::assertSent(static fn (Request $req): bool => $req->method() === 'PATCH'
        && $req['status'] === 'ACTIVE');
});

it('blocks forged completed orders without a real local owner linkage before GET', function (): void {
    $data = sb05Order();
    $status = app(ManageFulfilledSubscriptionStatus::class);
    config()->set('services.remnawave.writes_enabled', true);
    Http::fake();

    expect(fn () => $status->status($data['root']->id, $data['order']))
        ->toThrow(ValidationException::class);
    DB::table('sales_orders')->where('id', $data['order'])->update(['status' => 'fulfilled']);
    DB::table('sales_fulfillment_outbox')->where('sales_order_id', $data['order'])
        ->update(['state' => 'completed']);
    expect(fn () => $status->status($data['root']->id, $data['order']))
        ->toThrow(ValidationException::class);
    Http::assertNothingSent();
});

it('reconciles uncertain status updates with GET only and never replays PATCH', function (): void {
    $data = sb05Order();
    config()->set('services.remnawave.writes_enabled', true);
    $expiry = '';
    $bytes = 0;
    $remoteStatus = 'ACTIVE';
    Http::fake(static function (Request $req) use ($data, &$expiry, &$bytes, &$remoteStatus) {
        if ($req->method() === 'POST') {
            $expiry = (string) $req['expireAt'];
            $bytes = (int) $req['trafficLimitBytes'];
        }
        if ($req->method() === 'PATCH') {
            return Http::response('', 503);
        }

        return Http::response(['response' => [
            ...sb05Remote($data['order'], $expiry, $bytes),
            'status' => $remoteStatus,
        ]], $req->method() === 'POST' ? 201 : 200);
    });
    app(FulfillPaidPlanOrder::class)->handle($data['order']);

    $status = app(ManageFulfilledSubscriptionStatus::class);
    expect(fn () => $status->change($data['root']->id, $data['order'], 'disable',
        'mvp04:'.$data['order'].':'.str_repeat('c', 32)))->toThrow(RuntimeException::class);
    expect($status->status($data['root']->id, $data['order']))->toBe('review')
        ->and(DB::table('provisioning_operations')->where('kind', 'disable')->value('state'))->toBe('needs_review');
    Http::assertSentCount(3);

    config()->set('services.remnawave.writes_enabled', false);
    $remoteStatus = 'DISABLED';
    $status->reconcile($data['root']->id, $data['order']);
    expect(DB::table('provisioning_operations')->where('kind', 'disable')->value('state'))->toBe('completed');
    Http::assertSentCount(4);
    Http::assertSent(static fn (Request $req): bool => $req->method() === 'GET');
});

it('keeps private status callbacks read-only when provider writes are disabled', function (): void {
    $data = sb05Order();
    config()->set('services.remnawave.writes_enabled', true);
    sb05FakeCreate($data['order']);
    app(FulfillPaidPlanOrder::class)->handle($data['order']);
    config()->set('services.remnawave.writes_enabled', false);
    Http::fake();
    Queue::fake();

    $bot = Nutgram::fake();
    require base_path('app/Interfaces/Telegram/routes/admin.php');
    $bot->setCommonUser(TelegramUser::make(975001, false, 'Root'));
    $bot->setCommonChat(Chat::make(975001, ChatType::PRIVATE));

    $bot->hearCallbackQueryData('full:service:view:'.$data['order'])->reply()
        ->assertCalled('answerCallbackQuery')
        ->assertCalled('editMessageText');
    $bot->hearCallbackQueryData('full:service:prepare:'.$data['order'].':disable')->reply()
        ->assertCalled('editMessageText');
    $bot->hearCallbackQueryData('full:service:check:'.$data['order'])->reply()
        ->assertCalled('editMessageText');
    Queue::assertNothingPushed();
    Http::assertSentCount(1);

    $job = new ChangeFulfilledSubscriptionStatusJob($data['order'], $data['root']->id, 'disable',
        'mvp04:'.$data['order'].':'.str_repeat('d', 32));
    expect($job->tries)->toBe(1)
        ->and($job->uniqueId())->toBe('parsa:subscription-status:'.$data['order'])
        ->and($job->connection)->toBe('database');
});

it('rechecks queued Admin fulfillment trust and refuses revoked or legacy rootless jobs', function (): void {
    $data = sb05Order();
    config()->set('sales.auto_fulfillment_enabled', true);
    config()->set('services.remnawave.writes_enabled', true);
    Http::fake();
    $job = new FulfillPaidPlanOrderJob($data['order'], false, $data['root']->id);
    $legacy = new FulfillPaidPlanOrderJob($data['order']);

    // The one-time Telegram confirmation happened before this role revocation.
    $data['root']->syncRoles(['member']);
    $job->handle(app(FulfillPaidPlanOrder::class), app(AssertCatalogManagementAccess::class));
    $legacy->handle(app(FulfillPaidPlanOrder::class), app(AssertCatalogManagementAccess::class));

    expect(DB::table('sales_fulfillment_outbox')->where('sales_order_id', $data['order'])->value('state'))->toBe('pending')
        ->and(DB::table('provisioning_subscriptions')->count())->toBe(0);
    Http::assertNothingSent();
});

it('exposes a reserved status update for read-only recovery after worker interruption', function (): void {
    $data = sb05Order();
    config()->set('services.remnawave.writes_enabled', true);
    sb05FakeCreate($data['order']);
    app(FulfillPaidPlanOrder::class)->handle($data['order']);

    $reference = 'sales-order:'.$data['order'];
    $key = 'mvp04:'.$data['order'].':'.str_repeat('e', 32);
    $sub = DB::table('provisioning_subscriptions')->where('reference', $reference)->first();
    $createPayload = json_decode((string) DB::table('provisioning_operations')
        ->where('kind', 'create')->value('expected_payload'), true, 512, JSON_THROW_ON_ERROR);

    // Simulate a crash after the durable reservation, before marking the PATCH result.
    DB::table('provisioning_subscriptions')->where('id', $sub->id)->update([
        'state' => 'reserved', 'last_operation_key' => $key,
    ]);
    DB::table('provisioning_operations')->insert([
        'subscription_id' => $sub->id,
        'idempotency_key' => $key,
        'kind' => 'disable',
        'payload_hash' => hash('sha256', json_encode([$reference, 'disable', ['status' => 'DISABLED']], JSON_THROW_ON_ERROR)),
        'expected_payload' => json_encode(['status' => 'DISABLED'], JSON_THROW_ON_ERROR),
        'state' => 'reserved',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    config()->set('services.remnawave.writes_enabled', false);
    $remote = [
        ...sb05Remote($data['order'], $createPayload['expireAt'], $createPayload['trafficLimitBytes']),
        'status' => 'DISABLED',
    ];
    Http::fake(['*' => Http::response(['response' => $remote], 200)]);

    $statuses = app(ManageFulfilledSubscriptionStatus::class);
    expect($statuses->status($data['root']->id, $data['order']))->toBe('review');
    $statuses->authorizeReconcile($data['root']->id, $data['order']);
    expect(fn () => $statuses->authorizeChange($data['root']->id, $data['order'], 'enable'))
        ->toThrow(ValidationException::class);
    expect(fn () => $statuses->status($data['buyer']->id, $data['order']))
        ->toThrow(AuthorizationException::class);

    $statuses->reconcile($data['root']->id, $data['order']);
    expect(DB::table('provisioning_subscriptions')->where('id', $sub->id)->value('state'))->toBe('active')
        ->and(DB::table('provisioning_operations')->where('idempotency_key', $key)->value('state'))->toBe('completed')
        ->and($statuses->status($data['root']->id, $data['order']))->toBe('disabled');
    Http::assertSent(static fn (Request $req): bool => $req->method() === 'GET');
    Http::assertNotSent(static fn (Request $req): bool => $req->method() === 'PATCH');
});

it('queues automatic fulfillment after a committed root review only when all gates are enabled', function (): void {
    $data = sb05Order(pay: false);
    config()->set('sales.manual_bank_review_enabled', true);
    config()->set('sales.auto_fulfillment_enabled', true);
    config()->set('services.remnawave.writes_enabled', true);
    Queue::fake();
    $claim = app(ManualBankPayments::class)->submit(
        SubscriptionViewer::telegram(975099), $data['order'],
        'uxr03-file-123', 'uxr03-unique-123', 700, 'sales',
    );
    app(ManualBankPayments::class)->review($data['root']->id, $claim, true, 'UXR03BANK777', sb05VerifiedRials($claim));

    Queue::assertPushed(FulfillPaidPlanOrderJob::class,
        static fn (FulfillPaidPlanOrderJob $job): bool => $job->orderId === $data['order']
            && $job->actorId === $data['root']->id && ! $job->reconcile);
    expect(DB::table('sales_fulfillment_outbox')->value('state'))->toBe('pending');
    expect(DB::table('provisioning_subscriptions')->count())->toBe(0);
    Http::assertNothingSent();
});

it('recovers an approved pending bank order using the same guarded queue and no provider call in scheduler', function (): void {
    $data = sb05Order();
    Queue::fake();
    config()->set('sales.auto_fulfillment_enabled', true);
    config()->set('services.remnawave.writes_enabled', true);
    config()->set('queue.default', 'redis');

    $this->artisan('sales:fulfillment:dispatch')->assertSuccessful();

    Queue::assertPushed(FulfillPaidPlanOrderJob::class,
        static fn (FulfillPaidPlanOrderJob $job): bool => $job->orderId === $data['order']
            && $job->actorId === $data['root']->id && $job->connection === 'redis');
    Http::assertNothingSent();
});

it('recovers an untouched delegated bank approval exactly once without posting money again', function (): void {
    Queue::fake();
    $data = sb05DelegatedBankOrder();
    $orderId = $data['order'];
    $journals = DB::table('billing_journals')->orderBy('id')->get()->all();
    $postings = DB::table('billing_postings')->orderBy('id')->get()->all();
    Queue::assertNotPushed(FulfillPaidPlanOrderJob::class);

    $this->artisan('sales:fulfillment:dispatch')->assertSuccessful();
    $job = Queue::pushed(FulfillPaidPlanOrderJob::class)->sole();
    expect($job->orderId)->toBe($orderId)
        ->and($job->actorId)->toBe(FulfillPaidPlanOrderJob::VERIFIED_BANK_REVIEW);
    Http::assertNothingSent();

    sb05FakeCreate($orderId);
    app()->call([$job, 'handle']);
    app(UniqueLock::class)->release($job);
    app()->call([$job, 'handle']);
    Queue::fake();
    $this->artisan('sales:fulfillment:dispatch')->assertSuccessful();
    Queue::assertNotPushed(FulfillPaidPlanOrderJob::class);
    expect(DB::table('sales_orders')->where('id', $orderId)->value('status'))->toBe('fulfilled')
        ->and(DB::table('provisioning_order_links')->where('sales_order_id', $orderId)->count())->toBe(1)
        ->and(DB::table('sales_bank_settlements')->where('sales_order_id', $orderId)->count())->toBe(1)
        ->and(DB::table('billing_journals')->orderBy('id')->get()->all())->toEqual($journals)
        ->and(DB::table('billing_postings')->orderBy('id')->get()->all())->toEqual($postings);
    Http::assertSentCount(1);
});

it('keeps a delegated bank order pending when its review authority or settlement proof no longer holds', function (string $change): void {
    Queue::fake();
    $data = sb05DelegatedBankOrder();
    $this->artisan('sales:fulfillment:dispatch')->assertSuccessful();
    $job = Queue::pushed(FulfillPaidPlanOrderJob::class)->sole();

    match ($change) {
        'permission' => $data['reviewer']->revokePermissionTo('purchases.review'),
        'binding' => $data['reviewer']->telegramAccount()->delete(),
        'verifier' => DB::table('sales_bank_settlements')->where('sales_order_id', $data['order'])
            ->update(['verified_by' => DB::table('sales_orders')->where('id', $data['order'])->value('buyer_user_id')]),
        'amount' => DB::table('billing_postings')->where('account_code', 'order_liability')->update(['amount_rials' => 1]),
    };
    app()->call([$job, 'handle']);
    expect(DB::table('sales_fulfillment_outbox')->where('sales_order_id', $data['order'])->value('attempts'))->toBe(0)
        ->and(DB::table('sales_orders')->where('id', $data['order'])->value('status'))->toBe('paid')
        ->and(DB::table('provisioning_operations')->count())->toBe(0);
    if ($change !== 'amount') {
        app(UniqueLock::class)->release($job);
        Queue::fake();
        $this->artisan('sales:fulfillment:dispatch')->assertSuccessful();
        Queue::assertNotPushed(FulfillPaidPlanOrderJob::class);
    }
    Http::assertNothingSent();
})->with(['permission', 'binding', 'verifier', 'amount']);

it('recovers a lost wallet enqueue without another debit or duplicate provider create', function (): void {
    $data = sb05WalletOrder();
    // Discard the post-commit queue fake to model loss before enqueue. Durable
    // payment + intent remain; recovery must not charge or impersonate a root.
    Queue::fake();
    config()->set('queue.default', 'redis');
    // The enqueue failure may leave a unique lock until its 180s TTL expires.
    app(UniqueLock::class)->release(new FulfillPaidPlanOrderJob($data['order']));
    $postings = DB::table('billing_postings')->count();
    $this->artisan('sales:fulfillment:dispatch')->assertSuccessful();
    Queue::assertPushed(FulfillPaidPlanOrderJob::class, 1);
    Queue::assertPushed(FulfillPaidPlanOrderJob::class,
        static fn (FulfillPaidPlanOrderJob $job): bool => $job->orderId === $data['order']
            && $job->actorId === 0 && ! $job->reconcile && $job->connection === 'redis');
    Http::assertNothingSent();

    sb05FakeCreate($data['order']);
    $job = new FulfillPaidPlanOrderJob($data['order']);
    $job->handle(app(FulfillPaidPlanOrder::class), app(AssertCatalogManagementAccess::class));
    // A legacy database job may still arrive after the Redis worker succeeds.
    $job->onConnection('database');
    $job->handle(app(FulfillPaidPlanOrder::class), app(AssertCatalogManagementAccess::class));
    Queue::fake();
    $this->artisan('sales:fulfillment:dispatch')->assertSuccessful();
    Queue::assertNotPushed(FulfillPaidPlanOrderJob::class);
    expect(DB::table('billing_postings')->count())->toBe($postings)
        ->and(app(ViewWallet::class)->handle($data['buyer']->id)->balanceRials)->toBe(500_000)
        ->and(DB::table('provisioning_order_links')->count())->toBe(1);
    Http::assertSentCount(1);
});

it('does not recover wallet intents that are unsafe or ineligible', function (string $case): void {
    $data = sb05WalletOrder();
    Queue::fake();
    match ($case) {
        'auto-off' => config()->set('sales.auto_fulfillment_enabled', false),
        'writes-off' => config()->set('services.remnawave.writes_enabled', false),
        'squads-off' => config()->set('services.remnawave.squad_bindings_live_verified', false),
        'unpaid' => DB::table('sales_orders')->where('id', $data['order'])->update(['status' => 'pending_payment']),
        'legacy' => DB::table('sales_order_settlements')->update(['method' => 'reseller_wallet']),
        'amount' => DB::table('sales_order_settlements')->update(['amount_rials' => 1]),
        'ledger' => DB::table('billing_postings')->where('account_code', 'order_liability')->update(['amount_rials' => 1]),
        'attempted' => DB::table('sales_fulfillment_outbox')->update(['attempts' => 1]),
        'event-key' => DB::table('sales_fulfillment_outbox')->update(['event_key' => 'forged-event']),
        default => DB::table('sales_fulfillment_outbox')->update(['state' => $case]),
    };
    $this->artisan('sales:fulfillment:dispatch')->assertSuccessful();
    Queue::assertNotPushed(FulfillPaidPlanOrderJob::class);
    Http::assertNothingSent();
})->with(['auto-off', 'writes-off', 'squads-off', 'unpaid', 'legacy', 'amount', 'ledger', 'attempted', 'event-key', 'processing', 'needs_review', 'completed']);

it('reaches later eligible recovery orders past a full rejected batch while retaining the per-payment limit', function (string $payment, string $blocked): void {
    $data = sb05Order(pay: false);
    config()->set('sales.manual_bank_review_enabled', true);
    config()->set('sales.wallet_settlement_enabled', true);
    config()->set('sales.auto_fulfillment_enabled', true);
    config()->set('services.remnawave.writes_enabled', true);
    config()->set('telegram_notifications.enabled', true);
    config()->set('telegram.sales.enabled', true);
    config()->set('telegram.sales.token', '54321:sales_test');
    config()->set('nutgram.token', '12345:admin_test');
    Queue::fake();
    if ($payment === 'wallet') {
        config()->set('billing.topups_enabled', true);
        $topup = app(RequestTopup::class)->handle($data['buyer']->id, 43_000_000, 'recovery-batch-topup');
        app(SubmitTopupPhoto::class)->handle($data['buyer']->id, $topup, 975099, 'batch-photo', 'batch-unique', 9300);
        app(ReviewTopup::class)->handle($data['root']->id, $topup, true, 'BATCHWALLET100', (int) DB::table('billing_topups')->where('id', $topup)->value('amount_rials'));
    }
    $quote = app(CalculatePlanQuote::class)->handle($data['buyer']->id, $data['plan'], 30, 20);
    $orders = [];
    for ($i = 0; $i < 42; $i++) {
        $id = $i === 0 ? $data['order'] : app(CreatePendingPlanOrder::class)
            ->handle($data['buyer']->id, $quote, bin2hex(random_bytes(16)))->id;
        if ($payment === 'wallet') {
            app(SettleWalletOrder::class)->handle(SubscriptionViewer::telegram(975099), $id);
        } else {
            $claim = app(ManualBankPayments::class)->submit(SubscriptionViewer::telegram(975099), $id,
                'batch-receipt-'.$id, 'batch-unique-'.$id, 9400 + $id, 'sales');
            app(ManualBankPayments::class)->review($data['root']->id, $claim, true, 'BATCHBANK'.$id, sb05VerifiedRials($claim));
        }
        $orders[] = $id;
        app(UniqueLock::class)->release(new FulfillPaidPlanOrderJob($id));
        if ($i >= 21) {
            continue;
        }
        if ($blocked === 'event-key') {
            DB::table('sales_fulfillment_outbox')->where('sales_order_id', $id)->update(['event_key' => 'invalid-event:'.$id]);
        } elseif ($blocked === 'ledger') {
            $journal = DB::table('sales_order_settlements')->where('sales_order_id', $id)->value('billing_journal_id');
            DB::table('billing_postings')->where('journal_id', $journal)->where('account_code', 'order_liability')
                ->update(['amount_rials' => 1]);
        } else {
            // A separate source per paused renewal models a real old backlog.
            $source = $blocked === 'renewal-off' ? app(CreatePendingPlanOrder::class)
                ->handle($data['buyer']->id, $quote, bin2hex(random_bytes(16)))->id : $id;
            if ($blocked === 'renewal-off') {
                DB::table('sales_orders')->where('id', $source)->update(['status' => 'fulfilled']);
            }
            $subscription = DB::table('provisioning_subscriptions')->insertGetId([
                'reference' => 'sales-order:'.$source,
                'remote_username' => 'sk_'.substr(hash('sha256', 'sales-order:'.$source), 0, 24),
                'remote_user_id' => 1000 + $source, 'state' => 'active',
                'last_operation_key' => 'sales-order:'.$source.':create',
                'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($blocked === 'renewal-off') {
                DB::table('provisioning_order_links')->insert([
                    'sales_order_id' => $source, 'provisioning_subscription_id' => $subscription, 'created_at' => now(),
                ]);
                DB::table('sales_renewal_orders')->insert([
                    'sales_order_id' => $id, 'source_order_id' => $source,
                    'provisioning_subscription_id' => $subscription, 'created_at' => now(), 'updated_at' => now(),
                ]);
                DB::table('sales_fulfillment_outbox')->where('sales_order_id', $id)->update(['event_key' => 'sales-order:'.$id.':renew']);
            }
        }
    }
    config()->set('sales.renewal_enabled', false);
    $intents = DB::table('sales_fulfillment_outbox')->orderBy('id')->get()->all();
    $journals = DB::table('billing_journals')->orderBy('id')->get()->all();
    $postings = DB::table('billing_postings')->orderBy('id')->get()->all();
    Queue::fake();

    $this->artisan('sales:fulfillment:dispatch')->assertSuccessful();
    $expected = array_slice($orders, 21, 20);
    Queue::assertPushed(FulfillPaidPlanOrderJob::class, 20);
    expect(Queue::pushed(FulfillPaidPlanOrderJob::class)->map(static fn (FulfillPaidPlanOrderJob $job): int => $job->orderId)->all())
        ->toBe($expected);
    Queue::assertPushed(FulfillPaidPlanOrderJob::class,
        static fn (FulfillPaidPlanOrderJob $job): bool => $job->actorId === ($payment === 'wallet' ? 0 : $data['root']->id) && ! $job->reconcile);
    expect(DB::table('sales_fulfillment_outbox')->orderBy('id')->get()->all())->toEqual($intents);

    // Completed workers leave the final eligible order recoverable next tick.
    DB::table('sales_fulfillment_outbox')->whereIn('sales_order_id', $expected)->update(['state' => 'completed']);
    Queue::fake();
    $this->artisan('sales:fulfillment:dispatch')->assertSuccessful();
    Queue::assertPushed(FulfillPaidPlanOrderJob::class, 1);
    Queue::assertPushed(FulfillPaidPlanOrderJob::class,
        static fn (FulfillPaidPlanOrderJob $job): bool => $job->orderId === $orders[41]);
    expect(DB::table('billing_journals')->orderBy('id')->get()->all())->toEqual($journals)
        ->and(DB::table('billing_postings')->orderBy('id')->get()->all())->toEqual($postings)
        ->and(DB::table('provisioning_operations')->count())->toBe(0);
    Http::assertNothingSent();
})->with([
    ['bank', 'renewal-off'], ['wallet', 'renewal-off'],
    ['bank', 'event-key'], ['wallet', 'event-key'],
    ['bank', 'local-reference'], ['wallet', 'local-reference'],
    ['wallet', 'ledger'],
]);

it('never redispatches a reserved uncertain create even if its intent is incorrectly reset to pending', function (): void {
    $data = sb05Order();
    config()->set('services.remnawave.writes_enabled', true);
    config()->set('sales.auto_fulfillment_enabled', true);
    Http::fake(['https://remna.test/api/users' => Http::response('unavailable', 503)]);
    expect(fn () => app(FulfillPaidPlanOrder::class)->handle($data['order']))->toThrow(RuntimeException::class);
    DB::table('sales_fulfillment_outbox')->update(['state' => 'pending', 'attempts' => 0]);
    Queue::fake();
    $this->artisan('sales:fulfillment:dispatch')->assertSuccessful();
    Queue::assertNotPushed(FulfillPaidPlanOrderJob::class);
    Http::assertSentCount(1);
});

it('rechecks bank reviewer authorization on the recovery worker', function (): void {
    $data = sb05Order();
    config()->set('services.remnawave.writes_enabled', true);
    config()->set('sales.auto_fulfillment_enabled', true);
    Queue::fake();
    $this->artisan('sales:fulfillment:dispatch')->assertSuccessful();
    Queue::assertPushed(FulfillPaidPlanOrderJob::class, 1);
    $data['root']->syncRoles(['admin']);
    (new FulfillPaidPlanOrderJob($data['order'], false, $data['root']->id))
        ->handle(app(FulfillPaidPlanOrder::class), app(AssertCatalogManagementAccess::class));
    expect(DB::table('sales_fulfillment_outbox')->value('state'))->toBe('pending');
    Http::assertNothingSent();
});

it('emits one durable Sales activation notice only after verified RW completion and linked ownership', function (): void {
    config()->set('sales.subscription_page_host', 'sub.example.test');
    $data = sb05Order();
    config()->set('telegram_notifications.enabled', true);
    config()->set('telegram.sales.enabled', true);
    config()->set('telegram.sales.token', '54321:sales_test');
    config()->set('nutgram.token', '12345:admin_test');
    config()->set('services.remnawave.writes_enabled', true);
    DB::table('telegram_bot_contacts')->insert([
        'user_id' => $data['buyer']->id, 'bot_key' => 'sales', 'chat_id' => 975099,
        'delivery_status' => 'reachable', 'last_seen_at' => now(),
        'created_at' => now(), 'updated_at' => now(),
    ]);
    Queue::fake();
    sb05FakeCreate($data['order']);

    expect(app(FulfillPaidPlanOrder::class)->handle($data['order']))->toBe(52);
    $delivery = DB::table('telegram_notification_deliveries')
        ->where('event_type', 'SubscriptionActivated')->first();

    expect($delivery)->not->toBeNull()
        ->and($delivery->state)->toBe('pending')
        ->and($delivery->bot_key)->toBe('sales')
        ->and((int) $delivery->recipient_user_id)->toBe($data['buyer']->id)
        ->and((int) $delivery->order_id)->toBe($data['order']);
    expect(DB::table('telegram_notification_deliveries')->where('event_type', 'SubscriptionActivated')->count())->toBe(1);

    Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true])]);
    app(DispatchTelegramNotification::class, ['deliveryId' => $delivery->id])
        ->handle(app(TelegramNotificationSender::class));

    expect(DB::table('telegram_notification_deliveries')->where('id', $delivery->id)->value('state'))->toBe('sent');
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '54321:sales_test/sendMessage')
        && str_contains((string) ($request['reply_markup'] ?? ''), 'sales:subs:link:'.$data['order'].':0')
        && str_contains((string) ($request['reply_markup'] ?? ''), 'sales:subs:page:'.$data['order'].':0')
        && str_contains((string) ($request['reply_markup'] ?? ''), 'sales:help:apps')
        && str_contains((string) ($request['text'] ?? ''), 'راهنمای نصب')
        && ! str_contains((string) ($request['reply_markup'] ?? ''), 'sub.example.test'));
    expect(fn () => app(FulfillPaidPlanOrder::class)->handle($data['order']))->toThrow(RuntimeException::class);
    expect(DB::table('telegram_notification_deliveries')->where('event_type', 'SubscriptionActivated')->count())->toBe(1);
});

it('does not notify activation when provider CREATE is uncertain', function (): void {
    $data = sb05Order();
    config()->set('telegram_notifications.enabled', true);
    config()->set('telegram.sales.enabled', true);
    config()->set('services.remnawave.writes_enabled', true);
    DB::table('telegram_bot_contacts')->insert([
        'user_id' => $data['buyer']->id, 'bot_key' => 'sales', 'chat_id' => 975099,
        'delivery_status' => 'reachable', 'last_seen_at' => now(),
        'created_at' => now(), 'updated_at' => now(),
    ]);
    Queue::fake();
    Http::fake(['https://remna.test/api/users' => Http::response(['message' => 'provider unavailable'], 503)]);

    expect(fn () => app(FulfillPaidPlanOrder::class)->handle($data['order']))->toThrow(RuntimeException::class);
    expect(DB::table('sales_fulfillment_outbox')->value('state'))->toBe('needs_review')
        ->and(DB::table('telegram_notification_deliveries')->where('event_type', 'SubscriptionActivated')->count())->toBe(0);
});

it('captures a referral only after verified bank or wallet activation and defers credit to its worker', function (string $payment): void {
    Queue::fake();
    config()->set('referral', [
        'rewards_enabled' => true, 'reward_tomans' => 30000, 'max_rewards_per_referrer' => 7,
        'rewards_start_at' => now()->subDay()->utc()->format('Y-m-d\TH:i:s\Z'),
    ]);
    $data = $payment === 'wallet' ? sb05WalletOrder() : sb05Order();
    $referrer = ReferralRewardFixture::member();
    DB::table('referrals')->insert([
        'referrer_user_id' => $referrer->id, 'invited_user_id' => $data['buyer']->id, 'created_at' => now(),
    ]);
    $action = app(GrantReferralReward::class);
    expect($action->handle($data['order']))->toBeNull();
    config()->set('services.remnawave.writes_enabled', true);
    sb05FakeCreate($data['order']);
    app(FulfillPaidPlanOrder::class)->handle($data['order']);
    expect(DB::table('referral_rewards')->count())->toBe(0)
        ->and(DB::table('sales_fulfillment_outbox')->where('sales_order_id', $data['order'])->value('referral_state'))->toBe('pending');
    app(ReferralRewardOutbox::class)->process($data['order']);
    expect(app(ViewWallet::class)->handle($referrer->id)->balanceRials)->toBe(300000);
    Http::assertSentCount(1);
})->with(['bank', 'wallet']);

it('keeps successful provider fulfillment completed when referral enqueue is unavailable', function (): void {
    config()->set('referral', [
        'rewards_enabled' => true, 'reward_tomans' => 30000, 'max_rewards_per_referrer' => 7,
        'rewards_start_at' => now()->subDay()->utc()->format('Y-m-d\TH:i:s\Z'),
    ]);
    $data = sb05Order();
    config()->set('services.remnawave.writes_enabled', true);
    sb05FakeCreate($data['order']);
    Queue::shouldReceive('connection')->once()->andThrow(new RuntimeException('fixture transport unavailable'));
    expect(app(FulfillPaidPlanOrder::class)->handle($data['order']))->toBe(52);
    expect(DB::table('sales_orders')->where('id', $data['order'])->value('status'))->toBe('fulfilled')
        ->and(DB::table('sales_fulfillment_outbox')->where('sales_order_id', $data['order'])->value('state'))->toBe('completed')
        ->and(DB::table('sales_fulfillment_outbox')->where('sales_order_id', $data['order'])->value('referral_state'))->toBe('pending');
    Http::assertSentCount(1);
});

it('captures a single referral intent on GET reconciliation without another CREATE', function (): void {
    Queue::fake();
    config()->set('referral', [
        'rewards_enabled' => true, 'reward_tomans' => 30000, 'max_rewards_per_referrer' => 7,
        'rewards_start_at' => now()->subDay()->utc()->format('Y-m-d\TH:i:s\Z'),
    ]);
    $data = sb05Order();
    $referrer = ReferralRewardFixture::member();
    DB::table('referrals')->insert([
        'referrer_user_id' => $referrer->id, 'invited_user_id' => $data['buyer']->id, 'created_at' => now(),
    ]);
    config()->set('services.remnawave.writes_enabled', true);
    Http::fake(['https://remna.test/api/users' => Http::response('', 503)]);
    $action = app(FulfillPaidPlanOrder::class);
    expect(fn () => $action->handle($data['order']))->toThrow(RuntimeException::class);
    expect(DB::table('sales_fulfillment_outbox')->value('referral_state'))->toBeNull();
    $expected = json_decode(DB::table('provisioning_operations')->value('expected_payload'), true);
    config()->set('services.remnawave.writes_enabled', false);
    Http::fake(['https://remna.test/api/users/by-username/*' => Http::response([
        'response' => sb05Remote($data['order'], $expected['expireAt'], $expected['trafficLimitBytes']),
    ])]);
    $action->reconcile($data['order']);
    $outbox = app(ReferralRewardOutbox::class);
    $outbox->process($data['order']);
    $outbox->process($data['order']);
    expect(DB::table('referral_rewards')->count())->toBe(1)
        ->and(DB::table('sales_fulfillment_outbox')->value('referral_state'))->toBe('credited');
    Http::assertSentCount(1);
    Http::assertSent(static fn (Request $request): bool => $request->method() === 'GET');
});

it('does not fail paid fulfillment because referral configuration is invalid', function (): void {
    config()->set('referral.rewards_enabled', true);
    config()->set('referral.reward_tomans', 'invalid');
    $data = sb05Order();
    config()->set('services.remnawave.writes_enabled', true);
    sb05FakeCreate($data['order']);
    expect(app(FulfillPaidPlanOrder::class)->handle($data['order']))->toBe(52);
    expect(DB::table('sales_fulfillment_outbox')->value('state'))->toBe('completed')
        ->and(DB::table('sales_fulfillment_outbox')->value('referral_state'))->toBe('suppressed')
        ->and(DB::table('referral_rewards')->count())->toBe(0);
    Http::assertSentCount(1);
});

it('keeps old paid review cases reachable across pages and flags only genuinely overdue activation', function (): void {
    $data = sb05Order();
    $reader = app(ReviewPaidFulfillment::class);
    $orderTemplate = (array) DB::table('sales_orders')->where('id', $data['order'])->first();
    $intentTemplate = (array) DB::table('sales_fulfillment_outbox')
        ->where('sales_order_id', $data['order'])->first();
    $oldest = null;

    for ($i = 1; $i <= 22; $i++) {
        $order = $orderTemplate;
        unset($order['id']);
        $order['idempotency_key'] = 'denaban-review-order-'.$i;
        $orderId = DB::table('sales_orders')->insertGetId($order);
        $intent = $intentTemplate;
        unset($intent['id']);
        $intent['sales_order_id'] = $orderId;
        $intent['event_key'] = 'denaban-review-event-'.$i;
        $intent['state'] = 'needs_review';
        DB::table('sales_fulfillment_outbox')->insert($intent);
        $oldest ??= $orderId;
    }

    $staleOrder = $orderTemplate;
    unset($staleOrder['id']);
    $staleOrder['idempotency_key'] = 'denaban-overdue-paid';
    $staleOrderId = DB::table('sales_orders')->insertGetId($staleOrder);
    $staleIntent = $intentTemplate;
    unset($staleIntent['id']);
    $staleIntent['sales_order_id'] = $staleOrderId;
    $staleIntent['event_key'] = 'denaban-overdue-event';
    $staleIntent['state'] = 'pending';
    $staleIntent['created_at'] = now()->subMinutes(20);
    DB::table('sales_fulfillment_outbox')->insert($staleIntent);

    $processingOrder = $orderTemplate;
    unset($processingOrder['id']);
    $processingOrder['idempotency_key'] = 'denaban-processing-paid';
    $processingOrderId = DB::table('sales_orders')->insertGetId($processingOrder);
    $processingIntent = $intentTemplate;
    unset($processingIntent['id']);
    $processingIntent['sales_order_id'] = $processingOrderId;
    $processingIntent['event_key'] = 'denaban-processing-event';
    $processingIntent['state'] = 'processing';
    $processingIntent['created_at'] = now()->subMinutes(30);
    $processingIntent['updated_at'] = now()->subMinutes(20);
    DB::table('sales_fulfillment_outbox')->insert($processingIntent);

    // An old but not yet paid order must never be called overdue.
    $unpaidOrder = $orderTemplate;
    unset($unpaidOrder['id']);
    $unpaidOrder['idempotency_key'] = 'denaban-unpaid-order';
    $unpaidOrder['status'] = 'pending_payment';
    $unpaidId = DB::table('sales_orders')->insertGetId($unpaidOrder);
    $unpaidIntent = $intentTemplate;
    unset($unpaidIntent['id']);
    $unpaidIntent['sales_order_id'] = $unpaidId;
    $unpaidIntent['event_key'] = 'denaban-unpaid-event';
    $unpaidIntent['state'] = 'pending';
    $unpaidIntent['created_at'] = now()->subMinutes(30);
    DB::table('sales_fulfillment_outbox')->insert($unpaidIntent);

    // Active processing does not become overdue merely because its creation was old.
    $freshOrder = $orderTemplate;
    unset($freshOrder['id']);
    $freshOrder['idempotency_key'] = 'denaban-fresh-processing';
    $freshId = DB::table('sales_orders')->insertGetId($freshOrder);
    $freshIntent = $intentTemplate;
    unset($freshIntent['id']);
    $freshIntent['sales_order_id'] = $freshId;
    $freshIntent['event_key'] = 'denaban-fresh-event';
    $freshIntent['state'] = 'processing';
    $freshIntent['created_at'] = now()->subMinutes(30);
    $freshIntent['updated_at'] = now();
    DB::table('sales_fulfillment_outbox')->insert($freshIntent);

    $counts = $reader->attentionCounts($data['root']->id);
    expect($counts)->toBe(['review' => 22, 'overdue' => 2]);

    $first = $reader->attention($data['root']->id, '1');
    $last = $reader->attention($data['root']->id, '2');
    expect($first['total'])->toBe(24)
        ->and($first['pages'])->toBe(2)
        ->and($first['items'])->toHaveCount(20)
        ->and($first['items'][0]->id)->toBe($oldest)
        ->and($last['items'])->toHaveCount(4)
        ->and($last['items'][2]->id)->toBe($staleOrderId)
        ->and($last['items'][3]->id)->toBe($processingOrderId);

    $guest = User::factory()->create();
    expect(fn () => $reader->attention($guest->id, '1'))->toThrow(AuthorizationException::class)
        ->and(fn () => $reader->attention($data['root']->id, '0'))->toThrow(ValidationException::class)
        ->and(fn () => $reader->attention($data['root']->id, '1001'))->toThrow(ValidationException::class);

    Http::fake(['https://remna.test/*' => Http::response([], 503)]);
    $bot = Nutgram::fake();
    require base_path('app/Interfaces/Telegram/routes/admin.php');
    $bot->setCommonUser(TelegramUser::make(975001, false, 'Root'));
    $bot->setCommonChat(Chat::make(975001, ChatType::PRIVATE));
    $bot->hearCallbackQueryData('full:attention:2')->reply()
        ->assertRaw(static function (NutgramRequest $request) use ($staleOrderId): bool {
            $payload = sb05TelegramPayload($request);
            $html = sb05TelegramRich($payload);
            $buttons = json_encode($payload['reply_markup'] ?? null, JSON_THROW_ON_ERROR);

            return str_contains($html, '<h2>⚠️ پیگیری فعال‌سازی‌ها</h2>')
                && str_contains($html, '<table bordered striped compact>')
                && str_contains($html, 'صفحه 2 از 2')
                && str_contains($buttons, 'full:view:'.$staleOrderId)
                && str_contains($buttons, 'full:attention:1')
                && str_contains($buttons, 'full:list');
        }, index: 1);

    $bot->hearCallbackQueryData('denaban:show')->reply()
        ->assertRaw(static function (NutgramRequest $request): bool {
            $payload = sb05TelegramPayload($request);
            $html = sb05TelegramRich($payload);
            $buttons = json_encode($payload['reply_markup'] ?? null, JSON_THROW_ON_ERROR);

            return ! str_contains($html, 'فعال‌سازی‌های معوق')
                && ! str_contains($buttons, 'full:attention:1')
                && str_contains($buttons, 'denaban:health');
        }, index: 1);

    // The compact home moves follow-up to Health without removing the workflow.
    $bot->hearCallbackQueryData('denaban:health')->reply()
        ->assertRaw(static function (NutgramRequest $request): bool {
            $payload = sb05TelegramPayload($request);
            $buttons = json_encode($payload['reply_markup'] ?? null, JSON_THROW_ON_ERROR);

            return str_contains($buttons, 'full:attention:1');
        }, index: 1);

    expect(DB::table('sales_fulfillment_outbox')->count())->toBe(27);
    Http::assertSent(static fn (Request $request): bool => $request->method() === 'GET');
    Http::assertNotSent(static fn (Request $request): bool => $request->method() !== 'GET');
});

/** Simulates a settled, uncertain one-shot CREATE without sending a second POST. */
function sb05RecoveryOrder(): array
{
    $data = sb05Order();
    config()->set('services.remnawave.writes_enabled', true);
    Http::fake(['https://remna.test/api/users' => Http::response(['message' => 'unavailable'], 503)]);
    expect(fn () => app(FulfillPaidPlanOrder::class)->handle($data['order']))
        ->toThrow(RuntimeException::class, 'reconciliation');
    expect(DB::table('sales_fulfillment_outbox')->value('state'))->toBe('needs_review');
    Http::swap(new Factory);
    Http::preventStrayRequests();

    return $data;
}

it('defaults recovery CREATE to OFF even with an uncertain paid order', function (): void {
    $data = sb05RecoveryOrder();
    Http::fake();
    expect(config('services.remnawave.recovery_create_enabled', false))->toBeFalse()
        ->and(fn () => app(RecoverPaidPlanOrder::class)->handle($data['root']->id, $data['order']))
        ->toThrow(RuntimeException::class, 'not enabled');
    Http::assertNothingSent();
    expect(DB::table('provisioning_operations')->count())->toBe(1)
        ->and(DB::table('sales_orders')->value('status'))->toBe('paid');
});

it('accepts a MySQL-reordered CREATE JSON payload without weakening its original reservation hash', function (): void {
    $data = sb05RecoveryOrder();
    config()->set('services.remnawave.recovery_create_enabled', true);
    $key = 'sales-order:'.$data['order'].':create';
    $row = DB::table('provisioning_operations')->where('idempotency_key', $key)->first();
    $payload = json_decode((string) $row->expected_payload, true, 512, JSON_THROW_ON_ERROR);
    $unchangedHash = $row->payload_hash;

    // MySQL JSON columns may reorder object keys; PHP's associative array
    // encoding then differs from the original in-memory insertion order.
    ksort($payload);
    expect(hash('sha256', json_encode(['sales-order:'.$data['order'], 'create', $payload], JSON_THROW_ON_ERROR)))
        ->not->toBe($unchangedHash);
    DB::table('provisioning_operations')->where('idempotency_key', $key)
        ->update(['expected_payload' => json_encode($payload, JSON_THROW_ON_ERROR)]);

    Http::fake();
    $order = app(RecoverPaidPlanOrder::class)->authorize($data['root']->id, $data['order']);

    expect((int) $order->id)->toBe($data['order'])
        ->and(DB::table('provisioning_operations')->where('idempotency_key', $key)->value('payload_hash'))
        ->toBe($unchangedHash);
    Http::assertNothingSent();
});

it('rejects tampered or expanded CREATE JSON despite MySQL key normalization', function (): void {
    $data = sb05RecoveryOrder();
    config()->set('services.remnawave.recovery_create_enabled', true);
    $key = 'sales-order:'.$data['order'].':create';
    $payload = json_decode((string) DB::table('provisioning_operations')
        ->where('idempotency_key', $key)->value('expected_payload'), true, 512, JSON_THROW_ON_ERROR);
    ksort($payload);
    $payload['unsafeAdditionalField'] = true;
    DB::table('provisioning_operations')->where('idempotency_key', $key)
        ->update(['expected_payload' => json_encode($payload, JSON_THROW_ON_ERROR)]);

    Http::fake();
    expect(fn () => app(RecoverPaidPlanOrder::class)->authorize($data['root']->id, $data['order']))
        ->toThrow(RuntimeException::class, 'Original provider intent');
    Http::assertNothingSent();
});

it('performs a fully enumerated double GET before a single separately audited recovery POST', function (): void {
    $data = sb05RecoveryOrder();
    config()->set('services.remnawave.recovery_create_enabled', true);
    $before = DB::table('billing_journals')->count();
    $sentExpiry = null;

    Http::fake(static function (Request $request) use ($data, &$sentExpiry) {
        if ($request->method() === 'GET' && str_contains($request->url(), '/by-username/')) {
            return Http::response(['message' => 'not found'], 404);
        }
        if ($request->method() === 'GET' && parse_url($request->url(), PHP_URL_PATH) === '/api/users') {
            return Http::response(['response' => ['users' => [], 'total' => 0]], 200);
        }
        if ($request->method() === 'POST') {
            $sentExpiry = (string) $request['expireAt'];

            return Http::response(['response' => sb05Remote(
                $data['order'], (string) $request['expireAt'], (int) $request['trafficLimitBytes'],
            )], 201);
        }

        return Http::response(['message' => 'unexpected'], 500);
    });

    $remoteId = app(RecoverPaidPlanOrder::class)->handle($data['root']->id, $data['order']);
    $key = 'sales-order:'.$data['order'].':recovery:create:1';
    $initial = DB::table('provisioning_operations')
        ->where('idempotency_key', 'sales-order:'.$data['order'].':create')->first();
    $recovery = DB::table('provisioning_operations')->where('idempotency_key', $key)->first();

    expect($remoteId)->toBe(52)
        ->and($initial->state)->toBe('needs_review')
        ->and($recovery->state)->toBe('completed')
        ->and($recovery->kind)->toBe('create')
        ->and($recovery->actor_user_id)->toBe($data['root']->id)
        ->and($recovery->reason_code)->toBe('support')
        ->and(DB::table('sales_orders')->value('status'))->toBe('fulfilled')
        ->and(DB::table('sales_fulfillment_outbox')->value('state'))->toBe('completed')
        ->and(DB::table('provisioning_order_links')->count())->toBe(1)
        ->and(DB::table('billing_journals')->count())->toBe($before)
        ->and((new DateTimeImmutable($sentExpiry))->getTimestamp())->toBeGreaterThan(now()->utc()->addDays(29)->getTimestamp());
    Http::assertSentCount(5);
    Http::assertSent(static fn (Request $r): bool => $r->method() === 'POST'
        && (string) $r['username'] === 'sk_'.substr(hash('sha256', 'sales-order:'.$data['order']), 0, 24));
    expect(fn () => app(RecoverPaidPlanOrder::class)->handle($data['root']->id, $data['order']))
        ->toThrow(RuntimeException::class);
    Http::assertSentCount(5);
});

it('refuses provider CREATE when a single GET finds the original username', function (): void {
    $data = sb05RecoveryOrder();
    config()->set('services.remnawave.recovery_create_enabled', true);
    $op = DB::table('provisioning_operations')->first();
    $expected = json_decode($op->expected_payload, true, 512, JSON_THROW_ON_ERROR);
    Http::fake(['https://remna.test/api/users/by-username/*' => Http::response([
        'response' => sb05Remote($data['order'], $expected['expireAt'], $expected['trafficLimitBytes']),
    ], 200)]);

    expect(fn () => app(RecoverPaidPlanOrder::class)->handle($data['root']->id, $data['order']))
        ->toThrow(RuntimeException::class, 'already contains');
    Http::assertSentCount(1);
    Http::assertNotSent(static fn (Request $r): bool => $r->method() === 'POST');
    expect(DB::table('provisioning_operations')->count())->toBe(1);
});

it('fails closed if a provider user appears on the second preflight and never posts', function (): void {
    $data = sb05RecoveryOrder();
    config()->set('services.remnawave.recovery_create_enabled', true);
    $lists = 0;
    Http::fake(static function (Request $r) use ($data, &$lists) {
        if (str_contains($r->url(), '/by-username/')) {
            return Http::response(['message' => 'not found'], 404);
        }
        if ($r->method() === 'GET') {
            $lists++;

            return Http::response(['response' => [
                'users' => $lists === 1 ? [] : [sb05Remote(
                    $data['order'], now()->utc()->addDays(30)->format('Y-m-d\TH:i:s\Z'), 20 * 1073741824,
                )],
                'total' => $lists === 1 ? 0 : 1,
            ]], 200);
        }

        return Http::response(['message' => 'blocked'], 500);
    });

    expect(fn () => app(RecoverPaidPlanOrder::class)->handle($data['root']->id, $data['order']))
        ->toThrow(RuntimeException::class, 'reconciliation');
    $key = 'sales-order:'.$data['order'].':recovery:create:1';
    expect(DB::table('provisioning_operations')->where('idempotency_key', $key)->value('state'))->toBe('aborted')
        ->and(DB::table('provisioning_subscriptions')->value('state'))->toBe('needs_review')
        ->and(DB::table('provisioning_subscriptions')->value('last_operation_key'))->toBe('sales-order:'.$data['order'].':create')
        ->and(DB::table('sales_orders')->value('status'))->toBe('paid');
    Http::assertSentCount(4);
    Http::assertNotSent(static fn (Request $r): bool => $r->method() === 'POST');
    expect(fn () => app(RecoverPaidPlanOrder::class)->handle($data['root']->id, $data['order']))
        ->toThrow(RuntimeException::class);
    Http::assertSentCount(4);

    // The originally created user can now be reconciled using its *original*
    // immutable expiry, not the new recovery expiry that was never POSTed.
    $original = json_decode((string) DB::table('provisioning_operations')
        ->where('idempotency_key', 'sales-order:'.$data['order'].':create')
        ->value('expected_payload'), true, 512, JSON_THROW_ON_ERROR);
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake(['https://remna.test/api/users/by-username/*' => Http::response([
        'response' => sb05Remote($data['order'], $original['expireAt'], $original['trafficLimitBytes']),
    ], 200)]);

    expect(app(FulfillPaidPlanOrder::class)->reconcile($data['order']))->toBe(52)
        ->and(DB::table('sales_orders')->value('status'))->toBe('fulfilled')
        ->and(DB::table('provisioning_order_links')->count())->toBe(1);
    Http::assertSentCount(1);
    Http::assertSent(static fn (Request $r): bool => $r->method() === 'GET');
});

it('reconciles a single uncertain recovery with GET only and preserves the initial CREATE audit', function (): void {
    $data = sb05RecoveryOrder();
    config()->set('services.remnawave.recovery_create_enabled', true);
    Http::fake(static function (Request $r) {
        if ($r->method() === 'GET' && str_contains($r->url(), '/by-username/')) {
            return Http::response(['message' => 'not found'], 404);
        }
        if ($r->method() === 'GET') {
            return Http::response(['response' => ['users' => [], 'total' => 0]], 200);
        }

        return Http::response(['message' => 'unavailable'], 503);
    });
    expect(fn () => app(RecoverPaidPlanOrder::class)->handle($data['root']->id, $data['order']))
        ->toThrow(RuntimeException::class, 'reconciliation');
    $key = 'sales-order:'.$data['order'].':recovery:create:1';
    $expected = json_decode((string) DB::table('provisioning_operations')
        ->where('idempotency_key', $key)->value('expected_payload'), true, 512, JSON_THROW_ON_ERROR);
    config()->set('services.remnawave.recovery_create_enabled', false);
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake(['https://remna.test/api/users/by-username/*' => Http::response([
        'response' => sb05Remote($data['order'], $expected['expireAt'], $expected['trafficLimitBytes']),
    ], 200)]);

    expect(app(FulfillPaidPlanOrder::class)->reconcile($data['order']))->toBe(52)
        ->and(DB::table('sales_orders')->value('status'))->toBe('fulfilled')
        ->and(DB::table('provisioning_operations')->where('idempotency_key', $key)->value('state'))->toBe('completed')
        ->and(DB::table('provisioning_operations')->count())->toBe(2);
    Http::assertSentCount(1);
    Http::assertSent(static fn (Request $r): bool => $r->method() === 'GET');
});

it('rejects unauthorized roots, revoked plan bindings and missing settlements before recovery writes', function (): void {
    $data = sb05RecoveryOrder();
    config()->set('services.remnawave.recovery_create_enabled', true);
    Http::fake();
    $other = User::factory()->admin()->create();
    expect(fn () => app(RecoverPaidPlanOrder::class)->authorize($other->id, $data['order']))
        ->toThrow(AuthorizationException::class);
    DB::table('sales_plan_internal_squad_bindings')->where('plan_id', $data['plan'])
        ->update(['verified_at' => null]);
    expect(fn () => app(RecoverPaidPlanOrder::class)->handle($data['root']->id, $data['order']))
        ->toThrow(ValidationException::class);
    Http::assertNothingSent();
    expect(DB::table('provisioning_operations')->count())->toBe(1);
});

it('shows recovery only when independently enabled and consumes the root-only confirmation once', function (): void {
    $data = sb05RecoveryOrder();
    Queue::fake();
    Http::fake();

    $bot = Nutgram::fake();
    require base_path('app/Interfaces/Telegram/routes/admin.php');
    $bot->setCommonUser(TelegramUser::make(975001, false, 'Root'));
    $bot->setCommonChat(Chat::make(975001, ChatType::PRIVATE));

    $bot->hearCallbackQueryData('full:view:'.$data['order'])->reply()
        ->assertRaw(static function (NutgramRequest $r): bool {
            $buttons = json_encode(sb05TelegramPayload($r)['reply_markup'], JSON_THROW_ON_ERROR);

            return ! str_contains($buttons, 'full:prepare:') || ! str_contains($buttons, ':recovery');
        }, index: 1);

    config()->set('services.remnawave.recovery_create_enabled', true);
    $token = null;

    $bot->hearCallbackQueryData('full:view:'.$data['order'])->reply()
        ->assertRaw(static function (NutgramRequest $r) use ($data): bool {
            $buttons = json_encode(sb05TelegramPayload($r)['reply_markup'], JSON_THROW_ON_ERROR);

            return str_contains($buttons, 'full:prepare:'.$data['order'].':recovery');
        }, index: 1);

    $bot->hearCallbackQueryData('full:prepare:'.$data['order'].':recovery')->reply()
        ->assertRaw(static function (NutgramRequest $r) use (&$token): bool {
            $payload = sb05TelegramPayload($r);
            $buttons = json_encode($payload['reply_markup'], JSON_THROW_ON_ERROR);
            if (preg_match('/full:apply:([a-f0-9]{32})/', $buttons, $matches) !== 1) {
                return false;
            }
            $token = $matches[1];

            return str_contains((string) $payload['text'], 'تأیید درخواست بازیابی')
                && str_contains($buttons, '"style":"success"');
        }, index: 1);
    expect($token)->not->toBeNull();

    $bot->hearCallbackQueryData('full:apply:'.$token)->reply();
    Queue::assertPushed(RecoverPaidPlanOrderJob::class, 1);
    $bot->hearCallbackQueryData('full:apply:'.$token)->reply();
    Queue::assertPushed(RecoverPaidPlanOrderJob::class, 1);
    Http::assertNothingSent();
    expect(DB::table('provisioning_operations')->count())->toBe(1)
        ->and(DB::table('sales_orders')->value('status'))->toBe('paid');
});

it('refuses a queued recovery if the operator loses authorization after confirmation', function (): void {
    $data = sb05RecoveryOrder();
    config()->set('services.remnawave.recovery_create_enabled', true);
    Http::fake();
    $job = new RecoverPaidPlanOrderJob($data['order'], $data['root']->id);
    expect($job->tries)->toBe(1)
        ->and($job->uniqueId())->toBe('parsa:fulfillment:'.$data['order']);
    $data['root']->syncRoles(['member']);
    $job->handle(app(RecoverPaidPlanOrder::class));
    Http::assertNothingSent();
    expect(DB::table('provisioning_operations')->count())->toBe(1);
});

it('reverses a fulfilled direct bank receipt once through private admin UI and removes false cash and sales', function (): void {
    $data = sb05Order();
    $root = $data['root']->id;
    $bank = DB::table('sales_bank_settlements')->first();
    $receipt = (int) $bank->payment_claim_id;
    $amount = (int) $bank->amount_rials;
    $reverse = app(ReverseDirectBankReceipt::class);
    $apply = fn (int $actor, int $expected) => $reverse->handle($actor, $receipt, $data['order'], (int) $bank->billing_journal_id, $expected);
    expect(fn () => $apply($root, $amount))->toThrow(ValidationException::class);
    DB::table('sales_orders')->where('id', $data['order'])->update(['status' => 'fulfilled']);
    expect(fn () => $apply($data['buyer']->id, $amount))->toThrow(AuthorizationException::class)
        ->and(fn () => $apply($root, $amount + 1))->toThrow(ValidationException::class);

    $cash = app(ReadAdminCashReceipts::class);
    $book = app(ReadAdminAccountingReport::class);
    expect($cash->handle($root, 'all')['cashInRials'])->toBe($amount)
        ->and($book->handle($root, '30')['salesRials'])->toBe($amount);

    $bot = Nutgram::fake();
    require base_path('app/Interfaces/Telegram/routes/admin.php');
    $bot->setCommonUser(TelegramUser::make(975001, false, 'Root'));
    $bot->setCommonChat(Chat::make(975001, ChatType::PRIVATE));
    $bot->hearCallbackQueryData('bank:inspect:'.$receipt)->reply();
    $token = Cache::get('bank-reversal:'.$root)['token'];
    $bot->hearCallbackQueryData('bank:reverse:'.$token)->reply();
    $bot->hearCallbackQueryData('bank:reverse:'.$token)->reply();

    $id = DB::table('billing_journals')->where('kind', 'direct_bank_sale_reversal')->sole()->id;
    $postings = DB::table('billing_postings')->where('journal_id', $id);
    expect($postings->count())->toBe(2)
        ->and((int) (clone $postings)->where('account_code', 'cash_clearing')->where('side', 'credit')->value('amount_rials'))->toBe($amount)
        ->and((int) (clone $postings)->where('account_code', 'order_liability')->where('side', 'debit')->value('amount_rials'))->toBe($amount)
        ->and(DB::table('sales_payment_review_audits')->where('decision', 'no_bank_deposit')->value('reviewer_user_id'))->toEqual($root)
        ->and(DB::table('sales_bank_settlements')->first())->toEqual($bank)
        ->and($cash->handle($root, 'all')['cashInRials'])->toBe(0)
        ->and($cash->handle($root, 'all')['bankSalesCount'])->toBe(0)
        ->and($book->handle($root, '30')['salesRials'])->toBe(0)
        ->and(fn () => $apply($root, $amount))->toThrow(ValidationException::class);
    Http::assertNothingSent();
});
