<?php

declare(strict_types=1);

use App\Interfaces\Telegram\Jobs\TestDenizSupportProfile;
use App\Interfaces\Telegram\Processing\TelegramBotContext;
use App\Modules\AI\Application\AskAssistant;
use App\Modules\AI\Application\DenizKnowledge;
use App\Modules\AI\Application\DenizSupportProfile;
use App\Modules\Identity\Application\ResolveTelegramActor;
use App\Modules\Identity\Infrastructure\Models\TelegramAccount;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Settings\DenizBusinessSupportSettings;
use App\Settings\DenizSupportProfileSettings;
use GuzzleHttp\Psr7\Request;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ChatType;
use SergiX44\Nutgram\Telegram\Types\Chat\Chat;
use SergiX44\Nutgram\Telegram\Types\User\User as TelegramUser;
use SergiX44\Nutgram\Testing\FakeNutgram;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('super_admin.telegram_ids', ['191101', '191103']);
    config()->set('nutgram.token', '100001:admin-bot');
    Http::preventStrayRequests();
    Http::fake([]);
    $route = new Route('POST', 'api/telegram/admin/webhook', static fn (): null => null);
    $route->defaults('bot_key', TelegramBotContext::ADMIN);
    $route->bind(request());
    request()->setRouteResolver(static fn (): Route => $route);
});

function denizBusinessAdminBot(User $user, int $telegramId = 191101): Nutgram
{
    TelegramAccount::query()->create(['user_id' => $user->id, 'telegram_user_id' => $telegramId]);
    $bot = Nutgram::fake();
    require base_path('app/Interfaces/Telegram/routes/admin.php');
    $bot->setCommonUser(TelegramUser::make($telegramId, false, 'Operator'));
    $bot->setCommonChat(Chat::make($telegramId, ChatType::PRIVATE));

    return $bot;
}

function denizBusinessSettingsPayload(Request $request): array
{
    $data = FakeNutgram::getActualData($request);
    if (is_string($data['reply_markup'] ?? null)) {
        $data['reply_markup'] = json_decode($data['reply_markup'], true, flags: JSON_THROW_ON_ERROR);
    }

    return $data;
}

it('exposes a root-only toggle under system settings and saves only after one-use confirmation', function (): void {
    $root = User::factory()->create(['is_active' => true]);
    $root->syncRoles(['super-admin']);
    $bot = denizBusinessAdminBot($root);

    $bot->hearCallbackQueryData('admin:welcome:show')->reply()->assertRaw(
        static fn (Request $request): bool => str_contains(
            json_encode(denizBusinessSettingsPayload($request)['reply_markup'], JSON_THROW_ON_ERROR),
            'admin:deniz-support:show',
        ), index: 1,
    );

    $bot->hearCallbackQueryData('admin:deniz-support:show')->reply()->assertRaw(
        static fn (Request $request): bool => str_contains(
            json_encode(denizBusinessSettingsPayload($request)['reply_markup'], JSON_THROW_ON_ERROR),
            'admin:deniz-support:prepare:on',
        ), index: 1,
    );

    $bot->hearCallbackQueryData('admin:deniz-support:prepare:on')->reply();
    $key = TelegramBotContext::current()->cacheKey('admin:deniz-support:confirm:'.$root->id);
    $draft = Cache::get($key);

    expect($draft['old'])->toBeFalse()
        ->and($draft['next'])->toBeTrue()
        ->and(DenizBusinessSupportSettings::isEnabled())->toBeFalse();

    $bot->hearCallbackQueryData('admin:deniz-support:apply:'.$draft['token'])->reply();
    expect(DenizBusinessSupportSettings::isEnabled())->toBeTrue()
        ->and(DB::table('settings')->where('group', 'deniz_business_support')->count())->toBe(1);

    $bot->hearCallbackQueryData('admin:deniz-support:apply:'.$draft['token'])->reply();
    expect(DenizBusinessSupportSettings::isEnabled())->toBeTrue();

    $bot->hearCallbackQueryData('admin:deniz-support:prepare:off')->reply();
    $next = Cache::get($key);
    $bot->hearCallbackQueryData('admin:deniz-support:apply:'.$next['token'])->reply();
    expect(DenizBusinessSupportSettings::isEnabled())->toBeFalse();

    Http::assertNothingSent();
});

it('rejects revoked roots and forged confirmations without changing the setting', function (): void {
    $root = User::factory()->create(['is_active' => true]);
    $root->syncRoles(['super-admin']);
    $bot = denizBusinessAdminBot($root);

    $bot->hearCallbackQueryData('admin:deniz-support:prepare:on')->reply();
    $key = TelegramBotContext::current()->cacheKey('admin:deniz-support:confirm:'.$root->id);
    $draft = Cache::get($key);

    $bot->hearCallbackQueryData('admin:deniz-support:apply:'.str_repeat('f', 32))->reply();
    expect(DenizBusinessSupportSettings::isEnabled())->toBeFalse();

    $root->removeRole('super-admin');
    $bot->hearCallbackQueryData('admin:deniz-support:apply:'.$draft['token'])->reply();

    expect(DenizBusinessSupportSettings::isEnabled())->toBeFalse();
    Http::assertNothingSent();
});

it('denies ordinary accounts from viewing or toggling Deniz support', function (): void {
    $user = User::factory()->create(['is_active' => true]);
    $bot = denizBusinessAdminBot($user, 191102);

    $bot->hearCallbackQueryData('admin:deniz-support:show')->reply();
    $bot->hearCallbackQueryData('admin:deniz-support:prepare:on')->reply();
    $bot->hearCallbackQueryData('admin:deniz-support:apply:'.str_repeat('a', 32))->reply();

    expect(DenizBusinessSupportSettings::isEnabled())->toBeFalse()
        ->and(DB::table('settings')->where('group', 'deniz_business_support')->count())->toBe(1);
    Http::assertNothingSent();
});

it('isolates the Business support profile from the existing enable switch and group instructions', function (): void {
    $root = User::factory()->create(['is_active' => true]);
    $root->syncRoles(['super-admin']);
    $bot = denizBusinessAdminBot($root);
    $profiles = app(DenizSupportProfile::class);
    $default = $profiles->current();
    $group = app(DenizKnowledge::class)->instructions();

    expect($default)->toBe(['model' => '', 'guidance' => ''])
        ->and($profiles->effective($default)['guidance'])->toBe(DenizKnowledge::defaultSupportGuidance());

    $bot->hearCallbackQueryData('admin:deniz-support:show')->reply()->assertRaw(
        static fn (Request $request): bool => str_contains(
            json_encode(denizBusinessSettingsPayload($request)['reply_markup'], JSON_THROW_ON_ERROR),
            'admin:deniz-profile:show',
        ) && str_contains(json_encode(denizBusinessSettingsPayload($request)['reply_markup'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'مدل و پرامپت دنیز'), index: 1,
    );
    $bot->hearCallbackQueryData('admin:deniz-profile:model:2')->reply();
    $draft = Cache::get(DenizSupportProfile::draftKey($root->id));
    expect($profiles->current())->toBe($default)
        ->and($draft['next']['model'])->toBe('gapgpt-deepseek-v4.1-flash');

    $bot->hearCallbackQueryData('admin:deniz-profile:apply:'.$draft['token'])->reply();
    expect($profiles->current()['model'])->toBe('gapgpt-deepseek-v4.1-flash')
        ->and(DenizBusinessSupportSettings::isEnabled())->toBeFalse()
        ->and(app(DenizKnowledge::class)->instructions())->toBe($group);
    $bot->hearCallbackQueryData('admin:deniz-profile:apply:'.$draft['token'])->reply();
    expect($profiles->current()['model'])->toBe('gapgpt-deepseek-v4.1-flash');
    Http::assertNothingSent();
});

it('previews, confirms and restores a multiline support-only guidance without changing immutable rules', function (): void {
    $root = User::factory()->create(['is_active' => true]);
    $root->syncRoles(['super-admin']);
    $bot = denizBusinessAdminBot($root);
    require base_path('app/Interfaces/Telegram/routes/legacy_text.php');
    $profiles = app(DenizSupportProfile::class);
    $guidance = "پاسخ کوتاه بده.\nابتدا مسئله را روشن کن.";
    $bot->hearCallbackQueryData('admin:deniz-profile:edit')->reply();
    $bot->hearText('دستورالعمل دنیز: '.$guidance)->reply();
    $draft = Cache::get(DenizSupportProfile::draftKey($root->id));
    expect($draft['next']['guidance'])->toBe($guidance)
        ->and($profiles->current()['guidance'])->toBe('');

    $bot->hearCallbackQueryData('admin:deniz-profile:apply:'.$draft['token'])->reply();
    $effective = $profiles->effective($profiles->current());
    $instructions = app(DenizKnowledge::class)->instructions(true, $effective['guidance']);
    expect($effective['guidance'])->toBe($guidance)
        ->and($instructions)->toContain($guidance, '@denaGateBot', 'پشتیبان انسانی', 'رمز عبور')
        ->and(app(DenizKnowledge::class)->instructions())->not->toContain($guidance);

    $bot->hearCallbackQueryData('admin:deniz-profile:reset')->reply();
    $draft = Cache::get(DenizSupportProfile::draftKey($root->id));
    $bot->hearCallbackQueryData('admin:deniz-profile:apply:'.$draft['token'])->reply();
    expect($profiles->current()['guidance'])->toBe('');
    Http::assertNothingSent();
});

it('refuses invalid model and guidance values, stale changes and revoked profile confirmations', function (): void {
    $root = User::factory()->create(['is_active' => true]);
    $root->syncRoles(['super-admin']);
    $bot = denizBusinessAdminBot($root);
    $profiles = app(DenizSupportProfile::class);
    $old = $profiles->current();

    expect(fn () => $profiles->validate(['model' => 'unknown', 'guidance' => '']))->toThrow(ValidationException::class)
        ->and(fn () => $profiles->validate(['model' => '', 'guidance' => str_repeat('a', 2501)]))->toThrow(ValidationException::class);
    $bot->hearCallbackQueryData('admin:deniz-profile:model:2')->reply();
    $draft = Cache::get(DenizSupportProfile::draftKey($root->id));

    $settings = app(DenizSupportProfileSettings::class);
    $settings->guidance = 'راهنمای دیگر';
    $settings->save();
    $bot->hearCallbackQueryData('admin:deniz-profile:apply:'.$draft['token'])->reply();
    expect($profiles->current())->toBe(['model' => '', 'guidance' => 'راهنمای دیگر']);

    $bot->hearCallbackQueryData('admin:deniz-profile:model:2')->reply();
    $draft = Cache::get(DenizSupportProfile::draftKey($root->id));
    $root->removeRole('super-admin');
    $bot->hearCallbackQueryData('admin:deniz-profile:apply:'.$draft['token'])->reply();
    expect($profiles->current()['model'])->toBe($old['model']);
    Http::assertNothingSent();
});

it('queues an explicit single synthetic test of the unsaved draft and never contacts a customer', function (): void {
    config()->set('denagate_ai.enabled', true);
    config()->set('ai.providers.gapgpt.key', 'test-only');
    config()->set('ai.providers.gapgpt.url', 'https://api.gapgpt.app/v1');
    config()->set('cache.default', 'database');
    config()->set('queue.default', 'database');
    config()->set('queue.connections.database.retry_after', 90);
    Queue::fake();
    Http::fake(['https://api.gapgpt.app/*' => Http::response([
        'id' => 'preview-test', 'object' => 'chat.completion', 'model' => 'gapgpt-deepseek-v4.1-flash',
        'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => 'پاسخ نمونه'], 'finish_reason' => 'stop']],
        'usage' => ['prompt_tokens' => 5, 'completion_tokens' => 6, 'total_tokens' => 11],
    ])]);

    $root = User::factory()->create(['is_active' => true]);
    $root->syncRoles(['super-admin']);
    $bot = denizBusinessAdminBot($root);
    $bot->hearCallbackQueryData('admin:deniz-profile:model:2')->reply();
    $draft = Cache::get(DenizSupportProfile::draftKey($root->id));
    $bot->hearCallbackQueryData('admin:deniz-profile:test:'.$draft['token'])->reply();
    $bot->hearCallbackQueryData('admin:deniz-profile:test:'.$draft['token'])->reply();
    Http::assertNothingSent();
    Queue::assertPushed(TestDenizSupportProfile::class, 1);
    Queue::assertPushedOn('ai', TestDenizSupportProfile::class);

    $job = new TestDenizSupportProfile($root->id, 191101, $draft['token']);
    $job->handle(app(ResolveTelegramActor::class), app(DenizSupportProfile::class), app(AskAssistant::class));
    $job->handle(app(ResolveTelegramActor::class), app(DenizSupportProfile::class), app(AskAssistant::class));
    Http::assertSentCount(1);
    Http::assertSent(fn (Illuminate\Http\Client\Request $request): bool => $request['model'] === 'gapgpt-deepseek-v4.1-flash'
        && $request['messages'][1]['content'] === TestDenizSupportProfile::QUESTION);
    expect(Cache::get(TestDenizSupportProfile::resultKey($root->id, $draft['token'])))
        ->toBe(['status' => 'ready', 'text' => 'پاسخ نمونه'])
        ->and(app(DenizSupportProfile::class)->current()['model'])->toBe('');
});
