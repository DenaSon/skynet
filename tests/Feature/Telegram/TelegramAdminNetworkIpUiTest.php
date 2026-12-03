<?php

declare(strict_types=1);

use App\Modules\Identity\Infrastructure\Models\TelegramAccount;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Provisioning\Application\NetworkIpRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ChatType;
use SergiX44\Nutgram\Telegram\Types\Chat\Chat;
use SergiX44\Nutgram\Telegram\Types\User\User as TelegramUser;

uses(RefreshDatabase::class);

function ip03Bot(int $telegramId, bool $private = true): Nutgram
{
    $bot = Nutgram::fake();
    require base_path('app/Interfaces/Telegram/routes/admin.php');
    $bot->setCommonUser(TelegramUser::make($telegramId, false, 'Operator'));
    $bot->setCommonChat(Chat::make($private ? $telegramId : -1001234, $private ? ChatType::PRIVATE : ChatType::GROUP));

    return $bot;
}

it('routes private root registry navigation and direct search without provider calls', function (): void {
    config()->set('super_admin.telegram_ids', ['996802', '996899']);
    $root = User::factory()->create();
    $root->syncRoles(['super-admin']);
    TelegramAccount::query()->create(['user_id' => $root->id, 'telegram_user_id' => 996802]);
    $registry = app(NetworkIpRegistry::class);
    $registry->assign('192.0.2.24', 'node_management', 'node-a');
    $id = $registry->findId('192.0.2.24');
    Http::preventStrayRequests();

    $bot = ip03Bot(996802);
    $bot->hearCallbackQueryData('ipbank:list:0')->reply()->assertCalled('editMessageText');
    $bot->hearCallbackQueryData('ipbank:view:'.$id.':0')->reply()->assertCalled('editMessageText');
    $bot->hearCallbackQueryData('ipbank:search')->reply()->assertCalled('editMessageText');
    $bot->hearText('/iplookup 192.0.2.24')->reply()->assertCalled('sendMessage');
    Http::assertNothingSent();
});

it('registers single and multiline manual addresses through the private Admin router without drafts', function (): void {
    config()->set('super_admin.telegram_ids', ['996802', '996899']);
    $root = User::factory()->create();
    $root->syncRoles(['super-admin']);
    TelegramAccount::query()->create(['user_id' => $root->id, 'telegram_user_id' => 996802]);
    Http::preventStrayRequests();
    $bot = ip03Bot(996802);
    $bot->hearCallbackQueryData('ipbank:add')->reply()->assertCalled('editMessageText');
    $bot->hearText("/ipadd impaired 192.0.2.24\n2001:db8::1")->reply()->assertCalled('sendMessage');
    $bot->hearText('/ipadd healthy 192.0.2.24')->reply()->assertCalled('sendMessage');
    $bot->hearText('/iplookup 192.0.2.24')->reply()->assertCalled('sendMessage');
    expect(DB::table('network_ips')->whereNotNull('manual_added_at')->count())->toBe(2)
        ->and(DB::table('network_ips')->where('manual_health_status', NetworkIpRegistry::HEALTH_LIKELY)->count())->toBe(2)
        ->and(DB::table('network_ip_assignments')->count())->toBe(0);
    Http::assertNothingSent();
});

it('does not register manual addresses for non-root or nonprivate callers', function (): void {
    config()->set('super_admin.telegram_ids', ['996802', '996899']);
    $root = User::factory()->create();
    $root->syncRoles(['super-admin']);
    TelegramAccount::query()->create(['user_id' => $root->id, 'telegram_user_id' => 996802]);
    $member = User::factory()->create();
    TelegramAccount::query()->create(['user_id' => $member->id, 'telegram_user_id' => 996803]);
    Http::preventStrayRequests();
    ip03Bot(996803)->hearText('/ipadd impaired 192.0.2.1')->reply();
    ip03Bot(996802, false)->hearText('/ipadd impaired 192.0.2.2')->reply();
    ip03Bot(996802)->hearText("نمونه دستور\n/ipadd impaired 192.0.2.3")->reply();
    expect(DB::table('network_ips')->count())->toBe(0);
    Http::assertNothingSent();
});
