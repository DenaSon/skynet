<?php

declare(strict_types=1);

use App\Interfaces\Telegram\Support\ReplyMenuLabels;
use App\Interfaces\Telegram\Support\ReplyMenuRenderer;
use App\Interfaces\Telegram\Support\SalesAnnouncementsUi;
use App\Modules\Identity\Application\ResolveTelegramActor;
use App\Modules\Identity\Infrastructure\Models\TelegramAccount;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Sales\Application\OfficialChannelPosts;
use App\Settings\OfficialChannelSettings;
use GuzzleHttp\Psr7\Request as NutgramRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;
use SergiX44\Nutgram\Telegram\Properties\ChatType;
use SergiX44\Nutgram\Telegram\Types\Chat\Chat;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use SergiX44\Nutgram\Telegram\Types\RichMessage\InputRichMessage;
use SergiX44\Nutgram\Telegram\Types\User\User as TelegramUser;
use SergiX44\Nutgram\Testing\FakeNutgram;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('telegram.sales.bot_username', 'DenaGateSalesBot');
    config()->set('telegram.sales.support_username', null);
    Role::findOrCreate('member', 'web');
    Role::findOrCreate('reseller', 'web');
    Http::preventStrayRequests();
    Http::fake();

    $route = new Route('POST', 'api/telegram/sales/webhook', static fn (): null => null);
    $route->defaults('bot_key', 'sales');
    $route->bind(request());
    request()->setRouteResolver(static fn (): Route => $route);
});

function ann02User(string $role = 'member'): User
{
    $user = User::factory()->create();
    $user->syncRoles([$role]);

    return $user;
}

function ann02Bot(User $user, int $telegramId = 976201): Nutgram
{
    TelegramAccount::query()->create(['user_id' => $user->id, 'telegram_user_id' => $telegramId]);
    $bot = Nutgram::fake();
    require base_path('app/Interfaces/Telegram/routes/sales.php');
    $bot->setCommonUser(TelegramUser::make($telegramId, false, 'Buyer'));
    $bot->setCommonChat(Chat::make($telegramId, ChatType::PRIVATE));

    return $bot;
}

function ann02Record(string $title, string $body, string $status = 'published', int $minutesAgo = 1): int
{
    return (int) DB::table('announcements')->insertGetId([
        'title' => $title,
        'body' => $body,
        'status' => $status,
        'published_at' => $status === 'published' ? now()->subMinutes($minutesAgo) : null,
        'created_by' => 1,
        'revision' => 1,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

/** @return array<string, mixed> */
function ann02Payload(NutgramRequest $request): array
{
    $data = FakeNutgram::getActualData($request);
    if (is_string($data['reply_markup'] ?? null)) {
        $data['reply_markup'] = json_decode($data['reply_markup'], true, 512, JSON_THROW_ON_ERROR);
    }

    return $data;
}

/** @return array<string, mixed> */
function ann02Rich(NutgramRequest $request): array
{
    $rich = ann02Payload($request)['rich_message'] ?? [];

    return is_string($rich) ? json_decode($rich, true, 512, JSON_THROW_ON_ERROR) : $rich;
}

function channel02Configure(?array $channel = null): void
{
    $settings = app(OfficialChannelSettings::class);
    $settings->refresh();
    $settings->channel = $channel ?? [];
    $settings->save();
}

function channel02Post(int $id, string $title, int $channelId = -1001234567890, string $username = 'denagate_news'): void
{
    app(OfficialChannelPosts::class)->record([
        'chat' => ['type' => 'channel', 'id' => $channelId, 'username' => $username],
        'message_id' => $id,
        'date' => 1800000000 + $id,
        'text' => $title."\nمتن کامل پست",
    ], $id);
}

function channel02Keyboard(NutgramRequest $request): array
{
    return ann02Payload($request)['reply_markup']['inline_keyboard'] ?? [];
}

it('preserves the first Sales row and exposes the renamed shortcut in both menus for a connected empty channel', function (string $role): void {
    $buyer = ann02User($role);
    $bot = ann02Bot($buyer);
    channel02Configure(['id' => -1001234567890, 'username' => 'denagate_news']);

    $reply = app(ReplyMenuRenderer::class)->salesKeyboard(app(ResolveTelegramActor::class)->handle(976201));
    expect($reply->keyboard[0][0]->text)->toBe(ReplyMenuLabels::SALES_BUY)
        ->and($reply->keyboard[0][1]->text)->toBe(ReplyMenuLabels::SALES_SUBSCRIPTIONS);

    $bot->hearText('/start')->reply()->assertRaw(static function (NutgramRequest $request): bool {
        $payload = ann02Payload($request);
        $rich = ann02Rich($request);
        $reply = $payload['reply_markup']['keyboard'] ?? [];
        $labels = array_merge(...array_map(static fn (array $row): array => array_column($row, 'text'), $reply));

        return ($rich['is_rtl'] ?? false) === true
            && str_contains((string) ($rich['html'] ?? ''), 'data="sales:ann:list"')
            && $reply[0][0]['text'] === ReplyMenuLabels::SALES_BUY
            && $reply[0][1]['text'] === ReplyMenuLabels::SALES_SUBSCRIPTIONS
            && in_array('📢 اطلاعیه‌ها و آموزش‌ها', $labels, true)
            && ! in_array('📢 اطلاعیه‌ها', $labels, true);
    }, index: 0);
    Http::assertNothingSent();
})->with(['member', 'reseller']);

it('hides the shortcut when disconnected even if old notices are published, and rechecks the setting on every home render', function (): void {
    $buyer = ann02User();
    $bot = ann02Bot($buyer);
    ann02Record('اطلاعیه قدیمی', 'متن قدیمی');
    $actor = app(ResolveTelegramActor::class)->handle(976201);

    foreach ([false, true, false] as $connected) {
        channel02Configure($connected ? ['id' => -1001234567890, 'username' => 'denagate_news'] : null);
        $reply = app(ReplyMenuRenderer::class)->salesKeyboard($actor);
        $labels = array_merge(...array_map(static fn (array $row): array => array_map(static fn ($button): string => $button->text, $row), $reply->keyboard));
        expect(in_array(ReplyMenuLabels::SALES_ANNOUNCEMENTS, $labels, true))->toBe($connected);

        $bot->hearText('/start')->reply()->assertRaw(static function (NutgramRequest $request) use ($connected): bool {
            return str_contains((string) (ann02Rich($request)['html'] ?? ''), 'data="sales:ann:list"') === $connected;
        }, index: 0);
    }
    Http::assertNothingSent();
});

it('shows ten newest direct post links in order, excluding old announcements and other channels', function (): void {
    $bot = ann02Bot(ann02User());
    ann02Record('اطلاعیه قدیمی محرمانه', 'بدنه قدیمی');
    channel02Configure(['id' => -1009876543210, 'username' => 'foreign_channel']);
    channel02Post(99, 'مطلب کانال دیگر', -1009876543210, 'foreign_channel');
    channel02Configure(['id' => -1001234567890, 'username' => 'denagate_news']);

    foreach (range(1, 12) as $id) {
        channel02Post($id, "عنوان مطلب {$id}");
    }
    channel02Post(13, 'خبر <مهم> & آموزش');

    $bot->hearCallbackQueryData('sales:ann:list')->reply()->assertRaw(
        static function (NutgramRequest $request): bool {
            $rich = ann02Rich($request);
            $html = (string) ($rich['html'] ?? '');
            $rows = channel02Keyboard($request);
            $urls = array_map(static fn (array $row): mixed => $row[0]['url'] ?? null, array_slice($rows, 0, 11));
            $expected = array_map(static fn (int $id): string => 'https://t.me/denagate_news/'.$id, range(13, 4));
            $expected[] = 'https://t.me/denagate_news';

            return ($rich['is_rtl'] ?? false) === true
                && str_contains($html, '📢 اطلاعیه‌ها و آموزش‌ها')
                && ! str_contains($html, 'بدنه قدیمی')
                && ! str_contains($html, 'متن کامل پست')
                && $urls === $expected
                && count($rows) === 12
                && $rows[0][0]['text'] === 'خبر <مهم> & آموزش'
                && ! isset($rows[0][0]['callback_data'])
                && $rows[11][0]['callback_data'] === 'sales:home'
                && ! str_contains(json_encode($rows, JSON_THROW_ON_ERROR), 'foreign_channel');
        }, index: 1,
    );
    Http::assertNothingSent();
});

it('shows the official channel and back even if no posts are available', function (): void {
    $bot = ann02Bot(ann02User());
    channel02Configure(['id' => -1001234567890, 'username' => 'denagate_news']);

    $bot->hearText(ReplyMenuLabels::SALES_ANNOUNCEMENTS)->reply()->assertRaw(static function (NutgramRequest $request): bool {
        $rows = channel02Keyboard($request);

        return str_contains((string) (ann02Rich($request)['html'] ?? ''), 'هنوز مطلبی برای نمایش وجود ندارد.')
            && count($rows) === 2
            && $rows[0][0]['url'] === 'https://t.me/denagate_news'
            && $rows[1][0]['callback_data'] === 'sales:home';
    });
    Http::assertNothingSent();
});

it('routes old labels and old detail callbacks to the new list without exposing historical records', function (): void {
    $bot = ann02Bot(ann02User());
    $legacyId = ann02Record('عنوان قدیمی محرمانه', 'بدنه قدیمی');
    channel02Configure(['id' => -1001234567890, 'username' => 'denagate_news']);
    channel02Post(7, 'عنوان جدید');

    $check = static function (NutgramRequest $request): bool {
        $html = (string) (ann02Rich($request)['html'] ?? '');
        $rows = channel02Keyboard($request);

        return str_contains($html, '📢 اطلاعیه‌ها و آموزش‌ها')
            && ! str_contains($html, 'عنوان قدیمی محرمانه')
            && ! str_contains($html, 'بدنه قدیمی')
            && $rows[0][0]['text'] === 'عنوان جدید'
            && $rows[0][0]['url'] === 'https://t.me/denagate_news/7';
    };
    $bot->hearText(ReplyMenuLabels::PREVIOUS_SALES_ANNOUNCEMENTS)->reply()->assertRaw($check);
    foreach (['sales:ann:view:'.$legacyId, 'sales:ann:view:invalid', 'sales:ann:view:0001'] as $callback) {
        $bot->hearCallbackQueryData($callback)->reply()->assertRaw($check, index: 1);
    }
    expect(DB::table('announcements')->where('id', $legacyId)->exists())->toBeTrue();
    Http::assertNothingSent();
});

it('drops prior links immediately on disconnect and never exposes an arbitrary channel URL', function (): void {
    $bot = ann02Bot(ann02User());
    channel02Configure(['id' => -1001234567890, 'username' => 'denagate_news']);
    channel02Post(1, 'مطلب کانال');
    channel02Configure();

    $check = static function (NutgramRequest $request): bool {
        $rows = channel02Keyboard($request);

        return str_contains((string) (ann02Rich($request)['html'] ?? ''), 'کانال رسمی در دسترس نیست')
            && count($rows) === 1
            && $rows[0][0]['callback_data'] === 'sales:home';
    };
    $bot->hearCallbackQueryData('sales:ann:list')->reply()->assertRaw($check, index: 1);

    // Storage may be corrupt; validation must fail closed instead of making arbitrary URL buttons.
    channel02Configure(['id' => -1001234567890, 'username' => 'https://example.test']);
    $bot->hearCallbackQueryData('sales:ann:list')->reply()->assertRaw($check, index: 1);
    Http::assertNothingSent();
});

it('blocks group callbacks, unlinked and inactive accounts from reading the channel screen', function (): void {
    $user = ann02User();
    $bot = ann02Bot($user);
    channel02Configure(['id' => -1001234567890, 'username' => 'denagate_news']);
    channel02Post(1, 'مطلب کانال');

    $bot->setCommonChat(Chat::make(-976201, ChatType::GROUP));
    $bot->hearCallbackQueryData('sales:ann:list')->reply()->assertNoReply();
    $bot->setCommonChat(Chat::make(976201, ChatType::PRIVATE));
    $user->forceFill(['is_active' => false])->save();
    $bot->hearCallbackQueryData('sales:ann:list')->reply()->assertRaw(
        static fn (NutgramRequest $request): bool => ! str_contains(json_encode(ann02Payload($request), JSON_THROW_ON_ERROR), 'denagate_news'),
    );

    $guest = Nutgram::fake();
    require base_path('app/Interfaces/Telegram/routes/sales.php');
    $guest->setCommonUser(TelegramUser::make(976202, false, 'Guest'));
    $guest->setCommonChat(Chat::make(976202, ChatType::PRIVATE));
    $guest->hearCallbackQueryData('sales:ann:list')->reply()->assertRaw(
        static fn (NutgramRequest $request): bool => ! str_contains(json_encode(ann02Payload($request), JSON_THROW_ON_ERROR), 'denagate_news'),
    );
    expect(TelegramAccount::query()->where('telegram_user_id', 976202)->exists())->toBeFalse();
    Http::assertNothingSent();
});

it('falls back from Rich to native HTML with identical title buttons and direct links', function (): void {
    $user = ann02User();
    TelegramAccount::query()->create(['user_id' => $user->id, 'telegram_user_id' => 976201]);
    channel02Configure(['id' => -1001234567890, 'username' => 'denagate_news']);
    $title = str_repeat('ت', 100);
    channel02Post(5, $title);

    $richKeyboard = null;
    $bot = Mockery::mock(Nutgram::class);
    $bot->shouldReceive('chat')->andReturn(Chat::make(976201, ChatType::PRIVATE));
    $bot->shouldReceive('user')->andReturn(TelegramUser::make(976201, false, 'Buyer'));
    $bot->shouldReceive('isCallbackQuery')->andReturn(false);
    $bot->shouldReceive('sendRichMessage')->once()->andReturnUsing(static function (...$arguments) use (&$richKeyboard): void {
        foreach ($arguments as $argument) {
            if ($argument instanceof InputRichMessage) {
                expect($argument->is_rtl)->toBeTrue()
                    ->and($argument->html)->toContain('📢 اطلاعیه‌ها و آموزش‌ها');
            }
            if ($argument instanceof InlineKeyboardMarkup) {
                $richKeyboard = json_encode($argument, JSON_THROW_ON_ERROR);
            }
        }
        throw new TelegramException('Bad Request: Rich unsupported', 400);
    });
    $bot->shouldReceive('sendMessage')->once()->andReturnUsing(static function (...$arguments) use (&$richKeyboard): null {
        expect($arguments[0])->toContain('📢 اطلاعیه‌ها و آموزش‌ها')
            ->not->toContain('متن کامل پست');
        expect($arguments)->toContain('HTML');
        $keyboard = null;
        foreach ($arguments as $argument) {
            if ($argument instanceof InlineKeyboardMarkup) {
                $keyboard = $argument;
            }
        }
        expect($keyboard)->toBeInstanceOf(InlineKeyboardMarkup::class)
            ->and(json_encode($keyboard, JSON_THROW_ON_ERROR))->toBe($richKeyboard)
            ->and($keyboard->inline_keyboard[0][0]->text)->toBe(str_repeat('ت', 63).'…')
            ->and($keyboard->inline_keyboard[0][0]->url)->toBe('https://t.me/denagate_news/5')
            ->and($keyboard->inline_keyboard[1][0]->url)->toBe('https://t.me/denagate_news')
            ->and($keyboard->inline_keyboard[2][0]->callback_data)->toBe('sales:home');

        return null;
    });

    app(SalesAnnouncementsUi::class)->browse($bot);
    Http::assertNothingSent();
});
