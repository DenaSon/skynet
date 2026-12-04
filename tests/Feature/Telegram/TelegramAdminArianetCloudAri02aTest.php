<?php

declare(strict_types=1);

use App\Modules\Identity\Infrastructure\Models\TelegramAccount;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Provisioning\Application\ReadAdminArianetCloud;
use GuzzleHttp\Psr7\Request as NutgramRequest;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ChatType;
use SergiX44\Nutgram\Telegram\Types\Chat\Chat;
use SergiX44\Nutgram\Telegram\Types\User\User as TelegramUser;
use SergiX44\Nutgram\Testing\FakeNutgram;

uses(RefreshDatabase::class);

const ARI2_SERVER_ID = 101305418924;

beforeEach(function (): void {
    config()->set('super_admin.telegram_ids', ['991901', '991902']);
    config()->set('services.arianet_cloud.read_token', 'readonly-fixture-key');
    config()->set('services.arianet_cloud.writes_enabled', false);
    config()->set('services.arianet_cloud.write_token', null);
    Http::preventStrayRequests();
});

function ari2Root(bool $root = true, int $telegramId = 991901): User
{
    $user = User::factory()->create();
    if ($root) {
        $user->syncRoles(['super-admin']);
    }
    TelegramAccount::query()->create(['user_id' => $user->id, 'telegram_user_id' => $telegramId]);

    return $user;
}

function ari2Bot(int $telegramId = 991901, bool $private = true): Nutgram
{
    $bot = Nutgram::fake();
    require base_path('app/Interfaces/Telegram/routes/admin.php');
    $bot->setCommonUser(TelegramUser::make($telegramId, false, 'Root'));
    $bot->setCommonChat(Chat::make($private ? $telegramId : -998999,
        $private ? ChatType::PRIVATE : ChatType::GROUP));

    return $bot;
}

/** @return array<string,mixed> */
function ari2Payload(NutgramRequest $request): array
{
    $payload = FakeNutgram::getActualData($request);
    if (is_string($payload['reply_markup'] ?? null)) {
        $payload['reply_markup'] = json_decode($payload['reply_markup'], true, flags: JSON_THROW_ON_ERROR);
    }

    return $payload;
}

function ari2Html(NutgramRequest $request): string
{
    $payload = ari2Payload($request);
    $rich = is_string($payload['rich_message'] ?? null)
        ? json_decode($payload['rich_message'], true, flags: JSON_THROW_ON_ERROR)
        : ($payload['rich_message'] ?? []);

    return ($rich['is_rtl'] ?? null) === true ? (string) ($rich['html'] ?? '') : '';
}

function ari2Has(NutgramRequest $request, string $callback): bool
{
    return str_contains(
        json_encode(ari2Payload($request)['reply_markup'] ?? [], JSON_THROW_ON_ERROR),
        '"callback_data":"'.$callback.'"',
    );
}

function ari2Fake(bool $brokenCost = false, bool $brokenList = false): void
{
    Http::fake(static function (Request $request) use ($brokenCost, $brokenList) {
        $url = $request->url();
        $base = 'https://api.ariaservice.net/cloud/v1';
        $server = [
            'id' => ARI2_SERVER_ID,
            'name' => '<script>test-node</script>',
            'status' => 'running',
            'datacenter' => 'ovh',
            'plan_id' => 8,
            'disk_gb' => 30,
            'ipv4' => '62.144.51.204',
            'ipv6' => '2001:41d0:f00:da01::349',
            'ip_change' => [
                'allowed' => true, 'free_left' => 0, 'used' => 1,
                'pending' => false, 'currency' => 'IRR', 'fee' => 2500000,
            ],
        ];

        if (str_starts_with($url, $base.'/servers?')) {
            return $brokenList
                ? Http::response(['data' => ['not' => 'a list']], 200)
                : Http::response(['data' => [$server], 'meta' => ['pagination' => [
                    'page' => 1, 'per_page' => 8, 'last_page' => 1, 'total' => 1,
                ]]]);
        }
        if ($url === $base.'/servers/'.ARI2_SERVER_ID) {
            return Http::response(['data' => $server]);
        }
        if ($url === $base.'/servers/'.ARI2_SERVER_ID.'/costs') {
            return $brokenCost ? Http::response(['error' => 'secret-internal'], 503) : Http::response(['data' => [
                'server_id' => ARI2_SERVER_ID, 'hours_per_month' => 730,
                'totals' => [['currency' => 'IRR', 'hourly_price' => 20343, 'monthly_price' => 14850390]],
                'lines' => [['type' => 'server', 'name' => 'S2',
                    'currency' => 'IRR', 'hourly_price' => 20343, 'monthly_price' => 14850390]],
                'snapshots' => ['count' => 0], 'kept_backups' => ['count' => 0],
            ]]);
        }
        if (str_starts_with($url, $base.'/servers/'.ARI2_SERVER_ID.'/actions?')) {
            return Http::response(['data' => [['id' => 55, 'command' => 'change_ipv4',
                'status' => 'success', 'started_at' => '2026-11-21T12:00:00Z']],
                'meta' => ['pagination' => ['page' => 1, 'per_page' => 5, 'last_page' => 1]]]);
        }
        if ($url === $base.'/datacenters') {
            return Http::response(['data' => [['code' => 'ovh', 'name' => 'OVH']]]);
        }
        if ($url === $base.'/plans?datacenter=ovh') {
            return Http::response(['data' => [
                ['id' => 8, 'name' => 'S2', 'cores' => 1, 'memory_mb' => 2048, 'disk_gb' => 30,
                    'prices' => [['location' => 'ovh',
                        'price_hourly' => ['net' => 20343, 'currency' => 'IRR'],
                        'price_monthly' => ['net' => 14850390, 'currency' => 'IRR']]]],
            ]]);
        }

        return Http::response(['error' => 'unexpected API path'], 404);
    });
}

function ari2OnlyReads(): void
{
    expect(collect(Http::recorded())
        ->filter(static fn (array $entry): bool => $entry[0]->method() !== 'GET'
            || ! str_starts_with($entry[0]->url(), 'https://api.ariaservice.net/cloud/v1/')
            || ! $entry[0]->hasHeader('Authorization', 'Bearer readonly-fixture-key'))
        ->count())->toBe(0);
}

it('shows the Cloud entry within existing root server overview without changing existing buttons', function (): void {
    ari2Root();
    config()->set('services.remnawave.url', null);
    Http::fake();
    ari2Bot()->hearCallbackQueryData('menu:admin:servers')->reply()
        ->assertRaw(static fn (NutgramRequest $request): bool => ari2Has($request, 'ari2:list:1')
            && ari2Has($request, 'menu:admin:control')
            && ari2Has($request, 'servers:refresh')
            && ari2Has($request, 'cf2:zones'), index: 1);
    Http::assertNothingSent();
});

it('keeps green setup first and blue Cloud beside Nodes in the Network menu', function (): void {
    ari2Root();
    config()->set('services.remnawave.url', null);
    config()->set('services.remnawave.node_ssh_setup_enabled', true);
    Http::fake();
    ari2Bot()->hearCallbackQueryData('menu:admin:servers')->reply()
        ->assertRaw(static function (NutgramRequest $r): bool {
            $rows = ari2Payload($r)['reply_markup']['inline_keyboard'] ?? [];
            $buttons = array_merge(...$rows);
            $callbacks = array_column($buttons, 'callback_data');
            $setup = array_search('nw1:begin', $callbacks, true);
            $cloud = array_search('ari2:list:1', $callbacks, true);

            return $setup === 0 && $cloud === 2
                && ($rows[0][0]['callback_data'] ?? null) === 'nw1:begin'
                && ($rows[1][0]['callback_data'] ?? null) === 'node1:list:1'
                && ($rows[1][1]['callback_data'] ?? null) === 'ari2:list:1'
                && ($buttons[$setup]['style'] ?? null) === 'success'
                && ($buttons[$cloud]['style'] ?? null) === 'primary'
                && ari2Has($r, 'servers:refresh')
                && ari2Has($r, 'menu:admin:control');
        }, index: 1);
    Http::assertNothingSent();
});

it('shows the blue Cloud shortcut even when the separate SSH installer is disabled', function (): void {
    ari2Root();
    config()->set('services.remnawave.url', null);
    config()->set('services.remnawave.node_ssh_setup_enabled', false);
    Http::fake();
    ari2Bot()->hearCallbackQueryData('menu:admin:servers')->reply()
        ->assertRaw(static function (NutgramRequest $r): bool {
            $rows = ari2Payload($r)['reply_markup']['inline_keyboard'] ?? [];
            $buttons = array_merge(...$rows);

            return ($rows[0][0]['callback_data'] ?? null) === 'node1:list:1'
                && ($rows[0][1]['callback_data'] ?? null) === 'ari2:list:1'
                && ($buttons[1]['style'] ?? null) === 'primary'
                && ! ari2Has($r, 'nw1:begin');
        }, index: 1);
    Http::assertNothingSent();
});

it('keeps Cloud inventory order entry readable according to the purchase gate', function (): void {
    ari2Root();
    ari2Fake();
    config()->set('services.arianet_cloud.purchase_enabled', false);
    ari2Bot()->hearCallbackQueryData('ari2:list:1')->reply()
        ->assertRaw(static fn (NutgramRequest $r): bool => str_contains(json_encode(ari2Payload($r)['reply_markup'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'پیش‌نمایش سفارش سرور')
            && ari2Has($r, 'ari8:begin'), index: 1);

    config()->set('services.arianet_cloud.purchase_enabled', true);
    ari2Bot()->hearCallbackQueryData('ari2:list:1')->reply()
        ->assertRaw(static fn (NutgramRequest $r): bool => str_contains(json_encode(ari2Payload($r)['reply_markup'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'سفارش سرور جدید')
            && ari2Has($r, 'ari8:begin'), index: 1);
    ari2OnlyReads();
});

it('renders the bounded Cloud inventory as native RTL Rich and preserves paging/back controls', function (): void {
    ari2Root();
    ari2Fake();
    ari2Bot()->hearCallbackQueryData('ari2:list:1')->reply()
        ->assertRaw(static function (NutgramRequest $request): bool {
            $html = ari2Html($request);

            return str_contains($html, 'سرورهای ابری')
                && str_contains($html, '&lt;script&gt;test-node&lt;/script&gt;')
                && ! str_contains($html, '<script>')
                && str_contains($html, '۱٬۴۸۵٬۰۳۹')
                && ari2Has($request, 'ari2:view:'.ARI2_SERVER_ID.':1')
                && ari2Has($request, 'fip:list:1')
            && ari2Has($request, 'ari2:dc')
                && ari2Has($request, 'menu:admin:servers');
        }, index: 1);
    ari2OnlyReads();
    Http::assertSentCount(2);
});

it('renders server details with safe copy button, real IP fee and explicit read-only navigation', function (): void {
    ari2Root();
    ari2Fake();

    ari2Bot()->hearCallbackQueryData('ari2:view:'.ARI2_SERVER_ID.':1')->reply()
        ->assertRaw(static function (NutgramRequest $request): bool {
            $html = ari2Html($request);
            $payload = ari2Payload($request);
            $keyboard = json_encode($payload['reply_markup'] ?? [], JSON_THROW_ON_ERROR);

            return str_contains($html, '۶۲') === false
                && str_contains($html, '62.144.51.204')
                && str_contains($html, '۲۵۰٬۰۰۰ تومان')
                && str_contains($keyboard, '"copy_text":{"text":"62.144.51.204"}')
                && ari2Has($request, 'ari2:cost:'.ARI2_SERVER_ID.':1')
                && ari2Has($request, 'ari2:history:'.ARI2_SERVER_ID.':1:1')
                && ! str_contains($keyboard, 'change_ipv4')
                && ! str_contains($keyboard, 'confirm_paid');
        }, index: 1);
    ari2OnlyReads();
});

it('offers costs, action history and datacenter plans as GET-only Rich views', function (): void {
    ari2Root();
    ari2Fake();
    $bot = ari2Bot();

    $bot->hearCallbackQueryData('ari2:cost:'.ARI2_SERVER_ID.':1')->reply()
        ->assertRaw(static fn (NutgramRequest $r): bool => str_contains(ari2Html($r), '۱٬۴۸۵٬۰۳۹')
            && str_contains(ari2Html($r), 'نرخ ساعتی')
            && ari2Has($r, 'ari2:view:'.ARI2_SERVER_ID.':1'), index: 1);

    $bot->hearCallbackQueryData('ari2:history:'.ARI2_SERVER_ID.':1:1')->reply()
        ->assertRaw(static fn (NutgramRequest $r): bool => str_contains(ari2Html($r), 'تعویض IPv4')
            && ari2Has($r, 'ari2:view:'.ARI2_SERVER_ID.':1'), index: 1);

    $bot->hearCallbackQueryData('ari2:dc')->reply()
        ->assertRaw(static fn (NutgramRequest $r): bool => ari2Has($r, 'ari2:plans:ovh:1')
            && ari2Has($r, 'ari2:list:1'), index: 1);

    $bot->hearCallbackQueryData('ari2:plans:ovh:1')->reply()
        ->assertRaw(static fn (NutgramRequest $r): bool => str_contains(ari2Html($r), '۱٬۴۸۵٬۰۳۹')
            && str_contains(ari2Html($r), 'S2')
            && str_contains(ari2Html($r), '1 vCPU · 2 GB RAM · 30 GB Disk')
            && ! str_contains(ari2Html($r), '2048 MB RAM')
            && ari2Has($r, 'ari2:dc'), index: 1);

    ari2OnlyReads();
    Http::assertSentCount(4);
});

it('fails closed for invalid callbacks before provider HTTP requests', function (): void {
    ari2Root();
    Http::fake();
    $bot = ari2Bot();
    foreach (['ari2:list:0', 'ari2:list:101', 'ari2:view:-1:1',
        'ari2:cost:0:1', 'ari2:history:1:1:0',
        'ari2:plans:bad-DC:1', 'ari2:plans:ovh:1000'] as $callback) {
        $bot->hearCallbackQueryData($callback)->reply()
            ->assertRaw(static fn (NutgramRequest $r): bool => (
                ari2Has($r, 'ari2:list:1') || ari2Has($r, 'ari2:dc')
            ), index: 1);
    }
    Http::assertNothingSent();
});

it('denies delegated operators, revoked root and nonprivate access without provider reads', function (): void {
    $delegated = ari2Root(false);
    Http::fake();
    $bot = ari2Bot();
    $bot->hearCallbackQueryData('ari2:list:1')->reply()
        ->assertReply('answerCallbackQuery', ['text' => 'دسترسی مجاز نیست.']);
    Http::assertNothingSent();

    $delegated->syncRoles(['super-admin']);
    $delegated->syncRoles([]);
    $bot->hearCallbackQueryData('ari2:view:'.ARI2_SERVER_ID.':1')->reply()
        ->assertReply('answerCallbackQuery', ['text' => 'دسترسی مجاز نیست.']);
    Http::assertNothingSent();

    ari2Bot(private: false)->hearCallbackQueryData('ari2:list:1')->reply();
    Http::assertNothingSent();
});

it('also enforces trusted Super Admin at the application boundary', function (): void {
    $user = ari2Root(false);
    Http::fake();
    expect(fn () => app(ReadAdminArianetCloud::class)->browse($user->id, 1))
        ->toThrow(AuthorizationException::class);
    expect(fn () => app(ReadAdminArianetCloud::class)->detail($user->id, ARI2_SERVER_ID))
        ->toThrow(AuthorizationException::class);
    Http::assertNothingSent();
});

it('does not guess prices or show secret provider errors when reads fail', function (): void {
    ari2Root();
    ari2Fake(brokenCost: true);
    ari2Bot()->hearCallbackQueryData('ari2:view:'.ARI2_SERVER_ID.':1')->reply()
        ->assertRaw(static fn (NutgramRequest $r): bool => str_contains(ari2Html($r), 'برآورد ماهانه')
            && str_contains(ari2Html($r), 'نامشخص')
            && ! str_contains(ari2Html($r), 'secret-internal'), index: 1);

    ari2Bot()->hearCallbackQueryData('ari2:cost:'.ARI2_SERVER_ID.':1')->reply()
        ->assertRaw(static fn (NutgramRequest $r): bool => str_contains(
            (string) (ari2Payload($r)['text'] ?? ''), 'دریافت هزینه‌ها ممکن نیست',
        ) && ! str_contains(
            (string) (ari2Payload($r)['text'] ?? ''), 'secret-internal',
        ), index: 1);
    ari2OnlyReads();
});

it('handles malformed provider inventory without claiming server health or leaking secrets', function (): void {
    ari2Root();
    ari2Fake(brokenList: true);
    ari2Bot()->hearCallbackQueryData('ari2:list:1')->reply()
        ->assertRaw(static fn (NutgramRequest $r): bool => str_contains(
            (string) (ari2Payload($r)['text'] ?? ''), 'دریافت فهرست ممکن نیست',
        ) && ari2Has($r, 'menu:admin:servers'), index: 1);
    ari2OnlyReads();
});

it('rejects mismatched server identity and never invents monetary totals', function (): void {
    $root = ari2Root();
    Http::fake(['https://api.ariaservice.net/cloud/v1/*' => Http::response(['data' => [
        'id' => ARI2_SERVER_ID + 1, 'name' => 'wrong-server',
    ]])]);

    expect(fn () => app(ReadAdminArianetCloud::class)->detail($root->id, ARI2_SERVER_ID))
        ->toThrow(RuntimeException::class);
    ari2OnlyReads();
});

it('renders real Arianet Cloud /plans fields instead of unknown CPU, RAM and prices', function (): void {
    ari2Root();
    // Captured field names and amounts from a real Runflare GET /plans?datacenter=ovh.
    Http::fake(['https://api.ariaservice.net/cloud/v1/plans?datacenter=ovh' => Http::response([
        'data' => [[
            'id' => 18,
            'datacenter' => 'ovh',
            'name' => 'S0',
            'flavor' => 'arianet-s0',
            'vcpu' => 1,
            'ram_mb' => 1024,
            'disk_gb' => 5,
            'traffic_gb' => 50000,
            'hourly_price' => 13973,
            'monthly_price' => 10200290,
            'currency' => 'IRR',
            'is_active' => true,
            'availability' => ['available' => true, 'known' => true],
        ]],
    ])]);

    ari2Bot()->hearCallbackQueryData('ari2:plans:ovh:1')->reply()
        ->assertRaw(static function (NutgramRequest $request): bool {
            $html = ari2Html($request);

            return str_contains($html, 'S0 #18')
                && str_contains($html, '1 vCPU · 1 GB RAM · 5 GB Disk')
                && str_contains($html, '۱٬۳۹۸ تومان')
                && str_contains($html, '۱٬۰۲۰٬۰۲۹ تومان')
                && ! str_contains($html, 'نامشخص')
                && ari2Has($request, 'ari2:dc');
        }, index: 1);

    ari2OnlyReads();
    Http::assertSentCount(1);
});

it('keeps unverified or non-IRR Cloud plan prices hidden while showing safe hardware specs', function (): void {
    ari2Root();
    Http::fake(['https://api.ariaservice.net/cloud/v1/plans?datacenter=ovh' => Http::response([
        'data' => [[
            'id' => 18,
            'name' => 'S0',
            'vcpu' => 1,
            'ram_mb' => 1024,
            'disk_gb' => 5,
            'hourly_price' => 13973,
            'monthly_price' => 10200290,
            'currency' => 'USD',
        ]],
    ])]);

    ari2Bot()->hearCallbackQueryData('ari2:plans:ovh:1')->reply()
        ->assertRaw(static function (NutgramRequest $request): bool {
            $html = ari2Html($request);

            return str_contains($html, '1 vCPU · 1 GB RAM · 5 GB Disk')
                && str_contains($html, 'ساعتی: نامشخص')
                && str_contains($html, 'ماهانه: نامشخص')
                && ! str_contains($html, '۱٬۰۲۰٬۰۲۹ تومان');
        }, index: 1);

    ari2OnlyReads();
    Http::assertSentCount(1);
});

it('renders live data-only action history and paginates returned records locally', function (): void {
    ari2Root();
    $actions = [];
    foreach (range(1, 7) as $id) {
        $actions[] = [
            'id' => $id,
            'command' => $id === 7 ? 'reboot' : 'change_ipv4',
            'status' => 'success',
            'progress' => 100,
            'resource' => ['type' => 'server', 'id' => ARI2_SERVER_ID],
            'error' => null,
            'started_at' => '2026-11-21T12:00:00Z',
            'finished_at' => '2026-11-21T12:01:00Z',
        ];
    }

    Http::fake([
        'https://api.ariaservice.net/cloud/v1/servers/'.ARI2_SERVER_ID.'/actions*' => Http::response(['data' => $actions]),
    ]);

    $bot = ari2Bot();
    $bot->hearCallbackQueryData('ari2:history:'.ARI2_SERVER_ID.':1:1')->reply()
        ->assertRaw(static function (NutgramRequest $request): bool {
            $html = ari2Html($request);

            return str_contains($html, 'سوابق عملیات سرور')
                && str_contains($html, 'تعویض IPv4 #1')
                && str_contains($html, 'تعویض IPv4 #5')
                && ! str_contains($html, 'راه‌اندازی مجدد #7')
                && ari2Has($request, 'ari2:history:'.ARI2_SERVER_ID.':1:2')
                && ari2Has($request, 'ari2:view:'.ARI2_SERVER_ID.':1');
        }, index: 1);

    $bot->hearCallbackQueryData('ari2:history:'.ARI2_SERVER_ID.':1:2')->reply()
        ->assertRaw(static function (NutgramRequest $request): bool {
            $html = ari2Html($request);

            return str_contains($html, 'تعویض IPv4 #6')
                && str_contains($html, 'راه‌اندازی مجدد #7')
                && ! str_contains($html, 'تعویض IPv4 #1')
                && ari2Has($request, 'ari2:history:'.ARI2_SERVER_ID.':1:1')
                && ! ari2Has($request, 'ari2:history:'.ARI2_SERVER_ID.':1:3');
        }, index: 1);

    ari2OnlyReads();
    Http::assertSentCount(2);
});

it('fails closed on malformed Cloud history pagination instead of inventing pages', function (): void {
    ari2Root();
    Http::fake([
        'https://api.ariaservice.net/cloud/v1/servers/'.ARI2_SERVER_ID.'/actions*' => Http::response(['data' => [['id' => 42]], 'meta' => ['unexpected' => 1]]),
    ]);

    ari2Bot()->hearCallbackQueryData('ari2:history:'.ARI2_SERVER_ID.':1:1')->reply()
        ->assertRaw(static fn (NutgramRequest $request): bool => str_contains(
            (string) (ari2Payload($request)['text'] ?? ''), 'دریافت سوابق عملیات ممکن نیست',
        ) && ari2Has($request, 'ari2:view:'.ARI2_SERVER_ID.':1'), index: 1);

    ari2OnlyReads();
    Http::assertSentCount(1);
});

function fip01Fake(): void
{
    $base = 'https://api.ariaservice.net/cloud/v1';
    $first = [
        'id' => 80, 'name' => '<tag>vip', 'datacenter' => 'ovh', 'type' => 'ipv4',
        'ip' => '8.8.8.8', 'server_id' => ARI2_SERVER_ID, 'status' => 'active',
        'created_at' => '2026-12-01T10:00:00Z', 'protection_delete' => false,
        'dns_ptr' => 'example.test',
    ];
    $second = array_replace($first, ['id' => 81, 'ip' => '9.9.9.9']);
    $free = array_replace($first, ['id' => 82, 'ip' => '1.1.1.1', 'server_id' => null]);
    Http::fake([
        $base.'/floating-ips?page=1&per_page=8' => Http::response(['data' => [$first, $second, $free],
            'meta' => ['pagination' => ['page' => 1, 'last_page' => 1, 'total' => 3]]]),
        $base.'/floating-ips/80' => Http::response(['data' => $first]),
        $base.'/pricing' => Http::response(['data' => [
            ['datacenter' => 'ovh', 'sku' => 'floating_ipv4', 'unit' => 'hour', 'is_active' => true,
                'currency' => 'IRR', 'hourly_price' => 137.5, 'monthly_price' => 100375],
            ['datacenter' => 'ovh', 'sku' => 'floating_ipv4', 'unit' => 'hour', 'is_active' => false,
                'currency' => 'IRR', 'hourly_price' => 0, 'monthly_price' => 0],
        ]]),
        $base.'/datacenters' => Http::response(['data' => [
            ['code' => 'ovh', 'name' => 'OVH', 'features' => ['ipv4', 'floating_ips']],
            ['code' => 'other', 'name' => 'Other', 'features' => ['ipv4']],
        ]]),
        $base.'/limits' => Http::response(['data' => [
            ['datacenter' => 'ovh', 'limits' => [
                ['resource' => 'floating_ips', 'limit' => 5, 'used' => 3, 'source' => 'account'],
                ['resource' => 'servers', 'limit' => 10, 'used' => 1, 'source' => 'default'],
            ]],
        ]]),
    ]);
}

it('reads floating IP inventory without per-server fan-out and allows several addresses on one server', function (): void {
    $root = ari2Root();
    fip01Fake();
    $cloud = app(ReadAdminArianetCloud::class);
    $result = $cloud->floatingIps($root->id, 1);
    expect($result['total'])->toBe(3)
        ->and(array_column($result['items'], 'serverId'))->toBe([ARI2_SERVER_ID, ARI2_SERVER_ID, null]);
    Http::assertSentCount(1);

    ari2Bot()->hearCallbackQueryData('fip:list:1')->reply()
        ->assertRaw(static fn (NutgramRequest $r): bool => str_contains(ari2Html($r), '9.9.9.9')
            && str_contains(ari2Html($r), 'بدون تخصیص') && ari2Has($r, 'fip:view:80:1')
            && ari2Has($r, 'fip:catalog:1') && ari2Has($r, 'ari2:list:1'), index: 1);
    Http::assertSentCount(2);
    ari2OnlyReads();
});

it('shows verified floating IP details with escaped name and actual account rates', function (): void {
    ari2Root();
    fip01Fake();
    ari2Bot()->hearCallbackQueryData('fip:view:80:1')->reply()
        ->assertRaw(static fn (NutgramRequest $r): bool => str_contains(ari2Html($r), '&lt;tag&gt;vip')
            && ! str_contains(ari2Html($r), '<tag>')
            && str_contains(ari2Html($r), '۱۳.۷۵ تومان')
            && str_contains(ari2Html($r), '۱۰٬۰۳۷.۵ تومان')
            && str_contains(json_encode(ari2Payload($r)['reply_markup'], JSON_THROW_ON_ERROR), '"copy_text":{"text":"8.8.8.8"}')
            && ari2Has($r, 'ari2:view:'.ARI2_SERVER_ID.':1')
            && ari2Has($r, 'fip:list:1'), index: 1);
    Http::assertSentCount(2);
    ari2OnlyReads();
});

it('reads actual account quota and rates per datacenter, not a fictional per-server maximum', function (): void {
    ari2Root();
    fip01Fake();
    ari2Bot()->hearCallbackQueryData('fip:catalog:1')->reply()
        ->assertRaw(static fn (NutgramRequest $r): bool => str_contains(ari2Html($r), '۳ از ۵')
            && str_contains(ari2Html($r), '۱۳.۷۵ تومان')
            && str_contains(ari2Html($r), 'ارائه نمی‌شود')
            && str_contains(ari2Html($r), 'نامشخص')
            && str_contains(ari2Html($r), 'سقف تخصیص روی یک سرور از این داده قابل تعیین نیست')
            && ari2Has($r, 'fip:list:1'), index: 1);
    Http::assertSentCount(3);
    ari2OnlyReads();
});

it('denies floating IP reads before network access and rejects invalid route parameters', function (): void {
    $user = ari2Root(false);
    Http::fake();
    $cloud = app(ReadAdminArianetCloud::class);
    expect(fn () => $cloud->floatingIps($user->id, 1))->toThrow(AuthorizationException::class)
        ->and(fn () => $cloud->floatingIp($user->id, 80))->toThrow(AuthorizationException::class)
        ->and(fn () => $cloud->floatingCatalog($user->id, 1))->toThrow(AuthorizationException::class);
    ari2Bot()->hearCallbackQueryData('fip:list:1')->reply()
        ->assertReply('answerCallbackQuery', ['text' => 'دسترسی مجاز نیست.']);
    $user->syncRoles(['super-admin']);
    ari2Bot(private: false)->hearCallbackQueryData('fip:catalog:1')->reply();
    ari2Bot()->hearCallbackQueryData('fip:view:0:1')->reply();
    expect(fn () => $cloud->floatingIps($user->id, 0))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $cloud->floatingIp($user->id, 0))->toThrow(InvalidArgumentException::class);
    Http::assertNothingSent();
});

it('does not interpret missing assignment as free or accept a mismatched floating IP identity', function (): void {
    $root = ari2Root();
    Http::fakeSequence()
        ->push(['data' => ['id' => 81]])
        ->push(['data' => ['id' => 80, 'type' => 'ipv4', 'datacenter' => 'ovh']]);
    $cloud = app(ReadAdminArianetCloud::class);
    expect(fn () => $cloud->floatingIp($root->id, 80))->toThrow(RuntimeException::class)
        ->and(fn () => $cloud->floatingIp($root->id, 80))->toThrow(RuntimeException::class);
    Http::assertSentCount(2);
});

it('renders an empty floating IP inventory and preserves price navigation without extra requests', function (): void {
    ari2Root();
    Http::fake(['https://api.ariaservice.net/cloud/v1/floating-ips?page=1&per_page=8' => Http::response([
        'data' => [], 'meta' => ['pagination' => ['page' => 1, 'last_page' => 0, 'total' => 0]],
    ])]);
    ari2Bot()->hearCallbackQueryData('fip:list:1')->reply()
        ->assertRaw(static fn (NutgramRequest $r): bool => str_contains(ari2Html($r), 'آی‌پی شناوری یافت نشد')
            && ari2Has($r, 'fip:catalog:1'), index: 1);
    Http::assertSentCount(1);
    ari2OnlyReads();
});

it('keeps floating IP pages bounded and retains previous and next navigation', function (): void {
    ari2Root();
    Http::fake(['https://api.ariaservice.net/cloud/v1/floating-ips?page=2&per_page=8' => Http::response([
        'data' => [['id' => 80, 'datacenter' => 'ovh', 'type' => 'ipv6',
            'ip' => '2001:db8::1', 'server_id' => null]],
        'meta' => ['pagination' => ['page' => 2, 'last_page' => 3, 'total' => 17]],
    ])]);
    ari2Bot()->hearCallbackQueryData('fip:list:2')->reply()
        ->assertRaw(static fn (NutgramRequest $r): bool => str_contains(ari2Html($r), '2001:db8::1')
            && ari2Has($r, 'fip:list:1') && ari2Has($r, 'fip:list:3')
            && ari2Has($r, 'fip:view:80:2'), index: 1);
    Http::assertSentCount(1);
    ari2OnlyReads();
});

it('keeps verified floating IP details available if the account price request fails', function (): void {
    ari2Root();
    Http::fake([
        'https://api.ariaservice.net/cloud/v1/floating-ips/80' => Http::response(['data' => [
            'id' => 80, 'name' => 'vip', 'datacenter' => 'ovh', 'type' => 'ipv4',
            'ip' => '8.8.8.8', 'server_id' => null, 'status' => 'active',
        ]]),
        'https://api.ariaservice.net/cloud/v1/pricing' => Http::response(['error' => 'private-provider-detail'], 503),
    ]);
    ari2Bot()->hearCallbackQueryData('fip:view:80:1')->reply()
        ->assertRaw(static fn (NutgramRequest $r): bool => str_contains(ari2Html($r), '8.8.8.8')
            && str_contains(ari2Html($r), 'نامشخص') && ! str_contains(ari2Html($r), 'private-provider-detail'), index: 1);
    Http::assertSentCount(2);
    ari2OnlyReads();
});
