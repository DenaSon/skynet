<?php

declare(strict_types=1);

use App\Modules\Identity\Infrastructure\Models\TelegramAccount;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Provisioning\Application\ReadAdminHealth;
use App\Support\Health\OperationalProbe;
use GuzzleHttp\Psr7\Request as NutgramRequest;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ChatType;
use SergiX44\Nutgram\Telegram\Types\Chat\Chat;
use SergiX44\Nutgram\Telegram\Types\User\User as TelegramUser;
use SergiX44\Nutgram\Testing\FakeNutgram;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('super_admin.telegram_ids', ['993201', '993202']);
    config()->set('denagate_health.enabled', false);
    Http::preventStrayRequests();
});

function denabanHealthRoot(): User
{
    $root = User::factory()->create();
    $root->syncRoles(['super-admin']);
    TelegramAccount::query()->create(['user_id' => $root->id, 'telegram_user_id' => 993201]);

    return $root;
}

function denabanHealthBot(int $telegramId = 993201): Nutgram
{
    $bot = Nutgram::fake();
    require base_path('app/Interfaces/Telegram/routes/admin.php');
    $bot->setCommonUser(TelegramUser::make($telegramId, false, 'Admin'));
    $bot->setCommonChat(Chat::make($telegramId, ChatType::PRIVATE));

    return $bot;
}

/** @return array<string,mixed> */
function denabanHealthPayload(NutgramRequest $request): array
{
    $payload = FakeNutgram::getActualData($request);
    if (is_string($payload['reply_markup'] ?? null)) {
        $payload['reply_markup'] = json_decode($payload['reply_markup'], true, flags: JSON_THROW_ON_ERROR);
    }

    return $payload;
}

function denabanHealthStore(string $batch, string $name, string $status, string $when): void
{
    DB::table('health_check_result_history_items')->insert([
        'batch' => $batch,
        'check_name' => $name,
        'check_label' => $name,
        'status' => $status,
        'notification_message' => 'sensitive service message',
        'short_summary' => 'private connection information',
        'meta' => json_encode(['secret' => 'hidden-secret-token'], JSON_THROW_ON_ERROR),
        'ended_at' => $when,
        'created_at' => $when,
        'updated_at' => $when,
    ]);
}

it('returns disabled and waiting instead of fabricating green results', function (): void {
    $root = denabanHealthRoot();
    $reader = app(ReadAdminHealth::class);

    expect($reader->handle($root->id)['state'])->toBe('disabled');
    config()->set('denagate_health.enabled', true);
    expect($reader->handle($root->id)['state'])->toBe('waiting');

    denabanHealthBot()->hearCallbackQueryData('denaban:health:simple')->reply()
        ->assertRaw(static function (NutgramRequest $request): bool {
            $payload = denabanHealthPayload($request);

            return str_contains($payload['text'], 'در انتظار اولین نتیجه')
                && str_contains(json_encode($payload['reply_markup'], JSON_THROW_ON_ERROR), 'denaban:show')
                && ! str_contains($payload['text'], 'sensitive');
        }, index: 1);
    Http::assertNothingSent();
});

it('shows only the latest complete batch, status summaries and RTL Rich markup', function (): void {
    $root = denabanHealthRoot();
    config()->set('denagate_health.enabled', true);
    $older = '12121212-1212-4121-8121-121212121212';
    $latest = '34343434-3434-4343-8343-343434343434';
    denabanHealthStore($older, 'DatabaseCheck', 'failed', now()->subMinutes(8)->toDateTimeString());

    foreach ([
        'DatabaseCheck' => 'ok',
        'RedisCheck' => 'ok',
        'QueueCheck' => 'failed',
        'ScheduleCheck' => 'warning',
        'UsedDiskSpaceCheck' => 'ok',
    ] as $name => $status) {
        denabanHealthStore($latest, $name, $status, now()->toDateTimeString());
    }

    $snapshot = app(ReadAdminHealth::class)->handle($root->id);
    expect($snapshot['state'])->toBe('failed')
        ->and($snapshot['total'])->toBe(5)
        ->and($snapshot['items'])->toHaveCount(5);

    denabanHealthBot()->hearCallbackQueryData('denaban:health')->reply()
        ->assertRaw(static function (NutgramRequest $request): bool {
            $payload = denabanHealthPayload($request);
            $rich = is_string($payload['rich_message'] ?? null)
                ? json_decode($payload['rich_message'], true, 512, JSON_THROW_ON_ERROR)
                : ($payload['rich_message'] ?? []);
            $html = (string) ($rich['html'] ?? '');
            $buttons = json_encode($payload['reply_markup'], JSON_THROW_ON_ERROR);

            return ($rich['is_rtl'] ?? null) === true
                && str_contains($html, '🩺 دنابان | سلامت سیستم')
                && str_contains($html, 'اختلال شناسایی شد')
                && str_contains($html, 'پردازش صف')
                && str_contains($html, '<table bordered striped compact>')
                && ! str_contains($buttons, 'denaban:health:simple')
                && str_contains($buttons, 'denaban:show')
                && ! str_contains($html, 'hidden-secret-token')
                && ! str_contains($html, 'sensitive service message')
                && ! str_contains($html, 'private connection information');
        }, index: 1);

    Http::assertNothingSent();
});

it('allows a four-minute-old complete batch and refuses unexpected extra checks', function (): void {
    $root = denabanHealthRoot();
    config()->set('denagate_health.enabled', true);
    config()->set('cache.default', 'array');
    config()->set('queue.default', 'database');
    $batch = '86868686-8686-4868-8868-868686868686';
    $at = now()->subMinutes(4)->toDateTimeString();
    foreach (['DatabaseCheck', 'QueueCheck', 'ScheduleCheck', 'UsedDiskSpaceCheck'] as $name) {
        denabanHealthStore($batch, $name, 'ok', $at);
    }
    foreach (OperationalProbe::CHECKS as $name) {
        denabanHealthStore($batch, 'ops_'.$name, 'ok', $at);
    }

    expect(app(ReadAdminHealth::class)->handle($root->id)['state'])->toBe('healthy');
    denabanHealthStore($batch, 'UnrecognizedCheck', 'ok', $at);
    expect(app(ReadAdminHealth::class)->handle($root->id)['state'])->toBe('unknown');
});

it('shows bounded 24-hour status changes, approximate recovery duration and native fallback', function (): void {
    $root = denabanHealthRoot();
    config()->set('denagate_health.enabled', true);

    denabanHealthStore('11111111-1111-4111-8111-111111111111', 'QueueCheck', 'failed',
        now()->subHours(26)->toDateTimeString());
    denabanHealthStore('22222222-2222-4222-8222-222222222222', 'QueueCheck', 'ok',
        now()->subMinutes(12)->toDateTimeString());
    denabanHealthStore('33333333-3333-4333-8333-333333333333', 'QueueCheck', 'warning',
        now()->subMinutes(8)->toDateTimeString());
    denabanHealthStore('44444444-4444-4444-8444-444444444444', 'QueueCheck', 'ok',
        now()->subMinutes(3)->toDateTimeString());

    $history = app(ReadAdminHealth::class)->history($root->id, 1);
    expect($history['state'])->toBe('available')
        ->and($history['recurrences'])->toBe(1)
        ->and($history['total'])->toBe(2)
        ->and($history['rows'][0]['status'])->toBe('ok')
        ->and($history['rows'][0]['duration'])->toBe(5);

    denabanHealthBot()->hearCallbackQueryData('denaban:health-log:1')->reply()
        ->assertRaw(static function (NutgramRequest $request): bool {
            $payload = denabanHealthPayload($request);
            $rich = is_string($payload['rich_message'] ?? null)
                ? json_decode($payload['rich_message'], true, 512, JSON_THROW_ON_ERROR)
                : ($payload['rich_message'] ?? []);
            $html = (string) ($rich['html'] ?? '');
            $buttons = json_encode($payload['reply_markup'], JSON_THROW_ON_ERROR);

            return ($rich['is_rtl'] ?? null) === true
                && str_contains($html, 'تاریخچه سلامت')
                && str_contains($html, 'حدود 5 دقیقه')
                && ! str_contains($buttons, 'denaban:health-log-simple:1')
                && str_contains($buttons, 'denaban:health')
                && ! str_contains($html, 'hidden-secret-token')
                && ! str_contains($html, 'sensitive service message');
        }, index: 1);

    denabanHealthBot()->hearCallbackQueryData('denaban:health-log-simple:1')->reply()
        ->assertRaw(static function (NutgramRequest $request): bool {
            $payload = denabanHealthPayload($request);

            return str_contains($payload['text'], 'تاریخچه سلامت')
                && str_contains($payload['text'], 'حدود 5 دقیقه')
                && ! str_contains($payload['text'], 'private connection information');
        }, index: 1);

    Http::assertNothingSent();
});

it('distinguishes empty history from a verified day without health changes', function (): void {
    $root = denabanHealthRoot();
    config()->set('denagate_health.enabled', true);
    $history = app(ReadAdminHealth::class)->history($root->id);
    expect($history['state'])->toBe('waiting')
        ->and($history['total'])->toBe(0);
});

it('denies private health history to ordinary and revoked Admin roles and groups', function (): void {
    $root = denabanHealthRoot();
    $ordinary = User::factory()->admin()->create();
    TelegramAccount::query()->create(['user_id' => $ordinary->id, 'telegram_user_id' => 993203]);
    config()->set('denagate_health.enabled', true);

    expect(fn () => app(ReadAdminHealth::class)->history($ordinary->id))
        ->toThrow(AuthorizationException::class);
    denabanHealthBot(993203)->hearCallbackQueryData('denaban:health-log:1')->reply()
        ->assertCalled('answerCallbackQuery');

    $root->syncRoles(['member']);
    denabanHealthBot()->hearCallbackQueryData('denaban:health-log-simple:1')->reply()
        ->assertCalled('answerCallbackQuery');

    $group = denabanHealthBot();
    $group->setCommonChat(Chat::make(-993201, ChatType::GROUP));
    $group->hearCallbackQueryData('denaban:health-log:1')->reply()->assertNoReply();

    Http::assertNothingSent();
});

it('preserves one incident start through warning-to-failed and failed-to-warning transitions', function (): void {
    $root = denabanHealthRoot();
    config()->set('denagate_health.enabled', true);

    $base = now()->subMinutes(90);
    $entries = [
        ['QueueCheck', 'ok', 0],
        ['QueueCheck', 'warning', 40],
        ['QueueCheck', 'failed', 55],
        ['QueueCheck', 'ok', 70],
        ['ScheduleCheck', 'ok', 0],
        ['ScheduleCheck', 'failed', 35],
        ['ScheduleCheck', 'warning', 50],
        ['ScheduleCheck', 'ok', 65],
    ];
    foreach ($entries as $i => [$name, $status, $offset]) {
        denabanHealthStore(sprintf('b0000000-0000-4000-8000-%012d', $i + 1), $name, $status,
            $base->copy()->addMinutes($offset)->toDateTimeString());
    }

    $result = app(ReadAdminHealth::class)->history($root->id);
    $recoveries = array_values(array_filter($result['rows'],
        static fn (array $row): bool => $row['status'] === 'ok'));
    expect($result['recurrences'])->toBe(2)
        ->and($result['total'])->toBe(6)
        ->and(array_column($recoveries, 'duration'))->toEqualCanonicalizing([30, 30]);
});

it('marks stale and partial batches unknown instead of healthy', function (): void {
    $root = denabanHealthRoot();
    config()->set('denagate_health.enabled', true);
    $staleBatch = '56565656-5656-4565-8565-565656565656';
    foreach (['DatabaseCheck', 'QueueCheck', 'ScheduleCheck', 'UsedDiskSpaceCheck'] as $name) {
        denabanHealthStore($staleBatch, $name, 'ok', now()->subMinutes(6)->toDateTimeString());
    }

    $reader = app(ReadAdminHealth::class);
    expect($reader->handle($root->id)['state'])->toBe('stale');

    $freshBatch = '78787878-7878-4787-8787-787878787878';
    denabanHealthStore($freshBatch, 'DatabaseCheck', 'ok', now()->toDateTimeString());
    expect($reader->handle($root->id)['state'])->toBe('unknown');
});

it('blocks ordinary, revoked and group users and does not execute checks or provider calls', function (): void {
    $root = denabanHealthRoot();
    $ordinary = User::factory()->admin()->create();
    TelegramAccount::query()->create(['user_id' => $ordinary->id, 'telegram_user_id' => 993203]);
    config()->set('denagate_health.enabled', true);

    expect(fn () => app(ReadAdminHealth::class)->handle($ordinary->id))
        ->toThrow(AuthorizationException::class);
    denabanHealthBot(993203)->hearCallbackQueryData('denaban:health')->reply()
        ->assertCalled('answerCallbackQuery');

    $root->syncRoles(['member']);
    denabanHealthBot()->hearCallbackQueryData('denaban:health:simple')->reply()
        ->assertCalled('answerCallbackQuery');

    $groupBot = denabanHealthBot();
    $groupBot->setCommonChat(Chat::make(-993201, ChatType::GROUP));
    $groupBot->hearCallbackQueryData('denaban:health')->reply()->assertNoReply();
    Http::assertNothingSent();
});

it('offers only existing authorized diagnostic routes from the Health screen', function (): void {
    denabanHealthRoot();

    denabanHealthBot()->hearCallbackQueryData('denaban:health:simple')->reply()
        ->assertRaw(static function (NutgramRequest $request): bool {
            $buttons = json_encode(denabanHealthPayload($request)['reply_markup'], JSON_THROW_ON_ERROR);

            return str_contains($buttons, 'denaban:notifications:1')
                && str_contains($buttons, 'full:attention:1')
                && str_contains($buttons, 'menu:admin:servers')
                && str_contains($buttons, 'flt:home')
                && str_contains($buttons, 'denaban:show');
        }, index: 1);

    Http::assertNothingSent();
});

it('adds the Health button to the existing Denaban keyboard without changing its metrics', function (): void {
    denabanHealthRoot();
    config()->set('services.remnawave.url', 'https://health-ui.test');
    config()->set('services.remnawave.token', 'fixture');
    Http::fake(['https://health-ui.test/*' => Http::response([], 503)]);

    denabanHealthBot()->hearCallbackQueryData('denaban:simple')->reply()
        ->assertRaw(static function (NutgramRequest $request): bool {
            $payload = denabanHealthPayload($request);
            $buttons = json_encode($payload['reply_markup'], JSON_THROW_ON_ERROR);

            return str_contains($buttons, 'denaban:health')
                && str_contains($buttons, 'denaban:show')
                && str_contains($payload['text'], '📡 دنابان | وضعیت دنا');
        }, index: 1);

    Http::assertSent(static fn ($request): bool => $request->method() === 'GET');
});

it('renders resource and operational checks instead of the old about section and hides arbitrary metadata', function (): void {
    $root = denabanHealthRoot();
    config()->set('denagate_health.enabled', true);
    $batch = '90909090-9090-4090-8090-909090909090';

    foreach (['DatabaseCheck', 'QueueCheck', 'ScheduleCheck', 'UsedDiskSpaceCheck'] as $name) {
        denabanHealthStore($batch, $name, 'ok', now()->toDateTimeString());
    }

    foreach (OperationalProbe::CHECKS as $name) {
        DB::table('health_check_result_history_items')->insert([
            'batch' => $batch,
            'check_name' => 'ops_'.$name,
            'check_label' => $name,
            'status' => 'ok',
            'notification_message' => 'do-not-display-private-token',
            'short_summary' => match ($name) {
                'memory' => '64.0% / 2048 MiB',
                'cpu' => '20.0% / 0.45 CPU / 0.0% wait',
                default => '2 pending',
            },
            'meta' => json_encode(['password' => 'hidden-secret-token'], JSON_THROW_ON_ERROR),
            'ended_at' => now()->toDateTimeString(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    expect(app(ReadAdminHealth::class)->handle($root->id)['state'])->toBe('healthy');

    denabanHealthBot()->hearCallbackQueryData('denaban:health')->reply()
        ->assertRaw(static function (NutgramRequest $request): bool {
            $payload = denabanHealthPayload($request);
            $rich = is_string($payload['rich_message'] ?? null)
                ? json_decode($payload['rich_message'], true, 512, JSON_THROW_ON_ERROR)
                : ($payload['rich_message'] ?? []);
            $html = (string) ($rich['html'] ?? '');

            return str_contains($html, '📊 منابع و عملیات')
                && str_contains($html, 'مصرف CPU')
                && str_contains($html, '20.0% / 0.45 CPU / 0.0% wait')
                && str_contains($html, 'حافظه RAM برنامه')
                && str_contains($html, 'ارتباط با پنل')
                && str_contains($html, '64.0% / 2048 MiB')
                && str_contains($html, 'فعال‌سازی سفارش‌ها')
                && ! str_contains($html, 'درباره این گزارش')
                && ! str_contains($html, 'Remnawave')
                && ! str_contains($html, 'do-not-display-private-token')
                && ! str_contains($html, 'hidden-secret-token');
        }, index: 1);

    denabanHealthBot()->hearCallbackQueryData('denaban:health:simple')->reply()
        ->assertRaw(static function (NutgramRequest $request): bool {
            $payload = denabanHealthPayload($request);

            return str_contains($payload['text'], '📊 منابع و عملیات')
                && str_contains($payload['text'], 'مصرف CPU')
                && str_contains($payload['text'], '20.0% / 0.45 CPU / 0.0% wait')
                && str_contains($payload['text'], 'ارتباط با پنل')
                && ! str_contains($payload['text'], 'Remnawave');
        }, index: 1);
    Http::assertNothingSent();
});

it('rejects complete-looking batches missing one operational check', function (): void {
    $root = denabanHealthRoot();
    config()->set('denagate_health.enabled', true);
    $batch = '91919191-9191-4191-8191-919191919191';

    foreach (['DatabaseCheck', 'QueueCheck', 'ScheduleCheck', 'UsedDiskSpaceCheck'] as $name) {
        denabanHealthStore($batch, $name, 'ok', now()->toDateTimeString());
    }

    foreach (array_slice(OperationalProbe::CHECKS, 0, -1) as $name) {
        denabanHealthStore($batch, 'ops_'.$name, 'ok', now()->toDateTimeString());
    }

    expect(app(ReadAdminHealth::class)->handle($root->id)['state'])->toBe('unknown');
});

it('never reports a fresh batch healthy when a named basic check is missing', function (): void {
    $root = denabanHealthRoot();
    config()->set('denagate_health.enabled', true);
    config()->set('cache.default', 'array');
    config()->set('queue.default', 'database');
    $batch = '96969696-9696-4969-8969-969696969696';

    // The old minimum-row-count check passed this incomplete batch.
    foreach (['DatabaseCheck', 'QueueCheck', 'ScheduleCheck'] as $name) {
        denabanHealthStore($batch, $name, 'ok', now()->toDateTimeString());
    }
    foreach (OperationalProbe::CHECKS as $name) {
        denabanHealthStore($batch, 'ops_'.$name, 'ok', now()->toDateTimeString());
    }

    expect(app(ReadAdminHealth::class)->handle($root->id)['state'])->toBe('unknown');

    denabanHealthStore($batch, 'UsedDiskSpaceCheck', 'ok', now()->toDateTimeString());
    expect(app(ReadAdminHealth::class)->handle($root->id)['state'])->toBe('healthy');

    // Redis is mandatory whenever it is configured as an infrastructure dependency.
    config()->set('cache.default', 'redis');
    expect(app(ReadAdminHealth::class)->handle($root->id)['state'])->toBe('unknown');
    denabanHealthStore($batch, 'RedisCheck', 'ok', now()->toDateTimeString());
    expect(app(ReadAdminHealth::class)->handle($root->id)['state'])->toBe('healthy');
});

it('recognizes real Spatie names in production and rejects duplicate aliases', function (): void {
    $root = denabanHealthRoot();
    config()->set('denagate_health.enabled', true);
    config()->set('cache.default', 'redis');
    $batch = '92929292-9292-4292-8292-929292929292';
    $at = now()->toDateTimeString();

    foreach (['Database', 'Queue', 'Schedule', 'UsedDiskSpace', 'Redis'] as $name) {
        denabanHealthStore($batch, $name, 'ok', $at);
    }
    foreach (OperationalProbe::CHECKS as $name) {
        denabanHealthStore($batch, 'ops_'.$name, $name === 'subscription_jobs' ? 'warning' : 'ok', $at);
    }

    $reader = app(ReadAdminHealth::class);
    expect($reader->handle($root->id)['state'])->toBe('warning');
    DB::table('health_check_result_history_items')->where('batch', $batch)
        ->where('check_name', 'ops_subscription_jobs')->update(['status' => 'ok']);
    expect($reader->handle($root->id)['state'])->toBe('healthy');

    // Fourteen rows still cannot pass if an alias duplicates another check.
    DB::table('health_check_result_history_items')->where('batch', $batch)
        ->where('check_name', 'Redis')->update(['check_name' => 'DatabaseCheck']);
    expect($reader->handle($root->id)['state'])->toBe('unknown');
});

it('reads short-name basic checks and historical aliases as one chronological check', function (): void {
    $root = denabanHealthRoot();
    config()->set('denagate_health.enabled', true);

    denabanHealthStore('a0000000-0000-4000-8000-000000000001', 'DatabaseCheck', 'ok',
        now()->subMinutes(18)->toDateTimeString());
    denabanHealthStore('a0000000-0000-4000-8000-000000000002', 'Database', 'failed',
        now()->subMinutes(12)->toDateTimeString());
    denabanHealthStore('a0000000-0000-4000-8000-000000000003', 'DatabaseCheck', 'ok',
        now()->subMinutes(2)->toDateTimeString());

    $history = app(ReadAdminHealth::class)->history($root->id);
    expect($history['state'])->toBe('available')
        ->and($history['recurrences'])->toBe(1)
        ->and($history['total'])->toBe(2)
        ->and($history['rows'][0]['label'])->toBe('MySQL')
        ->and($history['rows'][0]['duration'])->toBe(10)
        ->and($history['rows'][1]['status'])->toBe('failed');
});
