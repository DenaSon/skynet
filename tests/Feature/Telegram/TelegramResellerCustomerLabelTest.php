<?php

declare(strict_types=1);

use App\Interfaces\Telegram\Processing\TelegramBotContext;
use App\Modules\Identity\Infrastructure\Models\TelegramAccount;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Sales\Application\CalculateQuote;
use App\Modules\Sales\Application\ConfigureProduct;
use App\Modules\Sales\Application\ConfigureRate;
use App\Modules\Sales\Application\CreatePendingOrder;
use App\Modules\Sales\Application\ManageResellerServiceLabels;
use App\Modules\Sales\Application\ReadResellerSalesReport;
use GuzzleHttp\Psr7\Request;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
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
    config()->set('services.remnawave.writes_enabled', false);
    config()->set('services.remnawave.url', 'https://rw-label.test');
    config()->set('services.remnawave.token', 'fake-token');
    config()->set('sales.manual_bank_review_enabled', false);
    Http::preventStrayRequests();
    Http::fake();

    app(ConfigureProduct::class)->handle('rsl-product', 'پلن نمایندگی');
    app(ConfigureRate::class)->handle('rsl-product', 30, 100_000, 20_000);
    $route = new Route('POST', 'api/telegram/sales/webhook', static fn (): null => null);
    $route->defaults('bot_key', 'sales');
    $route->bind(request());
    request()->setRouteResolver(static fn (): Route => $route);
});

function rslRichHtml(Request $request): string
{
    $data = FakeNutgram::getActualData($request);
    $rich = is_string($data['rich_message'] ?? null)
        ? json_decode($data['rich_message'], true, 512, JSON_THROW_ON_ERROR)
        : ($data['rich_message'] ?? []);

    return (string) ($rich['html'] ?? '');
}

function rslUser(bool $reseller = true): User
{
    $buyer = User::factory()->create();
    $buyer->syncRoles([$reseller ? 'reseller' : 'member']);

    return $buyer;
}

function rslOrder(User $buyer, bool $linked = true): int
{
    $quote = app(CalculateQuote::class)->handle($buyer->id, 'rsl-product', 30, 10);
    $id = app(CreatePendingOrder::class)->handle($buyer->id, $quote, bin2hex(random_bytes(16)))->id;
    if ($linked) {
        DB::table('sales_orders')->where('id', $id)->update(['status' => 'fulfilled']);
        $subscription = DB::table('provisioning_subscriptions')->insertGetId([
            'reference' => 'rsl-label:'.$id,
            'remote_username' => 'sk_'.substr(hash('sha256', 'rsl-label:'.$id), 0, 24),
            'remote_user_id' => $id + 2000,
            'state' => 'active',
            'last_operation_key' => 'rsl-label:'.$id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('provisioning_order_links')->insert([
            'sales_order_id' => $id,
            'provisioning_subscription_id' => $subscription,
            'created_at' => now(),
        ]);
    }

    return $id;
}

function rslBot(User $user, int $telegramId): Nutgram
{
    TelegramAccount::query()->create(['user_id' => $user->id, 'telegram_user_id' => $telegramId]);
    $bot = Nutgram::fake();
    require base_path('app/Interfaces/Telegram/routes/sales.php');
    $bot->setCommonUser(TelegramUser::make($telegramId, false, 'Sales'));
    $bot->setCommonChat(Chat::make($telegramId, ChatType::PRIVATE));

    return $bot;
}

it('stores, replaces and deletes only reseller-owned service labels without modifying orders or subscriptions', function (): void {
    $buyer = rslUser();
    $order = rslOrder($buyer);
    $labels = app(ManageResellerServiceLabels::class);
    $snapshot = DB::table('sales_orders')->where('id', $order)->first();

    expect($labels->get($buyer->id, $order))->toBeNull();
    $labels->save($buyer->id, $order, '  علی    رضایی  ');
    expect($labels->get($buyer->id, $order))->toBe('علی رضایی')
        ->and($labels->forOrders($buyer->id, [$order]))->toBe([$order => 'علی رضایی']);

    $labels->save($buyer->id, $order, 'سارا');
    expect($labels->get($buyer->id, $order))->toBe('سارا')
        ->and(DB::table('sales_service_customer_labels')->count())->toBe(1)
        ->and(DB::table('sales_orders')->where('id', $order)->first())->toEqual($snapshot);

    $labels->save($buyer->id, $order, null);
    $labels->save($buyer->id, $order, null);
    expect($labels->get($buyer->id, $order))->toBeNull()
        ->and(DB::table('sales_service_customer_labels')->count())->toBe(0)
        ->and(DB::table('provisioning_order_links')->count())->toBe(1);
    Http::assertNothingSent();
});

it('rejects foreign, unpaid, unlinked, revoked and invalid label attempts', function (): void {
    $buyer = rslUser();
    $other = rslUser();
    $member = rslUser(false);
    $order = rslOrder($buyer);
    $unpaid = rslOrder($buyer, false);
    $labels = app(ManageResellerServiceLabels::class);

    expect(fn () => $labels->save($other->id, $order, 'غیرمجاز'))->toThrow(ValidationException::class)
        ->and(fn () => $labels->get($other->id, $order))->toThrow(ValidationException::class)
        ->and($labels->forOrders($other->id, [$order]))->toBe([])
        ->and(fn () => $labels->save($buyer->id, $unpaid, 'بدون اشتراک'))->toThrow(ValidationException::class)
        ->and(fn () => $labels->save($member->id, $order, 'member'))->toThrow(AuthorizationException::class)
        ->and(fn () => $labels->save($buyer->id, $order, str_repeat('x', 61)))->toThrow(ValidationException::class)
        ->and(fn () => $labels->save($buyer->id, $order, '  '))->toThrow(ValidationException::class);

    $labels->save($buyer->id, $order, 'مشتری');
    $buyer->syncRoles(['member']);
    expect(fn () => $labels->save($buyer->id, $order, 'تغییر'))->toThrow(AuthorizationException::class)
        ->and(fn () => $labels->get($buyer->id, $order))->toThrow(AuthorizationException::class)
        ->and(DB::table('sales_service_customer_labels')->where('sales_order_id', $order)->value('label'))->toBe('مشتری');

    $buyer->syncRoles(['reseller']);
    $buyer->forceFill(['is_active' => false])->save();
    expect(fn () => $labels->save($buyer->id, $order, null))->toThrow(AuthorizationException::class);
    Http::assertNothingSent();
});

it('lets a reseller name their service in Sales Bot and displays escaped labels only in their own list and details', function (): void {
    $buyer = rslUser();
    $order = rslOrder($buyer);
    $bot = rslBot($buyer, 977901);
    $key = TelegramBotContext::current()->cacheKey('telegram:subs:customer_label:'.$buyer->id);

    $bot->hearCallbackQueryData("sales:subs:label:edit:{$order}:0")->reply()
        ->assertCalled('editMessageText');
    expect(Cache::has($key))->toBeTrue();

    $bot->hearText('علی & <دوست>')->reply()->assertCalled('sendMessage');
    expect(Cache::has($key))->toBeFalse()
        ->and(DB::table('sales_service_customer_labels')->where('sales_order_id', $order)->value('label'))->toBe('علی & <دوست>');

    $bot->hearCallbackQueryData('sales:subs:list:0')->reply()
        ->assertRaw(static function (Request $request) use ($order): bool {
            $data = FakeNutgram::getActualData($request);
            $keyboard = json_decode($data['reply_markup'], true, 512, JSON_THROW_ON_ERROR);

            $html = rslRichHtml($request);

            return str_contains($html, '<h4>👥 سرویس‌های مشتریان</h4>')
                && str_contains($html, '<b>1. علی &amp; &lt;دوست&gt;</b>')
                && str_contains($html, 'پلن نمایندگی<br>10 گیگ · 30 روز')
                && str_contains($html, 'فعال ثبت‌شده')
                && str_contains($html, 'وضعیت‌های این فهرست از سوابق داخلی‌اند')
                && ! str_contains($html, 'سرویس #')
                && ! str_contains($html, 'علی & <دوست>')
                && ($keyboard['inline_keyboard'][0][0]['callback_data'] ?? null) === 'sales:subs:search:start'
                && ($keyboard['inline_keyboard'][0][1]['callback_data'] ?? null) === 'sales:health:0'
                && ($keyboard['inline_keyboard'][1][0]['text'] ?? null) === '1. علی & <دوست>'
                && count($keyboard['inline_keyboard'][1]) === 1
                && ! str_contains(json_encode($keyboard, JSON_THROW_ON_ERROR), 'sales:subs:link:')
                && ($keyboard['inline_keyboard'][1][0]['callback_data'] ?? null) === "sales:subs:view:{$order}:0"
                && ! str_contains(json_encode($keyboard, JSON_THROW_ON_ERROR), 'sales:subs:list:0')
                && ($keyboard['inline_keyboard'][2][0]['callback_data'] ?? null) === 'sales:buy'
                && ($keyboard['inline_keyboard'][2][0]['style'] ?? null) === 'success'
                && ($keyboard['inline_keyboard'][3][0]['callback_data'] ?? null) === 'sales:checkout:orders'
                && ($keyboard['inline_keyboard'][3][1]['callback_data'] ?? null) === 'sales:home';
        }, index: 1);

    $bot->hearCallbackQueryData("sales:subs:view:{$order}:0")->reply()
        ->assertRaw(static function (Request $request) use ($order): bool {
            $data = FakeNutgram::getActualData($request);

            $html = rslRichHtml($request);

            return str_contains($html, '<h4>👤 علی &amp; &lt;دوست&gt;</h4>')
                && str_contains($html, 'پلن: پلن نمایندگی')
                && ! str_contains($html, "سرویس #{$order}")
                && ! str_contains($html, 'علی & <دوست>')
                && str_contains(json_encode($data['reply_markup'], JSON_THROW_ON_ERROR), "sales:subs:label:edit:{$order}:0");
        }, index: 2);
});

it('confirms deletion, cancels drafts on Home and refuses forged edit or revoked-role input', function (): void {
    $buyer = rslUser();
    $other = rslUser();
    $order = rslOrder($buyer);
    $bot = rslBot($buyer, 977902);
    $foreignBot = rslBot($other, 977903);
    $labels = app(ManageResellerServiceLabels::class);
    $labels->save($buyer->id, $order, 'سرویس مشتری');

    $foreignBot->hearCallbackQueryData("sales:subs:label:edit:{$order}:0")->reply()->assertCalled('editMessageText');
    $foreignBot->hearText('غیرمجاز')->reply();
    expect($labels->get($buyer->id, $order))->toBe('سرویس مشتری');

    $bot->hearCallbackQueryData("sales:subs:label:remove:{$order}:0")->reply()
        ->assertCalled('editMessageText');
    expect($labels->get($buyer->id, $order))->toBe('سرویس مشتری');
    $bot->hearCallbackQueryData("sales:subs:label:clear:{$order}:0")->reply()
        ->assertCalled('editMessageText');
    expect($labels->get($buyer->id, $order))->toBeNull();

    $bot->hearCallbackQueryData("sales:subs:label:edit:{$order}:0")->reply()->assertCalled('editMessageText');
    $bot->hearCallbackQueryData('sales:home')->reply()->assertCalled('editMessageText');
    $bot->hearText('نباید ذخیره شود')->reply();
    expect(DB::table('sales_service_customer_labels')->count())->toBe(0);

    $bot->hearCallbackQueryData("sales:subs:label:edit:{$order}:0")->reply()->assertCalled('editMessageText');
    $buyer->syncRoles(['member']);
    $bot->hearText('نقش لغوشده')->reply()->assertCalled('sendMessage');
    expect(DB::table('sales_service_customer_labels')->count())->toBe(0);

    $bot->setCommonChat(Chat::make(-977902, ChatType::GROUP));
    $bot->hearCallbackQueryData("sales:subs:label:edit:{$order}:0")->reply()->assertNoReply();
    Http::assertNothingSent();
});

it('keeps plan titles in the list and a customer-first heading for unnamed reseller details', function (): void {
    $buyer = rslUser();
    $older = rslOrder($buyer);
    $newer = rslOrder($buyer);
    $bot = rslBot($buyer, 977904);

    $bot->hearCallbackQueryData('sales:subs:list:0')->reply()
        ->assertRaw(static function (Request $request) use ($older, $newer): bool {
            $data = FakeNutgram::getActualData($request);
            $keyboard = json_decode($data['reply_markup'], true, 512, JSON_THROW_ON_ERROR);

            $html = rslRichHtml($request);

            return str_contains($html, '1. مشتری بدون نام')
                && str_contains($html, '2. مشتری بدون نام')
                && substr_count($html, 'پلن نمایندگی<br>') === 2
                && ! str_contains($html, "سرویس #{$older}")
                && ! str_contains($html, "سرویس #{$newer}")
                && ($keyboard['inline_keyboard'][1][0]['text'] ?? null) === '1. مشتری بدون نام'
                && ($keyboard['inline_keyboard'][1][1]['text'] ?? null) === '2. مشتری بدون نام'
                && count($keyboard['inline_keyboard'][1]) === 2
                && ! str_contains(json_encode($keyboard, JSON_THROW_ON_ERROR), 'sales:subs:link:')
                && ($keyboard['inline_keyboard'][1][0]['callback_data'] ?? null) === "sales:subs:view:{$newer}:0"
                && ($keyboard['inline_keyboard'][1][1]['callback_data'] ?? null) === "sales:subs:view:{$older}:0";
        }, index: 1);

    $bot->hearCallbackQueryData("sales:subs:view:{$newer}:0")->reply()
        ->assertRaw(static function (Request $request) use ($newer): bool {
            $data = FakeNutgram::getActualData($request);

            $html = rslRichHtml($request);

            return str_contains($html, '<h4>👤 مشتری بدون نام</h4>')
                && str_contains($html, '📦 پلن: پلن نمایندگی')
                && ! str_contains($html, "سرویس #{$newer}")
                && str_contains(json_encode($data['reply_markup'], JSON_THROW_ON_ERROR), "sales:subs:label:edit:{$newer}:0");
        }, index: 2);
});

it('keeps repeated and long customer names identifiable by page position without exposing link buttons', function (): void {
    $buyer = rslUser();
    $long = rslOrder($buyer);
    $longName = str_repeat('نام طولانی مشتری ', 3).'پایان';
    $first = rslOrder($buyer);
    $second = rslOrder($buyer);
    $labels = app(ManageResellerServiceLabels::class);
    $labels->save($buyer->id, $long, $longName);
    $labels->save($buyer->id, $first, 'محمد اسدی');
    $labels->save($buyer->id, $second, 'محمد اسدی');
    $bot = rslBot($buyer, 977914);

    $bot->hearCallbackQueryData('sales:subs:list:0')->reply()
        ->assertRaw(static function (Request $request) use ($first, $second, $long, $longName): bool {
            $data = FakeNutgram::getActualData($request);
            $keyboard = json_decode($data['reply_markup'], true, 512, JSON_THROW_ON_ERROR);

            $longButton = $keyboard['inline_keyboard'][2][0]['text'] ?? '';

            return str_contains(rslRichHtml($request), $longName)
                && str_starts_with($longButton, '3. نام طولانی مشتری')
                && str_ends_with($longButton, '…')
                && mb_strwidth($longButton) <= 27
                && ($keyboard['inline_keyboard'][2][0]['callback_data'] ?? null) === "sales:subs:view:{$long}:0"
                && str_contains(rslRichHtml($request), '1. محمد اسدی')
                && str_contains(rslRichHtml($request), '2. محمد اسدی')
                && ($keyboard['inline_keyboard'][1][0]['text'] ?? null) === '1. محمد اسدی'
                && ($keyboard['inline_keyboard'][1][1]['text'] ?? null) === '2. محمد اسدی'
                && ($keyboard['inline_keyboard'][1][0]['callback_data'] ?? null) === "sales:subs:view:{$second}:0"
                && ($keyboard['inline_keyboard'][1][1]['callback_data'] ?? null) === "sales:subs:view:{$first}:0"
                && count($keyboard['inline_keyboard'][1]) === 2;
        }, index: 1);
    Http::assertNothingSent();
});

it('finds only linked paid reseller-owned labels by name fragment with bounded pagination', function (): void {
    $buyer = rslUser();
    $other = rslUser();
    $labels = app(ManageResellerServiceLabels::class);

    $first = rslOrder($buyer);
    $second = rslOrder($buyer);
    $third = rslOrder($buyer);
    $unnamed = rslOrder($buyer);
    $foreign = rslOrder($other);
    $unlinked = rslOrder($buyer, false);

    $labels->save($buyer->id, $first, 'علی احمدی');
    $labels->save($buyer->id, $second, 'علی رضایی');
    $labels->save($buyer->id, $third, 'رضا علی‌پور');
    $labels->save($other->id, $foreign, 'علی همسایه');
    DB::table('sales_service_customer_labels')->insert([
        'sales_order_id' => $unlinked,
        'label' => 'علی بدون اشتراک',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $page1 = $labels->search($buyer->id, ' علی ', 2);
    expect(array_column($page1['items'], 'orderId'))->toBe([$third, $second])
        ->and($page1['nextBeforeOrderId'])->toBe($second);
    $page2 = $labels->search($buyer->id, 'علی', 2, $page1['nextBeforeOrderId']);
    expect(array_column($page2['items'], 'orderId'))->toBe([$first])
        ->and($page2['nextBeforeOrderId'])->toBeNull()
        ->and($labels->search($buyer->id, 'غیرموجود')['items'])->toBe([])
        ->and($labels->search($other->id, 'علی')['items'])->toBe([['orderId' => $foreign, 'label' => 'علی همسایه']])
        ->and($unnamed)->toBeGreaterThan(0);

    Http::assertNothingSent();
});

it('treats percent and underscore as literal fragments and denies revoked roles and invalid terms', function (): void {
    $buyer = rslUser();
    $labels = app(ManageResellerServiceLabels::class);
    $literal = rslOrder($buyer);
    $plain = rslOrder($buyer);
    $labels->save($buyer->id, $literal, 'نام %_ خاص');
    $labels->save($buyer->id, $plain, 'نام ABC خاص');

    expect(array_column($labels->search($buyer->id, '%_')['items'], 'orderId'))->toBe([$literal])
        ->and(array_column($labels->search($buyer->id, '_')['items'], 'orderId'))->toBe([$literal])
        ->and(fn () => $labels->search($buyer->id, ''))->toThrow(ValidationException::class)
        ->and(fn () => $labels->search($buyer->id, str_repeat('a', 61)))->toThrow(ValidationException::class)
        ->and(fn () => $labels->search($buyer->id, "علی\nرضا"))->toThrow(ValidationException::class)
        ->and(fn () => $labels->search($buyer->id, 'علی', 6, -1))->toThrow(ValidationException::class);

    $buyer->syncRoles(['member']);
    expect(fn () => $labels->search($buyer->id, 'نام'))->toThrow(AuthorizationException::class);
    Http::assertNothingSent();
});

it('searches only private reseller customer names and routes results to original service details', function (): void {
    $buyer = rslUser();
    $labels = app(ManageResellerServiceLabels::class);
    $named = rslOrder($buyer);
    $unmatched = rslOrder($buyer);
    $labels->save($buyer->id, $named, 'علی & <دوست>');
    $labels->save($buyer->id, $unmatched, 'سارا');
    $bot = rslBot($buyer, 977905);
    $key = TelegramBotContext::current()->cacheKey('telegram:subs:customer_search:'.$buyer->id);

    $bot->hearCallbackQueryData('sales:subs:list:0')->reply()
        ->assertRaw(static function (Request $request): bool {
            $data = FakeNutgram::getActualData($request);

            return str_contains(json_encode($data['reply_markup'], JSON_THROW_ON_ERROR), 'sales:subs:search:start');
        }, index: 1);

    $bot->hearCallbackQueryData('sales:subs:search:start')->reply()
        ->assertCalled('editMessageText');
    expect(Cache::has($key))->toBeTrue();

    $bot->hearText('علی')->reply()
        ->assertRaw(static function (Request $request) use ($named, $unmatched): bool {
            $data = FakeNutgram::getActualData($request);
            $markup = is_string($data['reply_markup'])
                ? json_decode($data['reply_markup'], true, 512, JSON_THROW_ON_ERROR)
                : $data['reply_markup'];

            return str_contains(rslRichHtml($request), 'علی &amp; &lt;دوست&gt;')
                && ! str_contains(rslRichHtml($request), 'سارا')
                && ! str_contains(rslRichHtml($request), 'علی & <دوست>')
                && ! str_contains(json_encode($data['reply_markup'], JSON_THROW_ON_ERROR), 'sales:subs:search:simple:0')
                && ($markup['inline_keyboard'][0][0]['text'] ?? null) === '1. علی & <دوست>'
                && ($markup['inline_keyboard'][0][0]['callback_data'] ?? null) === "sales:subs:search:detail:{$named}:0:rich"
                && ! str_contains(json_encode($data['reply_markup'], JSON_THROW_ON_ERROR), "sales:subs:search:detail:{$unmatched}:0:rich");
        });
    expect(Cache::get($key)['mode'])->toBe('results');

    $bot->hearCallbackQueryData('sales:subs:search:simple:0')->reply()
        ->assertRaw(static function (Request $request) use ($named): bool {
            $data = FakeNutgram::getActualData($request);

            $markup = is_string($data['reply_markup'])
                ? json_decode($data['reply_markup'], true, 512, JSON_THROW_ON_ERROR)
                : $data['reply_markup'];

            return ($markup['inline_keyboard'][0][0]['text'] ?? null) === '1. علی & <دوست>'
                && ! isset($data['rich_message'])
                && str_contains((string) ($data['text'] ?? ''), 'نتایج جستجو')
                && str_contains(json_encode($data['reply_markup'], JSON_THROW_ON_ERROR), "sales:subs:search:detail:{$named}:0:simple");
        }, index: 1);
    $bot->hearCallbackQueryData('sales:subs:search:page:0')->reply()
        ->assertCalled('answerCallbackQuery', 1)
        ->assertCalled('editMessageText');
    $bot->hearCallbackQueryData('sales:subs:search:page:0')
        ->willReceive(true)
        ->willReceive([], false)
        ->reply()
        ->assertCalled('answerCallbackQuery', 1)
        ->assertCalled('editMessageText', 2)
        ->assertRaw(static function (Request $request) use ($named): bool {
            $data = FakeNutgram::getActualData($request);
            $markup = json_decode($data['reply_markup'], true, 512, JSON_THROW_ON_ERROR);

            return ! isset($data['rich_message'])
                && ($markup['inline_keyboard'][0][0]['text'] ?? null) === '1. علی & <دوست>'
                && ($markup['inline_keyboard'][0][0]['callback_data'] ?? null) === "sales:subs:search:detail:{$named}:0:simple";
        }, index: 2);
    $bot->hearCallbackQueryData('sales:subs:search:cancel')->reply()
        ->assertCalled('editMessageText');
    expect(Cache::has($key))->toBeFalse();
    $bot->hearText('علی')->reply();
    expect(Cache::has($key))->toBeFalse();
    Http::assertNothingSent();
});

it('pages matching names and protects missing state, group chats and revoked reseller input', function (): void {
    $buyer = rslUser();
    $labels = app(ManageResellerServiceLabels::class);
    for ($i = 1; $i <= 11; $i++) {
        $labels->save($buyer->id, rslOrder($buyer), 'مشتری آزمایشی '.$i);
    }
    $bot = rslBot($buyer, 977906);
    $key = TelegramBotContext::current()->cacheKey('telegram:subs:customer_search:'.$buyer->id);

    $bot->hearCallbackQueryData('sales:subs:search:start')->reply()
        ->assertRaw(static function (Request $request): bool {
            $data = FakeNutgram::getActualData($request);

            return substr_count(json_encode($data['reply_markup'], JSON_THROW_ON_ERROR), 'sales:subs:search:cancel') === 1;
        }, index: 1);
    $bot->hearText('مشتری')->reply()
        ->assertRaw(static function (Request $request): bool {
            $data = FakeNutgram::getActualData($request);

            $markup = is_string($data['reply_markup'])
                ? json_decode($data['reply_markup'], true, 512, JSON_THROW_ON_ERROR)
                : $data['reply_markup'];
            $buttons = $markup['inline_keyboard'];
            $encoded = json_encode($markup, JSON_THROW_ON_ERROR);

            return substr_count($encoded, 'sales:subs:search:detail:') === 9
                && ($buttons[0][0]['text'] ?? null) === '1. مشتری آزمایشی 11'
                && ($buttons[4][0]['text'] ?? null) === '9. مشتری آزمایشی 3'
                && count($buttons[4]) === 1
                && str_contains($encoded, 'sales:subs:search:page:');
        });
    $cursor = $labels->search($buyer->id, 'مشتری', 9)['nextBeforeOrderId'];
    expect($cursor)->not->toBeNull();
    $bot->hearCallbackQueryData('sales:subs:search:page:'.$cursor)->reply()
        ->assertRaw(static function (Request $request): bool {
            $data = FakeNutgram::getActualData($request);

            return str_contains(rslRichHtml($request), 'نتایج جستجو')
                && str_contains(rslRichHtml($request), 'مشتری آزمایشی 2')
                && ! str_contains(rslRichHtml($request), 'مشتری آزمایشی 11');
        }, index: 1);

    $secondPage = $labels->search($buyer->id, 'مشتری', 9, $cursor);
    $order = $secondPage['items'][0]['orderId'];
    foreach (['rich', 'simple'] as $mode) {
        $bot->hearCallbackQueryData("sales:subs:search:detail:{$order}:{$cursor}:{$mode}")->reply()
            ->assertRaw(static function (Request $request) use ($order, $cursor, $mode): bool {
                $data = FakeNutgram::getActualData($request);
                $keyboard = json_encode($data['reply_markup'] ?? [], JSON_THROW_ON_ERROR);

                return str_contains($keyboard, "sales:subs:search:page:{$cursor}")
                    && str_contains($keyboard, "sales:subs:search:detail:{$order}:{$cursor}:{$mode}")
                    && ! str_contains($keyboard, 'sales:subs:list:0');
            }, index: 2);
    }
    $bot->hearCallbackQueryData("sales:subs:label:edit:{$order}:s{$cursor}")->reply()
        ->assertRaw(static function (Request $request) use ($order, $cursor): bool {
            $data = FakeNutgram::getActualData($request);

            return str_contains(json_encode($data['reply_markup'], JSON_THROW_ON_ERROR), "sales:subs:view:{$order}:s{$cursor}");
        }, index: 1);
    expect(Cache::get($key)['mode'])->toBe('results');
    $bot->hearCallbackQueryData('sales:subs:label:cancel')->reply()
        ->assertRaw(static function (Request $request) use ($order, $cursor): bool {
            $data = FakeNutgram::getActualData($request);

            return str_contains(json_encode($data['reply_markup'], JSON_THROW_ON_ERROR), "sales:subs:view:{$order}:s{$cursor}");
        }, index: 1);
    $bot->hearCallbackQueryData("sales:subs:view:{$order}:s{$cursor}")->reply()
        ->assertRaw(static function (Request $request) use ($cursor): bool {
            $data = FakeNutgram::getActualData($request);

            return str_contains(json_encode($data['reply_markup'], JSON_THROW_ON_ERROR), 'sales:subs:search:page:'.$cursor);
        }, index: 2);
    $bot->hearCallbackQueryData('sales:subs:search:page:'.$cursor)->reply()
        ->assertRaw(static fn (Request $request): bool => str_contains(rslRichHtml($request), 'مشتری آزمایشی 2'), index: 1);

    $bot->hearCallbackQueryData('sales:home')->reply();
    expect(Cache::has($key))->toBeFalse();
    $bot->hearCallbackQueryData('sales:subs:search:page:'.$cursor)->reply()
        ->assertCalled('editMessageText');
    $bot->hearCallbackQueryData('sales:subs:search:start')->reply();
    $buyer->syncRoles(['member']);
    $bot->hearText('مشتری')->reply()->assertCalled('sendMessage');
    expect(Cache::has($key))->toBeFalse();
    $bot->setCommonChat(Chat::make(-977906, ChatType::GROUP));
    $bot->hearCallbackQueryData('sales:subs:search:start')->reply()->assertNoReply();
    Http::assertNotSent(static fn (Illuminate\Http\Client\Request $request): bool => $request->method() !== 'GET');
});

it('preserves old reseller phone records while searching only customer names', function (): void {
    $buyer = rslUser();
    $other = rslUser();
    $order = rslOrder($buyer);
    $action = app(ManageResellerServiceLabels::class);
    $before = DB::table('sales_orders')->where('id', $order)->first();

    $action->savePhone($buyer->id, $order, '۰۹۱۲۳۴۵۶۷۸۹');
    expect($action->phone($buyer->id, $order))->toBe('+989123456789')
        ->and($action->get($buyer->id, $order))->toBeNull()
        ->and($action->search($buyer->id, '0912')['items'])->toBe([])
        ->and($action->search($buyer->id, '۹۱۲۳۴')['items'])->toBe([])
        ->and($action->search($buyer->id, '+989123456789')['items'])->toBe([])
        ->and(DB::table('sales_orders')->where('id', $order)->first())->toEqual($before);
    $action->save($buyer->id, $order, 'محمد احمدی');
    $action->save($buyer->id, $order, null);
    expect($action->get($buyer->id, $order))->toBeNull()
        ->and($action->phone($buyer->id, $order))->toBe('+989123456789');
    $action->savePhone($buyer->id, $order, null);
    expect($action->phone($buyer->id, $order))->toBeNull()
        ->and(DB::table('sales_service_customer_labels')->where('sales_order_id', $order)->exists())->toBeFalse()
        ->and(fn () => $action->savePhone($other->id, $order, '09123456789'))->toThrow(ValidationException::class);
    Http::assertNothingSent();
});

it('rejects malformed and unlinked phone changes and revoked reseller access', function (): void {
    $buyer = rslUser();
    $other = rslUser();
    $order = rslOrder($buyer);
    $unlinked = rslOrder($buyer, false);
    $action = app(ManageResellerServiceLabels::class);

    expect(fn () => $action->savePhone($buyer->id, $order, '123456'))->toThrow(ValidationException::class)
        ->and(fn () => $action->savePhone($buyer->id, $order, '0912345678'))->toThrow(ValidationException::class)
        ->and(fn () => $action->savePhone($buyer->id, $unlinked, '09123456789'))->toThrow(ValidationException::class)
        ->and(fn () => $action->phone($other->id, $order))->toThrow(ValidationException::class)
        ->and($action->search($other->id, '0912')['items'])->toBe([]);
    $buyer->syncRoles(['member']);
    expect(fn () => $action->savePhone($buyer->id, $order, '09123456789'))->toThrow(AuthorizationException::class);
    Http::assertNothingSent();
});

it('edits and removes a reseller phone through the private Sales bot', function (): void {
    $buyer = rslUser();
    $order = rslOrder($buyer);
    $action = app(ManageResellerServiceLabels::class);
    $action->save($buyer->id, $order, 'محمد اسدی');
    $bot = rslBot($buyer, 977910);
    $key = TelegramBotContext::current()->cacheKey('telegram:subs:customer_phone:'.$buyer->id);

    $bot->hearCallbackQueryData("sales:subs:phone:edit:{$order}:0")->reply()
        ->assertCalled('editMessageText');
    expect(Cache::has($key))->toBeTrue();
    $bot->hearText('۰۹۱۲۳۴۵۶۷۸۹')->reply()->assertCalled('sendMessage');
    expect(Cache::has($key))->toBeFalse()
        ->and($action->phone($buyer->id, $order))->toBe('+989123456789')
        ->and($action->get($buyer->id, $order))->toBe('محمد اسدی');

    $bot->hearCallbackQueryData("sales:subs:phone:remove:{$order}:0")->reply()
        ->assertCalled('editMessageText');
    expect($action->phone($buyer->id, $order))->toBe('+989123456789');
    $bot->hearCallbackQueryData("sales:subs:phone:clear:{$order}:0")->reply()
        ->assertCalled('editMessageText');
    expect($action->phone($buyer->id, $order))->toBeNull()
        ->and($action->get($buyer->id, $order))->toBe('محمد اسدی');
    Http::assertNothingSent();
});

it('isolates reseller reports and counts verified named services without using phones', function (): void {
    $buyer = rslUser();
    $other = rslUser();
    $first = rslOrder($buyer);
    $second = rslOrder($buyer);
    $unlinked = rslOrder($buyer, false);
    $foreign = rslOrder($other);
    $labels = app(ManageResellerServiceLabels::class);
    $labels->save($buyer->id, $first, 'محمد');
    $labels->savePhone($buyer->id, $first, '09123456789');
    $labels->save($buyer->id, $second, 'علی');
    $labels->savePhone($other->id, $foreign, '09123456789');
    $reports = app(ReadResellerSalesReport::class);
    $data = $reports->handle($buyer->id, 30);
    expect($data['services'])->toBe(2)
        ->and($data['namedServices'])->toBe(2)
        ->and($data['pending'])->toBe(1)
        ->and($data['transactions'])->toBe(0)
        ->and($data['revenueRials'])->toBe(0)
        ->and($reports->handle($other->id, 7)['services'])->toBe(1)
        ->and($unlinked)->toBeGreaterThan(0);
    expect(fn () => $reports->handle($buyer->id, 365))->toThrow(ValidationException::class);
    $buyer->syncRoles(['member']);
    expect(fn () => $reports->handle($buyer->id, 7))->toThrow(AuthorizationException::class);
    Http::assertNothingSent();
});

it('makes the Sales report visible only to resellers and provides 7/30 day navigation', function (): void {
    $buyer = rslUser();
    $bot = rslBot($buyer, 977920);
    $bot->hearCallbackQueryData('sales:report:30')->reply()
        ->assertRaw(static function (Request $request): bool {
            $data = FakeNutgram::getActualData($request);

            return str_contains(rslRichHtml($request), 'گزارش‌ها')
                && str_contains(rslRichHtml($request), 'مجموع خرید و تمدید از دناگیت')
                && str_contains(rslRichHtml($request), '<summary>🛒 جزئیات فروش</summary>')
                && str_contains(json_encode($data['reply_markup'], JSON_THROW_ON_ERROR), 'sales:report:7')
                && substr_count(json_encode($data['reply_markup'], JSON_THROW_ON_ERROR), 'sales:report:30') === 1
                && ! str_contains(json_encode($data['reply_markup'], JSON_THROW_ON_ERROR), 'تازه‌سازی')
                && ! str_contains(json_encode($data['reply_markup'], JSON_THROW_ON_ERROR), 'sales:report:simple:30')
                && ! str_contains(rslRichHtml($request), 'شماره موبایل');
        }, index: 1);
    $bot->hearCallbackQueryData('sales:report:simple:0')->reply()->assertRaw(static function (Request $request): bool {
        return str_contains((string) (FakeNutgram::getActualData($request)['text'] ?? ''), 'از ابتدا');
    }, index: 1);

    $bot->hearCallbackQueryData('sales:report:simple:7')->reply()->assertRaw(static function (Request $request): bool {
        $data = FakeNutgram::getActualData($request);

        return ! isset($data['rich_message'])
            && str_contains((string) ($data['text'] ?? ''), 'گزارش‌ها · 7 روز اخیر');
    }, index: 1);
    $buyer->syncRoles(['member']);
    $bot->hearCallbackQueryData('sales:report:simple:30')->reply()->assertRaw(static function (Request $request): bool {
        $data = FakeNutgram::getActualData($request);

        return ! isset($data['rich_message'])
            && str_contains((string) ($data['text'] ?? ''), 'فقط برای نمایندگان');
    }, index: 1);
    $bot->hearCallbackQueryData('sales:report:30')->reply()
        ->assertRaw(static function (Request $request): bool {
            $data = FakeNutgram::getActualData($request);

            return str_contains($data['text'], 'فقط برای نمایندگان');
        }, index: 1);
    Http::assertNothingSent();
});

it('keeps reseller list bounded to nine owned entries with stable detail callbacks and no provider calls', function (): void {
    $buyer = rslUser();
    $foreign = rslUser();
    $orders = [];
    for ($i = 0; $i < 19; $i++) {
        $orders[] = rslOrder($buyer);
        rslOrder($foreign);
    }
    $foreignOrder = rslOrder($foreign);
    $labels = app(ManageResellerServiceLabels::class);
    $labels->save($buyer->id, $orders[18], 'مشتری <اول> &');
    $labels->save($foreign->id, $foreignOrder, 'مشتری خارجی');
    $bot = rslBot($buyer, 977945);

    $bot->hearCallbackQueryData('sales:subs:list:0')->reply()
        ->assertRaw(static function (Request $request) use ($orders, $foreignOrder): bool {
            $data = FakeNutgram::getActualData($request);
            $keyboard = json_decode($data['reply_markup'], true, 512, JSON_THROW_ON_ERROR);
            $callbacks = json_encode($keyboard, JSON_THROW_ON_ERROR);
            $html = rslRichHtml($request);
            $rich = is_string($data['rich_message'] ?? null)
                ? json_decode($data['rich_message'], true, 512, JSON_THROW_ON_ERROR)
                : ($data['rich_message'] ?? []);

            return ($rich['is_rtl'] ?? false) === true
                && str_contains($html, '<table bordered striped compact>')
                && str_contains($html, '1. مشتری &lt;اول&gt; &amp;')
                && ! str_contains($html, 'مشتری <اول> &')
                && substr_count($html, 'فعال ثبت‌شده') === 9
                && substr_count($html, 'پلن نمایندگی<br>') === 9
                && str_contains($html, 'کل سرویس‌ها: <b>19</b>')
                && str_contains($html, 'وضعیت‌های این فهرست از سوابق داخلی‌اند')
                && ($keyboard['inline_keyboard'][0][0]['callback_data'] ?? null) === 'sales:subs:search:start'
                && ($keyboard['inline_keyboard'][0][1]['callback_data'] ?? null) === 'sales:health:0'
                && ($keyboard['inline_keyboard'][1][0]['text'] ?? null) === '1. مشتری <اول> &'
                && ($keyboard['inline_keyboard'][1][0]['callback_data'] ?? null) === "sales:subs:view:{$orders[18]}:0"
                && ($keyboard['inline_keyboard'][5][0]['callback_data'] ?? null) === "sales:subs:view:{$orders[10]}:0"
                && count($keyboard['inline_keyboard'][5]) === 1
                && substr_count($callbacks, 'sales:subs:view:') === 9
                && str_contains($callbacks, "sales:subs:list:{$orders[10]}")
                && ! str_contains($callbacks, 'sales:subs:list:0')
                && str_contains($callbacks, 'sales:buy')
                && ! str_contains($callbacks, 'menu:plan-catalog')
                && str_contains($callbacks, 'sales:checkout:orders')
                && ! str_contains($callbacks, "sales:subs:view:{$foreignOrder}:0")
                && ! str_contains($callbacks, 'sales:subs:link:')
                && ! str_contains($html, 'مشتری خارجی');
        }, index: 1);

    $bot->hearCallbackQueryData('sales:subs:list:'.$orders[10])->reply()
        ->assertRaw(static function (Request $request) use ($orders): bool {
            $data = FakeNutgram::getActualData($request);
            $keyboard = json_decode($data['reply_markup'], true, 512, JSON_THROW_ON_ERROR);
            $callbacks = json_encode($keyboard, JSON_THROW_ON_ERROR);

            return substr_count(rslRichHtml($request), 'فعال ثبت‌شده') === 9
                && ($keyboard['inline_keyboard'][1][0]['callback_data'] ?? null) === "sales:subs:view:{$orders[9]}:{$orders[10]}"
                && str_contains($callbacks, 'sales:subs:list:0')
                && str_contains($callbacks, "sales:subs:list:{$orders[1]}");
        }, index: 1);

    $bot->hearCallbackQueryData('sales:subs:list:'.$orders[1])->reply()
        ->assertRaw(static function (Request $request) use ($orders): bool {
            $data = FakeNutgram::getActualData($request);
            $keyboard = json_decode($data['reply_markup'], true, 512, JSON_THROW_ON_ERROR);
            $callbacks = json_encode($keyboard, JSON_THROW_ON_ERROR);

            return substr_count(rslRichHtml($request), 'فعال ثبت‌شده') === 1
                && ($keyboard['inline_keyboard'][1][0]['callback_data'] ?? null) === "sales:subs:view:{$orders[0]}:{$orders[1]}"
                && str_contains($callbacks, "sales:subs:list:{$orders[10]}");
        }, index: 1);

    $bot->hearCallbackQueryData('sales:subs:list:'.$orders[10])->reply()
        ->assertRaw(static fn (Request $request): bool => substr_count(rslRichHtml($request), 'فعال ثبت‌شده') === 9, index: 1);
    $bot->hearCallbackQueryData('sales:subs:list:0')->reply()
        ->assertRaw(static fn (Request $request): bool => str_contains(rslRichHtml($request), 'مشتری &lt;اول&gt; &amp;'), index: 1);

    $bot->hearCallbackQueryData('sales:subs:list:'.$orders[0])->reply()
        ->assertRaw(static function (Request $request): bool {
            $data = FakeNutgram::getActualData($request);

            return str_contains(rslRichHtml($request), 'مورد دیگری در این صفحه وجود ندارد')
                && str_contains(json_encode($data['reply_markup'], JSON_THROW_ON_ERROR), 'sales:subs:list:');
        }, index: 1);
    Http::assertNothingSent();
});

it('falls back to the same owned reseller service rows and actions when Rich transport fails', function (): void {
    $buyer = rslUser();
    $order = rslOrder($buyer);
    app(ManageResellerServiceLabels::class)->save($buyer->id, $order, 'علی & <دوست>');
    $bot = rslBot($buyer, 977947);

    $bot->hearCallbackQueryData('sales:subs:list:0')
        ->willReceive(true)
        ->willReceive([], false)
        ->reply()
        ->assertCalled('answerCallbackQuery', 1)
        ->assertCalled('editMessageText', 2)
        ->assertRaw(static function (Request $request) use ($order): bool {
            $data = FakeNutgram::getActualData($request);
            $keyboard = json_decode($data['reply_markup'], true, 512, JSON_THROW_ON_ERROR);
            $text = (string) ($data['text'] ?? '');

            return ($data['parse_mode'] ?? null) === 'HTML'
                && ! isset($data['rich_message'])
                && str_contains($text, 'علی &amp; &lt;دوست&gt;')
                && str_contains($text, 'پلن نمایندگی · 10 گیگ · 30 روز')
                && str_contains($text, 'فعال ثبت‌شده')
                && ($keyboard['inline_keyboard'][0][0]['callback_data'] ?? null) === 'sales:subs:search:start'
                && ($keyboard['inline_keyboard'][0][1]['callback_data'] ?? null) === 'sales:health:0'
                && ($keyboard['inline_keyboard'][1][0]['text'] ?? null) === '1. علی & <دوست>'
                && ($keyboard['inline_keyboard'][1][0]['callback_data'] ?? null) === "sales:subs:view:{$order}:0"
                && str_contains(json_encode($keyboard, JSON_THROW_ON_ERROR), 'sales:checkout:orders');
        }, index: 2);
    Http::assertNothingSent();
});

it('renders ordinary member services as Rich while retaining every native detail action', function (): void {
    $member = rslUser(false);
    $orders = [];
    for ($i = 0; $i < 10; $i++) {
        $orders[] = rslOrder($member);
    }
    $bot = rslBot($member, 977946);

    $bot->hearCallbackQueryData('sales:subs:list:0')->reply()
        ->assertRaw(static function (Request $request) use ($orders): bool {
            $data = FakeNutgram::getActualData($request);
            $keyboard = json_decode($data['reply_markup'], true, 512, JSON_THROW_ON_ERROR);
            $html = rslRichHtml($request);

            return str_contains($html, '<h4>📋 سرویس‌های من</h4>')
                && str_contains($html, '<b>1. پلن نمایندگی</b>')
                && str_contains($html, 'وضعیت ثبت‌شده:')
                && ! str_contains($html, '👥 سرویس‌های مشتریان')
                && substr_count($html, 'وضعیت ثبت‌شده:') === 9
                && ($keyboard['inline_keyboard'][0][0]['callback_data'] ?? null) === "sales:subs:view:{$orders[9]}:0"
                && ($keyboard['inline_keyboard'][8][0]['callback_data'] ?? null) === "sales:subs:view:{$orders[1]}:0"
                && ($keyboard['inline_keyboard'][9][0]['callback_data'] ?? null) === "sales:subs:list:{$orders[1]}"
                && ! str_contains(json_encode($keyboard, JSON_THROW_ON_ERROR), 'sales:subs:search:start')
                && ! str_contains(json_encode($keyboard, JSON_THROW_ON_ERROR), 'sales:health:');
        }, index: 1);
    $bot->hearCallbackQueryData('sales:subs:list:'.$orders[1])->reply()
        ->assertRaw(static function (Request $request) use ($orders): bool {
            $data = FakeNutgram::getActualData($request);
            $keyboard = json_decode($data['reply_markup'], true, 512, JSON_THROW_ON_ERROR);

            return substr_count(rslRichHtml($request), 'وضعیت ثبت‌شده:') === 1
                && ($keyboard['inline_keyboard'][0][0]['callback_data'] ?? null) === "sales:subs:view:{$orders[0]}:{$orders[1]}"
                && ! str_contains(json_encode($keyboard, JSON_THROW_ON_ERROR), 'sales:subs:list:');
        }, index: 1);
    Http::assertNothingSent();
});

it('dispatches specialized Sales callbacks exactly once through the real Nutgram router', function (): void {
    $buyer = rslUser();
    $bot = rslBot($buyer, 977912);

    foreach ([
        'sales:help:simple:builder',
        'sales:health:simple:0',
        'sales:report:simple:7',
        'sales:catalog:preview:simple:999999:1',
        'builder:quote:simple:999999:10:30:1',
        'sales:subs:renew:simple:999999:0',
        'sales:subs:renew:checkout:999999:0',
    ] as $callback) {
        $bot->hearCallbackQueryData($callback)->reply()
            ->assertCalled('editMessageText', 1);
    }

    expect(DB::table('sales_orders')->count())->toBe(0);
    Http::assertNothingSent();
});
