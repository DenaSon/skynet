<?php

declare(strict_types=1);

use App\Interfaces\Telegram\Support\AdminSystemLogsUi;
use App\Modules\Identity\Infrastructure\Models\TelegramAccount;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Provisioning\Application\SystemLogReader;
use GuzzleHttp\Psr7\Request as NutgramRequest;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;
use SergiX44\Nutgram\Telegram\Properties\ChatType;
use SergiX44\Nutgram\Telegram\Types\Chat\Chat;
use SergiX44\Nutgram\Telegram\Types\Message\Message;
use SergiX44\Nutgram\Telegram\Types\User\User as TelegramUser;
use SergiX44\Nutgram\Testing\FakeNutgram;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('super_admin.telegram_ids', ['994801', '994899']);
});

function systemLogsRoot(): User
{
    $root = User::factory()->create();
    $root->syncRoles(['super-admin']);
    TelegramAccount::query()->create(['user_id' => $root->id, 'telegram_user_id' => 994801]);

    return $root;
}

it('reads recent complete records in reverse order without exposing structured context, credentials or trace arguments', function (): void {
    $root = systemLogsRoot();
    $path = tempnam(sys_get_temp_dir(), 'denalog');
    expect($path)->not->toBeFalse();
    config()->set('logging.channels.single.path', $path);

    try {
        file_put_contents($path, str_repeat('x', 530000)."\n"
            ."[2026-12-01 10:00:00] production.WARNING: network unavailable\n"
            ."[2026-12-01 10:01:00] production.ERROR: activation failed https://example.com/sub/hidden-link {\"password\":\"context-secret\"}\n"
            ."#0 /app/Test.php(12): App\\Test::run('trace-secret')\n"
            ."[2026-12-01 10:02:00] production.CRITICAL: token=private-value\n");

        $data = app(SystemLogReader::class)->handle($root->id);
        expect($data['truncated'])->toBeTrue()
            ->and(array_column($data['entries'], 'level'))->toBe(['CRITICAL', 'ERROR', 'WARNING'])
            ->and($data['entries'][1]['message'])->toContain('activation failed')
            ->and($data['entries'][1]['detail'])->toContain('App\\Test::run');
        $encoded = json_encode($data, JSON_THROW_ON_ERROR);
        expect($encoded)->not->toContain('private-value', 'hidden-link', 'context-secret', 'trace-secret');
    } finally {
        unlink($path);
    }
});

it('denies a non-root reader and forged Admin callback', function (): void {
    $member = User::factory()->create();
    $member->syncRoles(['member']);
    TelegramAccount::query()->create(['user_id' => $member->id, 'telegram_user_id' => 994802]);
    expect(fn () => app(SystemLogReader::class)->handle($member->id))->toThrow(AuthorizationException::class);

    $bot = Nutgram::fake();
    require base_path('app/Interfaces/Telegram/routes/admin.php');
    $bot->setCommonUser(TelegramUser::make(994802, false, 'Member'));
    $bot->setCommonChat(Chat::make(994802, ChatType::PRIVATE));
    foreach (['syslog:list:all:1', 'syslog:view:all:1:fake', 'syslog:download'] as $callback) {
        $bot->hearCallbackQueryData($callback)->reply()
            ->assertReply('answerCallbackQuery', ['text' => 'دسترسی مجاز نیست.']);
    }
});

it('handles unavailable logs without exposing a path', function (): void {
    $root = systemLogsRoot();
    config()->set('logging.channels.single.path', storage_path('logs/does-not-exist-system-log-test.log'));

    expect(app(SystemLogReader::class)->handle($root->id))->toBe([
        'state' => 'unavailable', 'truncated' => false, 'entries' => [],
    ]);
});

it('opens the control panel log viewer, filters and pages, and sends a sanitized document only to root', function (): void {
    $root = systemLogsRoot();
    $path = tempnam(sys_get_temp_dir(), 'denalog');
    expect($path)->not->toBeFalse();
    config()->set('logging.channels.single.path', $path);

    try {
        $records = '';
        for ($i = 1; $i <= 6; $i++) {
            $records .= sprintf("[2026-12-01 10:00:%02d] production.ERROR: failure-%d\n", $i, $i);
        }
        $records .= "[2026-12-01 10:01:00] production.WARNING: warning-only {\"secret\":\"hidden-context\"}\n";
        file_put_contents($path, $records);
        $bot = Nutgram::fake();
        require base_path('app/Interfaces/Telegram/routes/admin.php');
        $bot->setCommonUser(TelegramUser::make(994801, false, 'Root'));
        $bot->setCommonChat(Chat::make(994801, ChatType::PRIVATE));

        $bot->hearCallbackQueryData('menu:admin:control')->reply()
            ->assertRaw(static fn (NutgramRequest $request): bool => str_contains(
                json_encode(FakeNutgram::getActualData($request), JSON_THROW_ON_ERROR), 'syslog:list:all:1',
            ), index: 1);

        $bot->hearCallbackQueryData('syslog:list:error:1')->reply()
            ->assertRaw(static function (NutgramRequest $request): bool {
                $payload = FakeNutgram::getActualData($request);
                $rich = is_string($payload['rich_message'] ?? null)
                    ? json_decode($payload['rich_message'], true, flags: JSON_THROW_ON_ERROR)
                    : ($payload['rich_message'] ?? []);
                $html = (string) ($rich['html'] ?? '');
                $buttons = json_encode($payload['reply_markup'] ?? [], JSON_THROW_ON_ERROR);

                return ($rich['is_rtl'] ?? null) === true
                    && str_contains($html, 'failure-6')
                    && ! str_contains($html, 'failure-1')
                    && ! str_contains($html, 'warning-only')
                    && str_contains($buttons, 'syslog:list:error:2');
            }, index: 1);

        $bot->hearCallbackQueryData('syslog:list:error:2')->reply()
            ->assertRaw(static fn (NutgramRequest $request): bool => str_contains(
                json_encode(FakeNutgram::getActualData($request), JSON_THROW_ON_ERROR), 'failure-1',
            ), index: 1);

        $id = app(SystemLogReader::class)->handle($root->id)['entries'][0]['id'];
        $bot->hearCallbackQueryData('syslog:view:warning:1:'.$id)->reply()
            ->assertRaw(static function (NutgramRequest $request): bool {
                $payload = json_encode(FakeNutgram::getActualData($request), JSON_THROW_ON_ERROR);

                return str_contains($payload, 'warning-only') && ! str_contains($payload, 'hidden-context');
            }, index: 1);

        $bot->hearCallbackQueryData('syslog:download')->reply()->assertCalled('sendDocument');

        $bot->setCommonChat(Chat::make(-994801, ChatType::GROUP));
        $bot->hearCallbackQueryData('syslog:download')->reply()->assertNoReply();
        $bot->setCommonChat(Chat::make(994801, ChatType::PRIVATE));
        $root->syncRoles(['member']);
        $bot->hearCallbackQueryData('syslog:download')->reply()
            ->assertReply('answerCallbackQuery', ['text' => 'دسترسی مجاز نیست.']);
    } finally {
        unlink($path);
    }
});

it('falls back to the same escaped and sanitized native list and detail on Rich rejection', function (): void {
    $root = systemLogsRoot();
    $path = tempnam(sys_get_temp_dir(), 'denalog');
    expect($path)->not->toBeFalse();
    config()->set('logging.channels.single.path', $path);

    try {
        file_put_contents($path, "[2026-12-01 10:00:00] production.ERROR: failure <b> {\"token\":\"hidden-context\"}\n");
        $id = app(SystemLogReader::class)->handle($root->id)['entries'][0]['id'];
        foreach ([null, $id] as $detail) {
            $bot = Mockery::mock(Nutgram::class);
            $bot->shouldReceive('chat')->once()->andReturn(Chat::make(994801, ChatType::PRIVATE));
            $bot->shouldReceive('user')->once()->andReturn(TelegramUser::make(994801, false, 'Root'));
            $bot->shouldReceive('isCallbackQuery')->andReturn(true);
            $bot->shouldReceive('answerCallbackQuery')->once()->andReturn(true);
            $bot->shouldReceive('callbackQuery')->twice()->andReturn(null);
            $bot->shouldReceive('editMessageText')->once()->ordered()->andThrow(new TelegramException('Rich rejected', 400));
            $bot->shouldReceive('editMessageText')->once()->ordered()->andReturnUsing(
                static function (...$arguments) use ($detail): Message {
                    $payload = json_encode($arguments, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                    expect($payload)->toContain('failure &lt;b&gt;')
                        ->not->toContain('hidden-context')
                        ->toContain($detail === null ? 'syslog:download' : 'syslog:list:error:1');

                    return new Message;
                },
            );

            app(AdminSystemLogsUi::class)->show($bot, 'error', '1', $detail);
        }
    } finally {
        unlink($path);
    }
});

it('projects only allowlisted operation details in the existing log viewer', function (): void {
    $root = systemLogsRoot();
    $path = tempnam(sys_get_temp_dir(), 'denalog');
    expect($path)->not->toBeFalse();
    config()->set('logging.channels.single.path', $path);

    try {
        file_put_contents($path, "[2026-12-01 10:00:00] production.ERROR: denagate.operation.activation {\"stage\":\"provider_create\",\"reason_code\":\"provider_unavailable\",\"order_id\":854,\"http_status\":503,\"password\":\"hidden-context\",\"user_id\":\"hidden-user\"} []\n"
            ."[2026-12-01 10:01:00] production.ERROR: denagate.operation.unknown {\"order_id\":777,\"reason_code\":\"hidden-reason\"} []\n");
        $entries = app(SystemLogReader::class)->handle($root->id)['entries'];
        expect($entries[1]['message'])->toBe('فعال‌سازی اشتراک ناموفق')
            ->and($entries[1]['detail'])->toContain('سفارش: #854', 'ساخت اشتراک', '503', 'ارائه‌دهنده در دسترس نیست')
            ->and($entries[0]['detail'])->toBe('');
        expect(json_encode($entries, JSON_THROW_ON_ERROR))->not->toContain('hidden-context', 'hidden-user', 'hidden-reason');
    } finally {
        unlink($path);
    }
});

it('shows only verified infrastructure diagnostic fields and rejects arbitrary target values', function (): void {
    $root = systemLogsRoot();
    $path = tempnam(sys_get_temp_dir(), 'denalog');
    expect($path)->not->toBeFalse();
    config()->set('logging.channels.single.path', $path);

    try {
        $target = '550e8400-e29b-41d4-a716-446655440181';
        file_put_contents($path, "[2026-12-01 10:00:00] production.ERROR: denagate.operation.ipv4_change {\"stage\":\"node_address\",\"reason_code\":\"provider_unavailable\",\"operation_id\":51,\"server_id\":918,\"target_id\":\"{$target}\",\"password\":\"hidden-ssh-secret\"} []\n"
            ."[2026-12-01 10:01:00] production.ERROR: denagate.operation.node_installation {\"stage\":\"ssh_start\",\"reason_code\":\"provider_outcome_uncertain\",\"target_id\":\"ssh://private-host\"} []\n");
        $entries = app(SystemLogReader::class)->handle($root->id)['entries'];
        expect($entries[1]['message'])->toBe('تعویض آی‌پی ناموفق یا نامشخص')
            ->and($entries[1]['detail'])->toContain('عملیات: #51', 'سرور: #918', $target, 'تغییر آدرس نود');
        expect(json_encode($entries, JSON_THROW_ON_ERROR))->not->toContain('hidden-ssh-secret', 'private-host');
    } finally {
        unlink($path);
    }
});

it('renders a safe trial-monitor failure with the claim and provider status', function (): void {
    $root = systemLogsRoot();
    $path = tempnam(sys_get_temp_dir(), 'denalog');
    expect($path)->not->toBeFalse();
    config()->set('logging.channels.single.path', $path);

    try {
        file_put_contents($path, "[2026-12-02 10:00:00] production.ERROR: denagate.operation.trial_monitoring {\"stage\":\"provider_read\",\"reason_code\":\"provider_unavailable\",\"trial_id\":98,\"user_id\":788,\"http_status\":503,\"password\":\"hidden-provider-value\"} []\n");
        $entry = app(SystemLogReader::class)->handle($root->id)['entries'][0];
        expect($entry['message'])->toBe('پایش سرویس آزمایشی ناموفق')
            ->and($entry['detail'])->toContain('سرویس آزمایشی: #98', 'کاربر: #788', '503', 'بررسی وضعیت اشتراک')
            ->not->toContain('hidden-provider-value');
    } finally {
        unlink($path);
    }
});

it('opens an exact operational alert from a private Admin deep link only for trusted root', function (): void {
    $root = systemLogsRoot();
    $path = tempnam(sys_get_temp_dir(), 'denalog');
    expect($path)->not->toBeFalse();
    config()->set('logging.channels.single.path', $path);

    try {
        $id = 'ERR-1234567890ABCDEF';
        file_put_contents($path, "[2026-12-02 10:00:00] production.ERROR: denagate.operation.ipv4_change {\"stage\":\"dns_update\",\"reason_code\":\"provider_unavailable\",\"error_id\":\"{$id}\",\"operation_id\":82,\"password\":\"hidden-value\"} []\n"
            ."[2026-12-02 10:01:00] production.ERROR: unrelated failure\n");
        $entries = app(SystemLogReader::class)->handle($root->id)['entries'];
        expect($entries[1]['id'])->toBe($id)->and($entries[1]['detail'])->toContain($id);

        $bot = Nutgram::fake();
        require base_path('app/Interfaces/Telegram/routes/shared.php');
        require base_path('app/Interfaces/Telegram/routes/admin.php');
        $bot->setCommonUser(TelegramUser::make(994801, false, 'Root'));
        $bot->setCommonChat(Chat::make(994801, ChatType::PRIVATE));
        $bot->hearText('/start ops_'.$id)->reply()
            ->assertRaw(static function (NutgramRequest $request) use ($id): bool {
                $payload = json_encode(FakeNutgram::getActualData($request), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

                return str_contains($payload, $id) && str_contains($payload, '#82')
                    && ! str_contains($payload, 'hidden-value') && ! str_contains($payload, 'unrelated failure');
            });
        $bot->setCommonChat(Chat::make(-994801, ChatType::GROUP));
        $bot->hearText('/start ops_'.$id)->reply()->assertNoReply();
        $bot->setCommonChat(Chat::make(994801, ChatType::PRIVATE));
        $root->syncRoles(['member']);
        $bot->hearText('/start ops_'.$id)->reply()->assertReply('sendMessage', ['text' => 'دسترسی مجاز نیست.']);
    } finally {
        unlink($path);
    }
});

it('opens a duplicate floating IPv4 warning by its private operational link and preserves warning severity', function (): void {
    $root = systemLogsRoot();
    $path = tempnam(sys_get_temp_dir(), 'denalog');
    expect($path)->not->toBeFalse();
    config()->set('logging.channels.single.path', $path);

    try {
        $id = 'ERR-1234567890ABCDEF';
        file_put_contents($path, "[2026-12-05 04:05:21] production.WARNING: denagate.operation.floating_ip_duplicate {\"stage\":\"preflight\",\"reason_code\":\"floating_ip_duplicate\",\"operation_id\":17,\"server_id\":1245,\"error_id\":\"{$id}\"} []\n");
        $entry = app(SystemLogReader::class)->handle($root->id)['entries'][0];
        expect($entry['id'])->toBe($id)
            ->and($entry['level'])->toBe('WARNING')
            ->and($entry['message'])->toBe('آی‌پی تکراری دریافت شد')
            ->and($entry['detail'])->toContain('تخصیص متوقف شد', '#17')
            ->not->toContain('خطای غیرمنتظره');

        $bot = Nutgram::fake();
        require base_path('app/Interfaces/Telegram/routes/shared.php');
        require base_path('app/Interfaces/Telegram/routes/admin.php');
        $bot->setCommonUser(TelegramUser::make(994801, false, 'Root'));
        $bot->setCommonChat(Chat::make(994801, ChatType::PRIVATE));
        $bot->hearText('/start ops_'.$id)->reply()
            ->assertRaw(static function (NutgramRequest $request) use ($id): bool {
                $payload = FakeNutgram::getActualData($request);
                $rich = is_string($payload['rich_message'] ?? null)
                    ? json_decode($payload['rich_message'], true, flags: JSON_THROW_ON_ERROR)
                    : ($payload['rich_message'] ?? []);
                $html = (string) ($rich['html'] ?? $payload['text'] ?? '');

                return str_contains($html, $id) && str_contains($html, 'آی‌پی تکراری دریافت شد')
                    && str_contains($html, 'هشدار') && str_contains($html, '#17');
            });
        $root->syncRoles(['member']);
        $bot->hearText('/start ops_'.$id)->reply()->assertReply('sendMessage', ['text' => 'دسترسی مجاز نیست.']);
    } finally {
        unlink($path);
    }
});
