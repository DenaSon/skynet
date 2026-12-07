<?php

use App\Interfaces\Telegram\Support\ReplyMenuLabels;
use App\Interfaces\Telegram\Support\ReplyMenuRenderer;
use App\Modules\Identity\Application\ResolveTelegramActor;
use App\Modules\Identity\Infrastructure\Models\TelegramAccount;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Settings\SalesWelcomeSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ChatType;
use SergiX44\Nutgram\Telegram\Types\Chat\Chat;
use SergiX44\Nutgram\Telegram\Types\Keyboard\ReplyKeyboardMarkup;
use SergiX44\Nutgram\Telegram\Types\Keyboard\ReplyKeyboardRemove;
use SergiX44\Nutgram\Telegram\Types\User\User as TelegramUser;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('telegram.hybrid_menu_enabled', true);
});

function hybridBot(int $telegramId, ?User $user = null): Nutgram
{
    if ($user !== null) {
        TelegramAccount::query()->create(['user_id' => $user->id, 'telegram_user_id' => $telegramId]);
    }

    $bot = app(Nutgram::class);
    $bot->setCommonUser(TelegramUser::make($telegramId, false, 'Visitor'));
    $bot->setCommonChat(Chat::make($telegramId, ChatType::PRIVATE));

    return $bot;
}

/**
 * @return list<string>
 */
function hybridLabels(ReplyKeyboardMarkup $keyboard): array
{
    return array_map(
        static fn ($button): string => $button->text,
        array_merge(...$keyboard->keyboard),
    );
}

it('removes the old member keyboard and points to the configured Sales Bot', function (): void {
    config()->set('telegram.sales.enabled', true);
    config()->set('telegram.sales.bot_username', 'DenaGateBot');
    $user = User::factory()->create(['name' => 'Hybrid Member']);
    $bot = hybridBot(931001, $user);

    $bot->hearText('/start')->reply()
        ->assertReplyText("خرید، اعتبار و سرویس‌های شما در بات فروش دناگیت در دسترس هستند.\n\n🛒 بات فروش: https://t.me/DenaGateBot");

    $actor = app(ResolveTelegramActor::class)->handle(931001);
    expect(app(ReplyMenuRenderer::class)->homeKeyboard($actor))->toBeInstanceOf(ReplyKeyboardRemove::class);
});

it('redirects old commerce labels without registering purchases or charging credit', function (): void {
    config()->set('telegram.sales.enabled', true);
    config()->set('telegram.sales.bot_username', 'DenaGateBot');
    $user = User::factory()->create();
    $bot = hybridBot(931002, $user);
    foreach ([ReplyMenuLabels::BUY, ReplyMenuLabels::SUBSCRIPTIONS, ReplyMenuLabels::CATALOG,
        ReplyMenuLabels::INVITE, ReplyMenuLabels::SALES_WALLET, ReplyMenuLabels::BUILDER] as $label) {
        $bot->hearText($label)->reply()->assertReplyText("خرید، اعتبار و سرویس‌های شما در بات فروش دناگیت در دسترس هستند.\n\n🛒 بات فروش: https://t.me/DenaGateBot");
    }

    expect(DB::table('sales_orders')->count())->toBe(0)
        ->and(DB::table('billing_journals')->count())->toBe(0);
});

it('keeps non-menu text and legacy commands and callbacks working', function (): void {
    $user = User::factory()->create();
    $bot = hybridBot(931003, $user);

    $bot->hearText('۷۵')->reply()->assertNoReply();
    $bot->hearText('/settings')->reply()->assertReplyText(
        "⚙️ تنظیمات\n\nدر حال حاضر گزینه‌ای برای تغییر تنظیمات وجود ندارد."
    );
    $bot->hearCallbackQueryData('menu:account')->reply()
        ->assertCalled('answerCallbackQuery')
        ->assertCalled('editMessageText');
    $bot->hearCallbackQueryData('menu:home')->reply()->assertCalled('sendMessage');
});

it('rejects forged menu labels sent by ordinary members', function (): void {
    $user = User::factory()->create();
    $bot = hybridBot(931004, $user);

    foreach ([ReplyMenuLabels::ADMIN, ReplyMenuLabels::ROLES] as $label) {
        $bot->hearText($label)->reply()
            ->assertReplyText('دسترسی مجاز نیست. منوی شما به‌روز شد.');
    }

    expect(DB::table('billing_journals')->count())->toBe(0);
});

it('shows normal admins only user management and protects against revocation', function (): void {
    $user = User::factory()->admin()->create();
    $bot = hybridBot(931005, $user);

    $actor = app(ResolveTelegramActor::class)->handle(931005);
    $labels = hybridLabels(app(ReplyMenuRenderer::class)->adminKeyboard($actor));
    expect($labels)->toContain(ReplyMenuLabels::USERS)
        ->not->toContain(ReplyMenuLabels::HOME, ReplyMenuLabels::ROLES, ReplyMenuLabels::SETTINGS, ReplyMenuLabels::TOPUPS, ReplyMenuLabels::RECEIPTS);

    $bot->hearText('/admin')->reply()
        ->assertReplyText("🛡️ مدیریت DenaGate\n\nبخش موردنظر را از منوی پایین انتخاب کنید.");
    $bot->hearText(ReplyMenuLabels::USERS)->reply()->assertCalled('sendMessage');
    $bot->hearText(ReplyMenuLabels::ROLES)->reply()
        ->assertReplyText('دسترسی مجاز نیست. منوی شما به‌روز شد.');

    $user->syncRoles(['member']);
    $bot->hearText(ReplyMenuLabels::USERS)->reply()
        ->assertReplyText('دسترسی مجاز نیست. منوی شما به‌روز شد.');
});

it('gates privileged reply buttons by trusted root and finance feature switches', function (): void {
    config()->set('super_admin.telegram_ids', ['931006', '931099']);
    $root = User::factory()->create();
    $root->syncRoles(['super-admin']);
    $bot = hybridBot(931006, $root);
    $actor = app(ResolveTelegramActor::class)->handle(931006);

    $labels = hybridLabels(app(ReplyMenuRenderer::class)->adminKeyboard($actor));
    expect($labels)->toContain(ReplyMenuLabels::NETWORK, ReplyMenuLabels::CONTROL_PANEL, ReplyMenuLabels::DENABAN_RADAR)
        ->not->toContain(ReplyMenuLabels::REPORTS, ReplyMenuLabels::DASHBOARD, ReplyMenuLabels::FILTERING, ReplyMenuLabels::ROLES, ReplyMenuLabels::SALES_SECTION, ReplyMenuLabels::SETTINGS, ReplyMenuLabels::TOPUPS, ReplyMenuLabels::RECEIPTS);

    $bot->hearText(ReplyMenuLabels::TOPUPS)->reply()
        ->assertReplyText('دسترسی مجاز نیست. منوی شما به‌روز شد.');

    config()->set('billing.topups_enabled', true);
    config()->set('sales.manual_bank_review_enabled', true);
    $labels = hybridLabels(app(ReplyMenuRenderer::class)->adminKeyboard($actor));
    expect($labels)->toContain(ReplyMenuLabels::FINANCE_SECTION)
        ->not->toContain(ReplyMenuLabels::TOPUPS, ReplyMenuLabels::RECEIPTS);

    $bot->hearText(ReplyMenuLabels::SETTINGS)->reply()
        ->assertReplyText('<b>⚙️ تنظیمات سیستم</b>'."\n\n".'بخش موردنظر را انتخاب کنید.');

    $bot->hearText(ReplyMenuLabels::CONTROL_PANEL)->reply()->assertCalled('sendMessage');
    $bot->hearText(ReplyMenuLabels::ROLES)->reply()->assertCalled('sendMessage');

    config()->set('super_admin.telegram_ids', ['931099', '931098']);
    $bot->hearText(ReplyMenuLabels::ROLES)->reply()
        ->assertReplyText('دسترسی مجاز نیست. منوی شما به‌روز شد.');
});

it('redirects resellers without granting access to the Admin menu', function (): void {
    Role::findOrCreate('reseller', 'web');
    $user = User::factory()->create();
    $user->assignRole('reseller');
    $bot = hybridBot(931007, $user);
    $actor = app(ResolveTelegramActor::class)->handle(931007);

    expect(app(ReplyMenuRenderer::class)->homeKeyboard($actor))->toBeInstanceOf(ReplyKeyboardRemove::class);
    $bot->hearText(ReplyMenuLabels::SALES_WALLET)->reply()->assertReplyText('بات فروش دناگیت فعلاً در دسترس نیست.');
    $bot->hearText(ReplyMenuLabels::WALLET)->reply()->assertReplyText('بات فروش دناگیت فعلاً در دسترس نیست.');
    $bot->hearText(ReplyMenuLabels::ADMIN)->reply()->assertReplyText('دسترسی مجاز نیست. منوی شما به‌روز شد.');
});

it('ignores group labels and removes stale keyboard for disabled or unlinked users', function (): void {
    $user = User::factory()->create();
    $bot = hybridBot(931008, $user);
    $bot->setCommonChat(Chat::make(-931008, ChatType::GROUP));

    $bot->hearText(ReplyMenuLabels::ADMIN)->reply()->assertNoReply();
    $bot->hearText(ReplyMenuLabels::BUY)->reply()->assertNoReply();

    $unlinked = hybridBot(931009);
    $unlinked->hearText(ReplyMenuLabels::ACCOUNT)->reply()
        ->assertReplyText('🔒 حساب شما به DenaGate متصل نیست. برای اتصال، کد یک‌بارمصرف صادرشده توسط مدیر را در گفت‌وگوی خصوصی با دستور /link وارد کنید.');

    $user->forceFill(['is_active' => false])->save();
    $bot->setCommonUser(TelegramUser::make(931008, false, 'Disabled'));
    $bot->setCommonChat(Chat::make(931008, ChatType::PRIVATE));
    $bot->hearText('/start')->reply()
        ->assertReplyText('🔒 حساب شما به DenaGate متصل نیست. برای اتصال، کد یک‌بارمصرف صادرشده توسط مدیر را در گفت‌وگوی خصوصی با دستور /link وارد کنید.');
});

it('can be rolled back by disabling the feature flag without intercepting messages', function (): void {
    config()->set('telegram.hybrid_menu_enabled', false);
    $user = User::factory()->create();
    $bot = hybridBot(931010, $user);

    $bot->hearText(ReplyMenuLabels::ACCOUNT)->reply()->assertNoReply();
    $bot->hearText('/start')->reply()
        ->assertReplyText('بات فروش دناگیت فعلاً در دسترس نیست.');
});

it('lets private users remove an old persistent keyboard after rollback', function (): void {
    config()->set('telegram.hybrid_menu_enabled', false);
    $user = User::factory()->create();
    $bot = hybridBot(931011, $user);

    $bot->hearText('/resetmenu')->reply()
        ->assertReplyText('✅ کیبورد سفارشی حذف شد. برای دریافت منوی فعلی /start را بزنید.');

    $bot->setCommonChat(Chat::make(-931011, ChatType::GROUP));
    $bot->hearText('/resetmenu')->reply()->assertNoReply();
});

it('persists every line of member and reseller welcome text through the real Admin text router', function (): void {
    config()->set('super_admin.telegram_ids', ['931012', '931099']);
    $root = User::factory()->create();
    $root->syncRoles(['super-admin']);
    $bot = hybridBot(931012, $root);

    foreach ([
        'member' => "🔥 اتصال به دنیای آزاد، با چند لمس ساده.\n\n✨ خط دوم خوشامدگویی\n👤 {name}",
        'reseller' => "🧩 پنل فروش نمایندگان\n\n💚 تخفیف ویژه نماینده\n{account_type}",
    ] as $kind => $welcome) {
        // Exercise the real text route with an active editor draft, independently
        // of Nutgram's callback fake state.
        Cache::put('admin:sales-welcome:draft:931012', $kind, now()->addMinutes(10));

        $bot->hearText($welcome)->reply()
            ->assertReplyText('✅ متن خوشامدگویی ذخیره شد.');
    }

    $settings = app(SalesWelcomeSettings::class);
    expect($settings->member)->toBe("🔥 اتصال به دنیای آزاد، با چند لمس ساده.\n\n✨ خط دوم خوشامدگویی\n👤 {name}")
        ->and($settings->reseller)->toBe("🧩 پنل فروش نمایندگان\n\n💚 تخفیف ویژه نماینده\n{account_type}");
});
