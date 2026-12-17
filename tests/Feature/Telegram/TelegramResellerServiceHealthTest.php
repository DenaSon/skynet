<?php

declare(strict_types=1);

use App\Modules\Identity\Application\SubscriptionViewer;
use App\Modules\Identity\Infrastructure\Models\TelegramAccount;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Provisioning\Application\GetSubscriptionUsage;
use App\Modules\Provisioning\Application\ReadResellerServiceHealth;
use App\Modules\Sales\Application\CalculateQuote;
use App\Modules\Sales\Application\ConfigureProduct;
use App\Modules\Sales\Application\ConfigureRate;
use App\Modules\Sales\Application\CreatePendingOrder;
use App\Modules\Sales\Application\ManageResellerServiceLabels;
use GuzzleHttp\Psr7\Request as NutgramRequest;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ChatType;
use SergiX44\Nutgram\Telegram\Types\Chat\Chat;
use SergiX44\Nutgram\Telegram\Types\User\User as TelegramUser;
use SergiX44\Nutgram\Testing\FakeNutgram;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Role::findOrCreate('reseller', 'web');
    Role::findOrCreate('member', 'web');
    config()->set('services.remnawave.url', 'https://rw-health.test');
    config()->set('services.remnawave.token', 'fake-token');
    config()->set('services.remnawave.writes_enabled', false);
    config()->set('sales.manual_bank_review_enabled', false);
    Http::preventStrayRequests();
    app(ConfigureProduct::class)->handle('health-vpn', 'پلن نمایندگی');
    app(ConfigureRate::class)->handle('health-vpn', 30, 100_000, 20_000);
    $route = new Route('POST', 'api/telegram/sales/webhook', static fn (): null => null);
    $route->defaults('bot_key', 'sales');
    $route->bind(request());
    request()->setRouteResolver(static fn (): Route => $route);
});

function rshRich(NutgramRequest $request): string
{
    $data = FakeNutgram::getActualData($request);
    $rich = is_string($data['rich_message'] ?? null)
        ? json_decode($data['rich_message'], true, 512, JSON_THROW_ON_ERROR)
        : ($data['rich_message'] ?? []);

    return (string) ($rich['html'] ?? '');
}

function rshUser(): User
{
    $user = User::factory()->create();
    $user->syncRoles(['reseller']);

    return $user;
}

function rshOrder(User $buyer): int
{
    $quote = app(CalculateQuote::class)->handle($buyer->id, 'health-vpn', 30, 10);
    $id = app(CreatePendingOrder::class)->handle($buyer->id, $quote, bin2hex(random_bytes(16)))->id;
    DB::table('sales_orders')->where('id', $id)->update(['status' => 'fulfilled']);
    $reference = 'rsh-owned:'.$id;
    $sub = DB::table('provisioning_subscriptions')->insertGetId([
        'reference' => $reference,
        'remote_username' => 'sk_'.substr(hash('sha256', $reference), 0, 24),
        'remote_user_id' => $id + 2300,
        'state' => 'active',
        'last_operation_key' => 'rsh-test:'.$id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::table('provisioning_order_links')->insert([
        'sales_order_id' => $id, 'provisioning_subscription_id' => $sub, 'created_at' => now(),
    ]);

    return $id;
}

/** @return array<string,mixed> */
function rshRemote(int $orderId, array $overrides = []): array
{
    $reference = 'rsh-owned:'.$orderId;

    return [
        'id' => $orderId + 2300,
        'username' => 'sk_'.substr(hash('sha256', $reference), 0, 24),
        'shortUuid' => 'health-owner',
        'status' => 'ACTIVE',
        'expireAt' => now()->addDays(14)->toIso8601String(),
        'trafficLimitBytes' => 2 * 1073741824,
        'trafficLimitStrategy' => 'NO_RESET',
        'subscriptionUrl' => 'https://private-health.test/token',
        'userTraffic' => ['usedTrafficBytes' => 0],
        'description' => 'SkyNetwork ref:'.hash('sha256', $reference),
        'activeInternalSquads' => [],
        ...$overrides,
    ];
}

function rshBot(User $buyer, int $telegramId): Nutgram
{
    TelegramAccount::query()->create(['user_id' => $buyer->id, 'telegram_user_id' => $telegramId]);
    $bot = Nutgram::fake();
    require base_path('app/Interfaces/Telegram/routes/sales.php');
    $bot->setCommonUser(TelegramUser::make($telegramId, false, 'Buyer'));
    $bot->setCommonChat(Chat::make($telegramId, ChatType::PRIVATE));

    return $bot;
}

it('counts only a bounded owner-scoped page and marks confirmed live status without leaking credentials', function (): void {
    $buyer = rshUser();
    $other = rshUser();
    $owned = rshOrder($buyer);
    $foreign = rshOrder($other);
    app(ManageResellerServiceLabels::class)->save($buyer->id, $owned, 'علی & <دوست>');
    $bot = rshBot($buyer, 981001);

    Http::fake(['https://rw-health.test/api/users/'.($owned + 2300) => Http::response(['response' => rshRemote($owned)])]);

    $page = app(ReadResellerServiceHealth::class)->handle(SubscriptionViewer::telegram(981001));
    expect($page['total'])->toBe(1)
        ->and($page['checked'])->toBe(1)
        ->and($page['active'])->toBe(1)
        ->and($page['expired'])->toBe(0)
        ->and($page['unknown'])->toBe(0)
        ->and($page['rows'][0]['orderId'])->toBe($owned)
        ->and($page['rows'][0]['name'])->toBe('علی & <دوست>')
        ->and(json_encode($page, JSON_THROW_ON_ERROR))->not->toContain('private-health.test');

    $bot->hearCallbackQueryData('sales:health:0')->reply()
        ->assertRaw(static function (NutgramRequest $request) use ($owned, $foreign): bool {
            $data = FakeNutgram::getActualData($request);

            return str_contains(rshRich($request), 'علی &amp; &lt;دوست&gt;')
                && str_contains(rshRich($request), 'استعلام لحظه‌ای فقط برای')
                && str_contains(rshRich($request), 'نامشخص')
                && ! str_contains(json_encode($data['reply_markup'], JSON_THROW_ON_ERROR), 'sales:health:simple:0')
                && ! str_contains(rshRich($request), 'private-health.test')
                && str_contains(json_encode($data['reply_markup'], JSON_THROW_ON_ERROR), "sales:subs:view:{$owned}:0")
                && ! str_contains(json_encode($data['reply_markup'], JSON_THROW_ON_ERROR), "sales:subs:view:{$foreign}:0");
        }, index: 1);

    Http::assertSent(static fn ($request): bool => $request->method() === 'GET');
    Http::assertSentCount(2);

    $bot->hearCallbackQueryData('sales:health:simple:0')->reply()
        ->assertRaw(static function (NutgramRequest $request) use ($owned): bool {
            $body = FakeNutgram::getActualData($request);

            return ! isset($body['rich_message'])
                && str_contains((string) ($body['text'] ?? ''), 'بررسی لحظه‌ای')
                && str_contains(json_encode($body['reply_markup'], JSON_THROW_ON_ERROR), "sales:subs:view:{$owned}:0");
        }, index: 1);
    Http::assertSentCount(3);
});

it('reports expired, imminent expiration and failed provider reads without guessing active status', function (): void {
    $buyer = rshUser();
    $expired = rshOrder($buyer);
    $soon = rshOrder($buyer);
    $unavailable = rshOrder($buyer);
    rshBot($buyer, 981002);
    Http::fake([
        'https://rw-health.test/api/users/'.($expired + 2300) => Http::response(['response' => rshRemote($expired, ['status' => 'EXPIRED', 'expireAt' => now()->subDay()->toIso8601String()])]),
        'https://rw-health.test/api/users/'.($soon + 2300) => Http::response(['response' => rshRemote($soon, ['expireAt' => now()->addDays(3)->toIso8601String()])]),
        'https://rw-health.test/api/users/'.($unavailable + 2300) => Http::response([], 503),
    ]);

    $r = app(ReadResellerServiceHealth::class)->handle(SubscriptionViewer::telegram(981002));
    expect($r['checked'])->toBe(3)
        ->and($r['expired'])->toBe(1)
        ->and($r['active'])->toBe(1)
        ->and($r['attention'])->toBe(1)
        ->and($r['unknown'])->toBe(1)
        ->and(implode(' ', array_column($r['rows'], 'action')))->toContain('انقضا در ۷ روز');
    Http::assertSentCount(3);
});

it('isolates failed pooled GETs and rejects changed or foreign bindings without exposing credentials', function (): void {
    $buyer = rshUser();
    $other = rshUser();
    $good = rshOrder($buyer);
    $failure = rshOrder($buyer);
    $spoofed = rshOrder($buyer);
    $changed = rshOrder($buyer);
    $foreign = rshOrder($other);
    rshBot($buyer, 981027);

    Http::fake(function ($request) use ($good, $failure, $spoofed, $changed) {
        $id = (int) basename($request->url()) - 2300;
        if ($id === $failure) {
            return Http::response([], 503);
        }
        if ($id === $spoofed) {
            return Http::response(['response' => rshRemote($spoofed, ['description' => 'foreign marker'])]);
        }
        if ($id === $changed) {
            DB::table('sales_orders')->where('id', $changed)->update(['status' => 'refunded']);

            return Http::response(['response' => rshRemote($changed)]);
        }

        return Http::response(['response' => rshRemote($good)]);
    });

    $usage = app(GetSubscriptionUsage::class)->forHealthPage(
        SubscriptionViewer::telegram(981027), [$good, $failure, $spoofed, $changed, $foreign],
    );
    expect(array_keys($usage))->toBe([$good])
        ->and($usage[$good]->status)->toBe('ACTIVE')
        ->and(json_encode($usage, JSON_THROW_ON_ERROR))->not->toContain('private-health.test');
    Http::assertSentCount(4);
    Http::assertNotSent(static fn ($request): bool => str_ends_with($request->url(), '/'.($foreign + 2300)));

    expect(fn () => app(GetSubscriptionUsage::class)->forHealthPage(SubscriptionViewer::telegram(981027), range(1, 7)))
        ->toThrow(InvalidArgumentException::class);
    Http::assertSentCount(4);
});

it('reauthorizes the reseller identity after the pooled provider reads', function (): void {
    $buyer = rshUser();
    $owned = rshOrder($buyer);
    rshBot($buyer, 981028);
    Http::fake(function () use ($buyer, $owned) {
        $buyer->syncRoles(['member']);

        return Http::response(['response' => rshRemote($owned)]);
    });

    expect(fn () => app(ReadResellerServiceHealth::class)->handle(SubscriptionViewer::telegram(981028)))
        ->toThrow(AuthorizationException::class);
    Http::assertSentCount(1);
});

it('bounds remote checks to six latest services and keeps unauthorized users and groups out', function (): void {
    $buyer = rshUser();
    $other = rshUser();
    for ($i = 0; $i < 8; $i++) {
        rshOrder($buyer);
    }
    $foreign = rshOrder($other);
    $bot = rshBot($buyer, 981003);
    Http::fake();
    $r = app(ReadResellerServiceHealth::class)->handle(SubscriptionViewer::telegram(981003));
    expect($r['total'])->toBe(8)
        ->and($r['checked'])->toBe(6)
        ->and($r['unknown'])->toBe(6)
        ->and($r['nextBeforeOrderId'])->not->toBeNull()
        ->and(array_column($r['rows'], 'orderId'))->not->toContain($foreign);
    Http::assertSentCount(6);
    $bot->setCommonChat(Chat::make(-981003, ChatType::GROUP));
    $bot->hearCallbackQueryData('sales:health:0')->reply()->assertNoReply();
    $bot->setCommonChat(Chat::make(981003, ChatType::PRIVATE));
    $buyer->syncRoles(['member']);
    expect(fn () => app(ReadResellerServiceHealth::class)->handle(SubscriptionViewer::telegram(981003)))
        ->toThrow(AuthorizationException::class);
    $bot->hearCallbackQueryData('sales:health:0')->reply()
        ->assertCalled('editMessageText');
    $bot->hearCallbackQueryData('sales:health:simple:0')->reply()
        ->assertCalled('editMessageText', 1)
        ->assertRaw(static function (NutgramRequest $request): bool {
            $data = FakeNutgram::getActualData($request);

            return str_contains((string) ($data['text'] ?? ''), 'این گزارش فقط برای نمایندگان فعال در دسترس است.');
        }, index: 1);
    Http::assertSentCount(6);
});

it('renders a compact RTL status table with explicit page recheck and return navigation', function (): void {
    $buyer = rshUser();
    $order = rshOrder($buyer);
    app(ManageResellerServiceLabels::class)->save($buyer->id, $order, 'علی <دوست> &');
    $bot = rshBot($buyer, 981007);
    Http::fake([
        'https://rw-health.test/api/users/'.($order + 2300) => Http::response([
            'response' => rshRemote($order),
        ]),
    ]);

    $bot->hearCallbackQueryData('sales:health:0')->reply()
        ->assertRaw(static function (NutgramRequest $request) use ($order): bool {
            $data = FakeNutgram::getActualData($request);
            $html = rshRich($request);
            $buttons = json_encode($data['reply_markup'], JSON_THROW_ON_ERROR);

            return str_contains($html, '<table bordered striped compact>')
                && str_contains($html, '<td><b>1. علی &lt;دوست&gt; &amp;</b></td>')
                && str_contains($html, '🟢 فعال')
                && str_contains($html, 'برای مشاهده وضعیت کامل')
                && str_contains($html, '<details><summary>ℹ️ درباره وضعیت‌ها</summary>')
                && str_contains($html, 'نیازمند پیگیری ممکن است شامل')
                && ! str_contains($html, 'علی <دوست> &')
                && ! str_contains($html, 'private-health.test')
                && str_contains($buttons, "sales:subs:view:{$order}:0")
                && str_contains($buttons, 'sales:health:0')
                && str_contains($buttons, 'sales:subs:list:0')
                && ! str_contains($html, 'Provider')
                && ! str_contains($buttons, 'sales:health:simple:0')
                && str_contains($buttons, 'sales:report:30')
                && str_contains($buttons, 'sales:home');
        }, index: 1);

    $bot->hearCallbackQueryData('sales:health:simple:0')->reply()
        ->assertRaw(static function (NutgramRequest $request): bool {
            $data = FakeNutgram::getActualData($request);

            return ! isset($data['rich_message'])
                && str_contains((string) ($data['text'] ?? ''), 'بررسی لحظه‌ای')
                && str_contains((string) ($data['text'] ?? ''), 'نیازمند پیگیری')
                && ! str_contains((string) ($data['text'] ?? ''), '<table')
                && str_contains(json_encode($data['reply_markup'], JSON_THROW_ON_ERROR), 'sales:health:0')
                && str_contains(json_encode($data['reply_markup'], JSON_THROW_ON_ERROR), 'sales:subs:list:0');
        }, index: 1);
    Http::assertSentCount(2);
});

it('distinguishes remotely LIMITED from confirmed exhausted traffic without exposing credentials', function (): void {
    $buyer = rshUser();
    $limited = rshOrder($buyer);
    $exhausted = rshOrder($buyer);
    rshBot($buyer, 981008);
    Http::fake([
        'https://rw-health.test/api/users/'.($limited + 2300) => Http::response([
            'response' => rshRemote($limited, [
                'status' => 'LIMITED',
                'userTraffic' => ['usedTrafficBytes' => 1024 * 1024],
            ]),
        ]),
        'https://rw-health.test/api/users/'.($exhausted + 2300) => Http::response([
            'response' => rshRemote($exhausted, [
                'status' => 'LIMITED',
                'userTraffic' => ['usedTrafficBytes' => 2 * 1073741824],
            ]),
        ]),
    ]);

    $result = app(ReadResellerServiceHealth::class)->handle(SubscriptionViewer::telegram(981008));
    $rows = array_column($result['rows'], null, 'orderId');
    expect($result['checked'])->toBe(2)
        ->and($result['attention'])->toBe(2)
        ->and($rows[$limited]['status'])->toBe('🟠 محدود شده')
        ->and($rows[$limited]['action'])->toBe('بررسی علت محدودیت')
        ->and($rows[$exhausted]['status'])->toBe('🟠 حجم تمام‌شده')
        ->and($rows[$exhausted]['action'])->toBe('بررسی تمدید')
        ->and(json_encode($rows, JSON_THROW_ON_ERROR))->not->toContain('private-health.test');

    Http::assertSentCount(2);
});

it('reports only verified upcoming 72-hour expiries with remaining time in Rich and simple views', function (): void {
    $buyer = rshUser();
    $soon = rshOrder($buyer);
    $justOutside = rshOrder($buyer);
    $expired = rshOrder($buyer);
    $disabled = rshOrder($buyer);
    $unknown = rshOrder($buyer);
    $bot = rshBot($buyer, 981009);

    Http::fake([
        'https://rw-health.test/api/users/'.($soon + 2300) => Http::response([
            'response' => rshRemote($soon, ['expireAt' => now()->addHours(71)->addMinutes(59)->toIso8601String()]),
        ]),
        'https://rw-health.test/api/users/'.($justOutside + 2300) => Http::response([
            'response' => rshRemote($justOutside, ['expireAt' => now()->addHours(72)->addMinutes(1)->toIso8601String()]),
        ]),
        'https://rw-health.test/api/users/'.($expired + 2300) => Http::response([
            'response' => rshRemote($expired, ['status' => 'EXPIRED', 'expireAt' => now()->subMinute()->toIso8601String()]),
        ]),
        'https://rw-health.test/api/users/'.($disabled + 2300) => Http::response([
            'response' => rshRemote($disabled, ['status' => 'DISABLED', 'expireAt' => now()->addHours(2)->addMinutes(30)->toIso8601String()]),
        ]),
        'https://rw-health.test/api/users/'.($unknown + 2300) => Http::response([], 503),
    ]);

    $page = app(ReadResellerServiceHealth::class)->handle(SubscriptionViewer::telegram(981009));
    $rows = array_column($page['rows'], null, 'orderId');
    expect($page['checked'])->toBe(5)
        ->and($page['expiringSoon'])->toBe(2)
        ->and($page['expired'])->toBe(1)
        ->and($page['unknown'])->toBe(1)
        ->and($rows[$soon]['status'])->toBe('🟢 فعال')
        ->and($rows[$soon]['action'])->toBe('انقضا در ۷ روز آینده')
        ->and($rows[$soon]['remainingSeconds'])->toBeGreaterThan(0)
        ->and($rows[$soon]['remainingSeconds'])->toBeLessThanOrEqual(3 * 86400)
        ->and($rows[$justOutside]['remainingSeconds'])->toBeNull()
        ->and($rows[$expired]['remainingSeconds'])->toBeNull()
        ->and($rows[$disabled]['status'])->toBe('🟠 غیرفعال')
        ->and($rows[$disabled]['remainingSeconds'])->toBeGreaterThan(0)
        ->and($rows[$unknown]['remainingSeconds'])->toBeNull()
        ->and(json_encode($page, JSON_THROW_ON_ERROR))->not->toContain('private-health.test');
    Http::assertSentCount(5);

    $bot->hearCallbackQueryData('sales:health:0')->reply()->assertRaw(
        static function (NutgramRequest $request): bool {
            $html = rshRich($request);

            return str_contains($html, 'انقضا تا ۳ روز (فقط این صفحه): <b>2</b>')
                && str_contains($html, '⏳ 2 ساعت و 30 دقیقه تا انقضا')
                && str_contains($html, 'انقضا در ۷ روز آینده')
                && str_contains($html, '🟠 غیرفعال')
                && ! str_contains($html, 'private-health.test');
        }, index: 1,
    );
    Http::assertSentCount(10);

    $bot->hearCallbackQueryData('sales:health:simple:0')->reply()->assertRaw(
        static function (NutgramRequest $request): bool {
            $data = FakeNutgram::getActualData($request);
            $text = (string) ($data['text'] ?? '');

            return str_contains($text, 'انقضا تا ۳ روز (فقط این صفحه): 2')
                && str_contains($text, '⏳ 2 ساعت و 30 دقیقه تا انقضا')
                && str_contains($text, 'انقضا در ۷ روز آینده')
                && ! str_contains($text, 'private-health.test')
                && ! isset($data['rich_message']);
        }, index: 1,
    );
    Http::assertSentCount(15);
    Http::assertSent(static fn ($request): bool => $request->method() === 'GET');
});

it('keeps 72-hour counts page-local without reordering or fetching off-page subscriptions', function (): void {
    $buyer = rshUser();
    $orders = [];
    for ($i = 0; $i < 8; $i++) {
        $orders[] = rshOrder($buyer);
    }
    rshBot($buyer, 981010);

    $responses = [];
    foreach ($orders as $index => $order) {
        $responses['https://rw-health.test/api/users/'.($order + 2300)] = Http::response([
            'response' => rshRemote($order, [
                'expireAt' => ($index === 0 ? now()->addHours(4) : now()->addDays(10))->toIso8601String(),
            ]),
        ]);
    }
    Http::fake($responses);

    $viewer = SubscriptionViewer::telegram(981010);
    $first = app(ReadResellerServiceHealth::class)->handle($viewer);
    expect($first['total'])->toBe(8)
        ->and($first['checked'])->toBe(6)
        ->and($first['expiringSoon'])->toBe(0)
        ->and($first['nextBeforeOrderId'])->not->toBeNull()
        ->and(array_column($first['rows'], 'orderId'))->toBe(array_reverse(array_slice($orders, 2)));
    Http::assertSentCount(6);

    $second = app(ReadResellerServiceHealth::class)->handle($viewer, $first['nextBeforeOrderId']);
    expect($second['checked'])->toBe(2)
        ->and($second['expiringSoon'])->toBe(1)
        ->and($second['nextBeforeOrderId'])->toBeNull()
        ->and(array_column($second['rows'], 'orderId'))->toBe(array_reverse(array_slice($orders, 0, 2)));
    Http::assertSentCount(8);
});

it('prioritizes only the checked page, preserves exact detail cursors and never checks services on list navigation', function (): void {
    $buyer = rshUser();
    $foreign = rshUser();
    $orders = [];
    for ($i = 0; $i < 8; $i++) {
        $orders[] = rshOrder($buyer);
        rshOrder($foreign);
    }
    $foreignOrder = rshOrder($foreign);
    $bot = rshBot($buyer, 981028);
    $responses = [];
    foreach ($orders as $index => $order) {
        $overrides = match ($index) {
            0 => ['expireAt' => now()->addHours(3)->toIso8601String()],
            2 => ['expireAt' => now()->addHour()->toIso8601String()],
            3 => ['status' => 'DISABLED'],
            4 => ['expireAt' => now()->addHours(2)->toIso8601String()],
            default => [],
        };
        $responses['https://rw-health.test/api/users/'.($order + 2300)] = Http::response([
            'response' => rshRemote($order, $overrides),
        ]);
    }
    Http::fake($responses);

    $bot->hearCallbackQueryData('sales:subs:list:0')->reply()
        ->assertRaw(static function (NutgramRequest $request): bool {
            $data = FakeNutgram::getActualData($request);
            $keyboard = json_decode($data['reply_markup'], true, 512, JSON_THROW_ON_ERROR);

            return ($keyboard['inline_keyboard'][0][1]['callback_data'] ?? null) === 'sales:health:0';
        }, index: 1);
    Http::assertNothingSent();

    $bot->hearCallbackQueryData('sales:health:0')->reply()
        ->assertRaw(static function (NutgramRequest $request) use ($orders): bool {
            $data = FakeNutgram::getActualData($request);
            $keyboard = json_decode($data['reply_markup'], true, 512, JSON_THROW_ON_ERROR);
            $buttons = $keyboard['inline_keyboard'];
            $html = rshRich($request);

            return ($buttons[0][0]['callback_data'] ?? null) === "sales:subs:view:{$orders[2]}:0"
                && ($buttons[1][0]['callback_data'] ?? null) === "sales:subs:view:{$orders[4]}:0"
                && ($buttons[2][0]['callback_data'] ?? null) === "sales:subs:view:{$orders[3]}:0"
                && ($buttons[3][0]['callback_data'] ?? null) === "sales:subs:view:{$orders[7]}:0"
                && ($buttons[4][0]['callback_data'] ?? null) === "sales:subs:view:{$orders[6]}:0"
                && ($buttons[5][0]['callback_data'] ?? null) === "sales:subs:view:{$orders[5]}:0"
                && ($buttons[6][0]['callback_data'] ?? null) === "sales:health:{$orders[2]}"
                && str_contains($html, 'انقضا تا ۳ روز (فقط این صفحه): <b>2</b>')
                && str_contains($html, 'در اولویت نمایش‌اند');
        }, index: 1);
    Http::assertSentCount(6);
    Http::assertNotSent(static fn ($request): bool => in_array($request->url(), [
        'https://rw-health.test/api/users/'.($orders[0] + 2300),
        'https://rw-health.test/api/users/'.($orders[1] + 2300),
        'https://rw-health.test/api/users/'.($foreignOrder + 2300),
    ], true));

    $cursor = $orders[2];
    $bot->hearCallbackQueryData('sales:subs:list:'.$cursor)->reply()
        ->assertRaw(static function (NutgramRequest $request) use ($cursor): bool {
            $data = FakeNutgram::getActualData($request);
            $keyboard = json_decode($data['reply_markup'], true, 512, JSON_THROW_ON_ERROR);

            return ($keyboard['inline_keyboard'][0][1]['callback_data'] ?? null) === 'sales:health:'.$cursor;
        }, index: 1);
    Http::assertSentCount(6);

    // Force Telegram Rich delivery failure: fallback must reuse this same
    // checked snapshot and cursor without another Provider request.
    $bot->hearCallbackQueryData('sales:health:'.$cursor)
        ->willReceive(true)
        ->willReceive([], false)
        ->reply()
        ->assertCalled('answerCallbackQuery', 1)
        ->assertCalled('editMessageText', 2)
        ->assertRaw(static function (NutgramRequest $request) use ($orders, $cursor): bool {
            $data = FakeNutgram::getActualData($request);
            $keyboard = json_decode($data['reply_markup'], true, 512, JSON_THROW_ON_ERROR);
            $buttons = $keyboard['inline_keyboard'];
            $text = (string) ($data['text'] ?? '');

            return ! isset($data['rich_message'])
                && ($data['parse_mode'] ?? null) === 'HTML'
                && ($buttons[0][0]['callback_data'] ?? null) === "sales:subs:view:{$orders[0]}:{$cursor}"
                && ($buttons[1][0]['callback_data'] ?? null) === "sales:subs:view:{$orders[1]}:{$cursor}"
                && ($buttons[2][0]['callback_data'] ?? null) === 'sales:health:0'
                && ($buttons[3][0]['callback_data'] ?? null) === 'sales:health:'.$cursor
                && ($buttons[4][0]['callback_data'] ?? null) === 'sales:subs:list:'.$cursor
                && str_contains($text, 'انقضا تا ۳ روز (فقط این صفحه): 1')
                && ! str_contains($text, 'private-health.test');
        }, index: 2);
    Http::assertSentCount(8);

    $bot->hearCallbackQueryData('sales:health:'.$cursor)->reply()->assertCalled('editMessageText');
    Http::assertSentCount(10);
    $bot->hearCallbackQueryData('sales:subs:list:'.$cursor)->reply()->assertCalled('editMessageText');
    Http::assertSentCount(10);
    Http::assertSent(static fn ($request): bool => $request->method() === 'GET');
    Http::assertNotSent(static fn ($request): bool => $request->method() !== 'GET');
});
