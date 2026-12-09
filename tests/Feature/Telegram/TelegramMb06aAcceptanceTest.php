<?php

use App\Interfaces\Telegram\Notifications\DispatchTelegramNotification;
use App\Modules\Identity\Infrastructure\Models\TelegramAccount;
use App\Modules\Identity\Infrastructure\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ChatType;
use SergiX44\Nutgram\Telegram\Types\Chat\Chat;
use SergiX44\Nutgram\Telegram\Types\User\User as TelegramUser;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

function mb06aLegacyActor(int $telegramId, User $user): Nutgram
{
    TelegramAccount::query()->create(['user_id' => $user->id, 'telegram_user_id' => $telegramId]);

    $bot = app(Nutgram::class);
    $bot->setCommonUser(TelegramUser::make($telegramId, false, 'Acceptance'));
    $bot->setCommonChat(Chat::make($telegramId, ChatType::PRIVATE));

    return $bot;
}

it('retires old customer actions for linked buyers without granting Admin access', function (): void {
    config()->set('telegram.hybrid_menu_enabled', true);
    config()->set('telegram.sales.enabled', true);
    config()->set('telegram.sales.bot_username', 'DenaGateBot');
    config()->set('telegram_notifications.enabled', false);
    Http::preventStrayRequests();
    Http::fake();

    Role::findOrCreate('reseller', 'web');
    foreach (['member', 'reseller'] as $index => $role) {
        $buyer = User::factory()->create();
        $buyer->syncRoles([$role]);
        $bot = mb06aLegacyActor(990601 + $index, $buyer);
        $bot->hearText('/start')->reply()
            ->assertReplyText("خرید، اعتبار و سرویس‌های شما در بات فروش دناگیت در دسترس هستند.\n\n🛒 بات فروش: https://t.me/DenaGateBot");
        foreach (['/buy', '/catalog', '/orders', '/subscriptions', '/builder', '/wallet', '/topup 500000'] as $command) {
            $bot->hearText($command)->reply()->assertNoReply();
        }
        foreach (['menu:shop', 'shop:order:forged', 'builder:list:1', 'subs:link:1:0', 'onboarding:join'] as $callback) {
            $bot->hearCallbackQueryData($callback)->reply()->assertNoReply();
        }
        $bot->hearText('/admin')->reply()->assertReplyText('دسترسی مجاز نیست.');
        $bot->hearCallbackQueryData('menu:admin:roles')->reply()
            ->assertReply('answerCallbackQuery', ['text' => 'دسترسی مجاز نیست.']);
    }

    expect(DB::table('sales_orders')->count())->toBe(0)
        ->and(DB::table('sales_bank_settlements')->count())->toBe(0)
        ->and(DB::table('billing_journals')->count())->toBe(0)
        ->and(DB::table('provisioning_subscriptions')->count())->toBe(0);
    Http::assertNothingSent();
});

it('keeps ordinary Admin read navigation without granting trusted root privileges after stale callbacks', function (): void {
    config()->set('telegram.hybrid_menu_enabled', false);
    config()->set('sales.manual_bank_review_enabled', true);
    Http::preventStrayRequests();
    Http::fake();

    $admin = User::factory()->admin()->create();
    $bot = mb06aLegacyActor(990603, $admin);
    $bot->hearText('/start')->reply()
        ->assertReplyText("🛡️ مدیریت DenaGate\n\nبخش موردنظر را انتخاب کنید.");
    $bot->hearText('/users')->reply()->assertCalled('sendMessage');
    $bot->hearText('/roles')->reply()->assertReplyText('دسترسی مجاز نیست.');
    $bot->hearText('/payments')->reply()->assertReplyText('دسترسی مجاز نیست.');
    $bot->hearCallbackQueryData('menu:admin:finance')->reply()
        ->assertReply('answerCallbackQuery', ['text' => 'دسترسی مجاز نیست.']);

    $admin->syncRoles(['member']);
    $bot->hearCallbackQueryData('menu:admin:users')->reply()
        ->assertReply('answerCallbackQuery', ['text' => 'دسترسی مجاز نیست.']);
    $bot->hearText('/admin')->reply()->assertReplyText('دسترسی مجاز نیست.');

    expect(DB::table('sales_bank_settlements')->count())->toBe(0)
        ->and(DB::table('billing_journals')->count())->toBe(0);
    Http::assertNothingSent();
});

it('runs one existing queued notification job through the real database worker without live delivery', function (): void {
    config()->set('telegram_notifications.enabled', false);
    config()->set('telegram.sales.enabled', false);
    Http::preventStrayRequests();
    Http::fake();

    DispatchTelegramNotification::dispatch(990699)->onConnection('database');

    expect(DB::table('jobs')->count())->toBe(1);

    expect(Artisan::call('queue:work', [
        'connection' => 'database',
        '--queue' => 'default',
        '--once' => true,
        '--tries' => 1,
        '--timeout' => 15,
        '--sleep' => 0,
    ]))->toBe(0);

    expect(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0)
        ->and(DB::table('telegram_notification_deliveries')->count())->toBe(0);
    Http::assertNothingSent();
});
