<?php

declare(strict_types=1);

use App\Modules\Identity\Infrastructure\Models\TelegramAccount;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Provisioning\Application\SystemLogReader;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ChatType;
use SergiX44\Nutgram\Telegram\Types\Chat\Chat;
use SergiX44\Nutgram\Telegram\Types\User\User as TelegramUser;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('super_admin.telegram_ids', ['994801']);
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
