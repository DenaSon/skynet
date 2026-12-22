<?php

declare(strict_types=1);

use App\Interfaces\Telegram\Processing\TelegramBotContext;
use App\Modules\Billing\Application\ViewWallet;
use App\Modules\Identity\Infrastructure\Models\TelegramAccount;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Referral\Application\ReviewYaldaReferralAwards;
use GuzzleHttp\Psr7\Request;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ChatType;
use SergiX44\Nutgram\Telegram\Types\Chat\Chat;
use SergiX44\Nutgram\Telegram\Types\User\User as TelegramUser;
use SergiX44\Nutgram\Testing\FakeNutgram;
use Tests\Support\ReferralRewardFixture as Fixture;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('super_admin.telegram_ids', ['964801', '964802']);
    config()->set('referral.yalda_start_at', '2026-12-21T12:00:00Z');
    $this->travelTo(now()->setDate(2026, 12, 22)->setTime(12, 0));
    $route = new Route('POST', 'api/telegram/admin/webhook', static fn (): null => null);
    $route->defaults('bot_key', TelegramBotContext::ADMIN);
    $route->bind(request());
    request()->setRouteResolver(static fn (): Route => $route);
});

function yaldaAwardRoot(int $telegramId): User
{
    $root = User::factory()->create();
    $root->syncRoles(['super-admin']);
    TelegramAccount::query()->create(['user_id' => $root->id, 'telegram_user_id' => $telegramId]);

    return $root;
}

function yaldaAwardWinner(): User
{
    $winner = Fixture::member();
    for ($i = 0; $i < 5; $i++) {
        $invitee = Fixture::member();
        DB::table('referrals')->insert([
            'referrer_user_id' => $winner->id,
            'invited_user_id' => $invitee->id,
            'created_at' => now(),
        ]);
    }

    return $winner;
}

it('approves only the displayed candidates, with root-bound single-use confirmation', function (): void {
    $root = yaldaAwardRoot(964801);
    $other = yaldaAwardRoot(964802);
    $winner = yaldaAwardWinner();
    $awards = app(ReviewYaldaReferralAwards::class);
    $preview = $awards->preview($root->id, 1);
    expect($preview['rows'])->toBe([$winner->id => 5])
        ->and($preview['amount_tomans'])->toBe(100000)
        ->and(DB::table('billing_journals')->count())->toBe(0);
    $later = yaldaAwardWinner();
    expect(fn () => $awards->apply($other->id, $preview['token']))->toThrow(ValidationException::class)
        ->and(fn () => $awards->preview($later->id, 1))->toThrow(AuthorizationException::class)
        ->and(fn () => $awards->apply($later->id, $preview['token']))->toThrow(AuthorizationException::class);
    expect($awards->apply($root->id, $preview['token']))->toBe(['credited' => 1, 'skipped' => 0])
        ->and(fn () => $awards->apply($root->id, $preview['token']))->toThrow(ValidationException::class)
        ->and(app(ViewWallet::class)->handle($winner->id)->balanceRials)->toBe(1000000)
        ->and($awards->preview($root->id, 1)['rows'])->toBe([$later->id => 5])
        ->and(DB::table('billing_journals')->count())->toBe(1);
});

it('rechecks eligibility and rejects superseded, expired or revoked confirmations', function (): void {
    $root = yaldaAwardRoot(964801);
    $winner = yaldaAwardWinner();
    $awards = app(ReviewYaldaReferralAwards::class);
    $old = $awards->preview($root->id, 1);
    $fresh = $awards->preview($root->id, 1);
    expect(fn () => $awards->apply($root->id, $old['token']))->toThrow(ValidationException::class);
    $this->travel(6)->minutes();
    expect(fn () => $awards->apply($root->id, $fresh['token']))->toThrow(ValidationException::class);
    $fresh = $awards->preview($root->id, 1);
    config()->set('super_admin.telegram_ids', ['964802', '964803']);
    expect(fn () => $awards->apply($root->id, $fresh['token']))->toThrow(AuthorizationException::class);
    config()->set('super_admin.telegram_ids', ['964801', '964802']);
    $winner->forceFill(['is_active' => false])->save();
    expect($awards->apply($root->id, $fresh['token']))->toBe(['credited' => 0, 'skipped' => 1])
        ->and(DB::table('billing_journals')->count())->toBe(0);
});

it('exposes the finance entry and requires a private Admin preview before paying', function (): void {
    $root = yaldaAwardRoot(964801);
    $winner = yaldaAwardWinner();
    $bot = Nutgram::fake();
    require base_path('app/Interfaces/Telegram/routes/admin.php');
    require base_path('app/Interfaces/Telegram/routes/legacy_text.php');
    $bot->setCommonUser(TelegramUser::make(964801, false, 'Admin'));
    $bot->setCommonChat(Chat::make(964801, ChatType::PRIVATE));
    $bot->hearCallbackQueryData('menu:admin:finance')->reply()->assertRaw(
        static fn (Request $request): bool => str_contains(json_encode(FakeNutgram::getActualData($request), JSON_THROW_ON_ERROR), 'finance:yalda:list:1'), index: 1,
    );
    $token = null;
    $bot->hearCallbackQueryData('finance:yalda:list:1')->reply()->assertRaw(
        static function (Request $request) use (&$token, $winner): bool {
            $data = FakeNutgram::getActualData($request);
            $keyboard = is_string($data['reply_markup']) ? $data['reply_markup'] : json_encode($data['reply_markup'], JSON_THROW_ON_ERROR);
            preg_match('/finance:yalda:apply:([a-f0-9]{24})/', $keyboard, $matches);
            $token = $matches[1] ?? null;

            return $token !== null && str_contains($data['text'], '#'.$winner->id)
                && str_contains($data['text'], '100,000');
        }, index: 1,
    );
    expect(DB::table('billing_journals')->count())->toBe(0);
    $bot->setCommonChat(Chat::make(-100123, ChatType::GROUP));
    $bot->hearCallbackQueryData('finance:yalda:apply:'.$token)->reply()->assertNoReply();
    expect(DB::table('billing_journals')->count())->toBe(0);
    $bot->setCommonChat(Chat::make(964801, ChatType::PRIVATE));
    $bot->hearCallbackQueryData('finance:yalda:apply:'.$token)->reply()->assertCalled('editMessageText');
    $bot->hearCallbackQueryData('finance:yalda:apply:'.$token)->reply()->assertCalled('editMessageText');
    expect(DB::table('billing_journals')->count())->toBe(1);
});

it('bounds each confirmation to ten displayed candidates and supports payouts after expiry', function (): void {
    $root = yaldaAwardRoot(964801);
    for ($i = 0; $i < 11; $i++) {
        yaldaAwardWinner();
    }
    $this->travel(2)->days();
    $awards = app(ReviewYaldaReferralAwards::class);
    $first = $awards->preview($root->id, 1);
    expect($first['total'])->toBe(11)
        ->and($first['pages'])->toBe(2)
        ->and($first['rows'])->toHaveCount(10);
    $last = $awards->preview($root->id, 2);
    expect($last['rows'])->toHaveCount(1)
        ->and(fn () => $awards->apply($root->id, $first['token']))->toThrow(ValidationException::class)
        ->and($awards->apply($root->id, $last['token']))->toBe(['credited' => 1, 'skipped' => 0])
        ->and(DB::table('billing_journals')->count())->toBe(1)
        ->and($awards->preview($root->id, 1)['total'])->toBe(10);
});
