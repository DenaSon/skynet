<?php

use App\Modules\Identity\Infrastructure\Models\TelegramAccount;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Referral\Infrastructure\Models\Referral;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ChatType;
use SergiX44\Nutgram\Telegram\Types\Chat\Chat;
use SergiX44\Nutgram\Telegram\Types\User\User as TelegramUser;

uses(RefreshDatabase::class);

function referralBot(int $telegramId): Nutgram
{
    $bot = app(Nutgram::class);
    $bot->setCommonUser(TelegramUser::make($telegramId, false, 'Referral'));
    $bot->setCommonChat(Chat::make($telegramId, ChatType::PRIVATE));

    return $bot;
}

it('does not enroll on the Admin token even with the former signup flag enabled', function (): void {
    config()->set('telegram.public_signup_enabled', true);
    config()->set('telegram.sales.enabled', true);
    config()->set('telegram.sales.bot_username', 'DenaGateBot');
    $bot = referralBot(601001);

    $bot->hearText('/start')->reply()->assertCalled('sendMessage');
    $bot->hearCallbackQueryData('onboarding:join')->reply()->assertNoReply();

    expect(User::query()->count())->toBe(0)
        ->and(Referral::query()->count())->toBe(0);
});

it('forwards only a valid legacy referral payload to the Sales Bot without registering here', function (): void {
    config()->set('telegram.sales.enabled', true);
    config()->set('telegram.sales.bot_username', 'DenaGateBot');
    $code = 'ref_'.str_repeat('a', 24);
    $bot = referralBot(601003);
    $notice = '🔒 حساب شما به DenaGate متصل نیست. برای اتصال، کد یک‌بارمصرف صادرشده توسط مدیر را در گفت‌وگوی خصوصی با دستور /link وارد کنید.';

    $bot->hearText('/start '.$code)->reply()
        ->assertReplyText($notice."\n\n🛒 بات فروش: https://t.me/DenaGateBot?start=".$code);
    $bot->hearText('/start invalid')->reply()
        ->assertReplyText($notice."\n\n🛒 بات فروش: https://t.me/DenaGateBot");
    expect(User::query()->count())->toBe(0)
        ->and(DB::table('referral_codes')->count())->toBe(0)
        ->and(Referral::query()->count())->toBe(0);
});

it('never redirects group chat referral requests or changes linked Admin identity', function (): void {
    config()->set('telegram.sales.enabled', true);
    config()->set('telegram.sales.bot_username', 'DenaGateBot');
    $bot = referralBot(601004);
    $bot->setCommonChat(Chat::make(-70000, ChatType::GROUP));
    $bot->hearText('/start ref_'.str_repeat('a', 24))->reply()->assertNoReply();

    $admin = User::factory()->admin()->create();
    TelegramAccount::query()->create(['user_id' => $admin->id, 'telegram_user_id' => 601005]);
    referralBot(601005)->hearText('/start ref_'.str_repeat('f', 24))->reply()
        ->assertReplyText("🛡️ مدیریت DenaGate\n\nبخش موردنظر را انتخاب کنید.");

    expect(User::query()->count())->toBe(1)
        ->and($admin->fresh()->hasRole('admin'))->toBeTrue()
        ->and(Referral::query()->count())->toBe(0);
});

it('does not advertise an invalid or disabled Sales Bot', function (): void {
    config()->set('telegram.sales.enabled', true);
    config()->set('telegram.sales.bot_username', 'https://invalid.example');
    $user = User::factory()->create();
    TelegramAccount::query()->create(['user_id' => $user->id, 'telegram_user_id' => 601007]);
    $bot = referralBot(601007);
    $bot->hearText('/start')->reply()->assertReplyText('بات فروش دناگیت فعلاً در دسترس نیست.');
    config()->set('telegram.sales.bot_username', 'DenaGateBot');
    config()->set('telegram.sales.enabled', false);
    $bot->hearText('/start')->reply()->assertReplyText('بات فروش دناگیت فعلاً در دسترس نیست.');
});
