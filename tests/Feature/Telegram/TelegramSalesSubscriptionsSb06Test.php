<?php

declare(strict_types=1);

use App\Interfaces\Telegram\Notifications\DispatchTelegramNotification;
use App\Interfaces\Telegram\Notifications\PaymentNotificationOutbox;
use App\Interfaces\Telegram\Notifications\TelegramNotificationSender;
use App\Interfaces\Telegram\Support\SubscriptionPageLink;
use App\Modules\Identity\Application\SubscriptionViewer;
use App\Modules\Identity\Infrastructure\Models\TelegramAccount;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Provisioning\Application\GetSubscriptionUsage;
use App\Modules\Sales\Application\CalculateQuote;
use App\Modules\Sales\Application\ConfigureProduct;
use App\Modules\Sales\Application\ConfigureRate;
use App\Modules\Sales\Application\CreatePendingOrder;
use App\Modules\Sales\Application\ManageResellerServiceLabels;
use GuzzleHttp\Psr7\Request as NutgramRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ChatType;
use SergiX44\Nutgram\Telegram\Properties\UpdateType;
use SergiX44\Nutgram\Telegram\Types\Chat\Chat;
use SergiX44\Nutgram\Telegram\Types\User\User as TelegramUser;
use SergiX44\Nutgram\Testing\FakeNutgram;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('services.remnawave.url', 'https://remna.test');
    config()->set('services.remnawave.token', 'fake-token');
    config()->set('services.remnawave.writes_enabled', false);
    config()->set('sales.manual_bank_review_enabled', false);
    config()->set('sales.subscription_page_host', '');
    config()->set('telegram.public_signup_enabled', false);
    Http::preventStrayRequests();
    app(ConfigureProduct::class)->handle('sb06-vpn', 'اشتراک آزمایشی');
    app(ConfigureRate::class)->handle('sb06-vpn', 30, 100_000, 20_000);
});

function sb06Bot(int $telegramId, ?User $account = null): Nutgram
{
    if ($account !== null) {
        TelegramAccount::query()->create(['user_id' => $account->id, 'telegram_user_id' => $telegramId]);
    }

    $bot = Nutgram::fake();
    require base_path('app/Interfaces/Telegram/routes/sales.php');
    $bot->setCommonUser(TelegramUser::make($telegramId, false, 'Buyer'));
    $bot->setCommonChat(Chat::make($telegramId, ChatType::PRIVATE));

    return $bot;
}

function sb06Order(User $buyer): int
{
    $quote = app(CalculateQuote::class)->handle($buyer->id, 'sb06-vpn', 30, 10);

    return app(CreatePendingOrder::class)->handle($buyer->id, $quote, bin2hex(random_bytes(16)))->id;
}

/** The Rich message payload must never contain private connection credentials. */
function sb06RichHtml(NutgramRequest $request): string
{
    $data = FakeNutgram::getActualData($request);
    $rich = is_string($data['rich_message'] ?? null)
        ? json_decode($data['rich_message'], true, 512, JSON_THROW_ON_ERROR)
        : ($data['rich_message'] ?? []);

    return (string) ($rich['html'] ?? '');
}

function sb06Activated(int $orderId): void
{
    DB::table('sales_orders')->where('id', $orderId)->update(['status' => 'fulfilled']);
    $subscription = DB::table('provisioning_subscriptions')->insertGetId([
        'reference' => 'sb06-owned:'.$orderId,
        'remote_username' => 'sk_'.substr(hash('sha256', 'sb06-owned:'.$orderId), 0, 24),
        'remote_user_id' => 42,
        'state' => 'active',
        'last_operation_key' => 'sb06-test:'.$orderId,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::table('provisioning_order_links')->insert([
        'sales_order_id' => $orderId, 'provisioning_subscription_id' => $subscription,
        'created_at' => now(),
    ]);
}

/** @return array<string, mixed> */
function sb06Provider(int $orderId, array $overrides = []): array
{
    $ref = 'sb06-owned:'.$orderId;

    return [
        'id' => 42, 'shortUuid' => 'sb06-test-user',
        'username' => 'sk_'.substr(hash('sha256', $ref), 0, 24),
        'status' => 'ACTIVE',
        'expireAt' => '2027-10-12T00:00:00.000Z',
        'trafficLimitBytes' => 2 * 1073741824,
        'trafficLimitStrategy' => 'NO_RESET',
        'subscriptionUrl' => 'https://test.example.test/private-sb06-credential',
        'userTraffic' => ['usedTrafficBytes' => 1073741824, 'lifetimeUsedTrafficBytes' => 1073741824],
        'description' => 'SkyNetwork ref:'.hash('sha256', $ref),
        'activeInternalSquads' => [['uuid' => '550e8400-e29b-41d4-a716-446655440005', 'name' => 'Squad']],
        ...$overrides,
    ];
}

it('adds owner-only Sales subscription navigation with an empty state and no provider calls', function (): void {
    $buyer = User::factory()->create();
    $bot = sb06Bot(976001, $buyer);
    Http::fake();

    $bot->hearText('/subscriptions')->reply()
        ->assertCalled('sendMessage');

    $orderId = sb06Order($buyer);
    sb06Order(User::factory()->create());

    // An unpaid order is not a registered service; the empty state stays plain.
    $bot->hearText('/subscriptions')->reply()->assertCalled('sendMessage');
    $bot->hearCallbackQueryData('sales:subs:list:0')->reply()->assertCalled('editMessageText');
    $bot->hearCallbackQueryData('sales:subs:view:'.$orderId.':0')->reply()
        ->assertCalled('editMessageText')->assertCalled('sendMessage', 0);

    expect(DB::table('sales_orders')->count())->toBe(2)
        ->and(DB::table('provisioning_order_links')->count())->toBe(0);
    Http::assertNothingSent();
});

it('keeps keyset paging bounded and blocks forged or stale cross-buyer identifiers', function (): void {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $foreign = sb06Order($owner);
    for ($i = 0; $i < 8; $i++) {
        sb06Order($other);
    }

    $bot = sb06Bot(976002, $other);
    Http::fake();
    $bot->hearCallbackQueryData('sales:subs:list:0')->reply()->assertCalled('editMessageText');
    $bot->hearCallbackQueryData('sales:subs:list:5')->reply()->assertCalled('editMessageText');
    $bot->hearCallbackQueryData('sales:subs:list:-1')->reply()->assertCalled('editMessageText');
    $bot->hearCallbackQueryData('sales:subs:view:'.$foreign.':0')->reply()
        ->assertCalled('editMessageText')->assertCalled('sendMessage', 0);
    $bot->hearCallbackQueryData('sales:subs:link:'.$foreign.':0')->reply()
        ->assertCalled('editMessageText')->assertCalled('sendMessage', 0);
    Http::assertNothingSent();
});

it('denies group chats, unlinked or deactivated identities on every callback', function (): void {
    $user = User::factory()->create();
    $order = sb06Order($user);
    $bot = sb06Bot(976003, $user);
    Http::fake();

    $bot->setCommonChat(Chat::make(-976003, ChatType::GROUP));
    $bot->hearText('/subscriptions')->reply()->assertNoReply();
    $bot->hearCallbackQueryData('sales:subs:link:'.$order.':0')->reply()->assertNoReply();

    $bot->setCommonChat(Chat::make(976003, ChatType::PRIVATE));
    $user->forceFill(['is_active' => false])->save();
    $bot->hearCallbackQueryData('sales:subs:view:'.$order.':0')->reply()
        ->assertCalled('editMessageText')->assertCalled('sendMessage', 0);
    $bot->hearCallbackQueryData('sales:subs:link:'.$order.':0')->reply()
        ->assertCalled('editMessageText')->assertCalled('sendMessage', 0);

    sb06Bot(976004)->hearText('/subscriptions')->reply()->assertCalled('sendMessage');
    Http::assertNothingSent();
});

it('never supplies credentials for unpaid orders, even through forged link callbacks', function (): void {
    $user = User::factory()->create();
    $order = sb06Order($user);
    $bot = sb06Bot(976005, $user);
    Http::fake();

    $bot->hearCallbackQueryData('sales:subs:view:'.$order.':0')->reply()->assertCalled('editMessageText');
    $bot->hearCallbackQueryData('sales:subs:link:'.$order.':0')->reply()
        ->assertCalled('editMessageText')->assertCalled('sendMessage', 0);
    expect(DB::table('sales_orders')->where('id', $order)->value('status'))->toBe('pending_payment');
    Http::assertNothingSent();
});

it('shows verified usage, remaining quota and UTC expiration without leaking the connection credential', function (): void {
    $buyer = User::factory()->create();
    $order = sb06Order($buyer);
    sb06Activated($order);
    $bot = sb06Bot(976006, $buyer);
    Http::fake([
        'https://remna.test/api/users/42' => Http::response(['response' => sb06Provider($order)]),
    ]);

    $usage = app(GetSubscriptionUsage::class)->handle(SubscriptionViewer::telegram(976006), $order);
    expect($usage->limitBytes)->toBe(2 * 1073741824)
        ->and($usage->usedBytes)->toBe(1073741824)
        ->and($usage->expireAt)->toBe('2027-10-12T00:00:00.000Z')
        ->and($usage->status)->toBe('ACTIVE')
        ->and(json_encode($usage, JSON_THROW_ON_ERROR))->not->toContain('private-sb06-credential');

    $bot->hearCallbackQueryData('sales:subs:view:'.$order.':0')->reply()
        ->assertReply('answerCallbackQuery', index: 0)
        ->assertReply('sendChatAction', ['action' => 'typing'], index: 1)
        ->assertReply('editMessageText', index: 2)
        ->assertCalled('answerCallbackQuery')->assertCalled('sendMessage', 0);
    Http::assertSentCount(2);
    Http::assertSent(static fn (Request $r): bool => $r->method() === 'GET'
        && $r->url() === 'https://remna.test/api/users/42');
    expect(config('services.remnawave.writes_enabled'))->toBeFalse();
});

it('shows one plan-named member entry while retaining private link access inside details', function (): void {
    $buyer = User::factory()->create();
    $order = sb06Order($buyer);
    sb06Activated($order);
    $bot = sb06Bot(976013, $buyer);
    Http::fake([
        'https://remna.test/api/users/42' => Http::response(['response' => sb06Provider($order)]),
    ]);

    $bot->hearCallbackQueryData('sales:subs:list:0')->reply()
        ->assertRaw(static function (NutgramRequest $request) use ($order): bool {
            $data = FakeNutgram::getActualData($request);
            $keyboard = json_decode($data['reply_markup'], true, 512, JSON_THROW_ON_ERROR);

            $html = sb06RichHtml($request);

            return ($keyboard['inline_keyboard'][0][0]['text'] ?? null) === '📦 اشتراک آزمایشی · 1'
                && ($keyboard['inline_keyboard'][0][0]['callback_data'] ?? null) === "sales:subs:view:{$order}:0"
                && count($keyboard['inline_keyboard'][0]) === 1
                && str_contains($html, '<h4>📋 سرویس‌های من</h4>')
                && str_contains($html, 'فعال در سوابق داخلی')
                && str_contains($html, 'وضعیت ثبت‌شده')
                && str_contains($html, 'وضعیت لحظه‌ای')
                && str_contains($html, 'اشتراک آزمایشی')
                && ! str_contains($html, 'private-sb06-credential')
                && ! str_contains(json_encode($keyboard, JSON_THROW_ON_ERROR), 'sales:subs:link:')
                && ! str_contains(json_encode($keyboard, JSON_THROW_ON_ERROR), 'sales:subs:list:0')
                && ($keyboard['inline_keyboard'][1][0]['callback_data'] ?? null) === 'sales:buy'
                && ($keyboard['inline_keyboard'][1][0]['style'] ?? null) === 'success'
                && ($keyboard['inline_keyboard'][2][0]['callback_data'] ?? null) === 'sales:checkout:orders'
                && ($keyboard['inline_keyboard'][2][1]['callback_data'] ?? null) === 'sales:home';
        }, index: 1);
    // Listing must never request live provider usage or private link credentials.
    Http::assertNothingSent();

    $bot->hearCallbackQueryData("sales:subs:view:{$order}:0")->reply()
        ->assertRaw(static function (NutgramRequest $request) use ($order): bool {
            $data = FakeNutgram::getActualData($request);
            $keyboard = json_decode($data['reply_markup'], true, 512, JSON_THROW_ON_ERROR);

            return str_contains(json_encode($keyboard, JSON_THROW_ON_ERROR), "sales:subs:link:{$order}:0")
                && ! str_contains(sb06RichHtml($request), 'private-sb06-credential');
        }, index: 2);

    Http::assertSentCount(1);
});

it('sends the secret only after an explicit, freshly authorized private-link request', function (): void {
    $buyer = User::factory()->create();
    $order = sb06Order($buyer);
    sb06Activated($order);
    $bot = sb06Bot(976007, $buyer);
    Http::fake([
        'https://remna.test/api/users/42' => Http::response(['response' => sb06Provider($order)]),
    ]);

    $bot->hearCallbackQueryData('sales:subs:link:'.$order.':0')->reply()
        ->assertCalled('answerCallbackQuery')
        ->assertCalled('sendPhoto')
        ->assertCalled('sendMessage', 0)
        ->assertCalled('editMessageText', 0);
    Http::assertSentCount(1);

    // A stale button must not bypass the current settlement/ownership policy.
    DB::table('sales_orders')->where('id', $order)->update(['status' => 'refunded']);
    $bot->hearCallbackQueryData('sales:subs:link:'.$order.':0')->reply()
        ->assertCalled('editMessageText')->assertCalled('sendMessage', 0);
    Http::assertSentCount(1);
});

it('handles an unavailable or expired provider without displaying fabricated live usage or delivering a link', function (): void {
    $buyer = User::factory()->create();
    $order = sb06Order($buyer);
    sb06Activated($order);
    $bot = sb06Bot(976008, $buyer);
    Http::fake([
        'https://remna.test/api/users/42' => Http::response([], 503),
    ]);

    $bot->hearCallbackQueryData('sales:subs:view:'.$order.':0')->reply()->assertCalled('editMessageText');
    $bot->hearCallbackQueryData('sales:subs:link:'.$order.':0')->reply()
        ->assertCalled('editMessageText')->assertCalled('sendMessage', 0);
    Http::assertSentCount(2);

    config()->set('services.remnawave.url', 'https://expired-remna.test');
    Http::fake([
        'https://expired-remna.test/api/users/42' => Http::response([
            'response' => sb06Provider($order, ['status' => 'EXPIRED']),
        ]),
    ]);
    $bot->hearCallbackQueryData('sales:subs:link:'.$order.':0')->reply()
        ->assertCalled('editMessageText')->assertCalled('sendMessage', 0);
    Http::assertSentCount(1);
});

it('refuses remote identity mismatch and remains read-only for customer subscription actions', function (): void {
    $buyer = User::factory()->create();
    $order = sb06Order($buyer);
    sb06Activated($order);
    $bot = sb06Bot(976009, $buyer);
    Http::fake([
        'https://remna.test/api/users/42' => Http::response([
            'response' => sb06Provider($order, ['description' => 'other-user']),
        ]),
    ]);

    $bot->hearCallbackQueryData('sales:subs:link:'.$order.':0')->reply()
        ->assertCalled('editMessageText')->assertCalled('sendMessage', 0);
    Http::assertSentCount(1);
    Http::assertSent(static fn (Request $r): bool => $r->method() === 'GET');
    expect(DB::table('provisioning_order_links')->count())->toBe(1);
});

it('links a pending subscription detail back to its own Sales order without extra writes', function (): void {
    $buyer = User::factory()->create();
    $order = sb06Order($buyer);
    $bot = sb06Bot(976011, $buyer);
    Http::fake();

    $bot->hearCallbackQueryData('sales:subs:view:'.$order.':0')->reply()
        ->assertCalled('answerCallbackQuery')
        ->assertCalled('editMessageText')
        ->assertCalled('sendMessage', 0);

    // The new order button reuses the existing owner-scoped Sales order callback.
    $bot->hearCallbackQueryData('sales:checkout:view:'.$order)->reply()
        ->assertCalled('editMessageText')
        ->assertCalled('sendMessage', 0);
    expect(DB::table('sales_orders')->where('id', $order)->value('status'))->toBe('pending_payment');
    Http::assertNothingSent();
});

it('delivers both short copyable and long selectable URLs only through a private confirmed link callback', function (): void {
    $buyer = User::factory()->create();
    $order = sb06Order($buyer);
    sb06Activated($order);
    $bot = sb06Bot(976012, $buyer);

    Http::fake([
        'https://remna.test/api/users/42' => Http::response(['response' => sb06Provider($order)]),
    ]);
    $bot->hearCallbackQueryData('sales:subs:link:'.$order.':0')->reply()
        ->assertCalled('answerCallbackQuery')
        ->assertCalled('sendPhoto')
        ->assertCalled('sendMessage', 0)
        ->assertCalled('editMessageText', 0);
    Http::assertSentCount(1);

    // URLs beyond Telegram CopyTextButton's 256-char limit still get delivered
    // as private selectable text; the copy control is safely omitted.
    $longUrl = 'https://test.example.test/'.str_repeat('x', 285);
    Http::fake([
        'https://remna.test/api/users/42' => Http::response([
            'response' => sb06Provider($order, ['subscriptionUrl' => $longUrl]),
        ]),
    ]);
    $bot->hearCallbackQueryData('sales:subs:link:'.$order.':0')->reply()
        ->assertCalled('sendPhoto')
        ->assertCalled('sendMessage', 0)
        ->assertCalled('editMessageText', 0);
    Http::assertSentCount(1);
    Http::assertSent(static fn (Request $request): bool => $request->method() === 'GET');
    expect(DB::table('provisioning_order_links')->count())->toBe(1)
        ->and(config('services.remnawave.writes_enabled'))->toBeFalse();
});

it('keeps private link delivery fail-closed when remote usage is temporarily unavailable', function (): void {
    $buyer = User::factory()->create();
    $order = sb06Order($buyer);
    sb06Activated($order);
    $bot = sb06Bot(976013, $buyer);

    Http::fake([
        'https://remna.test/api/users/42' => Http::response([], 503),
    ]);
    $bot->hearCallbackQueryData('sales:subs:view:'.$order.':0')->reply()
        ->assertCalled('editMessageText')
        ->assertCalled('sendMessage', 0);
    $bot->hearCallbackQueryData('sales:subs:link:'.$order.':0')->reply()
        ->assertCalled('editMessageText')
        ->assertCalled('sendMessage', 0);

    Http::assertSentCount(2);
    expect(DB::table('provisioning_order_links')->count())->toBe(1);
});

it('rejects unsafe subscription page hosts and foreign or non-https URLs without leaking credentials', function (): void {
    $page = app(SubscriptionPageLink::class);
    foreach (['', 'https://sub.example.test', 'sub.example.test/path', 'sub.example.test:443', '*.example.test'] as $invalid) {
        config()->set('sales.subscription_page_host', $invalid);
        expect($page->configured())->toBeFalse();
    }

    config()->set('sales.subscription_page_host', 'Sub.Example.Test');
    expect($page->configured())->toBeTrue()
        ->and($page->matches('https://sub.example.test/short-user'))->toBeTrue();
    foreach ([
        'http://sub.example.test/short-user',
        'https://other.example.test/short-user',
        'https://sub.example.test.evil.test/short-user',
        'https://user:password@sub.example.test/short-user',
        'https://sub.example.test:443/short-user',
        'https://sub.example.test/short-user#private',
        "https://sub.example.test/short-user\r\nInjected: true",
        'https://sub.example.test/',
    ] as $unsafe) {
        expect($page->matches($unsafe))->toBeFalse();
    }
});

it('keeps the official page hidden by default and denies unlinked or unpaid callbacks', function (): void {
    $buyer = User::factory()->create();
    $order = sb06Order($buyer);
    $bot = sb06Bot(976101, $buyer);
    Http::fake();

    $bot->hearCallbackQueryData('sales:subs:page:'.$order.':0')->reply()
        ->assertCalled('editMessageText')->assertCalled('sendMessage', 0);
    config()->set('sales.subscription_page_host', 'sub.example.test');
    $bot->hearCallbackQueryData('sales:subs:page:'.$order.':0')->reply()
        ->assertCalled('editMessageText')->assertCalled('sendMessage', 0);
    $bot->hearCallbackQueryData('sales:subs:page:invalid:0')->reply()
        ->assertCalled('editMessageText')->assertCalled('sendMessage', 0);
    $bot->hearCallbackQueryData('sales:subs:page:'.$order.':-1')->reply()
        ->assertCalled('editMessageText')->assertCalled('sendMessage', 0);
    Http::assertNothingSent();
});

it('offers the exact verified official page URL only in the owner private chat', function (): void {
    config()->set('sales.subscription_page_host', 'sub.example.test');
    $buyer = User::factory()->create();
    $order = sb06Order($buyer);
    sb06Activated($order);
    $bot = sb06Bot(976102, $buyer);
    $url = 'https://sub.example.test/short-user';
    Http::fake(['https://remna.test/api/users/42' => Http::response([
        'response' => sb06Provider($order, ['subscriptionUrl' => $url]),
    ])]);

    $bot->hearCallbackQueryData('sales:subs:page:'.$order.':0')->reply()
        ->assertCalled('answerCallbackQuery')
        ->assertCalled('sendPhoto')
        ->assertCalled('sendMessage', 0)
        ->assertCalled('editMessageText', 0);
    Http::assertSentCount(1);
    Http::assertSent(static fn (Request $request): bool => $request->method() === 'GET');
    expect(config('services.remnawave.writes_enabled'))->toBeFalse();
});

it('fails closed when RW returns a non-matching page URL or a stale/foreign owner', function (): void {
    config()->set('sales.subscription_page_host', 'sub.example.test');
    $buyer = User::factory()->create();
    $order = sb06Order($buyer);
    sb06Activated($order);
    $other = sb06Bot(976103, User::factory()->create());
    $owner = sb06Bot(976104, $buyer);
    Http::fake(['https://remna.test/api/users/42' => Http::response([
        'response' => sb06Provider($order, ['subscriptionUrl' => 'https://another.example.test/credential']),
    ])]);
    $other->hearCallbackQueryData('sales:subs:page:'.$order.':0')->reply()
        ->assertCalled('editMessageText')->assertCalled('sendMessage', 0);
    $owner->hearCallbackQueryData('sales:subs:page:'.$order.':0')->reply()
        ->assertCalled('editMessageText')->assertCalled('sendMessage', 0);
    Http::assertSentCount(1);

    Http::fake(['https://remna.test/api/users/42' => Http::response([
        'response' => sb06Provider($order, ['subscriptionUrl' => 'https://sub.example.test/short-user']),
    ])]);
    DB::table('sales_orders')->where('id', $order)->update(['status' => 'refunded']);
    $owner->hearCallbackQueryData('sales:subs:page:'.$order.':0')->reply()
        ->assertCalled('editMessageText')->assertCalled('sendMessage', 0);
    Http::assertNothingSent();
});

it('shows actual remote expiry, disability and exhausted traffic without a connection button', function (): void {
    $buyer = User::factory()->create();
    $order = sb06Order($buyer);
    sb06Activated($order);
    $bot = sb06Bot(976050, $buyer);

    $cases = [
        ['status' => 'EXPIRED', 'message' => 'منقضی شده'],
        ['status' => 'DISABLED', 'message' => 'غیرفعال'],
        ['status' => 'LIMITED', 'message' => 'محدود شده'],
        ['status' => 'ACTIVE', 'expireAt' => '2020-01-01T00:00:00.000Z', 'message' => 'منقضی شده'],
        ['status' => 'ACTIVE', 'userTraffic' => ['usedTrafficBytes' => 2147483648, 'lifetimeUsedTrafficBytes' => 2147483648], 'message' => 'حجم به پایان رسیده'],
    ];
    $sequence = Http::sequence();
    foreach ($cases as $case) {
        $overrides = $case;
        unset($overrides['message']);
        $payload = ['response' => sb06Provider($order, $overrides)];
        $sequence->push($payload)->push($payload);
    }
    Http::fake(['https://remna.test/api/users/42' => $sequence]);

    foreach ($cases as $case) {
        $expected = $case['message'];
        $bot->hearCallbackQueryData('sales:subs:view:'.$order.':0')->reply()
            ->assertRaw(static function (NutgramRequest $request) use ($expected): bool {
                $data = FakeNutgram::getActualData($request);
                $markup = json_encode($data['reply_markup'], JSON_THROW_ON_ERROR);

                $html = sb06RichHtml($request);

                return str_contains($html, 'وضعیت سرویس: <b>')
                    && str_contains($html, $expected)
                    && ! str_contains($html, 'وضعیت ثبت‌شده: 🟢')
                    && ! str_contains($markup, 'sales:subs:link:')
                    && str_contains($markup, 'sales:buy');
            }, index: 2);
        $bot->hearCallbackQueryData('sales:subs:link:'.$order.':0')->reply()
            ->assertCalled('sendMessage', 0);
        Http::assertSent(static fn (Request $r): bool => $r->method() === 'GET');
    }
    expect(DB::table('provisioning_subscriptions')->where('remote_user_id', 42)->value('state'))->toBe('active');
});

it('shows an unknown status for transport failure, not a false active or expired label', function (): void {
    $buyer = User::factory()->create();
    $order = sb06Order($buyer);
    sb06Activated($order);
    $bot = sb06Bot(976051, $buyer);
    Http::fake(['https://remna.test/api/users/42' => Http::response([], 503)]);

    $bot->hearCallbackQueryData('sales:subs:view:'.$order.':0')->reply()
        ->assertRaw(static function (NutgramRequest $request): bool {
            $data = FakeNutgram::getActualData($request);

            $html = sb06RichHtml($request);

            return str_contains($html, 'فعلاً قابل بررسی نیست')
                && ! str_contains($html, 'وضعیت ثبت‌شده: 🟢')
                && ! str_contains(json_encode($data['reply_markup'], JSON_THROW_ON_ERROR), 'sales:subs:link:');
        }, index: 2);
});

it('sends a private PNG QR after the existing link for authorized Sales accounts', function (string $role): void {
    Role::findOrCreate($role, 'web');

    $buyer = User::factory()->create();
    $buyer->syncRoles([$role]);
    $order = sb06Order($buyer);
    sb06Activated($order);
    $bot = sb06Bot(976080, $buyer);

    Http::fake([
        'https://remna.test/api/users/42' => Http::response(['response' => sb06Provider($order)]),
    ]);

    $bot->hearCallbackQueryData('sales:subs:link:'.$order.':0')->reply()
        ->assertCalled('sendPhoto')
        ->assertCalled('sendMessage', 0)
        ->assertCalled('editMessageText', 0);

    Http::assertSentCount(1);
    Http::assertSent(static fn (Request $request): bool => $request->method() === 'GET');

    expect(config('services.remnawave.writes_enabled'))->toBeFalse();
})->with(['member', 'reseller']);

it('renders an inline QR/photo and the full selectable URL in one Persian card', function (string $role): void {
    Role::findOrCreate($role, 'web');
    $buyer = User::factory()->create();
    $buyer->syncRoles([$role]);
    $order = sb06Order($buyer);
    sb06Activated($order);
    $bot = sb06Bot(976092, $buyer);
    Http::fake([
        'https://remna.test/api/users/42' => Http::response(['response' => sb06Provider($order)]),
    ]);

    // Nutgram's fake retains the stream reference, which is intentionally
    // closed after sending; do not reparse the expired multipart image body.
    $bot->hearCallbackQueryData('sales:subs:link:'.$order.':0')->reply()
        ->assertCalled('sendPhoto')
        ->assertCalled('sendMessage', 0);

    Http::assertSentCount(1);
})->with(['member', 'reseller']);

it('keeps a full text link and QR for URLs beyond Telegram media caption limits', function (): void {
    $buyer = User::factory()->create();
    $order = sb06Order($buyer);
    sb06Activated($order);
    $bot = sb06Bot(976093, $buyer);
    $url = 'https://test.example.test/'.str_repeat('a', 1100);
    Http::fake([
        'https://remna.test/api/users/42' => Http::response([
            'response' => sb06Provider($order, ['subscriptionUrl' => $url]),
        ]),
    ]);

    $bot->hearCallbackQueryData('sales:subs:link:'.$order.':0')->reply()
        ->assertCalled('sendPhoto')
        ->assertCalled('sendMessage')
        ->assertRaw(static function (NutgramRequest $request) use ($url): bool {
            $data = FakeNutgram::getActualData($request);

            return str_contains((string) ($data['text'] ?? ''), $url)
                && ! str_contains(json_encode($data['reply_markup'], JSON_THROW_ON_ERROR), 'copy_text');
        }, index: 2);

    Http::assertSentCount(1);
});

it('navigates QR photo Back to owned subscription without text-editing a photo', function (string $role): void {
    Role::findOrCreate($role, 'web');
    $buyer = User::factory()->create();
    $buyer->syncRoles([$role]);
    $order = sb06Order($buyer);
    sb06Activated($order);
    $bot = sb06Bot(976095, $buyer);
    Http::fake([
        'https://remna.test/api/users/42' => Http::response(['response' => sb06Provider($order)]),
    ]);

    // Exact kind of incoming update produced by tapping Back under the QR.
    $bot->hearUpdateType(UpdateType::CALLBACK_QUERY, [
        'id' => 'qr-back-fixture',
        'data' => 'sales:subs:view:'.$order.':0',
        'message' => [
            'from' => [], 'date' => 1703892479,
            'photo' => [
                ['file_id' => 'qr-test', 'file_unique_id' => 'qr-test', 'width' => 480, 'height' => 480],
            ],
            'caption' => '🔐 لینک اتصال',
        ],
    ])->reply()
        ->assertCalled('answerCallbackQuery')
        ->assertCalled('sendRichMessage')
        ->assertCalled('editMessageText', 0)
        ->assertCalled('sendPhoto', 0);

    Http::assertSentCount(1);
    expect(DB::table('sales_orders')->where('id', $order)->value('status'))->toBe('fulfilled');
})->with(['member', 'reseller']);

it('shows Persian Tehran expiry and remaining days to both members and resellers', function (string $role): void {
    Role::findOrCreate($role, 'web');
    $buyer = User::factory()->create();
    $buyer->syncRoles([$role]);
    $order = sb06Order($buyer);
    sb06Activated($order);
    $bot = sb06Bot(976097, $buyer);
    Http::fake([
        'https://remna.test/api/users/42' => Http::response(['response' => sb06Provider($order)]),
    ]);

    $bot->hearCallbackQueryData('sales:subs:view:'.$order.':0')->reply()
        ->assertRaw(static function (NutgramRequest $request): bool {
            $data = FakeNutgram::getActualData($request);
            $html = sb06RichHtml($request);

            return str_contains($html, 'تاریخ انقضا: <b>۱۴۰۶/۰۷/۲۰</b>')
                && str_contains($html, 'ساعت <b>۰۳:۳۰</b> (ایران)')
                && str_contains($html, 'روزهای باقی‌مانده: <b>')
                && ! str_contains($html, 'تاریخ انقضا (UTC)')
                && ! str_contains($html, 'private-sb06-credential');
        }, index: 2);

    Http::assertSentCount(1);
})->with(['member', 'reseller']);

it('opens Rich service details by default and preserves the old pilot and simple callbacks', function (): void {
    $buyer = User::factory()->create();
    $order = sb06Order($buyer);
    sb06Activated($order);
    $bot = sb06Bot(976098, $buyer);
    Http::fake([
        'https://remna.test/api/users/42' => Http::response(['response' => sb06Provider($order)]),
    ]);

    $bot->hearCallbackQueryData("sales:subs:view:{$order}:0")->reply()
        ->assertCalled('editMessageText')
        ->assertCalled('sendRichMessage', 0)
        ->assertRaw(static function (NutgramRequest $request) use ($order): bool {
            $data = FakeNutgram::getActualData($request);
            $rich = is_string($data['rich_message'] ?? null)
                ? json_decode($data['rich_message'], true, 512, JSON_THROW_ON_ERROR)
                : ($data['rich_message'] ?? []);
            $html = sb06RichHtml($request);
            $buttons = (string) ($data['reply_markup'] ?? '');

            return ($rich['is_rtl'] ?? false) === true
                && substr_count($html, '<details>') === 3
                && str_contains($html, '<h4>📦 اشتراک آزمایشی</h4>')
                && str_contains($html, '<summary>📊 جزئیات مصرف</summary>')
                && str_contains($html, '<summary>🧾 مشخصات سفارش</summary>')
                && str_contains($html, '<summary>📱 راهنمای اتصال</summary>')
                && str_contains($html, 'وضعیت سرویس:')
                && str_contains($html, 'باقی‌مانده:')
                && str_contains($html, 'تاریخ انقضا:')
                && ! str_contains($html, 'private-sb06-credential')
                && str_contains($buttons, "sales:subs:link:{$order}:0")
                && ! str_contains($buttons, "sales:subs:simple:{$order}:0")
                && ! str_contains($buttons, "sales:subs:view:{$order}:0")
                && str_contains($buttons, 'sales:help:apps')
                && ! str_contains($buttons, '✨ نمایش جدید');
        }, index: 2);

    // Already-sent pilot buttons continue to work after the promotion.
    $bot->hearCallbackQueryData("sales:subs:rich:{$order}:0")->reply()
        ->assertRaw(static fn (NutgramRequest $request): bool => str_contains(sb06RichHtml($request), '<details>'), index: 2);

    // The explicit compatibility route uses plain text without a redundant refresh.
    $bot->hearCallbackQueryData("sales:subs:simple:{$order}:0")->reply()
        ->assertRaw(static function (NutgramRequest $request) use ($order): bool {
            $data = FakeNutgram::getActualData($request);
            $buttons = (string) ($data['reply_markup'] ?? '');

            return ! isset($data['rich_message'])
                && str_contains((string) ($data['text'] ?? ''), 'وضعیت سرویس:')
                && ! str_contains($buttons, "sales:subs:simple:{$order}:0")
                && str_contains($buttons, "sales:subs:link:{$order}:0")
                && ! str_contains($buttons, '✨ نمایش جدید');
        }, index: 2);

    Http::assertSent(static fn (Request $r): bool => $r->method() === 'GET');
    expect(DB::table('sales_orders')->where('id', $order)->value('status'))->toBe('fulfilled');
});

it('keeps rich previews private, owner-checked, and honest for pending services', function (): void {
    $buyer = User::factory()->create();
    $other = User::factory()->create();
    $order = sb06Order($buyer);
    $bot = sb06Bot(976099, $buyer);
    $foreign = sb06Bot(976100, $other);
    Http::fake();

    $foreign->hearCallbackQueryData("sales:subs:rich:{$order}:0")->reply()
        ->assertCalled('editMessageText')->assertCalled('sendRichMessage', 0);

    $bot->hearCallbackQueryData("sales:subs:rich:{$order}:0")->reply()
        ->assertRaw(static function (NutgramRequest $request): bool {
            $data = FakeNutgram::getActualData($request);
            $rich = is_string($data['rich_message'] ?? null)
                ? json_decode($data['rich_message'], true, 512, JSON_THROW_ON_ERROR)
                : ($data['rich_message'] ?? []);
            $html = (string) ($rich['html'] ?? '');

            return str_contains($html, 'وضعیت ثبت‌شده:')
                && str_contains($html, 'پس از فعال‌سازی')
                && ! str_contains($html, '🟢 فعال')
                && ! str_contains((string) ($data['reply_markup'] ?? ''), 'sales:subs:link:');
        }, index: 1);

    $bot->setCommonChat(Chat::make(-976099, ChatType::GROUP));
    $bot->hearCallbackQueryData("sales:subs:rich:{$order}:0")->reply()->assertNoReply();
    Http::assertNothingSent();
});

it('shows a member-first limited service summary with exact exhausted quota and honest next steps', function (): void {
    $buyer = User::factory()->create();
    $buyer->syncRoles(['member']);
    $order = sb06Order($buyer);
    sb06Activated($order);
    $bot = sb06Bot(976090, $buyer);
    Http::fake([
        'https://remna.test/api/users/42' => Http::response(['response' => sb06Provider($order, [
            'status' => 'LIMITED',
            'userTraffic' => ['usedTrafficBytes' => 2 * 1073741824, 'lifetimeUsedTrafficBytes' => 2 * 1073741824],
        ])]),
    ]);

    $bot->hearCallbackQueryData('sales:subs:view:'.$order.':0')->reply()
        ->assertRaw(static function (NutgramRequest $request): bool {
            $html = sb06RichHtml($request);
            $payload = FakeNutgram::getActualData($request);
            $buttons = json_encode($payload['reply_markup'], JSON_THROW_ON_ERROR);

            return str_contains($html, '<p>وضعیت سرویس: <b>🟠 محدود شده</b></p>')
                && str_contains($html, '📊 حجم باقی‌مانده: <b>۰ مگابایت</b>')
                && str_contains($html, 'روزهای باقی‌مانده:')
                && str_contains($html, 'تاریخ انقضا:')
                && str_contains($html, 'حجم سرویس به پایان رسیده است')
                && str_contains($html, '<details><summary>📊 جزئیات مصرف</summary>')
                && str_contains($html, '<details><summary>🧾 مشخصات سفارش</summary>')
                && str_contains($html, '<details><summary>📱 راهنمای اتصال</summary>')
                && str_contains($buttons, 'sales:buy')
                && ! str_contains($buttons, 'sales:subs:simple:')
                && str_contains($buttons, 'sales:subs:list:')
                && ! str_contains($buttons, 'sales:subs:link:')
                && ! str_contains($html, 'private-sb06-credential')
                && ! str_contains($html, '0.00 گیگابایت');
        }, index: 2);
    Http::assertSentCount(1);
    Http::assertSent(static fn (Request $request): bool => $request->method() === 'GET');
});

it('shows member sub-gigabyte quota as MiB with connection as first native action', function (): void {
    $buyer = User::factory()->create();
    $buyer->syncRoles(['member']);
    $order = sb06Order($buyer);
    sb06Activated($order);
    $bot = sb06Bot(976091, $buyer);
    Http::fake([
        'https://remna.test/api/users/42' => Http::response(['response' => sb06Provider($order, [
            'userTraffic' => [
                'usedTrafficBytes' => 2 * 1073741824 - 100 * 1048576,
                'lifetimeUsedTrafficBytes' => 2 * 1073741824 - 100 * 1048576,
            ],
        ])]),
    ]);

    $bot->hearCallbackQueryData('sales:subs:view:'.$order.':0')->reply()
        ->assertRaw(static function (NutgramRequest $request) use ($order): bool {
            $html = sb06RichHtml($request);
            $payload = FakeNutgram::getActualData($request);
            $keyboard = json_decode($payload['reply_markup'], true, 512, JSON_THROW_ON_ERROR);

            return str_contains($html, '<p>وضعیت سرویس: <b>🟢 فعال</b></p>')
                && str_contains($html, 'حجم باقی‌مانده: <b>۱۰۰ مگابایت</b>')
                && ! str_contains($html, '0.10 گیگابایت')
                && ($keyboard['inline_keyboard'][0][0]['callback_data'] ?? null) === "sales:subs:link:{$order}:0"
                && ! str_contains($html, 'private-sb06-credential');
        }, index: 2);
    Http::assertSentCount(1);
});

it('does not claim exhaustion for a merely limited member and never fabricates usage during outage', function (): void {
    $buyer = User::factory()->create();
    $buyer->syncRoles(['member']);
    $order = sb06Order($buyer);
    sb06Activated($order);
    $bot = sb06Bot(976092, $buyer);
    Http::fake([
        'https://remna.test/api/users/42' => Http::response(['response' => sb06Provider($order, [
            'status' => 'LIMITED',
            'userTraffic' => ['usedTrafficBytes' => 1073741824, 'lifetimeUsedTrafficBytes' => 1073741824],
        ])]),
    ]);

    $bot->hearCallbackQueryData('sales:subs:view:'.$order.':0')->reply()
        ->assertRaw(static function (NutgramRequest $request): bool {
            $html = sb06RichHtml($request);

            return str_contains($html, 'وضعیت سرویس: <b>🟠 محدود شده</b>')
                && str_contains($html, 'این سرویس محدود شده است')
                && ! str_contains($html, 'حجم سرویس به پایان رسیده است');
        }, index: 2);

    config()->set('services.remnawave.url', 'https://offline-remna.test');
    Http::fake(['https://offline-remna.test/api/users/42' => Http::response([], 503)]);
    $bot->hearCallbackQueryData('sales:subs:view:'.$order.':0')->reply()
        ->assertRaw(static function (NutgramRequest $request) use ($order): bool {
            $html = sb06RichHtml($request);
            $markup = FakeNutgram::getActualData($request)['reply_markup'];
            $keyboard = is_string($markup) ? json_decode($markup, true, flags: JSON_THROW_ON_ERROR) : $markup;
            $retry = collect($keyboard['inline_keyboard'])->flatten(1)->firstWhere('callback_data', "sales:subs:view:{$order}:0");

            return str_contains($html, 'وضعیت سرویس: <b>⚪ فعلاً قابل بررسی نیست</b>')
                && str_contains($html, 'وضعیت و مصرف لحظه‌ای نامشخص است')
                && ($retry['text'] ?? null) === '🔄 بررسی دوباره'
                && ! str_contains($html, 'حجم باقی‌مانده: <b>۰ مگابایت</b>');
        }, index: 2);
});

it('shows reseller customer-first Rich details with exact zero quota and safe next steps', function (): void {
    Role::findOrCreate('reseller', 'web');
    $reseller = User::factory()->create();
    $reseller->syncRoles(['reseller']);
    $order = sb06Order($reseller);
    sb06Activated($order);
    $bot = sb06Bot(976093, $reseller);
    Http::fake([
        'https://remna.test/api/users/42' => Http::response(['response' => sb06Provider($order, [
            'status' => 'LIMITED',
            'userTraffic' => ['usedTrafficBytes' => 2 * 1073741824, 'lifetimeUsedTrafficBytes' => 2 * 1073741824],
        ])]),
    ]);

    $bot->hearCallbackQueryData('sales:subs:view:'.$order.':0')->reply()
        ->assertRaw(static function (NutgramRequest $request) use ($order): bool {
            $html = sb06RichHtml($request);
            $payload = FakeNutgram::getActualData($request);
            $keyboard = json_decode($payload['reply_markup'], true, 512, JSON_THROW_ON_ERROR);
            $actions = json_encode($keyboard, JSON_THROW_ON_ERROR);

            return str_contains($html, '<h4>👤 مشتری بدون نام</h4>')
                && str_contains($html, '📦 پلن: اشتراک آزمایشی · 10 گیگابایت · 30 روز')
                && str_contains($html, 'وضعیت سرویس: <b>🟠 محدود شده</b>')
                && str_contains($html, '📊 حجم باقی‌مانده: <b>۰ مگابایت</b>')
                && str_contains($html, 'روزهای باقی‌مانده:')
                && str_contains($html, 'تاریخ انقضا:')
                && str_contains($html, 'حجم سرویس تمام شده است')
                && str_contains($html, '<details><summary>📊 جزئیات مصرف</summary>')
                && str_contains($html, '<details><summary>🧾 مشخصات سفارش</summary>')
                && str_contains($html, '<details><summary>📱 راهنمای اتصال</summary>')
                && str_contains($actions, 'sales:buy')
                && str_contains($actions, "sales:subs:label:edit:{$order}:0")
                && ! str_contains($actions, "sales:subs:simple:{$order}:0")
                && ! str_contains($actions, 'sales:subs:link:')
                && ! str_contains($html, 'private-sb06-credential')
                && ! str_contains($html, '0.00 گیگابایت');
        }, index: 2);

    $bot->hearCallbackQueryData('sales:subs:simple:'.$order.':0')->reply()
        ->assertRaw(static function (NutgramRequest $request) use ($order): bool {
            $payload = FakeNutgram::getActualData($request);
            $actions = (string) ($payload['reply_markup'] ?? '');

            return ! isset($payload['rich_message'])
                && str_contains((string) ($payload['text'] ?? ''), 'باقی‌مانده: 0.00 گیگابایت')
                && str_contains($actions, "sales:subs:label:edit:{$order}:0");
        }, index: 2);
    Http::assertSentCount(2);
});

it('shows a reseller customer name and prioritizes a verified active service connection', function (): void {
    Role::findOrCreate('reseller', 'web');
    $reseller = User::factory()->create();
    $reseller->syncRoles(['reseller']);
    $order = sb06Order($reseller);
    sb06Activated($order);
    app(ManageResellerServiceLabels::class)->save(
        $reseller->id, $order, 'علی <Test> &',
    );
    $bot = sb06Bot(976094, $reseller);
    Http::fake([
        'https://remna.test/api/users/42' => Http::response(['response' => sb06Provider($order, [
            'userTraffic' => [
                'usedTrafficBytes' => 2 * 1073741824 - 100 * 1048576,
                'lifetimeUsedTrafficBytes' => 2 * 1073741824 - 100 * 1048576,
            ],
        ])]),
    ]);

    $bot->hearCallbackQueryData('sales:subs:view:'.$order.':0')->reply()
        ->assertRaw(static function (NutgramRequest $request) use ($order): bool {
            $html = sb06RichHtml($request);
            $payload = FakeNutgram::getActualData($request);
            $buttons = json_decode($payload['reply_markup'], true, 512, JSON_THROW_ON_ERROR);

            return str_contains($html, '<h4>👤 علی &lt;Test&gt; &amp;</h4>')
                && ! str_contains($html, '<Test>')
                && str_contains($html, 'حجم باقی‌مانده: <b>۱۰۰ مگابایت</b>')
                && str_contains($html, 'وضعیت سرویس: <b>🟢 فعال</b>')
                && ($buttons['inline_keyboard'][0][0]['callback_data'] ?? null) === "sales:subs:link:{$order}:0"
                && str_contains(json_encode($buttons, JSON_THROW_ON_ERROR), "sales:subs:label:edit:{$order}:0")
                && ! str_contains($html, 'private-sb06-credential');
        }, index: 2);
    Http::assertSentCount(1);
});

it('does not claim quota exhaustion from LIMITED alone or expose false live reseller values', function (): void {
    Role::findOrCreate('reseller', 'web');
    $reseller = User::factory()->create();
    $reseller->syncRoles(['reseller']);
    $order = sb06Order($reseller);
    sb06Activated($order);
    $bot = sb06Bot(976095, $reseller);
    Http::fake(['https://remna.test/api/users/42' => Http::response(['response' => sb06Provider($order, [
        'status' => 'LIMITED',
        'userTraffic' => ['usedTrafficBytes' => 1073741824, 'lifetimeUsedTrafficBytes' => 1073741824],
    ])])]);

    $bot->hearCallbackQueryData('sales:subs:view:'.$order.':0')->reply()
        ->assertRaw(static function (NutgramRequest $request): bool {
            $html = sb06RichHtml($request);

            return str_contains($html, 'این سرویس محدود شده است') === false
                && str_contains($html, 'سرویس محدود شده است.')
                && ! str_contains($html, 'حجم سرویس تمام شده است')
                && str_contains($html, 'حجم باقی‌مانده: <b>۱.۰۰ گیگابایت</b>');
        }, index: 2);

    config()->set('services.remnawave.url', 'https://offline-remna.test');
    Http::fake(['https://offline-remna.test/api/users/42' => Http::response([], 503)]);
    $bot->hearCallbackQueryData('sales:subs:view:'.$order.':0')->reply()
        ->assertRaw(static function (NutgramRequest $request) use ($order): bool {
            $html = sb06RichHtml($request);
            $markup = FakeNutgram::getActualData($request)['reply_markup'];
            $keyboard = is_string($markup) ? json_decode($markup, true, flags: JSON_THROW_ON_ERROR) : $markup;
            $retry = collect($keyboard['inline_keyboard'])->flatten(1)->firstWhere('callback_data', "sales:subs:view:{$order}:0");

            return str_contains($html, 'وضعیت سرویس: <b>⚪ فعلاً قابل بررسی نیست</b>')
                && str_contains($html, 'وضعیت و مصرف لحظه‌ای مشخص نیست')
                && ($retry['text'] ?? null) === '🔄 بررسی دوباره'
                && ! str_contains($html, 'حجم باقی‌مانده: <b>۰ مگابایت</b>');
        }, index: 2);
});

it('puts the reseller customer and plan before the unchanged full credential in long-link fallback', function (): void {
    Role::findOrCreate('reseller', 'web');
    $reseller = User::factory()->create();
    $reseller->syncRoles(['reseller']);
    $order = sb06Order($reseller);
    sb06Activated($order);
    app(ManageResellerServiceLabels::class)->save($reseller->id, $order, 'علی <دوست> &');
    $bot = sb06Bot(976099, $reseller);
    $url = 'https://test.example.test/'.str_repeat('x', 1100);
    Http::fake(['https://remna.test/api/users/42' => Http::response([
        'response' => sb06Provider($order, ['subscriptionUrl' => $url]),
    ])]);

    $bot->hearCallbackQueryData('sales:subs:link:'.$order.':0')->reply()
        ->assertCalled('sendPhoto')
        ->assertCalled('sendMessage')
        ->assertRaw(static function (NutgramRequest $request) use ($url, $order): bool {
            $data = FakeNutgram::getActualData($request);
            $text = (string) ($data['text'] ?? '');
            $keyboard = is_string($data['reply_markup'])
                ? json_decode($data['reply_markup'], true, 512, JSON_THROW_ON_ERROR)
                : $data['reply_markup'];
            $actions = json_encode($keyboard, JSON_THROW_ON_ERROR);

            return str_contains($text, '<b>🔐 اتصال سرویس</b>')
                && str_contains($text, '👤 علی &lt;دوست&gt; &amp;')
                && str_contains($text, '📦 اشتراک آزمایشی')
                && str_contains($text, '🔗 <b>لینک اشتراک</b>')
                && str_contains($text, '<code>'.$url.'</code>')
                && ($data['protect_content'] ?? false) !== true
                && ! str_contains($text, 'علی <دوست> &')
                && ! str_contains($text, "اتصال #{$order}")
                && str_contains($actions, 'sales:help:apps')
                && str_contains($actions, 'sales:support')
                && str_contains($actions, "sales:subs:view:{$order}:0")
                && ! str_contains($actions, 'copy_text');
        }, index: 2);
    Http::assertSentCount(1);
});

it('keeps the ordinary member card plan-first without customer metadata or extra provider reads', function (): void {
    Role::findOrCreate('member', 'web');
    $member = User::factory()->create();
    $member->syncRoles(['member']);
    $order = sb06Order($member);
    sb06Activated($order);
    $bot = sb06Bot(976100, $member);
    $url = 'https://test.example.test/'.str_repeat('y', 1100);
    Http::fake(['https://remna.test/api/users/42' => Http::response([
        'response' => sb06Provider($order, ['subscriptionUrl' => $url]),
    ])]);

    $bot->hearCallbackQueryData('sales:subs:link:'.$order.':0')->reply()
        ->assertCalled('sendPhoto')
        ->assertCalled('sendMessage')
        ->assertRaw(static function (NutgramRequest $request) use ($url): bool {
            $data = FakeNutgram::getActualData($request);
            $text = (string) ($data['text'] ?? '');

            return str_contains($text, '<b>🔐 اتصال سرویس</b>')
                && str_contains($text, '📦 اشتراک آزمایشی')
                && ! str_contains($text, '👤 مشتری')
                && str_contains($text, $url);
        }, index: 2);
    Http::assertSentCount(1);
});

it('preserves official subscription page access and selectable URL in the long fallback', function (): void {
    config()->set('sales.subscription_page_host', 'sub.example.test');
    Role::findOrCreate('reseller', 'web');
    $reseller = User::factory()->create();
    $reseller->syncRoles(['reseller']);
    $order = sb06Order($reseller);
    sb06Activated($order);
    $bot = sb06Bot(976110, $reseller);
    $url = 'https://sub.example.test/'.str_repeat('z', 1100);
    Http::fake(['https://remna.test/api/users/42' => Http::response([
        'response' => sb06Provider($order, ['subscriptionUrl' => $url]),
    ])]);

    $bot->hearCallbackQueryData('sales:subs:page:'.$order.':0')->reply()
        ->assertCalled('sendPhoto')
        ->assertCalled('sendMessage')
        ->assertRaw(static function (NutgramRequest $request) use ($url, $order): bool {
            $data = FakeNutgram::getActualData($request);
            $buttons = json_encode($data['reply_markup'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

            return str_contains((string) ($data['text'] ?? ''), '<b>🌐 صفحه اشتراک</b>')
                && str_contains((string) ($data['text'] ?? ''), '<code>'.$url.'</code>')
                && ($data['protect_content'] ?? false) !== true
                && str_contains($buttons, 'باز کردن صفحه اشتراک')
                && str_contains($buttons, "sales:subs:link:{$order}:0")
                && ! str_contains($buttons, 'copy_text');
        }, index: 2);
    Http::assertSentCount(1);
});

/**
 * Give activation-notification fixtures the exact Sales roles used in production.
 * The same SubscriptionActivated delivery path must remain shareable for both.
 */
function sb06ActivationBuyer(string $role): User
{
    Role::findOrCreate($role, 'web');
    $buyer = User::factory()->create();
    $buyer->syncRoles([$role]);
    TelegramAccount::query()->create(['user_id' => $buyer->id, 'telegram_user_id' => 976901]);

    return $buyer;
}

/**
 * Activation notices reuse the existing owner-checked credential Action and
 * old QR callback; test fixtures do not simulate real Provider deployment.
 */
function sb06ActivationNotice(User $buyer, int $orderId): int
{
    config()->set('telegram_notifications.enabled', true);
    config()->set('telegram.sales.enabled', true);
    config()->set('telegram.sales.token', '54321:sales_test');
    config()->set('nutgram.token', '12345:admin_test');
    Queue::fake();

    DB::table('telegram_bot_contacts')->insert([
        'user_id' => $buyer->id, 'bot_key' => 'sales', 'chat_id' => 976901,
        'delivery_status' => 'reachable', 'last_seen_at' => now(),
        'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('sales_fulfillment_outbox')->insert([
        'sales_order_id' => $orderId, 'event_key' => 'sb06-activation:'.$orderId,
        'state' => 'completed', 'attempts' => 1, 'created_at' => now(), 'updated_at' => now(),
    ]);
    app(PaymentNotificationOutbox::class)->activated($orderId, $buyer->id);

    return (int) DB::table('telegram_notification_deliveries')
        ->where('event_type', 'SubscriptionActivated')->where('order_id', $orderId)
        ->value('id');
}

/** Read a form field from either native or multipart fake HTTP requests. */
function sb06PhotoField(Request $request, string $name): ?string
{
    $fields = $request->data();
    if (isset($fields[$name]) && is_scalar($fields[$name])) {
        return (string) $fields[$name];
    }
    foreach ($fields as $part) {
        if (is_array($part) && ($part['name'] ?? null) === $name
            && is_scalar($part['contents'] ?? null)) {
            return (string) $part['contents'];
        }
    }

    return null;
}

it('keeps shared notification text protected unless a caller explicitly opts out', function (): void {
    config()->set('telegram.sales.enabled', true);
    config()->set('telegram.sales.token', '54321:sales_test');
    Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true])]);

    $method = new ReflectionMethod(TelegramNotificationSender::class, 'text');
    $method->invoke(app(TelegramNotificationSender::class), 'sales', 976901, 'پیام محافظت‌شده', null, 'HTML', false);

    Http::assertSent(static fn (Request $request): bool => str_contains($request->url(), '/sendMessage')
        && (string) $request['protect_content'] === 'true');
});

it('sends one shareable QR photo with the full caption link for members and resellers', function (string $role): void {
    $buyer = sb06ActivationBuyer($role);
    $orderId = sb06Order($buyer);
    sb06Activated($orderId);
    $deliveryId = sb06ActivationNotice($buyer, $orderId);
    $url = 'https://test.example.test/private-subscription?key=abc&mode=auto';
    config()->set('sales.subscription_page_host', 'test.example.test');
    Http::fake([
        'https://remna.test/api/users/42' => Http::response(['response' => sb06Provider($orderId, ['subscriptionUrl' => $url])]),
        'https://api.telegram.org/*' => Http::response(['ok' => true]),
    ]);

    app(DispatchTelegramNotification::class, ['deliveryId' => $deliveryId])
        ->handle(app(TelegramNotificationSender::class));

    expect(DB::table('telegram_notification_deliveries')->where('id', $deliveryId)->value('state'))->toBe('sent');
    Http::assertSentCount(2);
    Http::assertSent(static fn (Request $r): bool => $r->method() === 'GET'
        && $r->url() === 'https://remna.test/api/users/42');
    $photoRequest = Http::recorded(static fn (Request $request): bool => str_contains($request->url(), '54321:sales_test/sendPhoto'))->first();
    expect($photoRequest)->not->toBeNull();
    $request = $photoRequest[0];
    $buttons = json_decode((string) sb06PhotoField($request, 'reply_markup'), true, 512, JSON_THROW_ON_ERROR)['inline_keyboard'];

    expect((string) sb06PhotoField($request, 'chat_id'))->toBe('976901')
        ->and(sb06PhotoField($request, 'protect_content'))->toBeNull()
        ->and((string) sb06PhotoField($request, 'parse_mode'))->toBe('HTML')
        ->and((string) sb06PhotoField($request, 'caption'))->toContain('سرویس شما فعال شد')
        ->and((string) sb06PhotoField($request, 'caption'))->toContain('لینک اتصال اختصاصی')
        ->and((string) sb06PhotoField($request, 'caption'))->toContain('key=abc&amp;mode=auto')
        ->and((string) $request->body())->toContain('denagate-activation-qr.png')
        ->and((string) $request->body())->toContain("\x89PNG\r\n\x1a\n")
        ->and($buttons[0][0]['text'] ?? null)->toBe('📋 کپی لینک اتصال')
        ->and($buttons[0][0]['style'] ?? null)->toBe('success')
        ->and($buttons[0][0]['copy_text']['text'] ?? null)->toBe($url);
    $callbacks = array_map(
        static fn (array $row): ?string => $row[0]['callback_data'] ?? null,
        $buttons,
    );
    expect($callbacks)->toContain('sales:subs:page:'.$orderId.':0')
        ->toContain('sales:help:apps')
        ->not->toContain('sales:subs:link:'.$orderId.':0')
        ->not->toContain($url);
    Http::assertNotSent(static fn (Request $r): bool => str_contains($r->url(), '54321:sales_test/sendMessage'));
    expect(DB::table('telegram_notification_deliveries')->where('id', $deliveryId)->value('event_key'))
        ->not->toContain($url);
})->with(['member', 'reseller']);

it('keeps the full long URL below the shareable QR photo for members and resellers', function (string $role): void {
    $buyer = sb06ActivationBuyer($role);
    $orderId = sb06Order($buyer);
    sb06Activated($orderId);
    $id = sb06ActivationNotice($buyer, $orderId);
    $url = 'https://test.example.test/'.str_repeat('x', 275);
    Http::fake([
        'https://remna.test/api/users/42' => Http::response(['response' => sb06Provider($orderId, ['subscriptionUrl' => $url])]),
        'https://api.telegram.org/*' => Http::response(['ok' => true]),
    ]);

    app(DispatchTelegramNotification::class, ['deliveryId' => $id])->handle(app(TelegramNotificationSender::class));
    expect(DB::table('telegram_notification_deliveries')->where('id', $id)->value('state'))->toBe('sent');
    Http::assertSent(static function (Request $r) use ($url): bool {
        if (! str_contains($r->url(), '/sendPhoto')) {
            return false;
        }
        $markup = (string) sb06PhotoField($r, 'reply_markup');

        return str_contains((string) sb06PhotoField($r, 'caption'), $url)
            && str_contains((string) sb06PhotoField($r, 'caption'), 'برای دکمه کپی تلگرام')
            && ! str_contains($markup, 'copy_text')
            && ! str_contains($markup, 'sales:subs:link:')
            && sb06PhotoField($r, 'protect_content') === null;
    });
    Http::assertNotSent(static fn (Request $r): bool => str_contains($r->url(), '/sendMessage'));
})->with(['member', 'reseller']);

it('keeps activation guidance protected when the Provider credential read fails', function (string $role): void {
    $buyer = sb06ActivationBuyer($role);
    $orderId = sb06Order($buyer);
    sb06Activated($orderId);
    $id = sb06ActivationNotice($buyer, $orderId);
    Http::fake([
        'https://remna.test/api/users/42' => Http::response([], 503),
        'https://api.telegram.org/*' => Http::response(['ok' => true]),
    ]);
    app(DispatchTelegramNotification::class, ['deliveryId' => $id])->handle(app(TelegramNotificationSender::class));

    expect(DB::table('telegram_notification_deliveries')->where('id', $id)->value('state'))->toBe('sent');
    Http::assertSent(static function (Request $r) use ($orderId): bool {
        if (! str_contains($r->url(), '54321:sales_test/sendMessage')) {
            return false;
        }
        $markup = (string) sb06PhotoField($r, 'reply_markup');

        return str_contains((string) $r['text'], 'سرویس شما فعال شد')
            && str_contains((string) $r['text'], 'راهنمای نصب')
            && ! str_contains((string) $r['text'], 'private-sb06-credential')
            && ! str_contains($markup, 'copy_text')
            && str_contains($markup, 'sales:subs:link:'.$orderId.':0')
            && sb06PhotoField($r, 'protect_content') === 'true';
    });
    Http::assertSentCount(2);
})->with(['member', 'reseller']);

it('keeps the full link and QR action shareable when the caption is too long for one photo', function (string $role): void {
    $buyer = sb06ActivationBuyer($role);
    $orderId = sb06Order($buyer);
    sb06Activated($orderId);
    $id = sb06ActivationNotice($buyer, $orderId);
    $url = 'https://test.example.test/'.str_repeat('z', 900);
    Http::fake([
        'https://remna.test/api/users/42' => Http::response(['response' => sb06Provider($orderId, ['subscriptionUrl' => $url])]),
        'https://api.telegram.org/*' => Http::response(['ok' => true]),
    ]);

    app(DispatchTelegramNotification::class, ['deliveryId' => $id])->handle(app(TelegramNotificationSender::class));

    expect(DB::table('telegram_notification_deliveries')->where('id', $id)->value('state'))->toBe('sent');
    Http::assertSentCount(2);
    Http::assertSent(static function (Request $r) use ($url, $orderId): bool {
        if (! str_contains($r->url(), '54321:sales_test/sendMessage')) {
            return false;
        }

        return str_contains((string) $r['text'], $url)
            && str_contains((string) sb06PhotoField($r, 'reply_markup'), 'sales:subs:link:'.$orderId.':0')
            && sb06PhotoField($r, 'protect_content') === null;
    });
    Http::assertNotSent(static fn (Request $r): bool => str_contains($r->url(), '/sendPhoto'));
})->with(['member', 'reseller']);

it('never sends a duplicate text if the QR photo upload outcome is unsuccessful', function (string $role): void {
    $buyer = sb06ActivationBuyer($role);
    $orderId = sb06Order($buyer);
    sb06Activated($orderId);
    $id = sb06ActivationNotice($buyer, $orderId);
    Http::fake([
        'https://remna.test/api/users/42' => Http::response(['response' => sb06Provider($orderId)]),
        'https://api.telegram.org/*/sendPhoto' => Http::response(['ok' => false], 500),
    ]);

    app(DispatchTelegramNotification::class, ['deliveryId' => $id])->handle(app(TelegramNotificationSender::class));

    expect(DB::table('telegram_notification_deliveries')->where('id', $id)->value('state'))->toBe('pending');
    Http::assertSentCount(2);
    Http::assertSent(static fn (Request $r): bool => str_contains($r->url(), '/sendPhoto'));
    Http::assertNotSent(static fn (Request $r): bool => str_contains($r->url(), '/sendMessage'));
})->with(['member', 'reseller']);

it('offers a plain copyable reseller reminder only after a verified live read', function (): void {
    Role::findOrCreate('reseller', 'web');
    $buyer = User::factory()->create();
    $buyer->assignRole('reseller');
    $order = sb06Order($buyer);
    sb06Activated($order);
    app(ManageResellerServiceLabels::class)->save($buyer->id, $order, 'علی <مشتری>');
    $bot = sb06Bot(976250, $buyer);
    Http::fake(['https://remna.test/api/users/42' => Http::sequence()
        ->push(['response' => sb06Provider($order)])
        ->push([], 503),
    ]);
    $bot->hearCallbackQueryData('sales:subs:view:'.$order.':0')->reply()
        ->assertRaw(static function (NutgramRequest $request): bool {
            $data = FakeNutgram::getActualData($request);
            $keyboard = json_decode($data['reply_markup'], true, 512, JSON_THROW_ON_ERROR);
            foreach ($keyboard['inline_keyboard'] as $row) {
                foreach ($row as $button) {
                    if (($button['text'] ?? '') === '📋 کپی یادآوری تمدید') {
                        $text = $button['copy_text']['text'] ?? '';

                        return str_contains($text, 'سلام، وقتتون بخیر 🌱')
                            && str_contains($text, 'اعتبار سرویس علی <مشتری> در تاریخ')
                            && str_contains($text, ' ساعت ')
                            && str_contains($text, 'تموم می‌شه.')
                            && str_contains($text, 'اگر قصد تمدید دارید، پیام بدید تا راهنمایی‌تون کنم.')
                            && ! str_contains($text, 'تهران')
                            && ! str_contains($text, '«')
                            && ! str_contains($text, '»')
                            && ! str_contains($text, 'private-sb06')
                            && mb_strlen($text) <= 256;
                    }
                }
            }

            return false;
        }, index: 2);
    $bot->hearCallbackQueryData('sales:subs:view:'.$order.':0')->reply()
        ->assertRaw(static function (NutgramRequest $request): bool {
            $data = FakeNutgram::getActualData($request);

            return ! str_contains((string) ($data['reply_markup'] ?? ''), 'copy_text');
        }, index: 2);
    expect(DB::table('provisioning_operations')->count())->toBe(0);
});
