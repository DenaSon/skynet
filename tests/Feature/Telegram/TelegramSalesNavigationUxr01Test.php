<?php

declare(strict_types=1);

use App\Interfaces\Telegram\Processing\TelegramBotContext;
use App\Interfaces\Telegram\Support\PendingBuilderSelection;
use App\Interfaces\Telegram\Support\ReplyMenuLabels;
use App\Interfaces\Telegram\Support\ReplyMenuRenderer;
use App\Interfaces\Telegram\Support\SalesNativeMenu;
use App\Modules\Identity\Infrastructure\Models\TelegramAccount;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Referral\Application\GetReferralInvite;
use App\Settings\SalesWelcomeSettings;
use GuzzleHttp\Psr7\Request;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ButtonStyle;
use SergiX44\Nutgram\Telegram\Properties\ChatType;
use SergiX44\Nutgram\Telegram\Types\Chat\Chat;
use SergiX44\Nutgram\Telegram\Types\User\User as TelegramUser;
use SergiX44\Nutgram\Testing\FakeNutgram;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('telegram.public_signup_enabled', false);
    config()->set('telegram.sales.bot_username', 'DenaGateSalesBot');
    config()->set('telegram.sales.support_username', null);
    Role::findOrCreate('reseller', 'web');
    Http::preventStrayRequests();
    Http::fake();
    $route = new Route('POST', 'api/telegram/sales/webhook', static fn (): null => null);
    $route->defaults('bot_key', 'sales');
    $route->bind(request());
    request()->setRouteResolver(static fn (): Route => $route);
});

function uxr01Bot(User $user): Nutgram
{
    TelegramAccount::query()->create(['telegram_user_id' => 975001, 'user_id' => $user->id]);
    $bot = Nutgram::fake();
    require base_path('app/Interfaces/Telegram/routes/sales.php');
    $bot->setCommonUser(TelegramUser::make(975001, false, 'Buyer'));
    $bot->setCommonChat(Chat::make(975001, ChatType::PRIVATE));

    return $bot;
}

/** @return array<string, mixed> */
function uxr01Payload(Request $request): array
{
    $data = FakeNutgram::getActualData($request);
    if (is_string($data['reply_markup'] ?? null)) {
        $data['reply_markup'] = json_decode($data['reply_markup'], true, flags: JSON_THROW_ON_ERROR);
    }

    return $data;
}

/** Decode the actual Rich HTML instead of treating a Rich payload as plain text. */
function uxr01RichHtml(Request $request): string
{
    $data = uxr01Payload($request);
    $rich = is_string($data['rich_message'] ?? null)
        ? json_decode($data['rich_message'], true, 512, JSON_THROW_ON_ERROR)
        : ($data['rich_message'] ?? []);

    return (string) ($rich['html'] ?? '');
}

it('shows persistent Sales keyboard on start while accepting old button labels', function (): void {
    $user = User::factory()->create(['name' => '<Buyer> & "Name"']);
    $bot = uxr01Bot($user);
    $keyboard = app(ReplyMenuRenderer::class)->salesKeyboard();
    expect($keyboard->is_persistent)->toBeTrue()
        ->and($keyboard->resize_keyboard)->toBeTrue()
        ->and($keyboard->one_time_keyboard)->toBeFalse()
        ->and(array_map(static fn (array $row): array => array_column($row, 'text'), $keyboard->keyboard))
        ->toBe([
            [ReplyMenuLabels::SALES_BUY, ReplyMenuLabels::SALES_SUBSCRIPTIONS],
            [ReplyMenuLabels::SALES_SUPPORT],
        ]);

    expect($keyboard->keyboard[0][0]->style)->toBe(ButtonStyle::SUCCESS)
        ->and($keyboard->keyboard[0][1]->style)->toBe(ButtonStyle::PRIMARY)
        ->and($keyboard->keyboard[1][0]->style)->toBeNull();

    $encoded = json_decode(json_encode($keyboard, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
    expect($encoded['keyboard'][0][0]['style'])->toBe('success')
        ->and($encoded['keyboard'][0][1]['style'])->toBe('primary');

    $bot->hearText('/start')->reply()
        ->assertCalled('sendRichMessage', 1)
        ->assertCalled('sendMessage', 0)
        ->assertRaw(static function (Request $request): bool {
            $body = uxr01Payload($request);
            $rich = is_string($body['rich_message'] ?? null)
                ? json_decode($body['rich_message'], true, flags: JSON_THROW_ON_ERROR)
                : ($body['rich_message'] ?? []);
            $html = (string) ($rich['html'] ?? '');

            return ($body['reply_markup']['is_persistent'] ?? false) === true
                && ($body['reply_markup']['keyboard'][0][0]['text'] ?? null) === ReplyMenuLabels::SALES_BUY
                && ($body['reply_markup']['keyboard'][1][0]['text'] ?? null) === ReplyMenuLabels::SALES_WALLET
                && str_contains($html, '&lt;Buyer&gt; &amp; &quot;Name&quot;')
                && str_contains($html, 'type="callback_data"')
                && str_contains($html, 'data="sales:buy"')
                && str_contains($html, 'data="sales:wallet"')
                && str_contains($html, 'data="sales:subs:list:0"')
                && str_contains($html, 'data="sales:support"')
                && ! str_contains($html, 'منوی دناگیت آماده است')
                && ! array_key_exists('inline_keyboard', $body['reply_markup']);
        }, index: 0);
    $bot->hearText(ReplyMenuLabels::SALES_ACCOUNT)->reply()->assertRaw(static function (Request $request): bool {
        $body = uxr01Payload($request);

        return str_contains(uxr01RichHtml($request), '&lt;Buyer&gt; &amp; &quot;Name&quot;')
            && ! str_contains(uxr01RichHtml($request), '<Buyer>');
    });
    Http::assertNothingSent();
});

it('routes every primary destination ahead of pending input and retires only Sales drafts', function (): void {
    $user = User::factory()->create();
    $bot = uxr01Bot($user);
    $builder = app(PendingBuilderSelection::class);
    $salesReceipt = TelegramBotContext::current()->cacheKey('telegram:payphoto:'.$user->id);
    $adminBuilder = 'telegram:builder:selection:'.$user->id;
    $adminReceipt = 'telegram:payphoto:'.$user->id;
    Cache::put($adminBuilder, ['plan_id' => 9, 'page' => 1], 600);
    Cache::put($adminReceipt, 9, 600);

    foreach ([ReplyMenuLabels::SALES_BUY, ReplyMenuLabels::SALES_SUBSCRIPTIONS,
        ReplyMenuLabels::SALES_ACCOUNT, ReplyMenuLabels::SALES_SUPPORT,
        ReplyMenuLabels::HOME, '/cancel'] as $label) {
        $builder->remember($user->id, 123, 1);
        Cache::put($salesReceipt, 123, 600);
        foreach (['telegram:subs:customer_label:', 'telegram:subs:customer_phone:', 'telegram:subs:customer_search:', 'telegram:sales:customer_name:', 'telegram:sales:checkout_phone:'] as $prefix) {
            Cache::put(TelegramBotContext::current()->cacheKey($prefix.$user->id), ['pending' => true], 600);
        }
        $reply = $bot->hearText($label)->reply();
        if (in_array($label, [ReplyMenuLabels::SALES_ACCOUNT, ReplyMenuLabels::SALES_SUPPORT], true)) {
            $reply->assertCalled('sendRichMessage')->assertCalled('sendMessage', 0);
        } elseif (in_array($label, [ReplyMenuLabels::HOME, '/cancel'], true)) {
            $reply->assertCalled('sendRichMessage', 1)->assertCalled('sendMessage', 0);
        } else {
            $reply->assertCalled('sendMessage', 1);
        }
        expect($builder->peek($user->id))->toBeNull()
            ->and(Cache::has($salesReceipt))->toBeFalse()
            ->and(Cache::get($adminReceipt))->toBe(9)
            ->and(Cache::get($adminBuilder))->toBe(['plan_id' => 9, 'page' => 1]);
        foreach (['telegram:subs:customer_label:', 'telegram:subs:customer_phone:', 'telegram:subs:customer_search:', 'telegram:sales:customer_name:', 'telegram:sales:checkout_phone:'] as $prefix) {
            expect(Cache::has(TelegramBotContext::current()->cacheKey($prefix.$user->id)))->toBeFalse();
        }
    }
    expect(DB::table('sales_orders')->count())->toBe(0)
        ->and(DB::table('billing_journals')->count())->toBe(0)
        ->and(DB::table('provisioning_operations')->count())->toBe(0);
    Http::assertNothingSent();
});

it('acknowledges private read-only menu callbacks once before rendering and keeps text navigation usable', function (): void {
    $user = User::factory()->create();
    $user->syncRoles(['reseller']);
    $bot = uxr01Bot($user);

    foreach (['sales:home', 'sales:buy', 'sales:wallet', 'sales:subs:list:0', 'sales:subs:view:999:0', 'sales:subs:search:page:0', 'sales:report:30'] as $callback) {
        $bot->hearCallbackQueryData($callback)->reply()
            ->assertCalled('answerCallbackQuery', 1)
            ->assertReply('answerCallbackQuery', index: 0);
    }

    $bot->hearText(ReplyMenuLabels::SALES_WALLET)->reply()
        ->assertCalled('answerCallbackQuery', 0)
        ->assertCalled('sendRichMessage');
    Http::assertNothingSent();
});

it('uses the Sales identity for invitations and retains reseller access only while authorized', function (): void {
    $user = User::factory()->create();
    $user->assignRole('reseller');
    $bot = uxr01Bot($user);
    $invite = app(GetReferralInvite::class)->handle($user->id);
    $url = 'https://t.me/DenaGateSalesBot?start=ref_'.$invite->code;
    $bot->hearCallbackQueryData('sales:invite')->reply()->assertCalled('answerCallbackQuery')
        ->assertRaw(static function (Request $request) use ($url): bool {
            $body = uxr01Payload($request);

            $buttons = $body['reply_markup']['inline_keyboard'];
            $share = $buttons[0][0]['url'] ?? '';
            $query = parse_url($share, PHP_URL_QUERY);
            parse_str(is_string($query) ? $query : '', $params);

            return str_contains(uxr01RichHtml($request), $url)
                && str_contains(uxr01RichHtml($request), '<h4>🎁 دعوت کن، جایزه بگیر!</h4>')
                && str_contains(uxr01RichHtml($request), '<table bordered striped compact>')
                && str_contains(uxr01RichHtml($request), '<td>دوستان دعوت‌شده</td><td><b>۰ نفر</b>')
                && str_contains(uxr01RichHtml($request), '<td>دعوت‌های پاداش‌دار</td><td><b>۰ نفر</b>')
                && str_contains(uxr01RichHtml($request), '<details><summary>📋 چطور جایزه بگیرم؟</summary>')
                && ($buttons[1][0]['copy_text']['text'] ?? null) === $url
                && ($buttons[2][0]['callback_data'] ?? null) === 'sales:home'
                && ! str_contains(json_encode($buttons, JSON_THROW_ON_ERROR), 'sales:account')
                && parse_url($share, PHP_URL_HOST) === 't.me'
                && parse_url($share, PHP_URL_PATH) === '/share/url'
                && ($params['url'] ?? '') === $url
                && ($params['text'] ?? '') === 'با لینک من به DenaGate بپیوند 👇';
        }, index: 1);
    $bot->hearText('/account')->reply()->assertRaw(static fn (Request $request): bool => str_contains(json_encode(uxr01Payload($request), JSON_THROW_ON_ERROR), 'menu:builder'));
    $user->syncRoles(['member']);
    $bot->hearText('/account')->reply()->assertRaw(static fn (Request $request): bool => ! str_contains(json_encode(uxr01Payload($request), JSON_THROW_ON_ERROR), 'menu:builder'));
    $bot->hearCallbackQueryData('menu:builder')->reply()
        ->assertReply('answerCallbackQuery', ['text' => 'دسترسی مجاز نیست.']);
    Http::assertNothingSent();
});

it('keeps account and invite simple views usable with unchanged owner-safe actions', function (): void {
    $buyer = User::factory()->create();
    $buyer->syncRoles(['member']);
    $bot = uxr01Bot($buyer);

    $bot->hearCallbackQueryData('sales:account')->reply()->assertRaw(static function (Request $request): bool {
        $data = uxr01Payload($request);
        $html = uxr01RichHtml($request);
        $rich = is_string($data['rich_message'] ?? null)
            ? json_decode($data['rich_message'], true, 512, JSON_THROW_ON_ERROR)
            : ($data['rich_message'] ?? []);

        return ($rich['is_rtl'] ?? false) === true
            && str_contains($html, '📋 سرویس‌های ثبت‌شده')
            && str_contains($html, '<summary>📊 سوابق مالی حساب</summary>')
            && str_contains($html, '<summary>🪪 اطلاعات عضویت</summary>')
            && ! str_contains(json_encode($data['reply_markup'], JSON_THROW_ON_ERROR), 'sales:account:simple');
    }, index: 1);
    $bot->hearCallbackQueryData('sales:account:simple')->reply()->assertRaw(static function (Request $request): bool {
        $data = uxr01Payload($request);

        return ! isset($data['rich_message'])
            && str_contains((string) ($data['text'] ?? ''), 'خلاصه حساب')
            && str_contains(json_encode($data['reply_markup'], JSON_THROW_ON_ERROR), 'sales:subs:list:0');
    }, index: 1);

    $bot->hearCallbackQueryData('sales:invite')->reply()->assertRaw(static function (Request $request): bool {
        $data = uxr01Payload($request);

        return str_contains(uxr01RichHtml($request), '<summary>📋 چطور جایزه بگیرم؟</summary>')
            && ! str_contains(json_encode($data['reply_markup'], JSON_THROW_ON_ERROR), 'sales:invite:simple')
            && ! str_contains(json_encode($data['reply_markup'], JSON_THROW_ON_ERROR), 'sales:account');
    }, index: 1);
    $bot->hearCallbackQueryData('sales:invite:simple')->reply()->assertRaw(static function (Request $request): bool {
        $data = uxr01Payload($request);

        return ! isset($data['rich_message'])
            && str_contains((string) ($data['text'] ?? ''), 'لینک اختصاصی دعوت')
            && str_contains(json_encode($data['reply_markup'], JSON_THROW_ON_ERROR), 'copy_text')
            && str_starts_with((string) ($data['reply_markup']['inline_keyboard'][0][0]['url'] ?? ''), 'https://t.me/share/url?');
    }, index: 1);
    Http::assertNothingSent();
});

it('opens reward directly from the member home keyboard and old invite labels without leaking reward actions to reseller home', function (): void {
    $user = User::factory()->create();
    $user->syncRoles(['member']);
    $bot = uxr01Bot($user);
    $bot->hearText('/start')->reply()->assertRaw(static function (Request $request): bool {
        $payload = uxr01Payload($request);
        $rows = $payload['reply_markup']['keyboard'] ?? [];
        $html = uxr01RichHtml($request);

        return ($rows[1][1]['text'] ?? null) === ReplyMenuLabels::SALES_REWARD
            && str_contains($html, 'data="sales:invite"')
            && str_contains($html, '🎁 دریافت جایزه');
    }, index: 0);

    $bot->hearText(ReplyMenuLabels::SALES_REWARD)->reply()
        ->assertCalled('sendRichMessage')
        ->assertRaw(static fn (Request $request): bool => str_contains(
            uxr01RichHtml($request), '<h4>🎁 دعوت کن، جایزه بگیر!</h4>',
        ), index: 0);

    // Previously issued invite keyboard labels and callbacks remain routable.
    $bot->hearText(ReplyMenuLabels::INVITE)->reply()->assertCalled('sendRichMessage');
    $bot->hearText('👥 دعوت دوستان')->reply()->assertCalled('sendRichMessage');
    $bot->hearCallbackQueryData('sales:invite')->reply()->assertCalled('answerCallbackQuery');

    $user->syncRoles(['reseller']);
    $bot->hearText('/start')->reply()->assertRaw(static function (Request $request): bool {
        $data = uxr01Payload($request);
        $buttons = json_encode($data['reply_markup']['keyboard'], JSON_THROW_ON_ERROR);

        return ! str_contains($buttons, ReplyMenuLabels::SALES_REWARD)
            && ! str_contains(uxr01RichHtml($request), 'data="sales:invite"');
    }, index: 0);
    // Old referral links remain owner-scoped and safe even for a reseller.
    $bot->hearCallbackQueryData('sales:invite')->reply()->assertRaw(static function (Request $request): bool {
        $html = uxr01RichHtml($request);

        return str_contains($html, 'برای این نوع حساب')
            && ! str_contains($html, 'با معرفی موفق ۷ دوست');
    }, index: 1);
    Http::assertNothingSent();
});

it('renders customer referral prizes in toman without changing configured rial rewards', function (): void {
    config()->set('referral.rewards_enabled', true);
    config()->set('referral.reward_tomans', 30000);
    config()->set('referral.max_rewards_per_referrer', 7);
    config()->set('referral.rewards_start_at', '2026-01-01T00:00:00Z');
    $user = User::factory()->create();
    $user->syncRoles(['member']);
    $bot = uxr01Bot($user);

    $bot->hearCallbackQueryData('sales:invite')->reply()->assertRaw(static function (Request $request): bool {
        $html = uxr01RichHtml($request);

        return str_contains($html, 'هدیه هر دعوت موفق')
            && str_contains($html, '۳۰٬۰۰۰ تومان')
            && str_contains($html, '۲۱۰٬۰۰۰ تومان')
            && str_contains($html, 'مجموع پاداش')
            && ! str_contains($html, '۳۰٬۰۰۰ ریال')
            && ! str_contains($html, '۲۱۰٬۰۰۰ ریال');
    }, index: 1);
    $bot->hearCallbackQueryData('sales:invite:simple')->reply()->assertRaw(static function (Request $request): bool {
        $message = (string) (uxr01Payload($request)['text'] ?? '');

        return str_contains($message, '۳۰٬۰۰۰ تومان')
            && str_contains($message, '۲۱۰٬۰۰۰ تومان');
    }, index: 1);
    expect(config('referral.reward_tomans'))->toBe(30000);
    Http::assertNothingSent();
});

it('renders Yalda progress and the no-purchase prize in both invite views only during the promotion', function (): void {
    config()->set('referral.yalda_start_at', '2026-12-21T12:00:00Z');
    $this->travelTo(now()->setDate(2026, 12, 21)->setTime(12, 0));
    $user = User::factory()->create();
    $user->syncRoles(['member']);
    $bot = uxr01Bot($user);
    $bot->hearCallbackQueryData('sales:invite')->reply()->assertRaw(static function (Request $request): bool {
        $html = uxr01RichHtml($request);

        return str_contains($html, 'دعوت یلدایی') && str_contains($html, '۰ از ۵ نفر')
            && str_contains($html, '۱۰۰ هزار تومان') && str_contains($html, 'خرید لازم نیست')
            && ! str_contains($html, 'هدیه هر دعوت موفق');
    }, index: 1);
    $bot->hearCallbackQueryData('sales:invite:simple')->reply()->assertRaw(static function (Request $request): bool {
        $message = (string) (uxr01Payload($request)['text'] ?? '');

        return str_contains($message, '۰ از ۵ نفر') && str_contains($message, 'خرید لازم نیست');
    }, index: 1);
    $this->travel(48)->hours();
    $bot->hearCallbackQueryData('sales:invite')->reply()->assertRaw(static function (Request $request): bool {
        return ! str_contains(uxr01RichHtml($request), 'دعوت یلدایی');
    }, index: 1);
});

it('describes existing wallet and bank checkout options in Rich and plain help without payment side effects', function (): void {
    $member = User::factory()->create();
    $member->syncRoles(['member']);
    $bot = uxr01Bot($member);

    $bot->hearCallbackQueryData('sales:help:apps')->reply()->assertRaw(static function (Request $request): bool {
        return str_contains(uxr01RichHtml($request), 'در صورت موجودی کافی با اعتبار حساب پرداخت کنید');
    }, index: 1);
    $bot->hearCallbackQueryData('sales:help:purchase')->reply()->assertRaw(static function (Request $request): bool {
        $html = uxr01RichHtml($request);
        $buy = collect(uxr01Payload($request)['reply_markup']['inline_keyboard'])->flatten(1)->firstWhere('callback_data', 'sales:buy');

        return ($buy['text'] ?? null) === '🟢 خرید سرویس'
            && ($buy['style'] ?? null) === 'success'
            && str_contains($html, 'پرداخت از اعتبار')
            && str_contains($html, 'ارسال رسید پرداخت')
            && str_contains($html, 'سوابق خرید');
    }, index: 1);
    $bot->hearCallbackQueryData('sales:help:simple:purchase')->reply()->assertRaw(static function (Request $request): bool {
        $body = uxr01Payload($request);

        $buy = collect($body['reply_markup']['inline_keyboard'])->flatten(1)->firstWhere('callback_data', 'sales:buy');

        return ($buy['text'] ?? null) === '🟢 خرید سرویس'
            && ($buy['style'] ?? null) === 'success'
            && ! isset($body['rich_message'])
            && str_contains((string) ($body['text'] ?? ''), 'پرداخت از اعتبار')
            && str_contains((string) ($body['text'] ?? ''), 'ارسال رسید پرداخت');
    }, index: 1);
    expect(DB::table('sales_orders')->count())->toBe(0)
        ->and(DB::table('billing_journals')->count())->toBe(0);
    Http::assertNothingSent();
});

it('does not invent a referral share destination when Sales username is not valid', function (): void {
    $bot = uxr01Bot(User::factory()->create());
    foreach (['', '@bad-bot', 'https://t.me/fake', '12345', '<script>'] as $username) {
        config()->set('telegram.sales.bot_username', $username);
        $bot->hearCallbackQueryData('sales:invite')->reply()->assertRaw(
            static function (Request $request): bool {
                $data = uxr01Payload($request);
                $markup = json_encode($data['reply_markup'], JSON_THROW_ON_ERROR);

                return str_contains($data['text'], 'لینک دعوت فعلاً در دسترس نیست')
                    && ! str_contains($markup, 'share/url')
                    && ! str_contains($markup, 'copy_text');
            }, index: 1,
        );
    }
    expect(DB::table('referrals')->count())->toBe(0);
    Http::assertNothingSent();
});

it('places My Credit on the second row for ordinary Sales members and accepts stale wallet labels', function (): void {
    $user = User::factory()->create();
    $user->assignRole('member');
    $bot = uxr01Bot($user);

    $bot->hearText('/start')->reply()->assertRaw(static function (Request $request): bool {
        $data = uxr01Payload($request);
        $rows = $data['reply_markup']['keyboard'] ?? [];

        return ($data['reply_markup']['is_persistent'] ?? false) === true
            && ($rows[0][0]['text'] ?? null) === ReplyMenuLabels::SALES_BUY
            && ($rows[0][1]['text'] ?? null) === ReplyMenuLabels::SALES_SUBSCRIPTIONS
            && ($rows[1][0]['text'] ?? null) === ReplyMenuLabels::SALES_WALLET
            && ($rows[1][1]['text'] ?? null) === ReplyMenuLabels::SALES_REWARD
            && ($rows[2][0]['text'] ?? null) === ReplyMenuLabels::SALES_SUPPORT
            && ($rows[2][1]['text'] ?? null) === ReplyMenuLabels::SALES_PANEL_REQUEST
            && ! str_contains(json_encode($rows, JSON_THROW_ON_ERROR), ReplyMenuLabels::SALES_ACCOUNT)
            && ! str_contains(json_encode($rows, JSON_THROW_ON_ERROR), ReplyMenuLabels::SALES_TUTORIAL);
    }, index: 0)->assertRaw(static function (Request $request): bool {
        $html = uxr01RichHtml($request);

        return str_contains($html, 'data="sales:wallet"')
            && str_contains($html, 'data="sales:invite"')
            && str_contains($html, '🎁 دریافت جایزه')
            && str_contains($html, 'data="sales:buy"');
    }, index: 0);

    $bot->hearText(ReplyMenuLabels::SALES_WALLET)->reply()->assertRaw(static function (Request $request): bool {
        $data = uxr01Payload($request);

        return str_contains(uxr01RichHtml($request), '<h4>💰 اعتبار من</h4>')
            && str_contains(uxr01RichHtml($request), 'اعتبار قابل استفاده: <b>۰ تومان</b>')
            && ! str_contains(json_encode($data['reply_markup'], JSON_THROW_ON_ERROR), 'sales:wallet:simple');
    });
    $bot->hearText('💰 کیف پول')->reply()->assertCalled('sendRichMessage');
    $bot->hearCallbackQueryData('sales:wallet:simple')->reply()->assertRaw(static function (Request $request): bool {
        $data = uxr01Payload($request);

        return ! isset($data['rich_message'])
            && str_contains((string) ($data['text'] ?? ''), 'اعتبار قابل استفاده: <b>۰ تومان</b>');
    }, index: 1);
    $bot->hearText(ReplyMenuLabels::WALLET)->reply()->assertCalled('sendRichMessage');

    $bot->hearCallbackQueryData('sales:account')->reply()->assertRaw(static function (Request $request): bool {
        $keyboard = uxr01Payload($request)['reply_markup']['inline_keyboard'] ?? [];

        return ($keyboard[2][0]['text'] ?? null) === ReplyMenuLabels::SALES_WALLET
            && ($keyboard[2][0]['callback_data'] ?? null) === 'sales:wallet'
            && ! str_contains(json_encode($keyboard, JSON_THROW_ON_ERROR), 'sales:invite');
    }, index: 1);

    expect(DB::table('billing_topups')->count())->toBe(0)
        ->and(DB::table('billing_postings')->count())->toBe(0);
    Http::assertNothingSent();
});

it('shows an ordinary active member their own zero wallet balance without a top-up write', function (): void {
    $user = User::factory()->create();
    $user->assignRole('member');
    $bot = uxr01Bot($user);

    $bot->hearText('/account')->reply()->assertRaw(static function (Request $request): bool {
        $data = uxr01Payload($request);
        $buttons = json_encode($data['reply_markup'], JSON_THROW_ON_ERROR);

        return str_contains(uxr01RichHtml($request), 'اعتبار من: <b>۰ تومان</b>')
            && str_contains($buttons, 'sales:wallet')
            && ! str_contains($buttons, 'menu:builder');
    });
    $bot->hearCallbackQueryData('sales:wallet')->reply()->assertRaw(static function (Request $request): bool {
        $data = uxr01Payload($request);

        return str_contains(uxr01RichHtml($request), '<h4>💰 اعتبار من</h4>')
            && str_contains(uxr01RichHtml($request), 'اعتبار قابل استفاده: <b>۰ تومان</b>')
            && ! str_contains(json_encode($data['reply_markup'], JSON_THROW_ON_ERROR), 'sales:account');
    }, index: 1);

    expect(DB::table('billing_wallets')->where('user_id', $user->id)->count())->toBe(1)
        ->and(DB::table('billing_topups')->count())->toBe(0)
        ->and(DB::table('billing_postings')->count())->toBe(0);
    Http::assertNothingSent();
});

it('offers a real configured Telegram contact and short guides with working back navigation', function (): void {
    $user = User::factory()->create();
    $bot = uxr01Bot($user);
    config()->set('telegram.sales.support_username', '@DenaGateOperator');
    $bot->hearText(ReplyMenuLabels::SALES_SUPPORT)->reply()->assertRaw(static function (Request $request): bool {
        $body = uxr01Payload($request);

        $buttons = array_merge(...$body['reply_markup']['inline_keyboard']);

        $labels = array_column($buttons, 'text');

        return str_contains(uxr01RichHtml($request), 'ارتباط با پشتیبان')
            && in_array('https://t.me/DenaGateOperator', array_column($buttons, 'url'), true)
            && array_search('📋 سرویس‌های من', $labels, true) === array_search('💬 ارتباط با پشتیبان', $labels, true) + 1
            && ! str_contains(json_encode($buttons, JSON_THROW_ON_ERROR), 'sales:help:simple:');
    });
    foreach (['apps', 'android', 'ios', 'windows', 'macos', 'purchase', 'troubleshoot'] as $page) {
        $bot->hearCallbackQueryData('sales:help:'.$page)->reply()
            ->assertCalled('answerCallbackQuery')->assertCalled('editMessageText')->assertCalled('sendMessage', 0)
            ->assertRaw(static function (Request $request) use ($page): bool {
                $data = uxr01Payload($request);
                $rich = is_string($data['rich_message'] ?? null)
                    ? json_decode($data['rich_message'], true, 512, JSON_THROW_ON_ERROR)
                    : ($data['rich_message'] ?? []);

                $buttons = array_merge(...$data['reply_markup']['inline_keyboard']);
                $labels = array_column($buttons, 'text');
                $operator = array_search('💬 ارتباط با پشتیبان', $labels, true);
                $services = array_search('📋 سرویس‌های من', $labels, true);
                $hasServiceShortcut = in_array($page, ['android', 'ios', 'windows', 'macos', 'troubleshoot'], true);

                return ($rich['is_rtl'] ?? false) === true
                    && str_contains(uxr01RichHtml($request), '<details>')
                    && ! str_contains(json_encode($data['reply_markup'], JSON_THROW_ON_ERROR), 'sales:help:simple:')
                    && $operator !== false
                    && ($hasServiceShortcut ? $services === $operator + 1 : $services === false);
            }, index: 1);
    }
    // Old combined-desktop callback remains plain and navigates to each OS.
    $bot->hearCallbackQueryData('sales:help:desktop')->reply()
        ->assertRaw(static function (Request $request): bool {
            $data = uxr01Payload($request);
            $encoded = json_encode($data['reply_markup'], JSON_THROW_ON_ERROR);

            return ! isset($data['rich_message'])
                && str_contains($encoded, 'sales:help:windows')
                && str_contains($encoded, 'sales:help:macos');
        }, index: 1);

    foreach ([
        'android' => ['V2Box', 'گوگل‌پلی', 'https://play.google.com/store/apps/details?id=dev.hexasoftware.v2box'],
        'ios' => ['V2Box', 'اپ‌استور', 'https://apps.apple.com/us/app/v2box-v2ray-client/id6446814690'],
        'windows' => ['v2rayN', 'گیت‌هاب', 'https://github.com/2dust/v2rayN/releases/latest'],
        'macos' => ['V2Box', 'اپ‌استور', 'https://apps.apple.com/us/app/v2box-v2ray-client/id6446814690'],
    ] as $page => [$client, $source, $download]) {
        $bot->hearCallbackQueryData('sales:help:'.$page)->reply()->assertRaw(
            static function (Request $request) use ($page, $client, $source, $download): bool {
                $body = uxr01Payload($request);
                $keyboard = $body['reply_markup']['inline_keyboard'];
                $html = uxr01RichHtml($request);
                $encoded = json_encode($keyboard, JSON_THROW_ON_ERROR);

                return str_contains($html, '<summary>📱 مراحل نصب و اتصال</summary>')
                    && str_contains($html, '<b>'.$client.'</b>')
                    && str_contains($html, '<b>لینک اتصال</b>')
                    && str_contains($html, '«تست رایگان»')
                    && str_contains($html, 'اشتراک را به‌روزرسانی کنید')
                    && $keyboard[0][0]['url'] === $download
                    && $keyboard[0][0]['text'] === '⬇️ دانلود '.$client.' از '.$source
                    && ($page === 'android'
                        ? ($keyboard[1][0]['url'] ?? null) === 'https://github.com/2dust/v2rayNG/releases/latest'
                            && str_contains($keyboard[1][0]['text'], 'جایگزین v2rayNG')
                        : ! str_contains($encoded, 'v2rayNG'))
                    && ! str_contains($html, 'Remnawave')
                    && ! str_contains($encoded, 'docs.rw')
                    && str_contains($encoded, 'sales:subs:list:0')
                    && str_contains($encoded, 'sales:help:apps')
                    && str_contains($encoded, 'sales:home')
                    && ! str_contains($encoded, 'sales:help:simple:');
            }, index: 1,
        );

        // A client without Rich Message support must see the same download links and instructions.
        $bot->hearCallbackQueryData('sales:help:simple:'.$page)->reply()->assertRaw(
            static function (Request $request) use ($page, $client, $source, $download): bool {
                $body = uxr01Payload($request);
                $keyboard = $body['reply_markup']['inline_keyboard'];
                $encoded = json_encode($keyboard, JSON_THROW_ON_ERROR);
                $text = (string) ($body['text'] ?? '');

                return ! isset($body['rich_message'])
                    && str_contains($text, '<b>'.$client.'</b>')
                    && str_contains($text, '<b>لینک اتصال</b>')
                    && str_contains($text, '«تست رایگان»')
                    && str_contains($text, 'اشتراک را به‌روزرسانی کنید')
                    && $keyboard[0][0]['url'] === $download
                    && $keyboard[0][0]['text'] === '⬇️ دانلود '.$client.' از '.$source
                    && ($page === 'android'
                        ? ($keyboard[1][0]['url'] ?? null) === 'https://github.com/2dust/v2rayNG/releases/latest'
                        : ! str_contains($encoded, 'v2rayNG'))
                    && str_contains($encoded, 'sales:help:apps')
                    && str_contains($encoded, 'sales:home');
            }, index: 1,
        );
    }
    $bot->hearCallbackQueryData('sales:help:apps')->reply()->assertRaw(static function (Request $request): bool {
        $data = uxr01Payload($request);
        $encoded = json_encode($data['reply_markup']['inline_keyboard'], JSON_THROW_ON_ERROR);
        $html = uxr01RichHtml($request);

        return str_contains($encoded, 'sales:help:windows')
            && str_contains($encoded, 'sales:help:macos')
            && str_contains($html, '<summary>🪟 ویندوز</summary>')
            && str_contains($html, 'V2Box را از گوگل‌پلی دانلود')
            && str_contains($html, 'v2rayNG نیز گزینه جایگزین است')
            && ! str_contains($encoded, 'sales:help:desktop');
    }, index: 1);
    $bot->hearCallbackQueryData('sales:help:simple:apps')->reply()->assertRaw(static function (Request $request): bool {
        $body = uxr01Payload($request);

        return ! isset($body['rich_message'])
            && str_contains((string) ($body['text'] ?? ''), 'اندروید: V2Box')
            && str_contains((string) ($body['text'] ?? ''), 'آیفون / آیپد: V2Box')
            && str_contains(json_encode($body['reply_markup'], JSON_THROW_ON_ERROR), 'sales:help:android');
    }, index: 1);
    $bot->hearCallbackQueryData('sales:support')->reply()->assertRaw(static function (Request $request): bool {
        $body = uxr01Payload($request);
        $buttons = json_encode($body['reply_markup'], JSON_THROW_ON_ERROR);
        $html = uxr01RichHtml($request);

        return str_contains($html, '<h4>💬 پشتیبانی دناگیت</h4>')
            && str_contains($html, '<summary>🔧 مشکل اتصال دارید؟</summary>')
            && str_contains($buttons, 'sales:help:troubleshoot')
            && str_contains($buttons, 'sales:subs:list:0')
            && ! str_contains($buttons, 'sales:help:simple:support');
    }, index: 1);
    $bot->hearCallbackQueryData('sales:support:simple')->reply()->assertRaw(static function (Request $request): bool {
        $body = uxr01Payload($request);
        $buttons = json_encode($body['reply_markup'], JSON_THROW_ON_ERROR);

        return ! isset($body['rich_message'])
            && str_contains((string) ($body['text'] ?? ''), 'پشتیبانی')
            && str_contains($buttons, 'sales:help:apps');
    }, index: 1);
    $bot->hearCallbackQueryData('sales:home')->reply()->assertCalled('editMessageText')->assertCalled('sendMessage', 0);
    Http::assertNothingSent();
});

it('never fabricates an operator link when configuration is missing or invalid', function (): void {
    $bot = uxr01Bot(User::factory()->create());
    foreach ([null, '', 'https://example.test/operator', 'bad name', '<invalid>'] as $username) {
        config()->set('telegram.sales.support_username', $username);
        $bot->hearText('/help')->reply()->assertRaw(static function (Request $request): bool {
            $body = uxr01Payload($request);

            return str_contains(uxr01RichHtml($request), 'ارتباط مستقیم فعلاً در دسترس نیست')
                && ! str_contains(json_encode($body['reply_markup'], JSON_THROW_ON_ERROR), '"url"');
        });
    }
    Http::assertNothingSent();
});

it('gives safe fallback guidance and rechecks private identity on every new destination', function (): void {
    $user = User::factory()->create();
    $bot = uxr01Bot($user);
    $bot->hearText('متن نامرتبط')->reply()->assertReplyText('برای ادامه، یکی از دکمه‌های منو را انتخاب کنید.');
    $bot->hearCallbackQueryData('unknown:callback')->reply()
        ->assertCalled('answerCallbackQuery')->assertCalled('editMessageText');
    $bot->hearCallbackQueryData('sales:help:invalid')->reply()->assertCalled('editMessageText');
    $user->forceFill(['is_active' => false])->save();
    foreach ([ReplyMenuLabels::SALES_ACCOUNT, ReplyMenuLabels::SALES_SUPPORT] as $label) {
        $bot->hearText($label)->reply()->assertReplyText(
            "<b>⛔ حساب غیرفعال</b>\n\nحساب شما غیرفعال است. برای پیگیری با پشتیبانی تماس بگیرید."
        );
    }
    $bot->setCommonChat(Chat::make(-975001, ChatType::GROUP));
    $bot->hearText('/help')->reply()->assertNoReply();
    $bot->hearCallbackQueryData('sales:invite')->reply()->assertNoReply();
    $bot->hearCallbackQueryData('unknown:callback')->reply()->assertNoReply();
    Http::assertNothingSent();
});

it('keeps Home separate from purchase offers for all Sales home entry callbacks', function (): void {
    $bot = uxr01Bot(User::factory()->create());

    foreach (['menu:home', 'sales:home'] as $callback) {
        $bot->hearCallbackQueryData($callback)->reply()
            ->assertCalled('answerCallbackQuery')
            ->assertCalled('editMessageText')
            ->assertCalled('sendMessage', 0)
            ->assertRaw(static function (Request $request): bool {
                $data = uxr01Payload($request);
                $buttons = json_encode($data['reply_markup'], JSON_THROW_ON_ERROR);

                return str_contains($data['text'], '🏠 صفحه اصلی DenaGate')
                    && ! str_contains($data['text'], '🛒 پلن‌های آماده خرید')
                    && str_contains($buttons, 'sales:buy')
                    && str_contains($buttons, 'sales:subs:list:0')
                    && ! str_contains($buttons, 'sales:account')
                    && ! str_contains($buttons, 'sales:help:apps')
                    && str_contains($buttons, 'sales:support');
            }, index: 1);
    }

    $bot->hearCallbackQueryData('sales:buy')->reply()
        ->assertRaw(static function (Request $request): bool {
            $data = uxr01Payload($request);

            return str_contains($data['text'], '🛒 پلن‌های آماده خرید');
        }, index: 1);
    $bot->hearText('/menu')->reply()->assertRaw(
        static fn (Request $request): bool => str_contains(uxr01RichHtml($request), '🏠 صفحه اصلی DenaGate'),
        index: 0,
    );
    Http::assertNothingSent();
});

it('accepts old Sales keyboard labels and the new /buy command with existing authorization', function (): void {
    $bot = uxr01Bot(User::factory()->create());

    $bot->hearText('🛒 خرید سرویس')->reply()->assertRaw(static function (Request $request): bool {
        $body = uxr01Payload($request);

        return str_contains($body['text'], '🛒 پلن‌های آماده خرید');
    });
    $bot->hearText('/buy')->reply()->assertRaw(static function (Request $request): bool {
        $body = uxr01Payload($request);

        return str_contains($body['text'], '🛒 پلن‌های آماده خرید');
    });
    $bot->hearCallbackQueryData('sales:home')->reply()->assertRaw(static function (Request $request): bool {
        $body = uxr01Payload($request);
        $buttons = $body['reply_markup']['inline_keyboard'];

        return $buttons[0][0]['style'] === 'success'
            && $buttons[0][1]['style'] === 'primary'
            && $buttons[0][0]['callback_data'] === 'sales:buy';
    }, index: 1);
    Http::assertNothingSent();
});

it('pairs reseller custom plans with credit and moves reports into settings', function (): void {
    $buyer = User::factory()->create();
    $buyer->syncRoles(['reseller']);
    $bot = uxr01Bot($buyer);
    $bot->hearText('/start')->reply()->assertRaw(static function (Request $request): bool {
        $data = uxr01Payload($request);
        $keyboard = $data['reply_markup']['keyboard'] ?? [];

        return ($data['reply_markup']['is_persistent'] ?? false) === true
            && ($keyboard[0][0]['text'] ?? null) === ReplyMenuLabels::SALES_BUY
            && ($keyboard[0][1]['text'] ?? null) === ReplyMenuLabels::SALES_SUBSCRIPTIONS
            && ($keyboard[1][0]['text'] ?? null) === ReplyMenuLabels::SALES_WALLET
            && ($keyboard[1][1]['text'] ?? null) === ReplyMenuLabels::BUILDER
            && ($keyboard[2][0]['text'] ?? null) === ReplyMenuLabels::SALES_SUPPORT
            && ($keyboard[2][1]['text'] ?? null) === ReplyMenuLabels::SETTINGS
            && ! str_contains(json_encode($keyboard, JSON_THROW_ON_ERROR), ReplyMenuLabels::SALES_ACCOUNT)
            && ! str_contains(json_encode($keyboard, JSON_THROW_ON_ERROR), ReplyMenuLabels::SALES_TUTORIAL);
    }, index: 0);
    $bot->hearText(ReplyMenuLabels::SALES_WALLET)->reply()->assertCalled('sendRichMessage');
    $bot->hearText(ReplyMenuLabels::WALLET)->reply()->assertCalled('sendRichMessage');
    $bot->hearText(ReplyMenuLabels::BUILDER)->reply()->assertCalled('sendMessage');
    $bot->hearText(ReplyMenuLabels::SETTINGS)->reply()->assertCalled('sendRichMessage');
    $bot->hearText(ReplyMenuLabels::SALES_REPORTS)->reply()->assertCalled('sendRichMessage');
    $bot->hearText(ReplyMenuLabels::PREVIOUS_SALES_REPORTS)->reply()->assertCalled('sendRichMessage');

    $bot->hearCallbackQueryData('sales:home')->reply()->assertRaw(static function (Request $request): bool {
        $rows = uxr01Payload($request)['reply_markup']['inline_keyboard'] ?? [];

        return ($rows[1][0]['callback_data'] ?? null) === 'sales:wallet'
            && ($rows[1][1]['callback_data'] ?? null) === 'menu:builder'
            && ($rows[2][0]['callback_data'] ?? null) === 'sales:support'
            && ($rows[2][1]['callback_data'] ?? null) === 'sales:settings'
            && ! str_contains(json_encode($rows, JSON_THROW_ON_ERROR), 'sales:account')
            && ! str_contains(json_encode($rows, JSON_THROW_ON_ERROR), 'sales:help:apps');
    }, index: 1);
});

it('shows member panel setup and reseller builder Rich guides without role escalation', function (): void {
    Role::findOrCreate('member', 'web');
    $member = User::factory()->create();
    $member->syncRoles(['member']);
    $bot = uxr01Bot($member);

    $bot->hearCallbackQueryData('sales:help:apps')->reply()->assertRaw(static function (Request $request): bool {
        $data = uxr01Payload($request);
        $keyboard = json_encode($data['reply_markup'], JSON_THROW_ON_ERROR);

        return str_contains(uxr01RichHtml($request), 'راه‌اندازی پنل فروش')
            && str_contains($keyboard, 'sales:help:panel-setup')
            && ! str_contains($keyboard, 'sales:help:builder');
    }, index: 1);

    $bot->hearCallbackQueryData('sales:help:panel-setup')->reply()->assertRaw(static function (Request $request): bool {
        $html = uxr01RichHtml($request);
        $keyboard = json_encode(uxr01Payload($request)['reply_markup'], JSON_THROW_ON_ERROR);

        return substr_count($html, '<details>') === 4
            && str_contains($html, '۳۵۰٬۰۰۰ تومان')
            && str_contains($html, '۳۵٪')
            && str_contains($html, 'هزینه راه‌اندازی نیست')
            && str_contains($keyboard, 'sales:wallet:topup')
            && str_contains($keyboard, 'sales:panel:request');
    }, index: 1);
    $bot->hearCallbackQueryData('sales:help:builder')->reply()->assertCalled('editMessageText')
        ->assertRaw(static fn (Request $request): bool => ! isset(uxr01Payload($request)['rich_message']), index: 1);

    // An actual role change invalidates old member-only guide callbacks.
    $member->syncRoles(['reseller']);
    $bot->hearCallbackQueryData('sales:help:panel-setup')->reply()
        ->assertRaw(static fn (Request $request): bool => ! isset(uxr01Payload($request)['rich_message']), index: 1);
    $bot->hearCallbackQueryData('sales:help:simple:panel-setup')->reply()
        ->assertRaw(static fn (Request $request): bool => ! isset(uxr01Payload($request)['rich_message']), index: 1);

    $bot->hearCallbackQueryData('sales:help:apps')->reply()->assertRaw(static function (Request $request): bool {
        $data = uxr01Payload($request);
        $keyboard = json_encode($data['reply_markup'], JSON_THROW_ON_ERROR);

        return str_contains(uxr01RichHtml($request), 'آموزش پلن‌ساز')
            && str_contains($keyboard, 'sales:help:builder')
            && ! str_contains($keyboard, 'sales:help:panel-setup');
    }, index: 1);
    $bot->hearCallbackQueryData('sales:help:builder')->reply()->assertRaw(static function (Request $request): bool {
        $html = uxr01RichHtml($request);
        $keyboard = json_encode(uxr01Payload($request)['reply_markup'], JSON_THROW_ON_ERROR);

        return str_contains($html, 'مراحل خرید سفارشی')
            && str_contains($html, 'ابتدا حجم را انتخاب کنید')
            && str_contains($keyboard, 'menu:builder')
            && str_contains($keyboard, 'sales:help:apps');
    }, index: 1);
    $bot->hearCallbackQueryData('sales:help:simple:builder')->reply()->assertRaw(static function (Request $request): bool {
        $data = uxr01Payload($request);
        $buttons = json_encode($data['reply_markup']['inline_keyboard'] ?? [], JSON_THROW_ON_ERROR);

        return ! isset($data['rich_message'])
            && str_contains((string) ($data['text'] ?? ''), 'آموزش پلن‌ساز')
            && str_contains((string) ($data['text'] ?? ''), 'قیمت نهایی با تخفیف نمایندگی')
            && str_contains($buttons, 'menu:builder');
    }, index: 1);
    Http::assertNothingSent();
});

it('shows saved member and reseller welcome text in the interactive Home without duplicate welcome messages', function (): void {
    $settings = app(SalesWelcomeSettings::class);
    $settings->member = '👋 سلام {name}؛ به دناگیت خوش آمدی <member>';
    $settings->reseller = '🧩 خوش آمدی نماینده {name} <reseller>';
    $settings->save();

    $user = User::factory()->create(['name' => '<Buyer>']);
    $bot = uxr01Bot($user);

    $bot->hearText('/start')->reply()
        ->assertCalled('sendRichMessage', 1)
        ->assertCalled('sendMessage', 0)
        ->assertRaw(static function (Request $request): bool {
            $body = uxr01Payload($request);
            $rich = is_string($body['rich_message'] ?? null)
                ? json_decode($body['rich_message'], true, flags: JSON_THROW_ON_ERROR)
                : ($body['rich_message'] ?? []);
            $html = (string) ($rich['html'] ?? '');

            return str_contains($html, '👋 سلام &lt;Buyer&gt;؛ به دناگیت خوش آمدی &lt;member&gt;')
                && str_contains($html, '🏠 صفحه اصلی DenaGate')
                && str_contains($html, 'نوع حساب: <b>👤 کاربر عادی</b>')
                && str_contains($html, 'اعتبار من:')
                && str_contains($html, 'data="sales:buy"')
                && ! str_contains($html, '<member>')
                && ($body['reply_markup']['is_persistent'] ?? false) === true;
        }, index: 0);

    $bot->hearCallbackQueryData('sales:home')->reply()->assertRaw(static function (Request $request): bool {
        $body = uxr01Payload($request);

        return str_contains((string) ($body['text'] ?? ''), 'به دناگیت خوش آمدی &lt;member&gt;');
    }, index: 1);

    $user->syncRoles(['reseller']);

    $bot->hearText('/start')->reply()->assertRaw(static function (Request $request): bool {
        $body = uxr01Payload($request);
        $rich = is_string($body['rich_message'] ?? null)
            ? json_decode($body['rich_message'], true, flags: JSON_THROW_ON_ERROR)
            : ($body['rich_message'] ?? []);
        $html = (string) ($rich['html'] ?? '');

        return str_contains($html, '🧩 خوش آمدی نماینده &lt;Buyer&gt; &lt;reseller&gt;')
            && str_contains($html, 'نوع حساب: <b>🧩 پنل فروش</b>')
            && str_contains($html, 'data="menu:builder"')
            && ! str_contains($html, 'به دناگیت خوش آمدی');
    }, index: 0);

    Http::assertNothingSent();
});

it('opens the reseller app through an authorized inline Web App instead of an unsigned reply-keyboard Web App', function (): void {
    config()->set('denagate_live.enabled', true);
    config()->set('denagate_live.url', 'https://live.denagate.ir');
    $user = User::factory()->create();
    $user->assignRole('reseller');
    $bot = uxr01Bot($user);

    $bot->hearText('/start')->reply()->assertRaw(static function (Request $request): bool {
        $rows = uxr01Payload($request)['reply_markup']['keyboard'] ?? [];
        $last = $rows[count($rows) - 1][0] ?? [];

        return ($last['text'] ?? null) === ReplyMenuLabels::SALES_APP
            && ! array_key_exists('web_app', $last);
    }, index: 0);

    foreach ([ReplyMenuLabels::SALES_APP, '/live'] as $entry) {
        $bot->hearText($entry)->reply()->assertCalled('sendMessage', 1)
            ->assertRaw(static function (Request $request): bool {
                $button = uxr01Payload($request)['reply_markup']['inline_keyboard'][0][0] ?? [];

                return ($button['text'] ?? null) === ReplyMenuLabels::SALES_APP
                    && ($button['web_app']['url'] ?? null) === 'https://live.denagate.ir'
                    && ! isset($button['callback_data']);
            });
    }

    expect(DB::table('sales_orders')->count())->toBe(0)
        ->and(DB::table('billing_journals')->count())->toBe(0);
    Http::assertNothingSent();
});

it('denies app launch after role revocation, when disabled, and in group chats', function (): void {
    config()->set('denagate_live.enabled', true);
    config()->set('denagate_live.url', 'https://live.denagate.ir');
    $user = User::factory()->create();
    $user->assignRole('reseller');
    $bot = uxr01Bot($user);

    $user->syncRoles(['member']);
    $bot->hearText(ReplyMenuLabels::SALES_APP)->reply()
        ->assertReplyText('این بخش مخصوص نمایندگان فعال است.');

    $user->syncRoles(['reseller']);
    config()->set('denagate_live.enabled', false);
    $bot->hearText(ReplyMenuLabels::SALES_APP)->reply()
        ->assertReplyText('اپلیکیشن دناگیت فعلاً در دسترس نیست.');

    config()->set('denagate_live.enabled', true);
    $bot->setCommonChat(Chat::make(-975001, ChatType::GROUP));
    $bot->hearText(ReplyMenuLabels::SALES_APP)->reply()->assertNoReply();
    Http::assertNothingSent();
});

it('keeps training in Support with a green shortcut and removes only visible obsolete entries', function (): void {
    $user = User::factory()->create();
    $user->assignRole('member');
    $bot = uxr01Bot($user);

    $bot->hearCallbackQueryData('sales:support')->reply()->assertRaw(static function (Request $request): bool {
        $rows = uxr01Payload($request)['reply_markup']['inline_keyboard'] ?? [];

        return ($rows[0][0]['callback_data'] ?? null) === 'sales:help:apps'
            && ($rows[0][0]['style'] ?? null) === 'success'
            && ($rows[0][1]['callback_data'] ?? null) !== 'sales:account';
    }, index: 1);

    // Old messages and keyboards still resolve to the original handlers.
    $bot->hearText(ReplyMenuLabels::SALES_ACCOUNT)->reply()->assertCalled('sendRichMessage');
    $bot->hearText(ReplyMenuLabels::SALES_TUTORIAL)->reply()->assertCalled('sendRichMessage');
    $bot->hearCallbackQueryData('sales:help:apps')->reply()->assertCalled('editMessageText');
    $bot->hearText('/account')->reply()->assertCalled('sendRichMessage');

    expect(array_map(static fn ($command): string => $command->command, SalesNativeMenu::commands()))
        ->toBe(['buy', 'subscriptions', 'help']);
    expect(DB::table('sales_orders')->count())->toBe(0)
        ->and(DB::table('billing_journals')->count())->toBe(0);
    Http::assertNothingSent();
});
