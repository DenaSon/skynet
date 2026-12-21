<?php

declare(strict_types=1);

use App\Interfaces\Telegram\Handlers\OfficialChannelHandler;
use App\Interfaces\Telegram\Processing\ProcessSalesTelegramUpdate;
use App\Interfaces\Telegram\Processing\ProcessTelegramUpdate;
use App\Modules\Identity\Infrastructure\Models\TelegramAccount;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Sales\Application\OfficialChannelPosts;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ChatType;
use SergiX44\Nutgram\Telegram\Types\Chat\Chat;
use SergiX44\Nutgram\Telegram\Types\User\User as TelegramUser;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set([
        'super_admin.telegram_ids' => ['991201', '991202'],
        'nutgram.token' => '100001:admin-bot',
        'telegram.webhook_secret' => 'admin-secret',
        'telegram.sales.enabled' => true,
        'telegram.sales.token' => '100002:sales-bot',
        'telegram.sales.webhook_secret' => 'sales-secret',
        'telegram.sales.channel_reaction' => '❤',
        'telegram.sales.channel_button_enabled' => false,
    ]);
    Http::preventStrayRequests();
});

function officialChannelRoot(): User
{
    $root = User::factory()->create(['is_active' => true]);
    $root->syncRoles(['super-admin']);
    TelegramAccount::query()->create(['user_id' => $root->id, 'telegram_user_id' => 991201]);

    return $root;
}

function officialChannelChat(int $id = -1001234567890, string $username = 'denagate_news'): array
{
    return ['id' => $id, 'username' => $username, 'type' => 'channel', 'title' => 'Official channel'];
}

function officialChannelPost(int $id, array $extra = []): array
{
    return [...[
        'chat' => officialChannelChat(),
        'message_id' => $id,
        'date' => 1800000000 + $id,
        'text' => "عنوان {$id}\nمتن کامل",
    ], ...$extra];
}

function officialChannelForward(int $id, array $extra = []): array
{
    return [
        'message_id' => 999,
        'from' => ['id' => 991201, 'first_name' => 'Operator', 'is_bot' => false],
        'chat' => ['id' => 991201, 'type' => 'private'],
        'date' => 1800001000,
        'forward_origin' => ['type' => 'channel', 'chat' => officialChannelChat(), 'message_id' => $id, 'date' => 1800000000 + $id],
        ...$extra,
    ];
}

function configureOfficialChannel(User $root): OfficialChannelPosts
{
    $posts = app(OfficialChannelPosts::class);
    $posts->configure($root->id, null, ['id' => -1001234567890, 'username' => 'denagate_news']);

    return $posts;
}

it('starts disconnected and never mutates settings for an ordinary account', function (): void {
    $posts = app(OfficialChannelPosts::class);
    expect($posts->ready())->toBeTrue()
        ->and($posts->current())->toBeNull()
        ->and($posts->latest())->toBe([]);

    $posts->record(officialChannelPost(1), 100);
    expect(DB::table('official_channel_posts')->count())->toBe(0);

    $member = User::factory()->create();
    expect(fn () => $posts->configure($member->id, null, ['id' => -1001234567890, 'username' => 'denagate_news']))
        ->toThrow(AuthorizationException::class);
    expect(fn () => $posts->import($member->id, officialChannelForward(1, ['text' => 'test'])))
        ->toThrow(AuthorizationException::class);
});

it('accepts only the configured public channel and projects ten recent meaningful titles', function (): void {
    $posts = configureOfficialChannel(officialChannelRoot());

    foreach (range(1, 12) as $id) {
        $posts->record(officialChannelPost($id), $id);
    }
    $posts->record(officialChannelPost(13, ['text' => null, 'caption' => "\n  آموزش اتصال  \nجزئیات"]), 13);
    $posts->record(officialChannelPost(14, ['text' => null]), 14);
    $posts->record(officialChannelPost(15, ['chat' => officialChannelChat(-1009876543210)]), 15);
    $posts->record(officialChannelPost(16, ['chat' => officialChannelChat(username: 'another_channel')]), 16);

    $latest = $posts->latest();
    expect($latest)->toHaveCount(10)
        ->and($latest[0])->toBe([
            'title' => 'آموزش اتصال',
            'published_at' => 1800000013,
            'url' => 'https://t.me/denagate_news/13',
        ])
        ->and($latest[9]['url'])->toBe('https://t.me/denagate_news/4')
        ->and(DB::table('official_channel_posts')->count())->toBe(14);
});

it('handles duplicate deliveries, out of order edits and removed captions without stale titles', function (): void {
    $posts = configureOfficialChannel(officialChannelRoot());
    $posts->record(officialChannelPost(1), 100);
    $posts->record(officialChannelPost(1, ['edit_date' => 1800000050, 'text' => 'edited']), 102);
    $posts->record(officialChannelPost(1, ['edit_date' => 1800000050, 'text' => 'older update']), 101);
    $posts->record(officialChannelPost(1), 100);
    expect($posts->latest()[0]['title'])->toBe('edited')
        ->and(DB::table('official_channel_posts')->count())->toBe(1);

    $posts->record(officialChannelPost(1, ['edit_date' => 1800000060, 'text' => null]), 103);
    $posts->record(officialChannelPost(1), 100);
    expect($posts->latest())->toBe([]);
});

it('imports authentic older forwards once without overwriting later observations', function (): void {
    $root = officialChannelRoot();
    $posts = configureOfficialChannel($root);
    $forward = officialChannelForward(10, ['caption' => "عنوان تاریخی\nجزئیات"]);
    expect($posts->import($root->id, $forward))->toBeTrue()
        ->and($posts->import($root->id, $forward))->toBeTrue();
    $posts->record(officialChannelPost(10, ['text' => 'live title']), 99);
    expect($posts->import($root->id, $forward))->toBeTrue()
        ->and($posts->latest()[0]['title'])->toBe('live title')
        ->and(DB::table('official_channel_posts')->count())->toBe(1);

    $invalid = $forward;
    $invalid['forward_origin']['chat'] = officialChannelChat(-1001111111111);
    expect($posts->import($root->id, $invalid))->toBeFalse();

    $posts->configure($root->id, $posts->current(), ['id' => -1001111111111, 'username' => 'new_channel']);
    expect($posts->latest())->toBe([])
        ->and(DB::table('official_channel_posts')->count())->toBe(1);
});

it('isolates authenticated Sales channel updates from the normal router and contact tracking', function (): void {
    $posts = configureOfficialChannel(officialChannelRoot());
    $processor = new class implements ProcessSalesTelegramUpdate
    {
        public int $count = 0;

        public function handle(): void
        {
            $this->count++;
        }
    };
    $this->app->instance(ProcessSalesTelegramUpdate::class, $processor);

    $uri = '/api/telegram/sales/webhook';
    $headers = ['X-Telegram-Bot-Api-Secret-Token' => 'sales-secret'];
    $payload = ['update_id' => 100, 'channel_post' => officialChannelPost(1)];
    Http::fake(['https://api.telegram.org/bot100002:sales-bot/setMessageReaction' => Http::response(['ok' => true, 'result' => true])]);

    $this->postJson($uri, $payload, ['X-Telegram-Bot-Api-Secret-Token' => 'wrong'])->assertForbidden();
    $this->postJson($uri, $payload, $headers)->assertNoContent();
    $this->postJson($uri, $payload, $headers)->assertNoContent();
    $this->postJson($uri, ['update_id' => 101, 'edited_channel_post' => officialChannelPost(1, [
        'edit_date' => 1800000100, 'text' => 'ویرایش‌شده',
    ])], $headers)->assertNoContent();
    $this->postJson($uri, ['update_id' => 102, 'message' => ['text' => 'normal message']], $headers)->assertNoContent();

    expect($processor->count)->toBe(1)
        ->and($posts->latest()[0]['title'])->toBe('ویرایش‌شده')
        ->and(DB::table('official_channel_posts')->count())->toBe(1)
        ->and(DB::table('telegram_bot_contacts')->count())->toBe(0);
    Http::assertSentCount(1);
    Http::assertSent(static fn (Request $request): bool => $request->url() === 'https://api.telegram.org/bot100002:sales-bot/setMessageReaction'
        && $request->method() === 'POST'
        && $request->data() === [
            'chat_id' => -1001234567890,
            'message_id' => 1,
            'reaction' => [['type' => 'emoji', 'emoji' => '❤']],
        ]);
});

it('keeps the webhook safe before migration and only claims the scoped channel update', function (): void {
    Schema::drop('official_channel_posts');
    $this->postJson('/api/telegram/sales/webhook', [
        'update_id' => 103, 'channel_post' => officialChannelPost(1),
    ], ['X-Telegram-Bot-Api-Secret-Token' => 'sales-secret'])->assertNoContent();

    expect(app(OfficialChannelPosts::class)->latest())->toBe([]);
    Http::assertNothingSent();
});

it('requires a private root confirmation and explicit import mode on the Admin bot', function (): void {
    $root = officialChannelRoot();
    $posts = app(OfficialChannelPosts::class);
    $bot = Nutgram::fake();
    require base_path('app/Interfaces/Telegram/routes/admin.php');
    $bot->setCommonUser(TelegramUser::make(991201, false, 'Operator'));
    $bot->setCommonChat(Chat::make(991201, ChatType::PRIVATE));

    $normal = new class implements ProcessTelegramUpdate
    {
        public int $count = 0;

        public function handle(): void
        {
            $this->count++;
        }
    };
    $this->app->instance(ProcessTelegramUpdate::class, $normal);
    $this->app->instance(Nutgram::class, $bot);

    $uri = '/api/telegram/admin/webhook';
    $headers = ['X-Telegram-Bot-Api-Secret-Token' => 'admin-secret'];
    $forward = officialChannelForward(10, ['caption' => 'مطلب قدیمی']);
    $this->postJson($uri, ['update_id' => 200, 'message' => $forward], $headers)->assertNoContent();
    expect($normal->count)->toBe(1)->and($posts->current())->toBeNull();

    $bot->hearCallbackQueryData('admin:channel:connect')->reply();
    $this->postJson($uri, ['update_id' => 201, 'message' => $forward], $headers)->assertNoContent();
    $draft = Cache::get(OfficialChannelHandler::draftKey(991201));
    expect($draft['mode'])->toBe('confirm')
        ->and($posts->current())->toBeNull();
    $bot->hearCallbackQueryData('admin:channel:apply:'.str_repeat('f', 32))->reply();
    expect($posts->current())->toBeNull();
    $bot->hearCallbackQueryData('admin:channel:apply:'.$draft['token'])->reply();
    $bot->hearCallbackQueryData('admin:channel:apply:'.$draft['token'])->reply();
    expect($posts->current()['username'])->toBe('denagate_news');

    $bot->hearCallbackQueryData('admin:channel:import')->reply();
    $this->postJson($uri, ['update_id' => 202, 'message' => $forward], $headers)->assertNoContent();
    expect($posts->latest()[0]['title'])->toBe('مطلب قدیمی');
    $root->removeRole('super-admin');
    $this->postJson($uri, ['update_id' => 203, 'message' => officialChannelForward(11, ['text' => 'unauthorized'])], $headers)->assertNoContent();
    expect($posts->latest())->toHaveCount(1);
});

it('reacts to new media even without a title and uses the configured emoji', function (): void {
    $posts = configureOfficialChannel(officialChannelRoot());
    config()->set('telegram.sales.channel_reaction', '🔥');
    Http::fake(['https://api.telegram.org/bot100002:sales-bot/setMessageReaction' => Http::response(['ok' => true, 'result' => true])]);

    $this->postJson('/api/telegram/sales/webhook', [
        'update_id' => 300,
        'channel_post' => officialChannelPost(7, ['text' => null, 'photo' => [['file_id' => 'test-photo']]]),
    ], ['X-Telegram-Bot-Api-Secret-Token' => 'sales-secret'])->assertNoContent();

    expect($posts->latest())->toBe([])
        ->and(DB::table('official_channel_posts')->where('message_id', 7)->exists())->toBeTrue();
    Http::assertSentCount(1);
    Http::assertSent(static fn (Request $request): bool => $request['message_id'] === 7
        && $request['reaction'] === [['type' => 'emoji', 'emoji' => '🔥']]);
});

it('never reacts to a foreign or disconnected channel, invalid post, edit, or historical import', function (): void {
    $root = officialChannelRoot();
    $posts = configureOfficialChannel($root);
    Http::fake();
    $uri = '/api/telegram/sales/webhook';
    $headers = ['X-Telegram-Bot-Api-Secret-Token' => 'sales-secret'];

    foreach ([
        officialChannelPost(1, ['chat' => officialChannelChat(-1009876543210)]),
        officialChannelPost(2, ['chat' => officialChannelChat(username: 'another_channel')]),
        officialChannelPost(0),
        officialChannelPost(4, ['date' => 0]),
    ] as $i => $post) {
        $this->postJson($uri, ['update_id' => 310 + $i, 'channel_post' => $post], $headers)->assertNoContent();
    }

    $this->postJson($uri, ['update_id' => 320, 'edited_channel_post' => officialChannelPost(5)], $headers)->assertNoContent();
    expect($posts->import($root->id, officialChannelForward(6, ['caption' => 'مطلب قدیمی'])))->toBeTrue();
    $posts->configure($root->id, $posts->current(), null);
    $this->postJson($uri, ['update_id' => 321, 'channel_post' => officialChannelPost(7)], $headers)->assertNoContent();

    expect(DB::table('official_channel_posts')->orderBy('message_id')->pluck('message_id')->all())->toBe([5, 6]);
    Http::assertNothingSent();
});

it('can disable automatic reactions independently of channel intake', function (): void {
    $posts = configureOfficialChannel(officialChannelRoot());
    config()->set('telegram.sales.channel_reaction', '');
    Http::fake();

    $this->postJson('/api/telegram/sales/webhook', [
        'update_id' => 330, 'channel_post' => officialChannelPost(8),
    ], ['X-Telegram-Bot-Api-Secret-Token' => 'sales-secret'])->assertNoContent();

    expect($posts->latest()[0]['title'])->toBe('عنوان 8');
    Http::assertNothingSent();
});

it('keeps durable intake and acknowledges once even when Telegram rejects the reaction', function (int $status): void {
    $posts = configureOfficialChannel(officialChannelRoot());
    Http::fake(['https://api.telegram.org/bot100002:sales-bot/setMessageReaction' => Http::response([
        'ok' => false, 'description' => 'private Telegram response',
    ], $status)]);
    $warnings = [];
    Event::listen(MessageLogged::class, static function (MessageLogged $event) use (&$warnings): void {
        if ($event->level === 'warning' && str_starts_with($event->message, 'Official channel reaction')) {
            $warnings[] = [$event->message, $event->context];
        }
    });
    $payload = ['update_id' => 340, 'channel_post' => officialChannelPost(9)];
    $uri = '/api/telegram/sales/webhook';
    $headers = ['X-Telegram-Bot-Api-Secret-Token' => 'sales-secret'];

    $this->postJson($uri, $payload, $headers)->assertNoContent();
    $this->postJson($uri, $payload, $headers)->assertNoContent();
    expect($posts->latest()[0]['title'])->toBe('عنوان 9')
        ->and(DB::table('telegram_updates')->where('bot_key', 'sales')->where('update_id', 340)->value('status'))->toBe('processed');
    Http::assertSentCount(1);
    expect($warnings)->toBe([['Official channel reaction rejected.', ['http_status' => $status]]]);
})->with([400, 429, 503]);

it('does not replay intake or leak credentials when the reaction transport fails', function (): void {
    $posts = configureOfficialChannel(officialChannelRoot());
    $attempts = 0;
    Http::fake(function () use (&$attempts): never {
        $attempts++;

        throw new ConnectionException('private token 100002:sales-bot');
    });
    $warnings = [];
    Event::listen(MessageLogged::class, static function (MessageLogged $event) use (&$warnings): void {
        if ($event->level === 'warning' && str_starts_with($event->message, 'Official channel reaction')) {
            $warnings[] = [$event->message, $event->context];
        }
    });
    $payload = ['update_id' => 350, 'channel_post' => officialChannelPost(10)];
    $uri = '/api/telegram/sales/webhook';
    $headers = ['X-Telegram-Bot-Api-Secret-Token' => 'sales-secret'];

    $this->postJson($uri, $payload, $headers)->assertNoContent();
    $this->postJson($uri, $payload, $headers)->assertNoContent();
    expect($posts->latest()[0]['title'])->toBe('عنوان 10')
        ->and($attempts)->toBe(1)
        ->and(DB::table('telegram_updates')->where('bot_key', 'sales')->where('update_id', 350)->value('status'))->toBe('processed');
    expect($warnings)->toBe([['Official channel reaction unavailable.', ['exception_type' => ConnectionException::class]]]);
});

function enableOfficialChannelButton(): void
{
    config()->set([
        'telegram.sales.channel_button_enabled' => true,
        'telegram.sales.bot_username' => 'DenaGateSalesBot',
    ]);
}

function freshOfficialChannelPost(int $id, array $extra = []): array
{
    return officialChannelPost($id, ['date' => now()->timestamp, ...$extra]);
}

it('adds exactly one default-style URL button for a fresh official post while retaining its reaction and title', function (): void {
    $posts = configureOfficialChannel(officialChannelRoot());
    enableOfficialChannelButton();
    Http::fake([
        'https://api.telegram.org/bot100002:sales-bot/editMessageReplyMarkup' => Http::response(['ok' => true, 'result' => ['message_id' => 21]]),
        'https://api.telegram.org/bot100002:sales-bot/setMessageReaction' => Http::response(['ok' => true, 'result' => true]),
    ]);
    $uri = '/api/telegram/sales/webhook';
    $headers = ['X-Telegram-Bot-Api-Secret-Token' => 'sales-secret'];
    $payload = ['update_id' => 400, 'channel_post' => freshOfficialChannelPost(21)];
    $this->postJson($uri, $payload, ['X-Telegram-Bot-Api-Secret-Token' => 'wrong'])->assertForbidden();
    $this->postJson($uri, $payload, $headers)->assertNoContent();
    $this->postJson($uri, $payload, $headers)->assertNoContent();
    $this->postJson($uri, ['update_id' => 401, 'edited_channel_post' => freshOfficialChannelPost(21, [
        'edit_date' => now()->timestamp + 1, 'text' => 'edited',
    ])], $headers)->assertNoContent();

    Http::assertSentCount(2);
    Http::assertSent(static fn (Request $request): bool => $request->url() === 'https://api.telegram.org/bot100002:sales-bot/editMessageReplyMarkup'
        && $request->method() === 'POST' && $request->data() === [
            'chat_id' => -1001234567890,
            'message_id' => 21,
            'reply_markup' => ['inline_keyboard' => [[['text' => '🚀 ورود به دناگیت', 'url' => 'https://t.me/DenaGateSalesBot']]]],
        ]);
    Http::assertSent(static fn (Request $request): bool => str_ends_with($request->url(), '/setMessageReaction'));
    expect($posts->latest()[0]['title'])->toBe('edited');
});

it('preserves manual markup and avoids editing albums, delayed posts and observed edits', function (array $extra): void {
    $posts = configureOfficialChannel(officialChannelRoot());
    enableOfficialChannelButton();
    Http::fake(['*' => Http::response(['ok' => true, 'result' => true])]);
    $this->postJson('/api/telegram/sales/webhook', [
        'update_id' => 410, 'channel_post' => freshOfficialChannelPost(22, $extra),
    ], ['X-Telegram-Bot-Api-Secret-Token' => 'sales-secret'])->assertNoContent();
    Http::assertSentCount(1);
    Http::assertNotSent(static fn (Request $request): bool => str_ends_with($request->url(), '/editMessageReplyMarkup'));
    expect($posts->latest()[0]['title'])->toBe('عنوان 22');
})->with([
    [['reply_markup' => ['inline_keyboard' => [[['text' => 'Manual', 'url' => 'https://example.com']]]]]],
    [['reply_markup' => null]],
    [['media_group_id' => 'album-1']],
    [['date' => 1]],
    [['edit_date' => 2000000000]],
]);

it('uses the post identity as a one-shot fence even with another webhook update ID or prior edit', function (): void {
    configureOfficialChannel(officialChannelRoot());
    enableOfficialChannelButton();
    config()->set('telegram.sales.channel_reaction', '');
    Http::fake(['*' => Http::response(['ok' => true, 'result' => ['message_id' => 23]])]);
    $uri = '/api/telegram/sales/webhook';
    $headers = ['X-Telegram-Bot-Api-Secret-Token' => 'sales-secret'];
    $this->postJson($uri, ['update_id' => 420, 'channel_post' => freshOfficialChannelPost(23)], $headers)->assertNoContent();
    // Simulate a lost webhook acknowledgement / failed receipt and redelivery.
    DB::table('telegram_updates')->where('bot_key', 'sales')->where('update_id', 420)->update(['status' => 'failed']);
    $this->postJson($uri, ['update_id' => 420, 'channel_post' => freshOfficialChannelPost(23)], $headers)->assertNoContent();
    $this->postJson($uri, ['update_id' => 421, 'channel_post' => freshOfficialChannelPost(23)], $headers)->assertNoContent();
    $this->postJson($uri, ['update_id' => 423, 'edited_channel_post' => freshOfficialChannelPost(24, [
        'edit_date' => now()->timestamp + 1, 'reply_markup' => ['inline_keyboard' => [[['text' => 'Manual', 'url' => 'https://example.com']]]],
    ])], $headers)->assertNoContent();
    $this->postJson($uri, ['update_id' => 422, 'channel_post' => freshOfficialChannelPost(24)], $headers)->assertNoContent();
    Http::assertSentCount(1);
});

it('does not send markup to other channels, historical imports, or with an invalid username or disabled switch', function (): void {
    $root = officialChannelRoot();
    $posts = configureOfficialChannel($root);
    enableOfficialChannelButton();
    config()->set('telegram.sales.channel_reaction', '');
    Http::fake();
    $uri = '/api/telegram/sales/webhook';
    $headers = ['X-Telegram-Bot-Api-Secret-Token' => 'sales-secret'];
    $this->postJson($uri, ['update_id' => 430, 'channel_post' => freshOfficialChannelPost(25, ['chat' => officialChannelChat(-1009876543210)])], $headers)->assertNoContent();
    expect($posts->import($root->id, officialChannelForward(26, ['text' => 'old'])))->toBeTrue();
    config()->set('telegram.sales.bot_username', 'https://evil.example');
    $this->postJson($uri, ['update_id' => 431, 'channel_post' => freshOfficialChannelPost(27)], $headers)->assertNoContent();
    config()->set('telegram.sales.bot_username', 'DenaGateSalesBot');
    config()->set('telegram.sales.channel_button_enabled', false);
    $this->postJson($uri, ['update_id' => 432, 'channel_post' => freshOfficialChannelPost(28)], $headers)->assertNoContent();
    config()->set('telegram.sales.channel_button_enabled', true);
    $posts->configure($root->id, $posts->current(), null);
    $this->postJson($uri, ['update_id' => 433, 'channel_post' => freshOfficialChannelPost(29)], $headers)->assertNoContent();
    Http::assertNothingSent();
});

it('still records a media post and reacts if editing is forbidden or the button request times out', function (bool $timeout): void {
    $posts = configureOfficialChannel(officialChannelRoot());
    enableOfficialChannelButton();
    Http::fake(function (Request $request) use ($timeout) {
        if (str_ends_with($request->url(), '/editMessageReplyMarkup')) {
            if ($timeout) {
                throw new ConnectionException('private token');
            }

            return Http::response(['ok' => false, 'description' => 'private response'], 400);
        }

        return Http::response(['ok' => true, 'result' => true]);
    });
    $warnings = [];
    Event::listen(MessageLogged::class, static function (MessageLogged $event) use (&$warnings): void {
        if ($event->level === 'warning' && str_starts_with($event->message, 'Official channel button')) {
            $warnings[] = [$event->message, $event->context];
        }
    });
    $payload = ['update_id' => 440, 'channel_post' => freshOfficialChannelPost(30, ['text' => null, 'caption' => 'Photo', 'photo' => [['file_id' => 'photo']]])];
    $uri = '/api/telegram/sales/webhook';
    $headers = ['X-Telegram-Bot-Api-Secret-Token' => 'sales-secret'];
    $this->postJson($uri, $payload, $headers)->assertNoContent();
    $this->postJson($uri, $payload, $headers)->assertNoContent();
    expect($posts->latest()[0]['title'])->toBe('Photo')
        ->and(DB::table('telegram_updates')->where('bot_key', 'sales')->where('update_id', 440)->value('status'))->toBe('processed')
        ->and($warnings)->toBe($timeout
            ? [['Official channel button unavailable.', ['exception_type' => ConnectionException::class]]]
            : [['Official channel button rejected.', ['http_status' => 400]]]);
    Http::assertSent(static fn (Request $request): bool => str_ends_with($request->url(), '/setMessageReaction'));
})->with([false, true]);
