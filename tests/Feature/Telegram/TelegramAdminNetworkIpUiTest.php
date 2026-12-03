<?php

declare(strict_types=1);

use App\Modules\Identity\Infrastructure\Models\TelegramAccount;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Provisioning\Application\NetworkIpRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
