<?php

declare(strict_types=1);

use App\Interfaces\Telegram\Support\ReplyMenuLabels;
use App\Modules\Identity\Infrastructure\Models\TelegramAccount;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Provisioning\Application\ManageResellerWhiteLabel;
use App\Modules\Provisioning\Jobs\SaveResellerWhiteLabelJob;
use GuzzleHttp\Psr7\Request as TelegramRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ChatType;
use SergiX44\Nutgram\Telegram\Types\Chat\Chat;
use SergiX44\Nutgram\Telegram\Types\User\User as TelegramUser;
use SergiX44\Nutgram\Testing\FakeNutgram;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('telegram.sales.enabled', true);
    config()->set('services.remnawave.writes_enabled', true);
    config()->set('services.remnawave.url', 'https://white-label.example.test');
    config()->set('services.remnawave.token', 'fake-token');
    Role::findOrCreate('reseller', 'web');
    $route = new Route('POST', 'api/telegram/sales/webhook', static fn (): null => null);
    $route->defaults('bot_key', 'sales');
    $route->bind(request());
    request()->setRouteResolver(static fn (): Route => $route);
    Queue::fake();
    Http::preventStrayRequests();
});

function wl02Bot(User $user, int $telegramId): Nutgram
{
    TelegramAccount::query()->create(['telegram_user_id' => $telegramId, 'user_id' => $user->id]);
    $bot = Nutgram::fake();
    require base_path('app/Interfaces/Telegram/routes/sales.php');
    $bot->setCommonUser(TelegramUser::make($telegramId, false, 'Reseller'));
    $bot->setCommonChat(Chat::make($telegramId, ChatType::PRIVATE));

    return $bot;
}

function wl02Markup(TelegramRequest $request): string
{
    $data = FakeNutgram::getActualData($request);
    $markup = $data['reply_markup'] ?? [];

    return is_string($markup) ? $markup : json_encode($markup, JSON_THROW_ON_ERROR);
}

function wl02RichHtml(TelegramRequest $request): string
{
    $data = FakeNutgram::getActualData($request);
    $rich = is_string($data['rich_message'] ?? null)
        ? json_decode($data['rich_message'], true, 512, JSON_THROW_ON_ERROR)
        : ($data['rich_message'] ?? []);

    return (string) ($rich['html'] ?? '');
}

it('opens settings with reports and reseller settings, preserves old report routes, and denies members', function (): void {
    $actor = User::factory()->create();
    $actor->syncRoles(['reseller']);
    $bot = wl02Bot($actor, 962001);
    $bot->hearText(ReplyMenuLabels::SETTINGS)->reply()
        ->assertCalled('sendRichMessage')
        ->assertRaw(static fn (TelegramRequest $request): bool => str_contains(wl02Markup($request), 'sales:report:30')
            && str_contains(wl02Markup($request), 'sales:wl:show'));
    $bot->hearCallbackQueryData('sales:wl:show')->reply()->assertCalled('answerCallbackQuery', 1);
    $bot->hearCallbackQueryData('sales:report:30')->reply()->assertCalled('answerCallbackQuery', 1);
    $actor->syncRoles(['member']);
    $bot->hearCallbackQueryData('sales:wl:edit:title')->reply()->assertCalled('answerCallbackQuery', 1);
    expect(Cache::has('telegram:sales:wl:draft:'.$actor->id))->toBeFalse();
    Queue::assertNothingPushed();
    Http::assertNothingSent();
});

it('previews valid edits, rejects a forged confirmation, and consumes a real confirmation once', function (): void {
    $actor = User::factory()->create();
    $actor->syncRoles(['reseller']);
    $other = User::factory()->create();
    $other->syncRoles(['reseller']);
    $bot = wl02Bot($actor, 962002);
    $otherBot = wl02Bot($other, 962003);

    $bot->hearCallbackQueryData('sales:wl:edit:support')->reply()
        ->assertRaw(static fn (TelegramRequest $request): bool => str_contains(wl02RichHtml($request), 'بدون @'), index: 1);
    foreach (['http://bad.example.test', 'https://t.me/support_example', '@support_example', 'abc', 'a/bcd', 'a bcd', '1abcd', str_repeat('a', 33)] as $invalid) {
        $bot->hearText($invalid)->reply();
        expect(Cache::get('telegram:sales:wl:draft:'.$actor->id)['step'])->toBe('input');
    }
    $bot->hearText('support_example')->reply()->assertCalled('sendRichMessage')
        ->assertRaw(static fn (TelegramRequest $request): bool => str_contains(wl02RichHtml($request), '<a href="https://t.me/support_example">https://t.me/support_example</a>'));
    $draft = Cache::get('telegram:sales:wl:draft:'.$actor->id);
    expect($draft['step'])->toBe('confirm')->and($draft['supportUrl'])->toBe('https://t.me/support_example');
    $token = $draft['token'];
    Queue::assertNothingPushed();
    $otherBot->hearCallbackQueryData('sales:wl:save:'.$token)->reply();
    Queue::assertNothingPushed();
    $bot->hearCallbackQueryData('sales:wl:save:'.$token)->reply();
    $bot->hearCallbackQueryData('sales:wl:save:'.$token)->reply();
    Queue::assertPushed(SaveResellerWhiteLabelJob::class, 1);
    Queue::assertPushed(SaveResellerWhiteLabelJob::class, static fn (SaveResellerWhiteLabelJob $job): bool => $job->actorId === $actor->id && $job->telegramId === 962002 && $job->supportUrl === 'https://t.me/support_example');
    expect(Cache::get('telegram:sales:wl:draft:'.$actor->id))->toBeNull()
        ->and(DB::table('provisioning_reseller_external_squads')->count())->toBe(0);
    Http::assertNothingSent();
});

it('preserves existing support links, renders clickable native fallback, and clears a link explicitly', function (): void {
    $actor = User::factory()->create();
    $actor->syncRoles(['reseller']);
    $bot = wl02Bot($actor, 962008);
    $legacy = 'https://support.example.test/contact?a=1&b=2';
    DB::table('provisioning_reseller_external_squads')->insert([
        'reseller_user_id' => $actor->id, 'remote_name' => 'dg-wl-legacy',
        'remote_uuid' => '550e8400-e29b-41d4-a716-446655440000', 'support_url' => $legacy,
        'state' => 'ready', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $anchor = '<a href="https://support.example.test/contact?a=1&amp;b=2">https://support.example.test/contact?a=1&amp;b=2</a>';
    $bot->hearCallbackQueryData('sales:wl:show')->reply()
        ->assertRaw(static fn (TelegramRequest $request): bool => str_contains(wl02RichHtml($request), $anchor), index: 1);
    $bot->hearCallbackQueryData('sales:wl:show')
        ->willReceive(true)
        ->willReceive([], false)
        ->reply()
        ->assertRaw(static function (TelegramRequest $request) use ($anchor): bool {
            $data = FakeNutgram::getActualData($request);

            return ! isset($data['rich_message']) && str_contains($data['text'] ?? '', $anchor);
        }, index: 2);
    $bot->hearCallbackQueryData('sales:wl:edit:title')->reply();
    $bot->hearText('نام جدید')->reply();
    expect(Cache::get('telegram:sales:wl:draft:'.$actor->id)['supportUrl'])->toBe($legacy);
    $bot->hearCallbackQueryData('sales:wl:edit:support')->reply();
    $bot->hearText('-')->reply()
        ->assertRaw(static fn (TelegramRequest $request): bool => str_contains(wl02RichHtml($request), 'بدون لینک اختصاصی'));
    expect(Cache::get('telegram:sales:wl:draft:'.$actor->id)['supportUrl'])->toBeNull();
    Queue::assertNothingPushed();
    Http::assertNothingSent();
});

it('clears pending input on navigation and never submits a cancelled or role-revoked confirmation', function (): void {
    $actor = User::factory()->create();
    $actor->syncRoles(['reseller']);
    $bot = wl02Bot($actor, 962004);
    $bot->hearCallbackQueryData('sales:wl:edit:title')->reply();
    $bot->hearText('نام برند')->reply();
    $token = Cache::get('telegram:sales:wl:draft:'.$actor->id)['token'];
    $bot->hearText(ReplyMenuLabels::SETTINGS)->reply();
    $bot->hearCallbackQueryData('sales:wl:save:'.$token)->reply();
    $bot->hearCallbackQueryData('sales:wl:reset')->reply();
    $token = Cache::get('telegram:sales:wl:draft:'.$actor->id)['token'];
    $actor->syncRoles(['member']);
    $bot->hearCallbackQueryData('sales:wl:save:'.$token)->reply();
    Queue::assertNothingPushed();
    Http::assertNothingSent();
});

it('executes a fresh queued edit through the shared action and verifies the provider result', function (): void {
    $actor = User::factory()->create();
    $actor->syncRoles(['reseller']);
    $bot = wl02Bot($actor, 962005);
    $uuid = '550e8400-e29b-41d4-a716-446655440000';
    DB::table('provisioning_reseller_external_squads')->insert([
        'reseller_user_id' => $actor->id, 'remote_name' => 'dg-wl-test', 'remote_uuid' => $uuid,
        'state' => 'ready', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $bot->hearCallbackQueryData('sales:wl:edit:title')->reply();
    $bot->hearText('نام برند')->reply();
    $token = Cache::get('telegram:sales:wl:draft:'.$actor->id)['token'];
    $bot->hearCallbackQueryData('sales:wl:save:'.$token)->reply();
    $job = Queue::pushed(SaveResellerWhiteLabelJob::class)->first();
    expect($job)->toBeInstanceOf(SaveResellerWhiteLabelJob::class);
    $remote = ['uuid' => $uuid, 'name' => 'dg-wl-test', 'responseHeadersAdd' => [], 'responseHeadersRemove' => []];
    Http::fake(function (Request $request) use (&$remote) {
        if ($request->method() === 'PATCH') {
            $data = json_decode($request->body(), true, 512, JSON_THROW_ON_ERROR);
            $remote['responseHeadersAdd'] = $data['responseHeadersAdd'];
            $remote['responseHeadersRemove'] = $data['responseHeadersRemove'];
        }

        return Http::response(['response' => $remote]);
    });
    $job->handle(app(ManageResellerWhiteLabel::class));
    expect(DB::table('provisioning_reseller_external_squads')->where('reseller_user_id', $actor->id)->value('title'))->toBe('نام برند')
        ->and(Cache::get(SaveResellerWhiteLabelJob::receiptKey($actor->id))['status'])->toBe('saved');
    Http::assertSentCount(3);
    $job->handle(app(ManageResellerWhiteLabel::class));
    Http::assertSentCount(3);
});

it('rejects a stale queued edit after role loss without contacting the provider', function (): void {
    $actor = User::factory()->create();
    $actor->syncRoles(['reseller']);
    $bot = wl02Bot($actor, 962006);
    $bot->hearCallbackQueryData('sales:wl:edit:title')->reply();
    $bot->hearText('نام برند')->reply();
    $token = Cache::get('telegram:sales:wl:draft:'.$actor->id)['token'];
    $bot->hearCallbackQueryData('sales:wl:save:'.$token)->reply();
    $job = Queue::pushed(SaveResellerWhiteLabelJob::class)->first();
    $actor->syncRoles(['member']);
    $job->handle(app(ManageResellerWhiteLabel::class));
    expect(Cache::get(SaveResellerWhiteLabelJob::receiptKey($actor->id))['status'])->toBe('failed')
        ->and(DB::table('provisioning_reseller_external_squads')->count())->toBe(0);
    Http::assertNothingSent();
});

it('does not execute a queued confirmation after the persisted settings have changed', function (): void {
    $actor = User::factory()->create();
    $actor->syncRoles(['reseller']);
    $bot = wl02Bot($actor, 962007);
    $bot->hearCallbackQueryData('sales:wl:edit:title')->reply();
    $bot->hearText('old confirmation')->reply();
    $token = Cache::get('telegram:sales:wl:draft:'.$actor->id)['token'];
    $bot->hearCallbackQueryData('sales:wl:save:'.$token)->reply();
    $job = Queue::pushed(SaveResellerWhiteLabelJob::class)->first();
    DB::table('provisioning_reseller_external_squads')->insert([
        'reseller_user_id' => $actor->id, 'remote_name' => 'dg-wl-test',
        'remote_uuid' => '550e8400-e29b-41d4-a716-446655440000', 'title' => 'newer',
        'state' => 'ready', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $job->handle(app(ManageResellerWhiteLabel::class));
    expect(Cache::get(SaveResellerWhiteLabelJob::receiptKey($actor->id))['status'])->toBe('failed')
        ->and(DB::table('provisioning_reseller_external_squads')->where('reseller_user_id', $actor->id)->value('title'))->toBe('newer');
    Http::assertNothingSent();
});
