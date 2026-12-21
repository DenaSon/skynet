<?php

use App\Interfaces\Telegram\Processing\TelegramBotContext;
use App\Interfaces\Telegram\Support\PendingBuilderSelection;
use App\Modules\Identity\Infrastructure\Models\TelegramAccount;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Sales\Application\CalculatePlanQuote;
use App\Modules\Sales\Application\ConfigureProduct;
use App\Modules\Sales\Application\ListQuotedPresets;
use App\Modules\Sales\Application\ManagePlanPricing;
use App\Modules\Sales\Application\ManagePlans;
use App\Modules\Sales\Application\PlanDefinition;
use App\Modules\Sales\Application\PlanPricingDefinition;
use GuzzleHttp\Psr7\Request;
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
    config()->set('telegram.sales.enabled', false);
    config()->set('telegram.public_signup_enabled', false);
    config()->set('super_admin.telegram_ids', ['977001', '977002']);
    app(ConfigureProduct::class)->handle('vpn-access', 'VPN Access');
    Role::findOrCreate('reseller', 'web');
    Http::preventStrayRequests();
    Http::fake();
});

function sb02Bot(int $telegramId, ?User $user = null): Nutgram
{
    if ($user !== null) {
        TelegramAccount::query()->create(['user_id' => $user->id, 'telegram_user_id' => $telegramId]);
    }

    // Nutgram fake transport with the real Sales-only registry (not Admin).
    $bot = Nutgram::fake();
    require base_path('app/Interfaces/Telegram/routes/sales.php');
    $bot->setCommonUser(TelegramUser::make($telegramId, false, 'Sales'));
    $bot->setCommonChat(Chat::make($telegramId, ChatType::PRIVATE));

    return $bot;
}

/** Rich HTML sent to Telegram, never plain text masquerading as HTML. */
function sb02RichHtml(Request $request): string
{
    $body = FakeNutgram::getActualData($request);
    $rich = is_string($body['rich_message'] ?? null)
        ? json_decode($body['rich_message'], true, 512, JSON_THROW_ON_ERROR)
        : ($body['rich_message'] ?? []);

    return (string) ($rich['html'] ?? '');
}

function sb02Root(): User
{
    $root = User::factory()->create();
    $root->syncRoles(['super-admin']);
    TelegramAccount::query()->create(['user_id' => $root->id, 'telegram_user_id' => 977001]);

    return $root;
}

function sb02Plan(User $root, string $slug, string $audience = 'both', string $mode = 'preset', string $kind = 'hybrid', int $priceRials = 1_000_000, int $discount = 10): int
{
    $builder = $mode === 'builder';
    $plan = app(ManagePlans::class)->create($root->id, new PlanDefinition(
        'vpn-access', $slug, 'Plan '.$slug, $kind, $mode, $audience,
        $builder || $kind === 'time' ? null : 30,
        $builder ? null : 30,
        $kind === 'time' ? null : 1,
        $kind === 'time' ? null : 100,
        15, 90,
    ));

    $plans = app(ManagePlans::class);
    $token = $plans->requestChange($root->id, $plan->id, 1, 'activate');
    $plans->confirmChange($root->id, $token);

    $prices = app(ManagePlanPricing::class);
    $revision = $prices->configure(
        $root->id, $plan->id, 2, 0,
        $builder
            ? new PlanPricingDefinition('formula', null, 100_000, 10_000, 2_000, 10, 100_000)
            : new PlanPricingDefinition('fixed', $priceRials, 0, 0, 0, $discount, 100_000),
    );
    $token = $prices->requestChange($root->id, $plan->id, 2, $revision, 'activate');
    $prices->confirmChange($root->id, $token);

    return $plan->id;
}

it('presents only current published plans to the linked member with working home, list and detail navigation', function (): void {
    expect(TelegramBotContext::current()->key)->toBe(TelegramBotContext::ADMIN);
    $root = sb02Root();
    $publicId = sb02Plan($root, 'public-30');
    $privateId = sb02Plan($root, 'reseller-only', 'reseller');
    $member = User::factory()->create(['name' => 'Buyer']);
    $bot = sb02Bot(977010, $member);

    $bot->hearText('/start')->reply()->assertCalled('sendRichMessage', 1);
    $bot->hearText('/catalog')->reply()->assertCalled('sendMessage')
        ->assertRaw(static function (Request $request) use ($publicId): bool {
            $body = FakeNutgram::getActualData($request);
            $markup = is_string($body['reply_markup'])
                ? json_decode($body['reply_markup'], true, flags: JSON_THROW_ON_ERROR)
                : $body['reply_markup'];

            return $markup['inline_keyboard'][0][1]['text'] === 'Plan public-30 · 30گیگ/30روز'
                && $markup['inline_keyboard'][0][0]['callback_data'] === "catalog:detail:{$publicId}:1"
                && $markup['inline_keyboard'][0][1]['callback_data'] === "catalog:detail:{$publicId}:1"
                && $markup['inline_keyboard'][0][0]['text'] === '100,000 تومان';
        });
    $bot->hearCallbackQueryData('menu:plan-catalog')->reply()->assertCalled('editMessageText');
    $bot->hearCallbackQueryData('catalog:list:1')->reply()->assertCalled('editMessageText');
    $bot->hearCallbackQueryData("catalog:detail:{$publicId}:1")->reply()->assertCalled('editMessageText');
    $bot->hearCallbackQueryData("catalog:detail:{$privateId}:1")->reply()->assertCalled('editMessageText');
    $bot->hearCallbackQueryData('menu:home')->reply()->assertCalled('editMessageText');

    expect(collect(app(ListQuotedPresets::class)->handle($member->id))->pluck('plan.id')->all())
        ->toBe([$publicId]);
    expect(app(CalculatePlanQuote::class)->handle($member->id, $publicId, 30, 30)->totalPriceRials)
        ->toBe(1_000_000);
    Http::assertNothingSent();
});

it('shows reseller discounts once and safely previews custom builder volume and days in Sales', function (): void {
    expect(TelegramBotContext::current()->key)->toBe(TelegramBotContext::ADMIN);
    $root = sb02Root();
    $presetId = sb02Plan($root, 'both-plan');
    $builderId = sb02Plan($root, 'reseller-builder', 'reseller', 'builder');
    $reseller = User::factory()->create(['name' => 'Reseller']);
    $reseller->assignRole('reseller');
    $bot = sb02Bot(977011, $reseller);

    $bot->hearText('/start')->reply()->assertCalled('sendRichMessage', 1);
    $bot->hearText('/catalog')->reply()->assertCalled('sendMessage')
        ->assertRaw(static function (Request $request) use ($presetId): bool {
            $body = FakeNutgram::getActualData($request);
            $markup = is_string($body['reply_markup'])
                ? json_decode($body['reply_markup'], true, flags: JSON_THROW_ON_ERROR)
                : $body['reply_markup'];

            return $markup['inline_keyboard'][0][1]['text'] === 'Plan both-plan · 30گیگ/30روز'
                && $markup['inline_keyboard'][0][0]['callback_data'] === "catalog:detail:{$presetId}:1"
                && $markup['inline_keyboard'][0][1]['callback_data'] === "catalog:detail:{$presetId}:1"
                && $markup['inline_keyboard'][0][0]['text'] === '90,000 تومان'
                && str_contains($body['text'], '90,000 تومان');
        });
    $bot->hearCallbackQueryData("catalog:detail:{$presetId}:1")->reply()->assertCalled('editMessageText');
    $bot->hearText('/builder')->reply()->assertCalled('sendMessage');
    $bot->hearCallbackQueryData('menu:builder')->reply()->assertCalled('editMessageText');
    $bot->hearCallbackQueryData("builder:detail:{$builderId}:1")->reply()->assertCalled('editMessageText');
    $bot->hearCallbackQueryData("builder:days:{$builderId}:30:1")->reply()->assertCalled('editMessageText');
    $bot->hearCallbackQueryData("builder:quote:{$builderId}:30:45:1")->reply()->assertCalled('editMessageText');
    $bot->hearCallbackQueryData("builder:custom:{$builderId}:1")->reply()->assertCalled('editMessageText');
    expect(app(PendingBuilderSelection::class)->peek($reseller->id))->not->toBeNull();
    $bot->hearText('35 | 45')->reply()->assertCalled('sendMessage');
    expect(app(PendingBuilderSelection::class)->peek($reseller->id))->toBeNull();
    $bot->hearCallbackQueryData('builder:cancel')->reply()->assertCalled('editMessageText');

    expect(app(CalculatePlanQuote::class)->handle($reseller->id, $presetId, 30, 30)->totalPriceRials)
        ->toBe(900_000);
    expect(app(CalculatePlanQuote::class)->handle($reseller->id, $builderId, 45, 30)->totalPriceRials)
        ->toBe(441_000);
    Http::assertNothingSent();
});

it('denies unauthorized reseller callbacks and stale role or deactivated actor without restarting', function (): void {
    $root = sb02Root();
    $builderId = sb02Plan($root, 'restricted-builder', 'reseller', 'builder');
    $user = User::factory()->create();
    $bot = sb02Bot(977012, $user);

    $bot->hearText('/builder')->reply()->assertReplyText('دسترسی مجاز نیست.');
    $bot->hearCallbackQueryData("builder:quote:{$builderId}:30:45:1")->reply()
        ->assertReply('answerCallbackQuery', ['text' => 'دسترسی مجاز نیست.']);

    $user->assignRole('reseller');
    $bot->hearText('/builder')->reply()->assertCalled('sendMessage');
    $bot->hearCallbackQueryData("builder:custom:{$builderId}:1")->reply()->assertCalled('editMessageText');
    $user->syncRoles(['member']);
    $bot->hearText('35 | 45')->reply()->assertReplyText('دسترسی مجاز نیست.');
    $bot->hearCallbackQueryData("builder:quote:{$builderId}:30:45:1")->reply()
        ->assertReply('answerCallbackQuery', ['text' => 'دسترسی مجاز نیست.']);
    $user->forceFill(['is_active' => false])->save();
    $bot->hearText('/catalog')->reply()->assertReplyText('دسترسی مجاز نیست.');
    Http::assertNothingSent();
});

it('rejects withdrawn prices, invalid callbacks and non-private interactions', function (): void {
    $root = sb02Root();
    $id = sb02Plan($root, 'withdrawn');
    $user = User::factory()->create();
    $bot = sb02Bot(977013, $user);
    $bot->hearCallbackQueryData('catalog:detail:invalid:1')->reply()->assertCalled('editMessageText');
    $bot->hearCallbackQueryData('catalog:list:bad')->reply()->assertCalled('editMessageText');

    $prices = app(ManagePlanPricing::class);
    $token = $prices->requestChange($root->id, $id, 2, 2, 'deactivate');
    $prices->confirmChange($root->id, $token);
    expect(app(ListQuotedPresets::class)->handle($user->id))->toBe([]);
    $bot->hearCallbackQueryData("catalog:detail:{$id}:1")->reply()->assertCalled('editMessageText');

    $bot->setCommonChat(Chat::make(-977013, ChatType::GROUP));
    $bot->hearText('/catalog')->reply()->assertNoReply();
    $bot->hearText('/builder')->reply()->assertNoReply();
    $bot->hearCallbackQueryData('menu:plan-catalog')->reply()->assertNoReply();
    $bot->hearCallbackQueryData('menu:builder')->reply()->assertNoReply();
    Http::assertNothingSent();
});

it('keeps orders, settlement, provisioning and admin commands unavailable in the Sales token', function (): void {
    $user = User::factory()->create();
    $bot = sb02Bot(977014, $user);

    // MENU-01 deliberately allows only /buy as a new Sales navigation command.
    $bot->hearText('/buy')->reply()->assertReply('sendMessage', ['parse_mode' => 'HTML']);
    foreach (['/paid 1 ref', '/payments', '/roles', '/admin'] as $text) {
        $bot->hearText($text)->reply()->assertReplyText('برای ادامه، یکی از دکمه‌های منو را انتخاب کنید.');
    }
    foreach (['shop:order:forged', 'bank:apply:forged', 'menu:admin:users'] as $callback) {
        $bot->hearCallbackQueryData($callback)->reply()->assertCalled('answerCallbackQuery')->assertCalled('editMessageText');
    }
    expect(DB::table('sales_orders')->count())->toBe(0)
        ->and(DB::table('sales_bank_payment_claims')->count())->toBe(0)
        ->and(DB::table('billing_journals')->count())->toBe(0)
        ->and(DB::table('provisioning_subscriptions')->count())->toBe(0);
    Http::assertNothingSent();
});

/**
 * Reproduce the route-owned context of the real Sales webhook. Nutgram's fake
 * registers handlers but does not set Laravel's HTTP route by itself.
 */
function sb02SalesWebhookContext(): void
{
    $route = new Route('POST', 'api/telegram/sales/webhook', static fn (): null => null);
    $route->defaults('bot_key', 'sales');
    $route->bind(request());
    request()->setRouteResolver(static fn (): Route => $route);
}

it('clearly offers the Sales plan-selection path without claiming an unverified purchase is available', function (): void {
    sb02SalesWebhookContext();
    expect(TelegramBotContext::current()->key)->toBe('sales');
    $member = User::factory()->create();
    $bot = sb02Bot(977020, $member);

    $bot->hearText('/catalog')->reply()->assertReplyText(
        "📋 پلن‌ها و قیمت‌ها\nصفحه 1 از 1\n\nدر حال حاضر پلنی برای نمایش وجود ندارد."
    )->assertReply('sendMessage', ['parse_mode' => 'HTML']);
    $bot->hearText('/start')->reply()->assertCalled('sendRichMessage', 1);

    expect(DB::table('sales_orders')->count())->toBe(0);
    Http::assertNothingSent();
});

it('shows bold escaped catalog prices and sorts both plan lists by each buyers price before pagination', function (bool $reseller): void {
    sb02SalesWebhookContext();
    config()->set('services.remnawave.squad_bindings_live_verified', true);
    $root = sb02Root();
    $expensive = sb02Plan($root, 'price-expensive', priceRials: 9_000_000, discount: 0);
    $mid = sb02Plan($root, 'price-mid', priceRials: 2_500_000, discount: 0);
    $discounted = sb02Plan($root, 'price-discounted', priceRials: 7_000_000, discount: 50);
    $cheap = sb02Plan($root, 'price-cheap', priceRials: 1_500_000, discount: 0);
    $value = sb02Plan($root, 'price-value', priceRials: 4_000_000, discount: 0);
    $premium = sb02Plan($root, 'price-premium', priceRials: 6_000_000, discount: 0);
    DB::table('sales_plans')->where('id', $cheap)->update(['name' => '<ارزان & "پایه">']);
    foreach ([$expensive, $mid, $discounted, $cheap, $value, $premium] as $id) {
        DB::table('sales_plan_internal_squad_bindings')->insert([
            'plan_id' => $id, 'plan_revision' => 2,
            'internal_squad_uuid' => '123e4567-e89b-12d3-a456-426614174000',
            'verified_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
    $buyer = User::factory()->create();
    if ($reseller) {
        $buyer->assignRole('reseller');
    }
    $expected = $reseller
        ? [$cheap, $mid, $discounted, $value, $premium]
        : [$cheap, $mid, $value, $premium, $discounted];
    $expectedPrices = $reseller
        ? ['۱۵۰٬۰۰۰ تومان', '۲۵۰٬۰۰۰ تومان', '۳۵۰٬۰۰۰ تومان', '۴۰۰٬۰۰۰ تومان', '۶۰۰٬۰۰۰ تومان']
        : ['۱۵۰٬۰۰۰ تومان', '۲۵۰٬۰۰۰ تومان', '۴۰۰٬۰۰۰ تومان', '۶۰۰٬۰۰۰ تومان', '۷۰۰٬۰۰۰ تومان'];
    $bot = sb02Bot(977040, $buyer);
    $payload = static function (Request $request): array {
        $body = FakeNutgram::getActualData($request);
        $body['reply_markup'] = is_string($body['reply_markup'])
            ? json_decode($body['reply_markup'], true, flags: JSON_THROW_ON_ERROR)
            : $body['reply_markup'];

        return $body;
    };
    $bot->hearCallbackQueryData('catalog:list:1')->reply()
        ->assertRaw(static function (Request $request) use ($payload, $expected, $expectedPrices): bool {
            $body = $payload($request);
            $rows = array_slice($body['reply_markup']['inline_keyboard'], 0, 5);
            foreach ($rows as $row) {
                if (count($row) !== 2 || $row[0]['callback_data'] !== $row[1]['callback_data']) {
                    return false;
                }
            }
            $callbacks = array_map(static fn (array $row): string => $row[0]['callback_data'],
                $rows);

            return $callbacks === array_map(static fn (int $id): string => "catalog:detail:{$id}:1", $expected)
                && array_map(static fn (array $row): string => $row[0]['text'], $rows) === $expectedPrices
                && str_contains(sb02RichHtml($request), '<b>۱۵۰٬۰۰۰ تومان</b>')
                && str_contains(sb02RichHtml($request), '&lt;ارزان &amp; &quot;پایه&quot;&gt;')
                && str_contains(sb02RichHtml($request), '<tg-button type="callback_data" style="success" data="catalog:detail:'.$expected[0].':1">🛒 خرید این پلن</tg-button>')
                && substr_count(sb02RichHtml($request), '<tg-button-row>') === 5
                && ! str_contains(sb02RichHtml($request), 'sales:catalog:preview:')
                && ! str_contains(sb02RichHtml($request), '🔎 جزئیات این پلن')
                && ! str_contains(sb02RichHtml($request), 'قیمت‌ها از تعرفه')
                && ! str_contains(sb02RichHtml($request), 'مبلغ نمایش‌داده‌شده');
        }, index: 1);
    $bot->hearCallbackQueryData('catalog:list:2')->reply()
        ->assertRaw(static function (Request $request) use ($payload, $expensive): bool {
            $body = $payload($request);

            return $body['reply_markup']['inline_keyboard'][0][0]['callback_data'] === "catalog:detail:{$expensive}:2"
                && $body['reply_markup']['inline_keyboard'][0][1]['callback_data'] === "catalog:detail:{$expensive}:2"
                && $body['reply_markup']['inline_keyboard'][0][0]['text'] === '۹۰۰٬۰۰۰ تومان'
                && substr_count(sb02RichHtml($request), '<tg-button-row>') === 1;
        }, index: 1);
    $bot->hearCallbackQueryData('sales:buy')->reply()
        ->assertRaw(static function (Request $request) use ($payload, $expected, $expectedPrices): bool {
            $body = $payload($request);
            $rows = array_slice($body['reply_markup']['inline_keyboard'], 0, 5);
            foreach ($rows as $row) {
                if (count($row) !== 2 || $row[0]['callback_data'] !== $row[1]['callback_data']
                    || $row[0]['style'] !== 'primary' || $row[1]['style'] !== 'primary') {
                    return false;
                }
            }
            $callbacks = array_map(static fn (array $row): string => $row[0]['callback_data'],
                $rows);

            return $callbacks === array_map(static fn (int $id): string => "catalog:detail:{$id}:1", $expected)
                && array_map(static fn (array $row): string => $row[0]['text'], $rows) === $expectedPrices
                && str_contains(sb02RichHtml($request), '<b>۱۵۰٬۰۰۰ تومان</b>')
                && str_contains(sb02RichHtml($request), '<p>صفحه 1 از 2</p>')
                && str_contains(sb02RichHtml($request), '<tg-button type="callback_data" style="success" data="catalog:detail:'.$expected[0].':1">🛒 خرید این پلن</tg-button>')
                && substr_count(sb02RichHtml($request), '<tg-button-row>') === 5
                && ! str_contains(sb02RichHtml($request), 'sales:catalog:preview:');
        }, index: 1);
    $bot->hearCallbackQueryData('sales:home:2')->reply()
        ->assertRaw(static function (Request $request) use ($payload, $expensive): bool {
            $body = $payload($request);

            return $body['reply_markup']['inline_keyboard'][0][0]['callback_data'] === "catalog:detail:{$expensive}:1"
                && $body['reply_markup']['inline_keyboard'][0][1]['callback_data'] === "catalog:detail:{$expensive}:1"
                && $body['reply_markup']['inline_keyboard'][0][0]['text'] === '۹۰۰٬۰۰۰ تومان'
                && str_contains(sb02RichHtml($request), '<p>صفحه 2 از 2</p>')
                && ! str_contains(json_encode($body['reply_markup'], JSON_THROW_ON_ERROR), 'sales:buy:simple:2');
        }, index: 1);
    // An older Telegram client uses exactly the same paired native price/spec rows.
    $bot->hearCallbackQueryData('sales:buy:simple:1')->reply()
        ->assertRaw(static function (Request $request) use ($payload, $expected, $expectedPrices): bool {
            $body = $payload($request);
            $rows = array_slice($body['reply_markup']['inline_keyboard'], 0, 5);
            if (count($rows) !== 5) {
                return false;
            }
            foreach ($rows as $i => $row) {
                if (count($row) !== 2 || $row[0]['text'] !== $expectedPrices[$i]
                    || ! str_contains($row[1]['text'], '30گیگ/30روز')
                    || $row[0]['callback_data'] !== $row[1]['callback_data']) {
                    return false;
                }
            }

            return ! isset($body['rich_message'])
                && array_map(static fn (array $row): string => $row[0]['callback_data'], $rows)
                    === array_map(static fn (int $id): string => "catalog:detail:{$id}:1", $expected)
                && str_contains((string) $body['text'], '&lt;ارزان &amp; &quot;پایه&quot;&gt;')
                && str_contains((string) $body['text'], '<b>۱۵۰٬۰۰۰ تومان</b>');
        }, index: 1);
    $bot->hearCallbackQueryData('sales:catalog:simple:1')->reply()
        ->assertRaw(static function (Request $request) use ($payload, $expected): bool {
            $body = $payload($request);
            $rows = array_slice($body['reply_markup']['inline_keyboard'], 0, 5);

            return ! isset($body['rich_message'])
                && count($rows) === 5
                && array_reduce($rows, static fn (bool $ok, array $row): bool => $ok
                    && count($row) === 2 && $row[0]['callback_data'] === $row[1]['callback_data'], true)
                && array_map(static fn (array $row): string => $row[0]['callback_data'], $rows)
                    === array_map(static fn (int $id): string => "catalog:detail:{$id}:1", $expected);
        }, index: 1);
    $bot->hearCallbackQueryData('sales:buy:simple:2')->reply()
        ->assertRaw(static function (Request $request) use ($payload): bool {
            $body = $payload($request);

            return ! isset($body['rich_message'])
                && str_contains((string) ($body['text'] ?? ''), 'صفحه 2 از 2')
                && str_contains(json_encode($body['reply_markup'], JSON_THROW_ON_ERROR), 'catalog:detail:');
        }, index: 1);

    expect(collect(app(ListQuotedPresets::class)->handle($buyer->id))->pluck('plan.id')->all())
        ->toBe([...$expected, $expensive])
        ->and(DB::table('sales_orders')->count())->toBe(0)
        ->and(DB::table('billing_journals')->count())->toBe(0)
        ->and(DB::table('provisioning_operations')->count())->toBe(0);
    Http::assertNothingSent();
})->with(['member' => false, 'reseller' => true]);

it('buys directly from Rich catalog but retains read-only legacy quote links and native fallback', function (bool $isReseller): void {
    sb02SalesWebhookContext();
    $root = sb02Root();
    $plan = sb02Plan($root, 'rich-preview', discount: 35);
    $buyer = User::factory()->create();
    if ($isReseller) {
        $buyer->assignRole('reseller');
    }
    $bot = sb02Bot(977071, $buyer);
    $expectedPrice = $isReseller ? '۶۵٬۰۰۰ تومان' : '۱۰۰٬۰۰۰ تومان';

    $bot->hearCallbackQueryData('catalog:list:1')->reply()->assertRaw(static function (Request $request) use ($plan, $expectedPrice): bool {
        $body = FakeNutgram::getActualData($request);
        $buttons = (string) ($body['reply_markup'] ?? '');
        $html = sb02RichHtml($request);

        return str_contains($html, $expectedPrice)
            && str_contains($html, '<tg-button type="callback_data" style="success" data="catalog:detail:'.$plan.':1">🛒 خرید این پلن</tg-button>')
            && ! str_contains($html, 'sales:catalog:preview:')
            && ! str_contains($html, 'جزئیات این پلن')
            && str_contains($buttons, 'catalog:detail:'.$plan.':1')
            && ! str_contains($buttons, 'sales:catalog:simple:1');
    }, index: 1);

    // A button from an already-delivered old message must still open a
    // read-only preview. It must never silently become an order-creating action.
    $bot->hearCallbackQueryData("sales:catalog:preview:{$plan}:1")->reply()
        ->assertCalled('editMessageText')
        ->assertRaw(static function (Request $request) use ($plan, $isReseller, $expectedPrice): bool {
            $html = sb02RichHtml($request);
            $data = FakeNutgram::getActualData($request);
            $rich = is_string($data['rich_message'] ?? null)
                ? json_decode($data['rich_message'], true, 512, JSON_THROW_ON_ERROR)
                : ($data['rich_message'] ?? []);

            return ($rich['is_rtl'] ?? false) === true
                && str_contains($html, '<h4>📦 Plan rich-preview</h4>')
                && str_contains($html, $expectedPrice)
                && str_contains($html, '<tg-button type="callback_data" style="success" data="catalog:detail:'.$plan.':1">🛒 ادامه خرید</tg-button>')
                && ($isReseller === str_contains($html, 'تخفیف پنل فروش: 35٪'))
                && ! str_contains((string) ($data['reply_markup'] ?? ''), 'sales:catalog:preview:simple:'.$plan.':1');
        }, index: 1);

    $bot->hearCallbackQueryData("sales:catalog:preview:simple:{$plan}:1")->reply()
        ->assertRaw(static function (Request $request) use ($plan): bool {
            $data = FakeNutgram::getActualData($request);

            return ! isset($data['rich_message'])
                && str_contains((string) ($data['text'] ?? ''), 'پیش‌نمایش پلن')
                && str_contains((string) ($data['reply_markup'] ?? ''), 'sales:checkout:preview:'.$plan.':30:30');
        }, index: 1);

    $bot->hearCallbackQueryData('sales:catalog:simple:1')->reply()
        ->assertRaw(static function (Request $request): bool {
            $data = FakeNutgram::getActualData($request);

            return ! isset($data['rich_message'])
                && str_contains((string) ($data['text'] ?? ''), 'پلن‌ها و قیمت‌ها');
        }, index: 1);

    expect(DB::table('sales_orders')->count())->toBe(0)
        ->and(DB::table('billing_journals')->count())->toBe(0)
        ->and(DB::table('provisioning_operations')->count())->toBe(0);
    Http::assertNothingSent();
})->with(['member' => false, 'reseller' => true]);

it('gives Sales resellers truthful custom-plan guidance without unlocking finance or checkout', function (): void {
    sb02SalesWebhookContext();
    expect(TelegramBotContext::current()->key)->toBe('sales');
    $reseller = User::factory()->create();
    $reseller->assignRole('reseller');
    $bot = sb02Bot(977021, $reseller);

    $bot->hearText('/builder')->reply()->assertReplyText(
        "🧩 پلن سفارشی\nصفحه 1 از 1\n\n"
        ."حجم و مدت موردنیاز مشتری را انتخاب کنید؛ قیمت پیش از خرید نمایش داده می‌شود.\n\n"
        .'در حال حاضر پلن سفارشی فعالی وجود ندارد.'
    );

    expect(DB::table('sales_orders')->count())->toBe(0);
    Http::assertNothingSent();
});

it('shows Yalda only on reseller Home while the configured window and published 50 percent offers are valid', function (): void {
    config()->set([
        'referral.yalda_start_at' => '2026-12-21T12:09:55Z',
        'billing.topups_enabled' => true,
    ]);
    $this->travelTo(now('UTC')->setDate(2026, 12, 21)->setTime(12, 9, 54));
    $root = sb02Root();
    $plan = sb02Plan($root, 'yalda-50', discount: 50);
    $reseller = User::factory()->create();
    $reseller->assignRole('reseller');
    $bot = sb02Bot(977031, $reseller);
    $normalHome = static fn (Request $request): bool => str_contains(sb02RichHtml($request), '🟢 خرید سرویس')
        && ! str_contains(sb02RichHtml($request), 'جشنواره یلدایی نمایندگان')
        && ! str_contains(sb02RichHtml($request), 'خرید با ۵۰٪ تخفیف');

    $bot->hearText('/start')->reply()->assertRaw($normalHome, index: 0);
    $this->travel(1)->seconds();
    $bot->hearText('/start')->reply()
        ->assertCalled('sendRichMessage', 1)
        ->assertRaw(static function (Request $request): bool {
            $html = sb02RichHtml($request);

            return str_contains($html, '🍉 جشنواره یلدایی نمایندگان')
                && str_contains($html, '🎁 هر شارژ بیش از یک میلیون تومان: ۱۰٪ اعتبار اضافه')
                && str_contains($html, 'data="sales:buy">🍉 خرید با ۵۰٪ تخفیف</tg-button>')
                && str_contains($html, 'data="sales:subs:list:0"')
                && str_contains($html, 'data="sales:wallet"')
                && str_contains($html, 'data="menu:builder"');
        }, index: 0);
    $bot->hearCallbackQueryData('sales:home')->reply()->assertRaw(static function (Request $request): bool {
        $body = FakeNutgram::getActualData($request);
        $markup = is_string($body['reply_markup'])
            ? json_decode($body['reply_markup'], true, flags: JSON_THROW_ON_ERROR)
            : $body['reply_markup'];
        $buy = $markup['inline_keyboard'][0][0];

        return str_contains($body['text'], '🍉 جشنواره یلدایی نمایندگان')
            && $buy['text'] === '🍉 خرید با ۵۰٪ تخفیف'
            && $buy['callback_data'] === 'sales:buy'
            && $buy['style'] === 'success';
    }, index: 1);

    $member = User::factory()->create();
    sb02Bot(977032, $member)->hearText('/start')->reply()->assertRaw($normalHome, index: 0);
    config()->set('billing.topups_enabled', false);
    $bot->hearText('/start')->reply()->assertRaw(static fn (Request $request): bool => str_contains(sb02RichHtml($request), 'خرید با ۵۰٪ تخفیف')
        && ! str_contains(sb02RichHtml($request), '۱۰٪ اعتبار اضافه'), index: 0);
    DB::table('sales_plan_prices')->where('plan_id', $plan)->update(['status' => 'inactive']);
    $bot->hearText('/start')->reply()->assertRaw($normalHome, index: 0);
    DB::table('sales_plan_prices')->where('plan_id', $plan)->update(['status' => 'active']);

    // Reverting live pricing during the window hides the advertised discount.
    DB::table('sales_plan_prices')->where('plan_id', $plan)->update(['reseller_discount_percent' => 35]);
    $bot->hearText('/start')->reply()->assertRaw($normalHome, index: 0);
    DB::table('sales_plan_prices')->where('plan_id', $plan)->update(['reseller_discount_percent' => 50]);

    $second = sb02Plan($root, 'yalda-mixed', discount: 35);
    $bot->hearText('/start')->reply()->assertRaw($normalHome, index: 0);
    DB::table('sales_plan_prices')->where('plan_id', $second)->update(['reseller_discount_percent' => 50]);

    // The exclusive expiry removes the festive presentation even if tariffs
    // have not yet been restored. Old messages retain safe original callbacks.
    $this->travelTo(now('UTC')->setDate(2026, 12, 23)->setTime(12, 9, 55));
    $bot->hearText('/start')->reply()->assertRaw($normalHome, index: 0);
    expect(DB::table('sales_orders')->count())->toBe(0)
        ->and(DB::table('billing_journals')->count())->toBe(0);
    Http::assertNothingSent();
});

it('shows real Sales main navigation and keeps bounded buyer-quoted ready plans under Buy', function (): void {
    sb02SalesWebhookContext();
    config()->set('services.remnawave.squad_bindings_live_verified', true);
    $root = sb02Root();
    $ready = [];
    for ($i = 1; $i <= 6; $i++) {
        $ready[] = sb02Plan($root, 'home-'.$i);
    }
    $restricted = sb02Plan($root, 'private-home', 'reseller');
    $unready = sb02Plan($root, 'unready-home');
    foreach ([...$ready, $restricted] as $id) {
        DB::table('sales_plan_internal_squad_bindings')->insert([
            'plan_id' => $id, 'plan_revision' => 2,
            'internal_squad_uuid' => '123e4567-e89b-12d3-a456-426614174000',
            'verified_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
    DB::table('sales_plans')->where('id', $ready[0])->update(['name' => '<Home> & offer']);
    $buyer = User::factory()->create();
    $bot = sb02Bot(977030, $buyer);
    $bot->hearText('/start')->reply()->assertCalled('sendRichMessage', 1)
        ->assertRaw(static function (Request $request): bool {
            $body = FakeNutgram::getActualData($request);
            $encoded = json_encode($body, JSON_THROW_ON_ERROR);

            return isset($body['rich_message'])
                && str_contains(sb02RichHtml($request), '🏠 صفحه اصلی DenaGate')
                && ! str_contains($encoded, 'مبلغ:')
                && str_contains($encoded, 'sales:buy')
                && str_contains($encoded, 'sales:subs:list:0')
                && ! str_contains($encoded, 'sales:account')
                && str_contains($encoded, 'sales:support');
        }, index: 0);

    $bot->hearCallbackQueryData('sales:buy')->reply()
        ->assertCalled('answerCallbackQuery')->assertCalled('editMessageText')
        ->assertRaw(static function (Request $request) use ($ready, $restricted, $unready): bool {
            $body = FakeNutgram::getActualData($request);
            $encoded = json_encode($body, JSON_THROW_ON_ERROR);
            $markup = is_string($body['reply_markup'])
                ? json_decode($body['reply_markup'], true, flags: JSON_THROW_ON_ERROR)
                : $body['reply_markup'];

            return str_contains(sb02RichHtml($request), '&lt;Home&gt; &amp; offer')
                && $markup['inline_keyboard'][0][1]['text'] === '<Home> & offer · 30گیگ/30روز'
                && $markup['inline_keyboard'][0][0]['callback_data'] === 'catalog:detail:'.$ready[0].':1'
                && $markup['inline_keyboard'][0][0]['style'] === 'primary'
                && str_contains(sb02RichHtml($request), '<b>۱۰۰٬۰۰۰ تومان</b>')
                && substr_count(sb02RichHtml($request), '<tg-button-row>') === 5
                && str_contains($encoded, 'catalog:detail:'.$ready[0].':1')
                && ! str_contains($encoded, 'catalog:detail:'.$ready[5].':1')
                && ! str_contains($encoded, 'catalog:detail:'.$restricted.':1')
                && ! str_contains($encoded, 'catalog:detail:'.$unready.':1');
        }, index: 1);
    $bot->hearCallbackQueryData('sales:home:2')->reply()->assertCalled('sendMessage', 0)
        ->assertCalled('answerCallbackQuery')->assertCalled('editMessageText')
        ->assertRaw(static function (Request $request): bool {
            $body = FakeNutgram::getActualData($request);
            $markup = is_string($body['reply_markup'])
                ? json_decode($body['reply_markup'], true, flags: JSON_THROW_ON_ERROR)
                : $body['reply_markup'];

            return substr_count(sb02RichHtml($request), '<tg-button-row>') === 1
                && ! str_contains(json_encode($body, JSON_THROW_ON_ERROR), 'sales:buy:simple:2')
                && $markup['inline_keyboard'][0][1]['text'] === 'Plan home-6 · 30گیگ/30روز';
        }, index: 1);
    $buyer->assignRole('reseller');
    $bot->hearCallbackQueryData('sales:home:1')->reply()->assertRaw(static function (Request $request): bool {
        $body = FakeNutgram::getActualData($request);

        return str_contains(sb02RichHtml($request), '<b>۹۰٬۰۰۰ تومان</b>');
    }, index: 1);
    config()->set('services.remnawave.squad_bindings_live_verified', false);
    $bot->hearCallbackQueryData('sales:home:invalid')->reply()->assertRaw(static function (Request $request): bool {
        $body = FakeNutgram::getActualData($request);

        return str_contains($body['text'], 'فعلاً پلن آماده خریدی وجود ندارد')
            && ! str_contains($body['text'], 'مبلغ:');
    }, index: 1);
    expect(DB::table('sales_orders')->count())->toBe(0)
        ->and(DB::table('billing_journals')->count())->toBe(0)
        ->and(DB::table('provisioning_operations')->count())->toBe(0);
    Http::assertNothingSent();
});
