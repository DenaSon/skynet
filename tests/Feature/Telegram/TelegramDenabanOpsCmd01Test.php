<?php

declare(strict_types=1);

use App\Interfaces\Telegram\Support\ReplyMenuLabels;
use App\Interfaces\Telegram\Support\ReplyMenuRenderer;
use App\Modules\Billing\Application\RequestTopup;
use App\Modules\Billing\Application\ReviewTopup;
use App\Modules\Billing\Application\SubmitTopupPhoto;
use App\Modules\Identity\Application\ResolveTelegramActor;
use App\Modules\Identity\Infrastructure\Models\TelegramAccount;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Provisioning\Application\ReadAdminCommandCenter;
use GuzzleHttp\Psr7\Request as NutgramRequest;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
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
    config()->set('super_admin.telegram_ids', ['991201', '991202']);
    config()->set('telegram.hybrid_menu_enabled', true);
    config()->set('services.remnawave.url', 'https://denaban.test');
    config()->set('services.remnawave.token', 'fixture');
    Http::preventStrayRequests();
});

function denabanRoot(): User
{
    $root = User::factory()->create();
    $root->syncRoles(['super-admin']);
    TelegramAccount::query()->create(['user_id' => $root->id, 'telegram_user_id' => 991201]);

    return $root;
}

function denabanBot(int $telegramId): Nutgram
{
    $bot = Nutgram::fake();
    require base_path('app/Interfaces/Telegram/routes/admin.php');
    $bot->setCommonUser(TelegramUser::make($telegramId, false, 'Admin'));
    $bot->setCommonChat(Chat::make($telegramId, ChatType::PRIVATE));

    return $bot;
}

/** @return array<string,mixed> */
function denabanRichHtml(NutgramRequest $request): string
{
    $payload = denabanPayload($request);
    $rich = is_string($payload['rich_message'] ?? null)
        ? json_decode($payload['rich_message'], true, 512, JSON_THROW_ON_ERROR)
        : ($payload['rich_message'] ?? []);

    return (string) ($rich['html'] ?? '');
}

function denabanPayload(NutgramRequest $request): array
{
    $data = FakeNutgram::getActualData($request);
    if (is_string($data['reply_markup'] ?? null)) {
        $data['reply_markup'] = json_decode($data['reply_markup'], true, flags: JSON_THROW_ON_ERROR);
    }

    return $data;
}

/** @param list<string> $headings */
function denabanSectionsInOrder(string $content, array $headings): bool
{
    $last = -1;
    foreach ($headings as $heading) {
        $position = strpos($content, $heading);
        if ($position === false || $position <= $last) {
            return false;
        }
        $last = $position;
    }

    return true;
}

it('keeps radar Denaban in both private root Admin menus and excludes ordinary admins', function (): void {
    denabanRoot();
    $actor = app(ResolveTelegramActor::class)->handle(991201);
    $keyboard = app(ReplyMenuRenderer::class)->adminKeyboard($actor);
    expect($keyboard->keyboard[0][0]->text)->toBe(ReplyMenuLabels::DENABAN_RADAR);

    $bot = denabanBot(991201);
    $bot->hearCallbackQueryData('menu:admin')->reply()->assertRaw(static function (NutgramRequest $r): bool {
        $payload = denabanPayload($r);

        return ($payload['reply_markup']['inline_keyboard'][0][0]['callback_data'] ?? null) === 'denaban:show';
    }, index: 1);

    $ordinary = User::factory()->admin()->create();
    TelegramAccount::query()->create(['user_id' => $ordinary->id, 'telegram_user_id' => 991203]);
    $ordinaryActor = app(ResolveTelegramActor::class)->handle(991203);
    $labels = array_map(static fn ($button): string => $button->text,
        array_merge(...app(ReplyMenuRenderer::class)->adminKeyboard($ordinaryActor)->keyboard));
    expect($labels)->not->toContain(ReplyMenuLabels::DENABAN_RADAR);
});

it('shows canonical verified inflows and sales independently of unavailable RW', function (): void {
    $this->travelTo(Carbon::parse('2026-11-11 15:00', 'Asia/Tehran')->utc());
    $root = denabanRoot();
    $orderId = DB::table('sales_orders')->insertGetId([
        'buyer_user_id' => $root->id, 'idempotency_key' => 'denaban-order',
        'product_slug' => 'denaban', 'product_name' => 'Test',
        'duration_days' => 30, 'traffic_gb' => 20,
        'public_price_rials' => 3_000_000, 'discount_percent' => 0,
        'discount_rials' => 0, 'total_price_rials' => 3_000_000,
        'status' => 'fulfilled', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $journalId = DB::table('billing_journals')->insertGetId([
        'kind' => 'purchase', 'idempotency_key' => 'denaban-journal', 'created_at' => now(),
    ]);
    $claimId = DB::table('sales_bank_payment_claims')->insertGetId([
        'sales_order_id' => $orderId, 'buyer_user_id' => $root->id,
        'photo_encrypted' => 'fixture', 'photo_fingerprint' => hash('sha256', 'denaban'),
        'telegram_message_key' => 'denaban-claim', 'status' => 'approved',
        'reviewed_by' => $root->id, 'reviewed_at' => now(),
        'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('sales_bank_settlements')->insert([
        'sales_order_id' => $orderId, 'payment_claim_id' => $claimId,
        'billing_journal_id' => $journalId, 'verified_by' => $root->id,
        'payment_reference' => 'DENABAN-VERIFIED',
        'amount_rials' => 3_000_000, 'settled_at' => now(),
    ]);
    $this->travelTo(Carbon::parse('2026-11-11 15:01', 'Asia/Tehran')->utc());
    Http::fake(['https://denaban.test/*' => Http::response([], 503)]);
    $before = DB::table('billing_journals')->count();
    $snap = app(ReadAdminCommandCenter::class)->handle($root->id);
    expect($snap['cash']['cashInRials'])->toBe(3_000_000)
        ->and($snap['todayCash']['cashInRials'])->toBe(3_000_000)
        ->and($snap['todayCash']['bankSalesCount'])->toBe(1)
        ->and($snap['yesterdayCash']['cashInRials'])->toBe(0)
        ->and($snap['todayKpis']['transactions'])->toBe(1)
        ->and($snap['todayKpis']['newUsers'])->toBe(1)
        ->and($snap['resellers'])->toBe(0)
        ->and($snap['stats']['salesTodayRials'])->toBe(3_000_000)
        ->and($snap['stats']['nodes'])->toBeNull()
        ->and($snap['pendingTopups'])->toBe(0);

    $bot = denabanBot(991201);
    $bot->hearCallbackQueryData('denaban:simple')->reply()->assertRaw(static function (NutgramRequest $r): bool {
        $p = denabanPayload($r);

        return str_contains($p['text'], '📡 دنابان | وضعیت دنا')
            && str_contains($p['text'], 'کل واریزی امروز: 300,000 تومان')
            && str_contains($p['text'], 'دیروز تا همین ساعت: 0 تومان')
            && str_contains($p['text'], 'تغییر نسبت به دیروز: بدون مبنا')
            && str_contains($p['text'], 'کل واریزی از ابتدا: 300,000 تومان')
            && str_contains($p['text'], 'فروش امروز: 300,000 تومان')
            && str_contains($p['text'], 'تعداد فروش امروز: 1')
            && str_contains($p['text'], 'تعداد واریزی امروز: 1')
            && str_contains($p['text'], 'نمایندگان: 0')
            && str_contains($p['text'], 'کاربران جدید امروز: 1')
            && str_contains($p['text'], 'مجموع آنلاین نودها: نامشخص')
            && ! str_contains($p['text'], 'نیازمند رسیدگی')
            && ! str_contains($p['text'], 'صبح بخیر')
            && ($p['parse_mode'] ?? null) === 'HTML';
    }, index: 1);
    expect(DB::table('billing_journals')->count())->toBe($before);
    Http::assertSent(static fn (Request $r): bool => $r->method() === 'GET');
    Http::assertNotSent(static fn (Request $r): bool => $r->method() !== 'GET');
});

it('reuses a single ledger-backed wallet balance for all three Denaban cash windows', function (): void {
    $root = denabanRoot();
    Http::fake(['https://denaban.test/*' => Http::response([], 503)]);

    $postingReads = 0;
    DB::listen(static function ($query) use (&$postingReads): void {
        if (str_contains(strtolower($query->sql), 'billing_postings')) {
            $postingReads++;
        }
    });

    $snapshot = app(ReadAdminCommandCenter::class)->handle($root->id);
    expect($snapshot['cash']['currentWalletBalanceRials'])->toBe(0)
        ->and($snapshot['todayCash']['currentWalletBalanceRials'])->toBe(0)
        ->and($snapshot['yesterdayCash']['currentWalletBalanceRials'])->toBe(0)
        ->and($postingReads)->toBe(1);
});

it('counts only real reseller roles, today registrations and approved wallet receipts', function (): void {
    $this->travelTo(Carbon::parse('2026-11-11 15:00', 'Asia/Tehran')->utc());
    $root = denabanRoot();
    Role::findOrCreate('reseller', 'web');
    $first = User::factory()->create();
    $first->syncRoles(['reseller']);
    $second = User::factory()->create();
    $second->syncRoles(['reseller']);
    $old = User::factory()->create();
    DB::table('users')->where('id', $old->id)->update(['created_at' => now()->subDay()]);
    $customer = User::factory()->create();

    config()->set('billing.topups_enabled', true);
    $topup = app(RequestTopup::class)->handle($customer->id, 2_000_000, 'denaban:daily-topup');
    app(SubmitTopupPhoto::class)->handle($customer->id, $topup, 991251,
        'file-denaban-daily', 'fingerprint-denaban-daily', $topup);
    app(ReviewTopup::class)->handle($root->id, $topup, true, 'DENABAN-DAILY-TOPUP',
        (int) DB::table('billing_topups')->where('id', $topup)->value('amount_rials'));

    $this->travelTo(Carbon::parse('2026-11-11 15:01', 'Asia/Tehran')->utc());
    Http::fake(['https://denaban.test/*' => Http::response([], 503)]);
    $before = DB::table('billing_journals')->count();
    $snapshot = app(ReadAdminCommandCenter::class)->handle($root->id);

    expect($snapshot['todayCash']['cashInRials'])->toBe(2_000_000)
        ->and($snapshot['todayCash']['topupsCount'])->toBe(1)
        ->and($snapshot['todayCash']['bankSalesCount'])->toBe(0)
        ->and($snapshot['cash']['cashInRials'])->toBe(2_000_000)
        ->and($snapshot['todayKpis']['transactions'])->toBe(0)
        ->and($snapshot['todayKpis']['newUsers'])->toBe(4)
        ->and($snapshot['resellers'])->toBe(2);

    denabanBot(991201)->hearCallbackQueryData('denaban:show')->reply()
        ->assertRaw(static function (NutgramRequest $request): bool {
            $html = denabanRichHtml($request);

            return str_contains($html, 'کل واریزی امروز</td><td align="left"><b>200,000 تومان</b>')
                && str_contains($html, 'تعداد واریزی امروز</td><td align="left"><b>1</b>')
                && str_contains($html, 'تعداد فروش امروز</td><td align="left"><b>0</b>')
                && str_contains($html, 'نمایندگان</td><td align="left"><b>2</b>')
                && str_contains($html, 'کاربران جدید امروز</td><td align="left"><b>4</b>');
        }, index: 1);

    expect(DB::table('billing_journals')->count())->toBe($before);
    Http::assertNotSent(static fn (Request $request): bool => $request->method() !== 'GET');
});

it('renders signed aligned cash growth for both Telegram views', function (int $yesterday, int $today, string $expected): void {
    $this->travelTo(Carbon::parse('2026-11-10 12:00', 'Asia/Tehran')->utc());
    $root = denabanRoot();
    $customer = User::factory()->create();
    config()->set('billing.topups_enabled', true);

    foreach ([
        ['date' => '2026-11-10 14:00', 'amount' => $yesterday, 'key' => 'previous'],
        ['date' => '2026-11-11 14:00', 'amount' => $today, 'key' => 'current'],
    ] as $item) {
        if ($item['amount'] === 0) {
            continue;
        }

        $this->travelTo(Carbon::parse($item['date'], 'Asia/Tehran')->utc());
        $topup = app(RequestTopup::class)->handle($customer->id, $item['amount'], 'denaban:trend:'.$item['key']);
        app(SubmitTopupPhoto::class)->handle($customer->id, $topup, 991251,
            'file-trend-'.$item['key'], 'fingerprint-trend-'.$item['key'], $topup);
        app(ReviewTopup::class)->handle($root->id, $topup, true, 'DENABAN-TREND-'.strtoupper($item['key']),
            (int) DB::table('billing_topups')->where('id', $topup)->value('amount_rials'));
    }

    $this->travelTo(Carbon::parse('2026-11-11 15:00', 'Asia/Tehran')->utc());
    Http::fake(['https://denaban.test/*' => Http::response([], 503)]);
    $before = DB::table('billing_journals')->count();
    $snapshot = app(ReadAdminCommandCenter::class)->handle($root->id);
    expect($snapshot['todayCash']['cashInRials'])->toBe($today)
        ->and($snapshot['yesterdayCash']['cashInRials'])->toBe($yesterday);

    denabanBot(991201)->hearCallbackQueryData('denaban:show')->reply()
        ->assertRaw(static function (NutgramRequest $request) use ($expected, $yesterday): bool {
            $html = denabanRichHtml($request);

            return str_contains($html, '<tr><td>📊 تغییر نسبت به دیروز</td><td align="left"><b>'.$expected.'</b>')
                && str_contains($html, '<tr><td>💵 دیروز تا همین ساعت</td><td align="left"><b>'
                    .number_format(intdiv($yesterday, 10)).' تومان</b>');
        }, index: 1);
    denabanBot(991201)->hearCallbackQueryData('denaban:simple')->reply()
        ->assertRaw(static fn (NutgramRequest $request): bool => str_contains(
            denabanPayload($request)['text'], '📊 تغییر نسبت به دیروز: '.$expected,
        ), index: 1);
    expect(DB::table('billing_journals')->count())->toBe($before);
    Http::assertNotSent(static fn (Request $request): bool => $request->method() !== 'GET');
})->with([
    'higher' => [2_800_000, 3_500_000, '📈 +۲۵٫۰٪'],
    'lower' => [10_000_000, 9_100_000, '📉 −۹٫۰٪'],
    'equal' => [3_000_000, 3_000_000, '➖ ۰٫۰٪'],
    'zero yesterday' => [0, 3_000_000, 'بدون مبنا'],
    'zero both' => [0, 0, 'بدون مبنا'],
]);

it('rejects unauthorized, revoked and group callbacks without RW calls', function (): void {
    $root = denabanRoot();
    $other = User::factory()->admin()->create();
    TelegramAccount::query()->create(['user_id' => $other->id, 'telegram_user_id' => 991203]);
    Http::fake();

    expect(fn () => app(ReadAdminCommandCenter::class)->handle($other->id))
        ->toThrow(AuthorizationException::class);
    denabanBot(991203)->hearCallbackQueryData('denaban:simple')->reply()->assertCalled('answerCallbackQuery');

    $root->syncRoles(['member']);
    $bot = denabanBot(991201);
    $bot->hearCallbackQueryData('denaban:simple')->reply()->assertCalled('answerCallbackQuery');
    $bot->setCommonChat(Chat::make(-991201, ChatType::GROUP));
    $bot->hearCallbackQueryData('denaban:simple')->reply()->assertNoReply();
    Http::assertNothingSent();
});

it('sums all node online counts and reads only the required provider endpoints', function (): void {
    denabanRoot();
    Http::fake(static function (Request $request) {
        $payload = match (parse_url($request->url(), PHP_URL_PATH)) {
            '/api/system/health' => ['runtimeMetrics' => [['status' => 'HEALTHY']]],
            '/api/system/stats' => [
                'cpu' => ['cores' => 4],
                'memory' => ['total' => 2147483648, 'used' => 1073741824, 'free' => 1073741824],
                'users' => ['totalUsers' => 4], 'onlineStats' => ['onlineNow' => 2], 'uptime' => 850,
            ],
            '/api/nodes' => [
                [
                    'uuid' => '123e4567-e89b-12d3-a456-426614174001',
                    'name' => 'EU<internal>&', 'isConnected' => true, 'isDisabled' => false,
                    'isConnecting' => false, 'usersOnline' => 2,
                    'system' => ['stats' => ['interface' => [
                        'rxBytesPerSec' => 2048, 'txBytesPerSec' => 1048576,
                    ]]],
                    'isTrafficTrackingActive' => true, 'trafficLimitBytes' => 1000,
                    'trafficUsedBytes' => 250, 'address' => 'super-secret.private.example',
                ],
                [
                    'uuid' => '123e4567-e89b-12d3-a456-426614174002',
                    'name' => 'UAE-01', 'isConnected' => false, 'isDisabled' => false,
                    'isConnecting' => true, 'usersOnline' => 0,
                    'lastStatusChange' => '2026-10-24T18:00:00.000Z',
                    'system' => ['stats' => ['interface' => [
                        'rxBytesPerSec' => -1, 'txBytesPerSec' => 'not a number',
                    ]]],
                    'isTrafficTrackingActive' => false, 'trafficLimitBytes' => 1000,
                    'trafficUsedBytes' => 1000,
                ],
                [
                    'uuid' => '123e4567-e89b-12d3-a456-426614174003',
                    'name' => 'DE-standby', 'isConnected' => false, 'isDisabled' => true, 'usersOnline' => 3,
                ],
            ],
            '/api/hosts' => [['uuid' => '1']],
            '/api/internal-squads' => ['internalSquads' => [], 'total' => 0],
            '/api/config-profiles' => ['configProfiles' => [], 'total' => 0],
            '/api/users' => ['users' => [], 'total' => 0],
            default => null,
        };

        return $payload === null
            ? Http::response([], 404)
            : Http::response(['response' => $payload], 200);
    });

    denabanBot(991201)->hearCallbackQueryData('denaban:simple')->reply()
        ->assertRaw(static function (NutgramRequest $request): bool {
            $payload = denabanPayload($request);
            $text = $payload['text'];

            return str_contains($text, 'مجموع آنلاین نودها: 5')
                && ! str_contains($text, 'نودهای متصل')
                && ! str_contains($text, 'آنلاین پنل')
                && ! str_contains($text, 'جزئیات نودها')
                && ! str_contains($text, 'DE-standby')
                && ! str_contains($text, 'super-secret.private.example')
                && ! str_contains($text, 'EU<internal>');
        }, index: 1);

    // No health, hosts, system stats or full inventory read is needed.
    Http::assertSentCount(2);
    Http::assertSent(static fn (Request $request): bool => $request->method() === 'GET');
    Http::assertNotSent(static fn (Request $request): bool => ! in_array(parse_url($request->url(), PHP_URL_PATH), ['/api/nodes', '/api/users'], true));
    expect(Http::recorded(static fn (Request $request): bool => str_ends_with($request->url(), '/api/nodes')))->toHaveCount(1);
});

it('keeps Denaban financial/local stats readable when the RW node inventory fails', function (): void {
    denabanRoot();
    Http::fake(['https://denaban.test/*' => Http::response([], 503)]);
    denabanBot(991201)->hearCallbackQueryData('denaban:simple')->reply()
        ->assertRaw(static function (NutgramRequest $request): bool {
            $payload = denabanPayload($request);

            return str_contains($payload['text'], 'مجموع آنلاین نودها: نامشخص')
                && str_contains($payload['text'], '<b>💰 وضعیت مالی</b>')
                && str_contains($payload['text'], '<b>👥 کاربران و اشتراک‌ها</b>');
        }, index: 1);
    Http::assertSent(static fn (Request $request): bool => $request->method() === 'GET');
});

it('renders a bounded RTL rich executive dashboard and retains navigation and simple view', function (): void {
    denabanRoot();
    Http::fake(['https://denaban.test/*' => Http::response([], 503)]);

    denabanBot(991201)->hearCallbackQueryData('denaban:show')->reply()
        ->assertRaw(static function (NutgramRequest $request): bool {
            $payload = denabanPayload($request);
            $rich = is_string($payload['rich_message'] ?? null)
                ? json_decode($payload['rich_message'], true, 512, JSON_THROW_ON_ERROR)
                : ($payload['rich_message'] ?? []);
            $html = denabanRichHtml($request);
            $buttons = json_encode($payload['reply_markup'], JSON_THROW_ON_ERROR);

            return ($rich['is_rtl'] ?? null) === true
                && str_contains($html, '<h2>📡 دنابان')
                && substr_count($html, '<table bordered striped compact>') === 3
                && denabanSectionsInOrder($html, [
                    '<h3>💰 وضعیت مالی</h3>',
                    '<h3>👥 کاربران و اشتراک‌ها</h3>',
                    '<h3>🖥️ وضعیت سرورها</h3>',
                ])
                && str_contains($html, '<tr><td>💵 کل واریزی امروز</td>')
                && str_contains($html, '<tr><td>💵 دیروز تا همین ساعت</td>')
                && str_contains($html, '<tr><td>📊 تغییر نسبت به دیروز</td>')
                && str_contains($html, '<tr><td>💰 کل واریزی از ابتدا</td>')
                && str_contains($html, '<tr><td>🛍️ تعداد فروش امروز</td>')
                && str_contains($html, '<tr><td>🧾 تعداد واریزی امروز</td>')
                && str_contains($html, '<tr><td>🤝 نمایندگان</td>')
                && str_contains($html, '<tr><td>👤 کاربران جدید امروز</td>')
                && str_contains($html, '<tr><td>💼 مانده اعتبار</td>')
                && ! str_contains($html, 'فعال‌سازی‌های معوق')
                && ! str_contains($html, 'نیازمند رسیدگی')
                && str_contains($html, '<tr><td>مجموع آنلاین نودها</td>')
                && str_contains($html, 'آخرین بررسی:')
                && str_contains($html, '(تهران)')
                && ! str_contains($html, 'نرخ رشد')
                && ! str_contains($html, 'جزئیات نودها')
                && str_contains($html, 'نامشخص')
                && str_contains($html, '<tr><td>کل کاربران</td>')
                && str_contains($html, '<tr><td>اشتراک‌های فعال</td>')
                && ! str_contains($html, 'آنلاین پنل')
                && ! str_contains($html, 'بررسی سفارش‌ها')
                && ! str_contains($html, 'دریافتی تأییدشده از ابتدا')
                && ! str_contains($html, '<td>سفارش‌های نیازمند بررسی</td>')
                && str_contains($html, 'فروش امروز')
                && ! str_contains($html, 'super-secret')
                && ! str_contains($buttons, 'denaban:simple')
                && str_contains($buttons, 'denaban:show')
                && ($payload['reply_markup']['inline_keyboard'][0][0]['callback_data'] ?? null) === 'menu:admin:finance'
                && str_contains($buttons, 'menu:admin:finance')
                && str_contains($buttons, 'menu:admin:servers')
                && str_contains($buttons, 'denaban:health')
                && str_contains($buttons, 'menu:admin');
        }, index: 1);

    denabanBot(991201)->hearCallbackQueryData('denaban:simple')->reply()
        ->assertRaw(static function (NutgramRequest $request): bool {
            $payload = denabanPayload($request);
            $buttons = json_encode($payload['reply_markup'], JSON_THROW_ON_ERROR);

            return ($payload['parse_mode'] ?? null) === 'HTML'
                && str_contains($payload['text'], '📡 دنابان | وضعیت دنا')
                && denabanSectionsInOrder($payload['text'], [
                    '<b>💰 وضعیت مالی</b>',
                    '<b>👥 کاربران و اشتراک‌ها</b>',
                    '<b>🖥️ وضعیت سرورها</b>',
                ])
                && str_contains($payload['text'], 'کل واریزی امروز:')
                && str_contains($payload['text'], 'دیروز تا همین ساعت:')
                && str_contains($payload['text'], 'تغییر نسبت به دیروز:')
                && str_contains($payload['text'], 'تعداد فروش امروز:')
                && str_contains($payload['text'], 'تعداد واریزی امروز:')
                && str_contains($payload['text'], 'کل واریزی از ابتدا:')
                && str_contains($payload['text'], 'نمایندگان:')
                && str_contains($payload['text'], 'کاربران جدید امروز:')
                && str_contains($payload['text'], 'مانده اعتبار:')
                && str_contains($payload['text'], 'کل کاربران:')
                && str_contains($payload['text'], 'اشتراک‌های فعال:')
                && str_contains($payload['text'], 'مجموع آنلاین نودها:')
                && ! str_contains($payload['text'], 'آنلاین پنل:')
                && ! str_contains($payload['text'], 'بررسی سفارش‌ها:')
                && ! str_contains($payload['text'], 'دریافتی‌های تأییدشده از ابتدا')
                && ! str_contains($payload['text'], 'فعال‌سازی‌های معوق')
                && ! str_contains($payload['text'], 'نیازمند رسیدگی')
                && str_contains($payload['text'], 'آخرین بررسی:')
                && str_contains($payload['text'], '(تهران)')
                && ($payload['reply_markup']['inline_keyboard'][0][0]['callback_data'] ?? null) === 'menu:admin:finance'
                && str_contains($buttons, 'denaban:show')
                && ! str_contains($buttons, 'denaban:simple');
        }, index: 1);
    Http::assertSent(static fn (Request $request): bool => $request->method() === 'GET');
});

it('keeps optional review buttons gated and preserves navigation in the rearranged keyboard', function (): void {
    denabanRoot();
    config()->set('billing.topups_enabled', true);
    config()->set('sales.manual_bank_review_enabled', true);
    Http::fake(['https://denaban.test/*' => Http::response([], 503)]);

    denabanBot(991201)->hearCallbackQueryData('denaban:show')->reply()
        ->assertRaw(static function (NutgramRequest $request): bool {
            $payload = denabanPayload($request);
            $buttons = json_encode($payload['reply_markup'], JSON_THROW_ON_ERROR);

            return str_contains($buttons, 'finance:topups:1')
                && str_contains($buttons, 'bank:list')
                && str_contains($buttons, 'denaban:health')
                && str_contains($buttons, 'menu:admin:servers')
                && str_contains($buttons, 'denaban:show')
                && ! str_contains($buttons, 'denaban:simple')
                && str_contains($buttons, 'menu:admin');
        }, index: 1);

    config()->set('billing.topups_enabled', false);
    config()->set('sales.manual_bank_review_enabled', false);
    denabanBot(991201)->hearCallbackQueryData('denaban:simple')->reply()
        ->assertRaw(static function (NutgramRequest $request): bool {
            $payload = denabanPayload($request);
            $buttons = json_encode($payload['reply_markup'], JSON_THROW_ON_ERROR);

            return ! str_contains($buttons, 'finance:topups:1')
                && ! str_contains($buttons, 'bank:list')
                && str_contains($buttons, 'denaban:health')
                && str_contains($buttons, 'denaban:show');
        }, index: 1);

    Http::assertSent(static fn (Request $request): bool => $request->method() === 'GET');
    Http::assertNotSent(static fn (Request $request): bool => $request->method() !== 'GET');
});

it('keeps denied and revoked users out of both Denaban render modes', function (): void {
    $root = denabanRoot();
    $ordinary = User::factory()->admin()->create();
    TelegramAccount::query()->create(['user_id' => $ordinary->id, 'telegram_user_id' => 991203]);
    Http::fake();

    denabanBot(991203)->hearCallbackQueryData('denaban:show')->reply()
        ->assertCalled('answerCallbackQuery');
    denabanBot(991203)->hearCallbackQueryData('denaban:simple')->reply()
        ->assertCalled('answerCallbackQuery');

    $root->syncRoles(['member']);
    denabanBot(991201)->hearCallbackQueryData('denaban:show')->reply()
        ->assertCalled('answerCallbackQuery');
    Http::assertNothingSent();
});

it('keeps the compact node online total unknown on missing or duplicate observations', function (bool $duplicate): void {
    $root = denabanRoot();
    $node = [
        'uuid' => '123e4567-e89b-12d3-a456-426614174001',
        'name' => 'Node', 'isConnected' => true, 'isDisabled' => false,
        'usersOnline' => 4,
    ];
    $missing = [...$node, 'uuid' => '123e4567-e89b-12d3-a456-426614174002', 'usersOnline' => null];
    Http::fake([
        'https://denaban.test/api/nodes' => Http::response(['response' => [$node, $duplicate ? $node : $missing]]),
        'https://denaban.test/api/users*' => Http::response(['response' => ['users' => [], 'total' => 0]]),
    ]);

    $snapshot = app(ReadAdminCommandCenter::class)->handle($root->id, compact: true);
    expect($snapshot['stats']['nodesOnline'])->toBeNull()
        ->and($snapshot['stats']['subscriptionsActive'])->toBe(0)
        ->and($snapshot['pendingTopups'])->toBeNull()
        ->and(array_key_exists('notificationIssues', $snapshot['stats']))->toBeFalse();
})->with(['missing count' => false, 'duplicate node' => true]);

it('reuses only verified provider totals for thirty seconds and keeps local totals fresh', function (): void {
    $root = denabanRoot();
    config()->set('cache.default', 'array');
    $this->travelTo(Carbon::parse('2026-11-24 12:30:00', 'Asia/Tehran')->utc());
    Http::fake([
        'https://denaban.test/api/nodes' => Http::response(['response' => [[
            'uuid' => '123e4567-e89b-12d3-a456-426614174001',
            'name' => 'Node', 'isConnected' => true, 'isDisabled' => false, 'usersOnline' => 7,
        ]]]),
        'https://denaban.test/api/users*' => Http::response(['response' => ['users' => [], 'total' => 0]]),
    ]);

    $center = app(ReadAdminCommandCenter::class);
    $first = $center->handle($root->id, compact: true);
    expect($first['stats']['nodesOnline'])->toBe(7)
        ->and($first['stats']['subscriptionsActive'])->toBe(0)
        ->and($first['stats']['providerObservedAt'])->toBe(now()->timestamp);
    Http::assertSentCount(2);

    User::factory()->create();
    $this->travel(10)->seconds();
    $warm = $center->handle($root->id, compact: true);
    expect($warm['stats']['nodesOnline'])->toBe(7)
        ->and($warm['stats']['providerObservedAt'])->toBe($first['stats']['providerObservedAt'])
        ->and($warm['stats']['localUsers'])->toBe($first['stats']['localUsers'] + 1);
    Http::assertSentCount(2);

    denabanBot(991201)->hearCallbackQueryData('denaban:simple')->reply()
        ->assertRaw(static function (NutgramRequest $request): bool {
            $payload = denabanPayload($request);

            return str_contains($payload['text'], 'مجموع آنلاین نودها: 7')
                && str_contains($payload['text'], 'آخرین دریافت آمار پنل:');
        }, index: 1);
    Http::assertSentCount(2);

    $this->travel(21)->seconds();
    $refreshed = $center->handle($root->id, compact: true);
    expect($refreshed['stats']['providerObservedAt'])->toBe(now()->timestamp);
    Http::assertSentCount(4);

    $root->syncRoles(['member']);
    expect(fn () => $center->handle($root->id, compact: true))->toThrow(AuthorizationException::class);
    Http::assertSentCount(4);
});

it('does not cache incomplete provider observations as verified totals', function (): void {
    $root = denabanRoot();
    config()->set('cache.default', 'array');
    Http::fake([
        'https://denaban.test/api/nodes' => Http::sequence()
            ->push([], 503)
            ->push(['response' => []]),
        'https://denaban.test/api/users*' => Http::response(['response' => ['users' => [], 'total' => 0]]),
    ]);

    $center = app(ReadAdminCommandCenter::class);
    $first = $center->handle($root->id, compact: true);
    expect($first['stats']['nodesOnline'])->toBeNull()
        ->and($first['stats']['subscriptionsActive'])->toBe(0);

    $second = $center->handle($root->id, compact: true);
    expect($second['stats']['nodesOnline'])->toBe(0);
    Http::assertSentCount(4);

    $center->handle($root->id, compact: true);
    Http::assertSentCount(4);
});
