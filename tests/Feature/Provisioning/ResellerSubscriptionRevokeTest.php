<?php

declare(strict_types=1);

use App\Modules\Identity\Application\SubscriptionViewer;
use App\Modules\Identity\Infrastructure\Models\TelegramAccount;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Provisioning\Application\ManageResellerSubscriptionRevoke;
use App\Modules\Provisioning\Application\ManageResellerSubscriptionStatus;
use App\Modules\Provisioning\Application\RemnawaveSubscriptionLifecycle;
use App\Modules\Provisioning\Jobs\RevokeResellerSubscriptionJob;
use App\Modules\Sales\Application\CalculatePlanQuote;
use App\Modules\Sales\Application\ConfigureProduct;
use App\Modules\Sales\Application\CreatePendingPlanOrder;
use App\Modules\Sales\Application\ManagePlanPricing;
use App\Modules\Sales\Application\ManagePlans;
use App\Modules\Sales\Application\PlanDefinition;
use App\Modules\Sales\Application\PlanPricingDefinition;
use App\Settings\ResellerServiceStatusSettings;
use GuzzleHttp\Psr7\Request as NutgramRequest;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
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

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->travelTo(now()->startOfSecond());
    config()->set('telegram.sales.enabled', true);
    config()->set('telegram.sales.revoke_enabled', true);
    config()->set('denagate_live.enabled', true);
    config()->set('services.remnawave.writes_enabled', true);
    config()->set('services.remnawave.url', 'https://revoke-only.test');
    config()->set('services.remnawave.token', 'fake-revoke-token');
    config()->set('services.remnawave.squad_bindings_live_verified', true);
    config()->set('super_admin.telegram_ids', ['997651', '997654']);
    Role::findOrCreate('super-admin', 'web');
    Role::findOrCreate('member', 'web');
    Role::findOrCreate('reseller', 'web');
    Http::preventStrayRequests();
});

function rev02Fixture(): array
{
    $root = User::factory()->create();
    $root->assignRole('super-admin');
    TelegramAccount::query()->create(['user_id' => $root->id, 'telegram_user_id' => 997651]);
    $buyer = User::factory()->create();
    $buyer->assignRole('reseller');
    TelegramAccount::query()->create(['user_id' => $buyer->id, 'telegram_user_id' => 997652]);

    app(ConfigureProduct::class)->handle('revoke-control-test', 'سرویس آزمایشی');
    $plans = app(ManagePlans::class);
    $plan = $plans->create($root->id, new PlanDefinition(
        'revoke-control-test', 'revoke-control-30d', 'پلن تعویض', 'hybrid', 'preset', 'reseller',
        20, 30, 1, 100, 15, 90,
    ));
    $plans->confirmChange($root->id, $plans->requestChange($root->id, $plan->id, 1, 'activate'));
    $prices = app(ManagePlanPricing::class);
    $rev = $prices->configure($root->id, $plan->id, 2, 0,
        new PlanPricingDefinition('fixed', 1_000_000, 0, 0, 0, 35, 1));
    $prices->confirmChange($root->id, $prices->requestChange($root->id, $plan->id, 2, $rev, 'activate'));
    DB::table('sales_plan_internal_squad_bindings')->insert([
        'plan_id' => $plan->id, 'plan_revision' => 2,
        'internal_squad_uuid' => '123e4567-e89b-12d3-a456-426614174000',
        'verified_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);

    $quote = app(CalculatePlanQuote::class)->handle($buyer->id, $plan->id, 30, 20);
    $orderId = app(CreatePendingPlanOrder::class)->handle(
        $buyer->id, $quote, bin2hex(random_bytes(16)),
    )->id;
    DB::table('sales_orders')->where('id', $orderId)->update(['status' => 'fulfilled']);
    DB::table('sales_fulfillment_outbox')->insert([
        'sales_order_id' => $orderId, 'event_key' => 'revoke-control:'.$orderId,
        'state' => 'completed', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $reference = 'sales-order:'.$orderId;
    $subId = DB::table('provisioning_subscriptions')->insertGetId([
        'reference' => $reference,
        'remote_username' => 'sk_'.substr(hash('sha256', $reference), 0, 24),
        'remote_user_id' => 52, 'state' => 'active',
        'last_operation_key' => 'revoke-control:original',
        'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('provisioning_order_links')->insert([
        'sales_order_id' => $orderId, 'provisioning_subscription_id' => $subId,
        'created_at' => now(),
    ]);

    return ['root' => $root, 'buyer' => $buyer, 'order' => $orderId, 'sub' => $subId];
}

/** @return array<string,mixed> */
function rev02Remote(int $orderId, string $status): array
{
    $reference = 'sales-order:'.$orderId;

    return [
        'id' => 52,
        'shortUuid' => 'old-private-short',
        'username' => 'sk_'.substr(hash('sha256', $reference), 0, 24),
        'description' => 'SkyNetwork ref:'.hash('sha256', $reference),
        'status' => $status,
        'expireAt' => now()->addDays(10)->utc()->format('Y-m-d\TH:i:s\Z'),
        'trafficLimitBytes' => 20 * 1073741824,
        'trafficLimitStrategy' => 'NO_RESET',
        'subscriptionUrl' => 'https://secret.test/old-private-link',
        'userTraffic' => ['usedTrafficBytes' => 1073741824],
        'activeInternalSquads' => [],
    ];
}

function rev02Key(array $d, string $suffix = 'a'): string
{
    return 'sales:revoke:'.$d['order'].':'.$d['buyer']->id.':'.str_repeat($suffix, 32);
}

function rev02Viewer(): SubscriptionViewer
{
    return SubscriptionViewer::telegram(997652);
}

function rev02Rotate(array $remote): array
{
    return [...$remote, 'shortUuid' => 'new-private-short', 'subscriptionUrl' => 'https://secret.test/new-private-link'];
}

it('records one verified full revoke and returns the fresh link only to its current owner', function (): void {
    $d = rev02Fixture();
    $remote = rev02Remote($d['order'], 'ACTIVE');
    $posts = 0;
    Http::fake(function (Request $request) use (&$remote, &$posts) {
        if ($request->method() === 'POST') {
            $posts++;
            expect($request->url())->toBe('https://revoke-only.test/api/users/52/actions/revoke')
                ->and($request->data())->toBe(['revokeOnlyPasswords' => false])
                ->and(DB::table('provisioning_operations')->where('kind', 'revoke')->value('state'))->toBe('reserved');
            $remote = rev02Rotate($remote);
            $remote['userTraffic']['usedTrafficBytes']++;
        }

        return Http::response(['response' => $remote]);
    });

    $action = app(ManageResellerSubscriptionRevoke::class);
    $key = rev02Key($d);
    $action->change(rev02Viewer(), $d['order'], $key);
    $operation = DB::table('provisioning_operations')->where('idempotency_key', $key)->first();
    expect($operation->kind)->toBe('revoke')
        ->and($operation->state)->toBe('completed')
        ->and((int) $operation->actor_user_id)->toBe($d['buyer']->id)
        ->and($operation->expected_payload)->not->toContain('old-private-short', 'old-private-link', 'new-private-link', 'new-private-short')
        ->and(DB::table('provisioning_subscriptions')->where('id', $d['sub'])->value('state'))->toBe('active')
        ->and($action->result(rev02Viewer(), $d['order'], $key)->subscriptionUrl)->toBe($remote['subscriptionUrl'])
        ->and(fn () => $action->change(rev02Viewer(), $d['order'], $key))->toThrow(ValidationException::class)
        ->and($posts)->toBe(1)
        ->and(DB::table('billing_journals')->count())->toBe(0);
    Http::assertSentCount(4);

    $remote = rev02Remote($d['order'], 'ACTIVE');
    expect(fn () => $action->result(rev02Viewer(), $d['order'], $key))->toThrow(RuntimeException::class, 'no longer verified');
    $d['buyer']->syncRoles(['member']);
    expect(fn () => $action->result(rev02Viewer(), $d['order'], $key))->toThrow(AuthorizationException::class);
    expect($posts)->toBe(1);
});

it('rejects forged ownership, member, web actor and disabled gates before provider access', function (): void {
    $d = rev02Fixture();
    $other = User::factory()->create();
    $other->assignRole('reseller');
    TelegramAccount::query()->create(['user_id' => $other->id, 'telegram_user_id' => 997653]);
    Http::fake();

    $action = app(ManageResellerSubscriptionRevoke::class);
    expect(fn () => $action->authorizeChange(SubscriptionViewer::telegram(997653), $d['order']))->toThrow(AuthorizationException::class)
        ->and(fn () => $action->change(rev02Viewer(), $d['order'], 'forged'))->toThrow(ValidationException::class)
        ->and(fn () => $action->authorizeChange(SubscriptionViewer::web(), $d['order']))->toThrow(AuthorizationException::class);
    config()->set('services.remnawave.writes_enabled', false);
    expect(fn () => $action->authorizeChange(rev02Viewer(), $d['order']))->toThrow(AuthorizationException::class);
    config()->set('services.remnawave.writes_enabled', true);
    $d['buyer']->syncRoles(['member']);
    expect(fn () => $action->authorizeChange(rev02Viewer(), $d['order']))->toThrow(AuthorizationException::class);
    Http::assertNothingSent();
});

it('refuses disabled expired exhausted or foreign remote services before reserving', function (array $override): void {
    $d = rev02Fixture();
    Http::fake(['https://revoke-only.test/api/users/52' => Http::response(['response' => [...rev02Remote($d['order'], 'ACTIVE'), ...$override]])]);
    expect(fn () => app(ManageResellerSubscriptionRevoke::class)->change(rev02Viewer(), $d['order'], rev02Key($d)))
        ->toThrow(ValidationException::class);
    expect(DB::table('provisioning_operations')->count())->toBe(0);
    Http::assertSentCount(1);
})->with([
    'disabled' => [['status' => 'DISABLED']],
    'expired' => [['expireAt' => '2020-01-01T00:00:00Z']],
    'limited' => [['status' => 'LIMITED']],
    'exhausted' => [['userTraffic' => ['usedTrafficBytes' => 20 * 1073741824]]],
    'wrong identity' => [['description' => 'different ownership']],
    'wrong remote id' => [['id' => 99]],
]);

it('rejects changed local operation or revoked role during the provider preflight', function (string $race): void {
    $d = rev02Fixture();
    Http::fake(function (Request $request) use ($d, $race) {
        expect($request->method())->toBe('GET');
        if ($race === 'role') {
            $d['buyer']->syncRoles(['member']);
        } else {
            DB::table('provisioning_subscriptions')->where('id', $d['sub'])->update(['last_operation_key' => 'concurrent-update']);
        }

        return Http::response(['response' => rev02Remote($d['order'], 'ACTIVE')]);
    });
    expect(fn () => app(ManageResellerSubscriptionRevoke::class)->change(rev02Viewer(), $d['order'], rev02Key($d)))
        ->toThrow(AuthorizationException::class);
    expect(DB::table('provisioning_operations')->count())->toBe(0);
    Http::assertSentCount(1);
})->with(['role', 'key']);

it('holds uncertain revoke without replay or link delivery and requires explicit verified operator review', function (string $failure): void {
    $d = rev02Fixture();
    $remote = rev02Remote($d['order'], 'ACTIVE');
    $posts = 0;
    Http::fake(function (Request $request) use (&$remote, &$posts, $failure) {
        if ($request->method() === 'POST') {
            $posts++;
            if ($failure === 'timeout') {
                throw new ConnectionException('private-provider-timeout');
            }
            if ($failure === 'http') {
                return Http::response(['message' => 'private-provider-error'], 503);
            }
            if ($failure === 'changed quota') {
                return Http::response(['response' => [...rev02Rotate($remote), 'trafficLimitBytes' => 1]]);
            }

            return Http::response(['response' => $failure === 'post-read mismatch' ? rev02Rotate($remote) : $remote]);
        }

        return Http::response(['response' => $remote]);
    });
    Log::spy();
    $action = app(ManageResellerSubscriptionRevoke::class);
    $key = rev02Key($d);
    expect(fn () => $action->change(rev02Viewer(), $d['order'], $key))
        ->toThrow(RuntimeException::class, 'Remnawave revoke outcome is uncertain; reconciliation required.');
    expect(DB::table('provisioning_subscriptions')->where('id', $d['sub'])->value('state'))->toBe('needs_review')
        ->and(DB::table('provisioning_operations')->where('idempotency_key', $key)->value('state'))->toBe('needs_review')
        ->and(fn () => $action->change(rev02Viewer(), $d['order'], $key))->toThrow(AuthorizationException::class)
        ->and(fn () => $action->change(rev02Viewer(), $d['order'], rev02Key($d, 'b')))->toThrow(AuthorizationException::class)
        ->and(fn () => $action->result(rev02Viewer(), $d['order'], $key))->toThrow(AuthorizationException::class)
        ->and(fn () => $action->reconcile($d['buyer']->id, $d['order'], $key))->toThrow(AuthorizationException::class)
        ->and(fn () => $action->reconcile($d['root']->id, $d['order'], $key))->toThrow(RuntimeException::class, 'remains unverified');
    Log::shouldHaveReceived('error')->once()->with('denagate.operation.subscription_revoke', [
        'stage' => 'provider_update', 'reason_code' => 'provider_outcome_uncertain', 'user_id' => $d['buyer']->id, 'order_id' => $d['order'],
    ]);

    // Operator-established desired outcome; review performs GET only.
    $remote = rev02Rotate($remote);
    $action->reconcile($d['root']->id, $d['order'], $key);
    expect(DB::table('provisioning_operations')->where('idempotency_key', $key)->value('state'))->toBe('completed')
        ->and($action->result(rev02Viewer(), $d['order'], $key)->subscriptionUrl)->toBe($remote['subscriptionUrl'])
        ->and($posts)->toBe(1);
})->with(['timeout', 'http', 'changed quota', 'post-read mismatch', 'unchanged']);

it('preserves the existing pause resume and renewal lifecycle after a successful revoke', function (): void {
    $d = rev02Fixture();
    $settings = app(ResellerServiceStatusSettings::class);
    $settings->enabled = true;
    $settings->save();
    $remote = rev02Remote($d['order'], 'ACTIVE');
    Http::fake(function (Request $request) use (&$remote) {
        if ($request->method() === 'POST') {
            $remote = rev02Rotate($remote);
        } elseif ($request->method() === 'PATCH') {
            foreach (['status', 'expireAt', 'trafficLimitBytes'] as $field) {
                if (isset($request[$field])) {
                    $remote[$field] = $request[$field];
                }
            }
        }

        return Http::response(['response' => $remote]);
    });
    app(ManageResellerSubscriptionRevoke::class)->change(rev02Viewer(), $d['order'], rev02Key($d));
    $status = app(ManageResellerSubscriptionStatus::class);
    $key = 'live:status:'.$d['order'].':'.$d['buyer']->id.':';
    $status->change($d['buyer']->id, $d['order'], 'disable', $key.str_repeat('b', 32));
    expect($status->canResume($d['buyer']->id, $d['order']))->toBeTrue();
    expect(fn () => app(ManageResellerSubscriptionRevoke::class)->change(rev02Viewer(), $d['order'], rev02Key($d, 'c')))
        ->toThrow(ValidationException::class);
    expect($status->canResume($d['buyer']->id, $d['order']))->toBeTrue();
    $status->change($d['buyer']->id, $d['order'], 'enable', $key.str_repeat('d', 32));
    $expires = now()->addDays(20)->utc()->format('Y-m-d\TH:i:s\Z');
    app(RemnawaveSubscriptionLifecycle::class)->renew('sales-order:'.$d['order'], 'renew-rev02:'.$d['order'], $expires, 30 * 1073741824);
    expect($remote['status'])->toBe('ACTIVE')
        ->and($remote['expireAt'])->toBe($expires)
        ->and($remote['shortUuid'])->toBe('new-private-short')
        ->and(DB::table('provisioning_operations')->where('state', 'completed')->count())->toBe(4);
});


function rev03Bot(int $telegramId = 997652): Nutgram
{
    $bot = Nutgram::fake();
    require base_path('app/Interfaces/Telegram/routes/sales.php');
    $bot->setCommonUser(TelegramUser::make($telegramId, false, 'Buyer'));
    $bot->setCommonChat(Chat::make($telegramId, ChatType::PRIVATE));

    return $bot;
}

function rev03Token(Nutgram $bot, int $order, string $cursor = '0'): string
{
    $token = '';
    $bot->hearCallbackQueryData('sales:subs:revoke:'.$order.':'.$cursor)->reply()
        ->assertRaw(static function (NutgramRequest $request) use (&$token): bool {
            $data = FakeNutgram::getActualData($request);
            $keyboard = is_string($data['reply_markup'] ?? null)
                ? json_decode($data['reply_markup'], true, 512, JSON_THROW_ON_ERROR)
                : ($data['reply_markup'] ?? []);
            $callback = $keyboard['inline_keyboard'][0][0]['callback_data'] ?? '';
            $text = (string) ($data['text'] ?? '');
            if (! is_string($callback) || preg_match('/\Asales:rev:confirm:([a-f0-9]{32})\z/D', $callback, $matches) !== 1) {
                return false;
            }
            $token = $matches[1];

            return ($keyboard['inline_keyboard'][1][0]['callback_data'] ?? null) === 'sales:rev:cancel:'.$token
                && ($keyboard['inline_keyboard'][0][0]['style'] ?? null) === 'danger'
                && str_contains($text, 'حجم و مدت اعتبار سرویس تغییر نمی‌کند')
                && ! str_contains($text, 'old-private-link');
        }, index: 1);

    expect($token)->toHaveLength(32);

    return $token;
}

it('REV-03 preserves the private link card and offers revoke only with the rollout gate and reseller ownership', function (): void {
    $d = rev02Fixture();
    $remote = rev02Remote($d['order'], 'ACTIVE');
    // Force the existing long-caption native fallback to inspect the exact keyboard.
    $remote['subscriptionUrl'] = 'https://secret.test/'.str_repeat('x', 910);
    Http::fake(['https://revoke-only.test/api/users/52' => Http::response(['response' => $remote])]);
    $bot = rev03Bot();
    config()->set('telegram.sales.revoke_enabled', false);
    $bot->hearCallbackQueryData('sales:subs:link:'.$d['order'].':s9')->reply()
        ->assertRaw(static function (NutgramRequest $request): bool {
            $data = FakeNutgram::getActualData($request);

            return ! str_contains(json_encode($data['reply_markup'], JSON_THROW_ON_ERROR), 'sales:subs:revoke:');
        }, index: 2);
    config()->set('telegram.sales.revoke_enabled', true);
    $bot->hearCallbackQueryData('sales:subs:link:'.$d['order'].':s9')->reply()
        ->assertRaw(static function (NutgramRequest $request) use ($d, $remote): bool {
            $data = FakeNutgram::getActualData($request);
            $markup = json_encode($data['reply_markup'], JSON_THROW_ON_ERROR);

            return str_contains($markup, 'sales:subs:revoke:'.$d['order'].':s9')
                && str_contains($markup, 'sales:subs:view:'.$d['order'].':s9')
                && str_contains($markup, 'sales:help:apps')
                && str_contains($markup, 'sales:support')
                && str_contains((string) $data['text'], $remote['subscriptionUrl']);
        }, index: 2);
    $d['buyer']->syncRoles(['member']);
    $bot->hearCallbackQueryData('sales:subs:link:'.$d['order'].':0')->reply()
        ->assertRaw(static function (NutgramRequest $request): bool {
            $data = FakeNutgram::getActualData($request);

            return ! str_contains(json_encode($data['reply_markup'], JSON_THROW_ON_ERROR), 'sales:subs:revoke:');
        }, index: 2);
    Http::assertNotSent(static fn (Request $request): bool => $request->method() !== 'GET');
});

it('REV-03 consumes one explicit confirmation and returns only a verified fresh link via the existing card', function (): void {
    $d = rev02Fixture();
    Queue::fake();
    $remote = rev02Remote($d['order'], 'ACTIVE');
    $posts = 0;
    Http::fake(function (Request $request) use (&$remote, &$posts) {
        if ($request->method() === 'POST') {
            $posts++;
            $remote = rev02Rotate($remote);
            $remote['subscriptionUrl'] = 'https://secret.test/new-private-link-'.str_repeat('y', 910);
        }

        return Http::response(['response' => $remote]);
    });

    $bot = rev03Bot();
    $token = rev03Token($bot, $d['order'], 's9');
    Queue::assertNothingPushed();
    expect($posts)->toBe(0);
    $bot->hearCallbackQueryData('sales:rev:confirm:'.$token)->reply()
        ->assertRaw(static function (NutgramRequest $request) use ($token): bool {
            $data = FakeNutgram::getActualData($request);
            $markup = json_encode($data['reply_markup'], JSON_THROW_ON_ERROR);

            return str_contains($markup, 'sales:rev:result:'.$token)
                && ! str_contains($markup, 'sales:rev:confirm:')
                && ! str_contains((string) $data['text'], 'موفقیت تعویض شد');
        }, index: 1);
    $bot->hearCallbackQueryData('sales:rev:confirm:'.$token)->reply();
    Queue::assertPushed(RevokeResellerSubscriptionJob::class, 1);
    $job = Queue::pushed(RevokeResellerSubscriptionJob::class)->first();
    expect($job->orderId)->toBe($d['order'])
        ->and($job->tries)->toBe(1)
        ->and($job->connection)->toBeIn(['database', 'redis'])
        ->and($posts)->toBe(0)
        ->and(DB::table('provisioning_operations')->count())->toBe(0);
    $bot->hearCallbackQueryData('sales:rev:result:'.$token)->reply()
        ->assertCalled('sendPhoto', 0);
    $job->handle(app(ManageResellerSubscriptionRevoke::class));
    $bot->hearCallbackQueryData('sales:rev:result:'.$token)->reply()
        ->assertCalled('sendPhoto')
        ->assertRaw(static function (NutgramRequest $request) use ($d, $remote): bool {
            $data = FakeNutgram::getActualData($request);
            $markup = json_encode($data['reply_markup'], JSON_THROW_ON_ERROR);

            return str_contains((string) $data['text'], 'لینک اشتراک با موفقیت تعویض شد')
                && str_contains((string) $data['text'], $remote['subscriptionUrl'])
                && ! str_contains((string) $data['text'], 'old-private-link')
                && str_contains($markup, 'sales:subs:view:'.$d['order'].':s9')
                && ! str_contains($markup, 'sales:rev:confirm:');
        }, index: 2);
    $d['buyer']->syncRoles(['member']);
    $bot->hearCallbackQueryData('sales:rev:result:'.$token)->reply()->assertCalled('sendPhoto', 0);
    expect($posts)->toBe(1);
});

it('REV-03 rejects foreign private, group, cancelled, expired and invented confirmations', function (): void {
    $d = rev02Fixture();
    Queue::fake();
    $other = User::factory()->create();
    $other->assignRole('reseller');
    TelegramAccount::query()->create(['user_id' => $other->id, 'telegram_user_id' => 997653]);
    Http::fake(['https://revoke-only.test/api/users/52' => Http::response(['response' => rev02Remote($d['order'], 'ACTIVE')])]);
    $bot = rev03Bot();
    $foreign = rev03Bot(997653);
    $token = rev03Token($bot, $d['order']);
    $foreign->hearCallbackQueryData('sales:rev:confirm:'.$token)->reply()->assertCalled('sendPhoto', 0);
    $foreign->hearCallbackQueryData('sales:subs:revoke:'.$d['order'].':0')->reply();
    $bot->setCommonChat(Chat::make(-997652, ChatType::GROUP));
    $bot->hearCallbackQueryData('sales:rev:confirm:'.$token)->reply()->assertNoReply();
    $bot->setCommonChat(Chat::make(997652, ChatType::PRIVATE));
    $bot->hearCallbackQueryData('sales:rev:cancel:'.$token)->reply()->assertCalled('sendPhoto');
    $bot->hearCallbackQueryData('sales:rev:confirm:'.$token)->reply();
    $expired = rev03Token($bot, $d['order']);
    $this->travel(4)->minutes();
    $bot->hearCallbackQueryData('sales:rev:confirm:'.$expired)->reply();
    $bot->hearCallbackQueryData('sales:rev:confirm:'.str_repeat('f', 32))->reply();
    Queue::assertNothingPushed();
    expect(DB::table('provisioning_operations')->count())->toBe(0);
    Http::assertNotSent(static fn (Request $request): bool => $request->method() !== 'GET');
});

it('REV-03 worker rejects stale confirmations and gates or role changed after confirmation', function (string $race): void {
    $d = rev02Fixture();
    Queue::fake();
    $remote = rev02Remote($d['order'], 'ACTIVE');
    Http::fake(function (Request $request) use (&$remote) {
        expect($request->method())->toBe('GET');

        return Http::response(['response' => $remote]);
    });
    $bot = rev03Bot();
    $token = rev03Token($bot, $d['order']);
    $bot->hearCallbackQueryData('sales:rev:confirm:'.$token)->reply();
    $job = Queue::pushed(RevokeResellerSubscriptionJob::class)->first();
    match ($race) {
        'key' => DB::table('provisioning_subscriptions')->where('id', $d['sub'])->update(['last_operation_key' => 'renewed']),
        'credential' => $remote = rev02Rotate($remote),
        'role' => $d['buyer']->syncRoles(['member']),
        'gate' => config()->set('telegram.sales.revoke_enabled', false),
        'deadline' => $this->travel(4)->minutes(),
    };
    $job->handle(app(ManageResellerSubscriptionRevoke::class));
    expect(DB::table('provisioning_operations')->count())->toBe(0);
    Http::assertNotSent(static fn (Request $request): bool => $request->method() !== 'GET');
})->with(['key', 'credential', 'role', 'gate', 'deadline']);

it('REV-03 shows review rather than success after an uncertain provider write and never resubmits', function (): void {
    $d = rev02Fixture();
    Queue::fake();
    $posts = 0;
    Http::fake(function (Request $request) use ($d, &$posts) {
        if ($request->method() === 'POST') {
            $posts++;

            return Http::response(['message' => 'private-provider-error'], 503);
        }

        return Http::response(['response' => rev02Remote($d['order'], 'ACTIVE')]);
    });
    $bot = rev03Bot();
    $token = rev03Token($bot, $d['order']);
    $bot->hearCallbackQueryData('sales:rev:confirm:'.$token)->reply();
    Queue::pushed(RevokeResellerSubscriptionJob::class)->first()->handle(app(ManageResellerSubscriptionRevoke::class));
    $bot->hearCallbackQueryData('sales:rev:result:'.$token)->reply()
        ->assertRaw(static function (NutgramRequest $request): bool {
            $data = FakeNutgram::getActualData($request);

            return str_contains((string) $data['text'], 'نامشخص است و نیازمند بررسی')
                && ! str_contains((string) $data['text'], 'private-provider-error')
                && ! str_contains((string) $data['text'], 'old-private-link');
        }, index: 1)
        ->assertCalled('sendPhoto', 0);
    $bot->hearCallbackQueryData('sales:rev:confirm:'.$token)->reply();
    $bot->hearCallbackQueryData('sales:rev:result:'.$token)->reply();
    Queue::assertPushed(RevokeResellerSubscriptionJob::class, 1);
    expect($posts)->toBe(1);
});
