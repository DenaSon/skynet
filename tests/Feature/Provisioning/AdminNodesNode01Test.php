<?php

declare(strict_types=1);

use App\Interfaces\Telegram\Processing\TelegramBotContext;
use App\Interfaces\Telegram\Support\AdminNodeSetupUi;
use App\Interfaces\Telegram\Support\AdminNodesUi;
use App\Modules\Identity\Infrastructure\Models\TelegramAccount;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Provisioning\Application\ManageAdminNodes;
use App\Modules\Provisioning\Application\NetworkIpRegistry;
use App\Modules\Provisioning\Infrastructure\NodeSetup\NodeSshPreflight;
use GuzzleHttp\Psr7\Request as TelegramRequest;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;
use SergiX44\Nutgram\Telegram\Properties\ChatType;
use SergiX44\Nutgram\Telegram\Types\Chat\Chat;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use SergiX44\Nutgram\Telegram\Types\RichMessage\InputRichMessage;
use SergiX44\Nutgram\Telegram\Types\User\User as TelegramUser;
use SergiX44\Nutgram\Testing\FakeNutgram;

uses(RefreshDatabase::class);

const NODE01_UUID = '550e8400-e29b-41d4-a716-446655440000';
const NODE01_PROFILE = '550e8400-e29b-41d4-a716-446655440001';
const NODE01_INBOUND = '550e8400-e29b-41d4-a716-446655440002';

beforeEach(function (): void {
    config()->set('super_admin.telegram_ids', ['951111', '951113']);
    config()->set('services.remnawave.url', 'https://remna.node01.test');
    config()->set('services.remnawave.token', 'fake-token');
    config()->set('services.remnawave.writes_enabled', false);
    Http::preventStrayRequests();
});

/** @return array{root:User,buyer:User} */
function node01Actors(): array
{
    $root = User::factory()->create();
    $root->syncRoles(['super-admin']);
    TelegramAccount::query()->create(['user_id' => $root->id, 'telegram_user_id' => 951111]);

    $buyer = User::factory()->create();
    TelegramAccount::query()->create(['user_id' => $buyer->id, 'telegram_user_id' => 951112]);

    return compact('root', 'buyer');
}

function node01Bot(int $telegramId = 951111, bool $private = true): Nutgram
{
    $bot = app(Nutgram::class);
    $bot->setCommonUser(TelegramUser::make($telegramId, false, 'User'));
    $bot->setCommonChat(Chat::make($private ? $telegramId : -1001234, $private ? ChatType::PRIVATE : ChatType::SUPERGROUP));

    return $bot;
}

function node01FakeProvider(bool $postFail = false, bool $includeExisting = true, string $existingAddress = 'node.example.com'): void
{
    Http::fake(static function (Request $r) use ($postFail, $includeExisting, $existingAddress) {
        if ($r->url() === 'https://remna.node01.test/api/nodes' && $r->method() === 'GET') {
            return Http::response(['response' => $includeExisting ? [[
                'uuid' => NODE01_UUID, 'name' => 'Germany-01',
                'address' => $existingAddress, 'port' => 2222,
                'isConnected' => true, 'isDisabled' => false,
            ]] : []], 200);
        }
        if ($r->url() === 'https://remna.node01.test/api/nodes/'.NODE01_UUID && $r->method() === 'GET') {
            return Http::response(['response' => [
                'uuid' => NODE01_UUID, 'name' => 'Germany-01',
                'isConnected' => true, 'isDisabled' => false,
            ]], 200);
        }
        if ($r->url() === 'https://remna.node01.test/api/nodes/tags') {
            return Http::response(['response' => ['tags' => ['PROD']]], 200);
        }
        if ($r->url() === 'https://remna.node01.test/api/config-profiles') {
            return Http::response(['response' => [
                'total' => 1,
                'configProfiles' => [['uuid' => NODE01_PROFILE, 'name' => 'Main']],
            ]], 200);
        }
        if ($r->url() === 'https://remna.node01.test/api/config-profiles/'.NODE01_PROFILE.'/inbounds') {
            return Http::response(['response' => [
                'inbounds' => [['uuid' => NODE01_INBOUND, 'tag' => 'VLESS']],
            ]], 200);
        }
        if ($r->url() === 'https://remna.node01.test/api/nodes' && $r->method() === 'POST') {
            return $postFail
                ? Http::response('', 504)
                : Http::response(['response' => ['uuid' => NODE01_UUID]], 201);
        }

        return Http::response(['message' => 'not found'], 404);
    });
}

it('shows a bounded, sanitized Node list/detail/tags with GET only for trusted root', function (): void {
    $actors = node01Actors();
    node01FakeProvider();
    $nodes = app(ManageAdminNodes::class);

    expect($nodes->all($actors['root']->id))->toHaveCount(1)
        ->and($nodes->one($actors['root']->id, NODE01_UUID)['connected'])->toBeTrue()
        ->and($nodes->tags($actors['root']->id))->toBe(['PROD']);
    Http::assertSentCount(3);
    Http::assertSent(static fn (Request $r): bool => $r->method() === 'GET'
        && $r->hasHeader('Authorization', 'Bearer fake-token'));

    $bot = node01Bot();
    $bot->hearCallbackQueryData('node1:list:1')->reply()->assertCalled('editMessageText');
    $bot->hearCallbackQueryData('node1:view:'.NODE01_UUID)->reply()->assertCalled('editMessageText');
    $bot->hearCallbackQueryData('node1:tags')->reply()->assertCalled('editMessageText');
    Http::assertSentCount(6);
});

it('denies non-root and nonprivate Node actions without provider requests', function (): void {
    $actors = node01Actors();
    node01FakeProvider();
    $nodes = app(ManageAdminNodes::class);

    expect(fn () => $nodes->all($actors['buyer']->id))->toThrow(AuthorizationException::class)
        ->and(fn () => $nodes->create($actors['buyer']->id, 'X', 'host.example.com', NODE01_PROFILE, [NODE01_INBOUND], 2222))
        ->toThrow(AuthorizationException::class);
    Http::assertNothingSent();

    app(AdminNodesUi::class)->begin(node01Bot(951111, false));
    app(AdminNodesUi::class)->browse(node01Bot(951112));
    Http::assertNothingSent();
});

it('keeps Node creation disabled by default and rejects invalid input before POST', function (): void {
    $actors = node01Actors();
    node01FakeProvider();
    $ui = app(AdminNodesUi::class);
    $ui->begin(node01Bot());

    expect(Cache::get(TelegramBotContext::current()->cacheKey('node01:draft:'.$actors['root']->id)))->toBeNull();
    $nodes = app(ManageAdminNodes::class);
    expect(fn () => $nodes->create($actors['root']->id, 'Germany-01', 'node.example.com', NODE01_PROFILE, [NODE01_INBOUND], 2222))
        ->toThrow(ValidationException::class);
    expect(fn () => $nodes->validateIdentity($actors['root']->id, 'Unsafe', 'https://node.example.com'))
        ->toThrow(ValidationException::class);
    Http::assertNothingSent();
});

it('rejects non-public IPv4 registration in the application and Telegram before provider calls', function (): void {
    $actors = node01Actors();
    config()->set('services.remnawave.writes_enabled', true);
    node01FakeProvider();
    $nodes = app(ManageAdminNodes::class);
    $bot = node01Bot();
    $key = TelegramBotContext::current()->cacheKey('node01:draft:'.$actors['root']->id);
    $bot->hearCallbackQueryData('node1:begin')->reply();

    foreach (['node.example.com', '127.0.0.1', '10.0.0.1', '100.64.0.1', '169.254.1.1', '192.0.2.1', '224.0.0.1', '::1', '2001:4860:4860::8888', '194.5.192.133:2222'] as $invalid) {
        expect(fn () => $nodes->create($actors['root']->id, 'New-01', $invalid, NODE01_PROFILE, [NODE01_INBOUND], 2222))
            ->toThrow(ValidationException::class);
        $bot->hearText('New-01 | '.$invalid)->reply();
        expect(Cache::get($key)['stage'])->toBe('info');
    }
    Http::assertNothingSent();
});

it('rejects an already confirmed legacy domain registration without a provider write', function (): void {
    $actors = node01Actors();
    config()->set('services.remnawave.writes_enabled', true);
    node01FakeProvider();
    $key = TelegramBotContext::current()->cacheKey('node01:draft:'.$actors['root']->id);
    $token = bin2hex(random_bytes(16));
    Cache::put($key, [
        'stage' => 'preview', 'name' => 'Legacy-01', 'address' => 'node.example.com',
        'port' => 2222, 'profile' => ['uuid' => NODE01_PROFILE, 'name' => 'Main'],
        'selected' => [NODE01_INBOUND], 'token' => $token,
    ], now()->addMinutes(3));

    node01Bot()->hearCallbackQueryData('node1:apply:'.$token)->reply();
    expect(Cache::get($key))->toBeNull();
    Http::assertNothingSent();
});

it('guides Admin name/address, profile, inbound, preview and a one-use provider POST', function (): void {
    $actors = node01Actors();
    config()->set('services.remnawave.writes_enabled', true);
    node01FakeProvider(includeExisting: false);
    $registry = app(NetworkIpRegistry::class);
    $registry->release($registry->assign('194.5.192.133', 'node_management', 'old-node'));
    $ipId = $registry->findId('194.5.192.133');
    $bot = node01Bot();
    $ui = app(AdminNodesUi::class);

    $bot->hearCallbackQueryData('node1:begin')->reply()->assertCalled('editMessageText');
    $bot->hearText('Germany-01 | 194.5.192.133')->reply()->assertCalled('sendMessage');
    $key = TelegramBotContext::current()->cacheKey('node01:draft:'.$actors['root']->id);
    expect(Cache::get($key)['stage'])->toBe('node_port');
    $bot->hearText('2222')->reply()->assertCalled('sendMessage');
    expect(Cache::get($key)['stage'])->toBe('profile');
    $bot->hearCallbackQueryData('node1:profile:0')->reply()->assertCalled('editMessageText');
    $bot->hearCallbackQueryData('node1:inbound:0')->reply()->assertCalled('editMessageText');
    $bot->hearCallbackQueryData('node1:preview')->reply()->assertCalled('editMessageText');

    $key = TelegramBotContext::current()->cacheKey('node01:draft:'.$actors['root']->id);
    $draft = Cache::get($key);
    expect($draft['stage'])->toBe('preview');
    $bot->hearCallbackQueryData('node1:apply:'.$draft['token'])->reply()->assertCalled('editMessageText');
    expect(Cache::get($key))->toBeNull();
    $bot->hearCallbackQueryData('node1:apply:'.$draft['token'])->reply()->assertCalled('editMessageText');

    expect(DB::table('network_ip_assignments')->where('network_ip_id', $ipId)->where('active', 1)->count())->toBe(1);
    Http::assertSentCount(6);
    Http::assertSent(static fn (Request $r): bool => $r->method() === 'POST'
        && $r->url() === 'https://remna.node01.test/api/nodes'
        && $r['name'] === 'Germany-01'
        && $r['address'] === '194.5.192.133'
        && $r['port'] === 2222
        && $r['configProfile'] === [
            'activeConfigProfileUuid' => NODE01_PROFILE,
            'activeInbounds' => [NODE01_INBOUND],
        ]);
    expect(collect(Http::recorded())->filter(static fn ($pair): bool => $pair[0]->method() === 'POST'))->toHaveCount(1);
});

it('renders registration preview Rich RTL and preserves escaped data and callbacks in fallback', function (bool $callback, bool $fallback): void {
    $actors = node01Actors();
    config()->set('services.remnawave.writes_enabled', true);
    node01FakeProvider();
    $registry = app(NetworkIpRegistry::class);
    $registry->release($registry->assign('194.5.192.133', 'node_management', 'old-node'));
    $key = TelegramBotContext::current()->cacheKey('node01:draft:'.$actors['root']->id);
    Cache::put($key, [
        'stage' => 'inbounds', 'name' => 'New & Node', 'address' => '194.5.192.133',
        'port' => 2222, 'profile' => ['uuid' => NODE01_PROFILE, 'name' => 'Main <Test>'],
        'selected' => [NODE01_INBOUND],
    ], now()->addMinutes(3));

    $bot = Mockery::mock(Nutgram::class);
    $bot->shouldReceive('chat')->andReturn(Chat::make(951111, ChatType::PRIVATE));
    $bot->shouldReceive('user')->andReturn(TelegramUser::make(951111, false, 'Operator'));
    $bot->shouldReceive('isCallbackQuery')->andReturn($callback);
    if ($callback) {
        $bot->shouldReceive('callbackQuery')->andReturnNull();
        $bot->shouldReceive('answerCallbackQuery')->once()->andReturnNull();
    }
    $richKeyboard = null;
    $bot->shouldReceive($callback ? 'editMessageText' : 'sendRichMessage')->once()
        ->andReturnUsing(function (...$arguments) use ($fallback, &$richKeyboard, $key): null {
            $rich = collect($arguments)->first(static fn ($arg): bool => $arg instanceof InputRichMessage);
            $richKeyboard = collect($arguments)->first(static fn ($arg): bool => $arg instanceof InlineKeyboardMarkup);
            expect($rich)->toBeInstanceOf(InputRichMessage::class)
                ->and($rich->is_rtl)->toBeTrue()
                ->and($rich->html)->toContain('<table bordered striped compact>', '<footer>', 'New &amp; Node', 'Main &lt;Test&gt;', '194.5.192.133', '2222', 'ورودی‌های انتخاب‌شده', 'قبلاً در بانک آی‌پی ثبت شده است')
                ->not->toContain('Main <Test>');
            expect($richKeyboard)->toBeInstanceOf(InlineKeyboardMarkup::class)
                ->and(json_encode($richKeyboard, JSON_THROW_ON_ERROR))->toContain('node1:apply:'.Cache::get($key)['token'], 'node1:cancel');
            if ($fallback) {
                throw new TelegramException('Bad Request: rich messages unavailable', 400);
            }

            return null;
        });
    if ($fallback) {
        $bot->shouldReceive($callback ? 'editMessageText' : 'sendMessage')->once()
            ->andReturnUsing(function (...$arguments) use (&$richKeyboard): null {
                $keyboard = collect($arguments)->first(static fn ($arg): bool => $arg instanceof InlineKeyboardMarkup);
                expect($arguments[0])->toContain('New &amp; Node', 'Main &lt;Test&gt;', '194.5.192.133', '2222', 'ورودی‌های انتخاب‌شده', 'قبلاً در بانک آی‌پی ثبت شده است')
                    ->not->toContain('Main <Test>');
                expect($keyboard)->toBe($richKeyboard)
                    ->and(in_array('HTML', $arguments, true))->toBeTrue();

                return null;
            });
    }
    app(AdminNodesUi::class)->preview($bot);
    expect(Cache::get($key)['stage'])->toBe('preview');
    Http::assertNothingSent();
})->with([[true, false], [true, true], [false, false], [false, true]]);

it('requires an explicit valid Node management port for a ready server', function (): void {
    $actors = node01Actors();
    config()->set('services.remnawave.writes_enabled', true);
    node01FakeProvider();
    $bot = node01Bot();
    $key = TelegramBotContext::current()->cacheKey('node01:draft:'.$actors['root']->id);

    $bot->hearCallbackQueryData('node1:begin')->reply();
    $bot->hearText('Sydney-01 | 194.5.192.133')->reply();
    foreach (['0', '65536', '-1', '2222x'] as $invalid) {
        $bot->hearText($invalid)->reply();
        expect(Cache::get($key)['stage'])->toBe('node_port');
    }
    expect(collect(Http::recorded())->filter(static fn (array $pair): bool => $pair[0]->method() === 'POST'))->toBeEmpty();

    $bot->hearText('2456')->reply();
    expect(Cache::get($key)['port'])->toBe(2456);
    $bot->hearCallbackQueryData('node1:profile:0')->reply();
    $bot->hearCallbackQueryData('node1:inbound:0')->reply();
    $bot->hearCallbackQueryData('node1:preview')->reply();
    expect(Cache::get($key)['port'])->toBe(2456);
    $token = Cache::get($key)['token'];
    $bot->hearCallbackQueryData('node1:apply:'.$token)->reply();

    Http::assertSent(static fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === 'https://remna.node01.test/api/nodes'
        && $request['port'] === 2456);
});

it('rejects an old ready-node draft without a management port before provider POST', function (): void {
    $actors = node01Actors();
    config()->set('services.remnawave.writes_enabled', true);
    node01FakeProvider();
    $key = TelegramBotContext::current()->cacheKey('node01:draft:'.$actors['root']->id);
    $token = bin2hex(random_bytes(16));
    Cache::put($key, [
        'stage' => 'preview', 'name' => 'Sydney-01', 'address' => 'node.example.com',
        'profile' => ['uuid' => NODE01_PROFILE, 'name' => 'Main'],
        'selected' => [NODE01_INBOUND], 'token' => $token,
    ], now()->addMinutes(3));

    node01Bot()->hearCallbackQueryData('node1:apply:'.$token)->reply();
    expect(Cache::get($key))->toBeNull();
    Http::assertNothingSent();
});

it('rejects out-of-range management ports in the shared Node create action', function (): void {
    $actors = node01Actors();
    config()->set('services.remnawave.writes_enabled', true);
    node01FakeProvider();
    $nodes = app(ManageAdminNodes::class);

    foreach ([0, 65536] as $invalid) {
        expect(fn () => $nodes->create(
            $actors['root']->id, 'Sydney-01', '194.5.192.133',
            NODE01_PROFILE, [NODE01_INBOUND], $invalid
        ))->toThrow(ValidationException::class);
    }
    Http::assertNothingSent();
});

it('consumes confirmation even if provider response is uncertain and never retries POST', function (): void {
    $actors = node01Actors();
    config()->set('services.remnawave.writes_enabled', true);
    node01FakeProvider(postFail: true, includeExisting: false);
    $ui = app(AdminNodesUi::class);
    $bot = node01Bot();

    $bot->hearCallbackQueryData('node1:begin')->reply();
    $bot->hearText('Germany-01 | 194.5.192.133')->reply();
    $bot->hearText('2222')->reply();
    $bot->hearCallbackQueryData('node1:profile:0')->reply();
    $bot->hearCallbackQueryData('node1:inbound:0')->reply();
    $bot->hearCallbackQueryData('node1:preview')->reply();

    $key = TelegramBotContext::current()->cacheKey('node01:draft:'.$actors['root']->id);
    $token = Cache::get($key)['token'];
    $bot->hearCallbackQueryData('node1:apply:'.$token)->reply();
    $bot->hearCallbackQueryData('node1:apply:'.$token)->reply();
    expect(Cache::get($key))->toBeNull();
    expect(collect(Http::recorded())->filter(static fn ($pair): bool => $pair[0]->method() === 'POST'))->toHaveCount(1);
    expect(app(NetworkIpRegistry::class)->findId('194.5.192.133'))->toBeNull();
});

it('revalidates chosen profile/inbounds and current root authority immediately before a write', function (): void {
    $actors = node01Actors();
    node01FakeProvider();
    config()->set('services.remnawave.writes_enabled', true);
    $nodes = app(ManageAdminNodes::class);

    expect(fn () => $nodes->create($actors['root']->id, 'Germany', '194.5.192.133', NODE01_PROFILE, [NODE01_UUID], 2222))
        ->toThrow(ValidationException::class);
    expect(collect(Http::recorded())->filter(static fn ($pair): bool => $pair[0]->method() === 'POST'))->toBeEmpty();

    $actors['root']->syncRoles(['member']);
    expect(fn () => $nodes->create($actors['root']->id, 'Germany', '194.5.192.133', NODE01_PROFILE, [NODE01_INBOUND], 2222))
        ->toThrow(AuthorizationException::class);
    expect(collect(Http::recorded())->filter(static fn ($pair): bool => $pair[0]->method() === 'POST'))->toBeEmpty();
});

it('renders a compact Node list with a single status summary and no duplicated names', function (): void {
    node01Actors();
    node01FakeProvider();

    node01Bot()->hearCallbackQueryData('node1:list:1')->reply()->assertCalled('editMessageText');
    Http::assertSentCount(1);
});

it('retires other pending Node forms when starting the create wizard', function (): void {
    $actors = node01Actors();
    config()->set('services.remnawave.writes_enabled', true);
    node01FakeProvider();
    $root = $actors['root']->id;

    Cache::put('node02:draft:'.$root, ['stage' => 'edit'], now()->addMinutes(10));
    Cache::put('node03:draft:'.$root, ['stage' => 'value'], now()->addMinutes(10));

    node01Bot()->hearCallbackQueryData('node1:begin')->reply()->assertCalled('editMessageText');

    expect(Cache::get('node02:draft:'.$root))->toBeNull()
        ->and(Cache::get('node03:draft:'.$root))->toBeNull()
        ->and(Cache::get('node01:draft:'.$root)['stage'])->toBe('info');
    Http::assertNothingSent();
});

it('NW-01 setup remains default-disabled and cannot cause a provider write', function (): void {
    node01Actors();
    node01FakeProvider();
    $bot = node01Bot();

    $bot->hearCallbackQueryData('nw1:begin')->reply()->assertCalled('editMessageText');

    expect(Cache::get(TelegramBotContext::current()->cacheKey('nw01:draft:1')))->toBeNull();
    Http::assertNothingSent();
});

it('NW-01 private root wizard validates a public VPS and uses existing GET-only profiles', function (): void {
    $actors = node01Actors();
    node01FakeProvider();
    config()->set('services.remnawave.node_ssh_setup_enabled', true);
    $root = $actors['root']->id;
    $key = TelegramBotContext::current()->cacheKey('nw01:draft:'.$root);
    $bot = node01Bot();

    $bot->hearCallbackQueryData('nw1:begin')->reply()->assertCalled('editMessageText');
    expect(Cache::get($key)['stage'])->toBe('name');

    $bot->hearText('Test02')->reply();
    expect(Cache::get($key)['stage'])->toBe('ip');

    $bot->hearText('127.0.0.1')->reply();
    expect(Cache::get($key)['stage'])->toBe('ip');

    $bot->hearText('194.5.192.133')->reply();
    expect(Cache::get($key)['stage'])->toBe('port');

    $bot->hearCallbackQueryData('nw1:default:port')->reply();
    expect(Cache::get($key)['stage'])->toBe('username');

    $bot->hearCallbackQueryData('nw1:default:root')->reply();
    expect(Cache::get($key)['stage'])->toBe('auth');
    $bot->hearCallbackQueryData('nw1:auth:password')->reply();
    expect(Cache::get($key)['stage'])->toBe('password');

    Http::assertSent(static fn (Request $request): bool => $request->method() === 'GET');
    expect(collect(Http::recorded())->filter(static fn (array $pair): bool => $pair[0]->method() !== 'GET'))->toBeEmpty();

    $bot->hearCallbackQueryData('nw1:cancel')->reply()->assertCalled('editMessageText');
    expect(Cache::get($key))->toBeNull();
});

it('NW-01 blocks untrusted and group chat from opening SSH readiness', function (): void {
    node01Actors();
    node01FakeProvider();
    config()->set('services.remnawave.node_ssh_setup_enabled', true);
    $ui = app(AdminNodeSetupUi::class);

    $ui->begin(node01Bot(951112));
    $ui->begin(node01Bot(951111, false));
    Http::assertNothingSent();
});

it('NW-01 preflight rejects local SSH destinations and invalid ports without network', function (): void {
    $ssh = app(NodeSshPreflight::class);
    expect(fn () => $ssh->validateTarget('127.0.0.1', 22))->toThrow(RuntimeException::class)
        ->and(fn () => $ssh->validateTarget('192.168.1.1', 22))->toThrow(RuntimeException::class)
        ->and(fn () => $ssh->validateTarget('194.5.192.133', 0))->toThrow(RuntimeException::class);
    $ssh->validateTarget('194.5.192.133', 22);
});

it('NW-01 attempts password deletion and never persists plaintext for each explicit Telegram outcome', function (bool $deletionConfirmed): void {
    $actors = node01Actors();
    node01FakeProvider();
    config()->set('services.remnawave.node_ssh_setup_enabled', true);
    $bot = node01Bot();
    $key = TelegramBotContext::current()->cacheKey('nw01:draft:'.$actors['root']->id);

    $bot->hearCallbackQueryData('nw1:begin')->reply();
    $bot->hearText('Test02')->reply();
    $bot->hearText('194.5.192.133')->reply();
    $bot->hearText('22')->reply();
    $bot->hearText('root')->reply();
    expect(Cache::get($key)['stage'])->toBe('auth');
    $bot->hearCallbackQueryData('nw1:auth:password')->reply();
    expect(Cache::get($key)['stage'])->toBe('password');

    $bot->willReceive($deletionConfirmed ? true : [], $deletionConfirmed);
    $bot->hearText('not-a-real-ssh-password')->reply()->assertCalled('deleteMessage');
    $state = Cache::get($key);
    if ($deletionConfirmed) {
        expect($state['stage'])->toBe('profile')
            ->and($state['secret'])->not->toBe('not-a-real-ssh-password')
            ->and(Crypt::decryptString($state['secret']))->toBe('not-a-real-ssh-password');
        $bot->hearCallbackQueryData('nw1:cancel')->reply();
        expect(Cache::get($key))->toBeNull();
    } else {
        expect($state)->toBeNull();
    }
    Http::assertSent(static fn (Request $request): bool => $request->method() === 'GET');
})->with([
    'confirmed deletion' => [true],
    'rejected deletion' => [false],
]);

it('NW-01 yields to a newer legacy Node wizard instead of intercepting its text', function (): void {
    $actors = node01Actors();
    node01FakeProvider();
    config()->set('services.remnawave.node_ssh_setup_enabled', true);
    config()->set('services.remnawave.writes_enabled', true);
    $key = TelegramBotContext::current()->cacheKey('nw01:draft:'.$actors['root']->id);
    $bot = node01Bot();

    $bot->hearCallbackQueryData('nw1:begin')->reply();
    expect(Cache::get($key)['stage'])->toBe('name');
    $bot->hearCallbackQueryData('node1:begin')->reply();
    $bot->hearText('Legacy-01 | 194.5.192.133')->reply();
    expect(Cache::get($key))->toBeNull();
    expect(Cache::get(TelegramBotContext::current()->cacheKey('node01:draft:'.$actors['root']->id))['stage'])->toBe('node_port');
});

it('NW-04 private Admin can resume a recent setup while ordinary users cannot', function (): void {
    $actors = node01Actors();
    node01FakeProvider();
    config()->set('services.remnawave.node_ssh_setup_enabled', true);
    config()->set('services.remnawave.node_ssh_install_enabled', true);
    $id = str_repeat('b', 32);
    Cache::put('nw02:last:'.$actors['root']->id, $id, now()->addHours(3));
    Cache::put('nw02:status:'.$id, [
        'owner' => $actors['root']->id,
        'name' => 'Node-02',
        'state' => 'queued',
    ], now()->addHours(3));

    node01Bot()->hearCallbackQueryData('nw4:recent')->reply()->assertCalled('editMessageText');
    expect(Cache::get('nw02:last:'.$actors['root']->id))->toBe($id);

    node01Bot(951112)->hearCallbackQueryData('nw4:recent')->reply();
    node01Bot(951111, false)->hearCallbackQueryData('nw4:recent')->reply();
    Http::assertNothingSent();
});

it('places new server setup and Nodes together in Network', function (): void {
    node01Actors();
    node01FakeProvider();
    config()->set('services.remnawave.writes_enabled', true);
    config()->set('services.remnawave.node_ssh_setup_enabled', true);
    $bot = node01Bot();

    $bot->hearCallbackQueryData('node1:list:1')->reply()
        ->assertRaw(static function (TelegramRequest $request): bool {
            $body = FakeNutgram::getActualData($request);
            $markup = $body['reply_markup'];
            if (is_string($markup)) {
                $markup = json_decode($markup, true, flags: JSON_THROW_ON_ERROR);
            }
            $buttons = array_merge(...$markup['inline_keyboard']);
            $paths = array_column($buttons, 'callback_data');

            return str_contains($body['text'], 'افزودن سرور جدید از «شبکه»')
                && in_array('node1:begin', $paths, true)
                && ! in_array('nw1:begin', $paths, true);
        }, index: 1);

    $bot->hearCallbackQueryData('menu:admin:control')->reply()
        ->assertRaw(static function (TelegramRequest $request): bool {
            $body = FakeNutgram::getActualData($request);
            $markup = $body['reply_markup'];
            if (is_string($markup)) {
                $markup = json_decode($markup, true, flags: JSON_THROW_ON_ERROR);
            }
            $buttons = array_merge(...$markup['inline_keyboard']);
            $paths = array_column($buttons, 'callback_data');

            return ! in_array('menu:admin:servers', $paths, true)
                && in_array('stats:overview', $paths, true)
                && ! in_array('node1:list:1', $paths, true)
                && ! in_array('nw1:begin', $paths, true);
        }, index: 1);

    $bot->hearCallbackQueryData('menu:admin:servers')->reply()
        ->assertRaw(static function (TelegramRequest $request): bool {
            $body = FakeNutgram::getActualData($request);
            $markup = $body['reply_markup'];
            if (is_string($markup)) {
                $markup = json_decode($markup, true, flags: JSON_THROW_ON_ERROR);
            }
            $buttons = array_merge(...$markup['inline_keyboard']);
            foreach ($buttons as $button) {
                if (($button['callback_data'] ?? null) === 'nw1:begin') {
                    return ($button['style'] ?? null) === 'success'
                        && in_array('node1:list:1', array_column($buttons, 'callback_data'), true);
                }
            }

            return false;
        }, index: 1);

    config()->set('services.remnawave.node_ssh_setup_enabled', false);
    $bot->hearCallbackQueryData('menu:admin:servers')->reply()
        ->assertRaw(static function (TelegramRequest $request): bool {
            $body = FakeNutgram::getActualData($request);
            $markup = $body['reply_markup'];
            if (is_string($markup)) {
                $markup = json_decode($markup, true, flags: JSON_THROW_ON_ERROR);
            }
            $buttons = array_merge(...$markup['inline_keyboard']);

            return ! in_array('nw1:begin', array_column($buttons, 'callback_data'), true);
        }, index: 1);

    Http::assertSent(static fn (Request $request): bool => $request->method() === 'GET');
    Http::assertNotSent(static fn (Request $request): bool => $request->method() !== 'GET');
});

it('supports split inputs, real back navigation, and stage-bound defaults without Provider writes', function (): void {
    $actors = node01Actors();
    node01FakeProvider();
    config()->set('services.remnawave.node_ssh_setup_enabled', true);
    $key = TelegramBotContext::current()->cacheKey('nw01:draft:'.$actors['root']->id);
    $bot = node01Bot();
    $bot->hearCallbackQueryData('nw1:begin')->reply()
        ->assertRaw(static function (TelegramRequest $request): bool {
            $body = FakeNutgram::getActualData($request);

            return ($body['parse_mode'] ?? null) === 'HTML'
                && str_contains($body['text'], '<b>نام سرور</b>');
        }, index: 1);
    $bot->hearText('Test03')->reply();
    expect(Cache::get($key)['stage'])->toBe('ip');
    $bot->hearCallbackQueryData('nw1:step:back')->reply();
    expect(Cache::get($key)['stage'])->toBe('name');
    $bot->hearText('Test03')->reply();
    $bot->hearText('194.5.192.133')->reply();
    expect(Cache::get($key)['stage'])->toBe('port');
    $bot->hearCallbackQueryData('nw1:default:root')->reply();
    expect(Cache::get($key)['stage'])->toBe('port');
    $bot->hearCallbackQueryData('nw1:default:port')->reply();
    expect(Cache::get($key)['stage'])->toBe('username');
    $bot->hearCallbackQueryData('nw1:step:back')->reply();
    expect(Cache::get($key)['stage'])->toBe('port');
    $bot->hearCallbackQueryData('nw1:default:port')->reply();
    $bot->hearCallbackQueryData('nw1:default:root')->reply();
    expect(Cache::get($key)['stage'])->toBe('auth');
    $bot->hearCallbackQueryData('nw1:auth:password')->reply();
    expect(Cache::get($key)['stage'])->toBe('password');
    $bot->hearCallbackQueryData('nw1:step:back')->reply();
    expect(Cache::get($key)['stage'])->toBe('auth');
    $bot->hearCallbackQueryData('nw1:step:back')->reply();
    expect(Cache::get($key)['stage'])->toBe('username');
    expect(Cache::get($key)['secret'] ?? null)->toBeNull();
    Http::assertSent(static fn (Request $request): bool => $request->method() === 'GET');
    expect(collect(Http::recorded())->filter(static fn (array $pair): bool => $pair[0]->method() !== 'GET'))->toBeEmpty();
});

it('invalidates sensitive SSH state and stale confirmations when navigating back', function (): void {
    $actors = node01Actors();
    node01FakeProvider();
    config()->set('services.remnawave.node_ssh_setup_enabled', true);
    $key = TelegramBotContext::current()->cacheKey('nw01:draft:'.$actors['root']->id);
    $bot = node01Bot();

    Cache::put($key, [
        'stage' => 'profile', 'secret' => Crypt::encryptString('example-password'),
        'profiles' => [['uuid' => NODE01_PROFILE, 'name' => 'Main']],
    ], now()->addMinutes(10));
    $bot->hearCallbackQueryData('nw1:step:back')->reply();
    expect(Cache::get($key)['stage'])->toBe('password')
        ->and(Cache::get($key)['secret'] ?? null)->toBeNull();

    $old = str_repeat('a', 32);
    Cache::put($key, [
        'stage' => 'trust', 'token' => $old, 'name' => 'Test02',
        'ip' => '194.5.192.133', 'port' => 22, 'username' => 'root',
        'profile' => ['uuid' => NODE01_PROFILE, 'name' => 'Main'],
        'inbound' => ['uuid' => NODE01_INBOUND, 'name' => 'VLESS'],
        'host' => ['fingerprint' => 'old', 'knownHost' => 'old'],
    ], now()->addMinutes(10));
    $bot->hearCallbackQueryData('nw1:step:back')->reply();
    expect(Cache::get($key)['stage'])->toBe('preview')
        ->and(Cache::get($key)['host'] ?? null)->toBeNull()
        ->and(Cache::get($key)['token'])->not->toBe($old);
    $bot->hearCallbackQueryData('nw1:trust:'.$old)->reply();
    expect(Cache::get($key)['stage'])->toBe('preview');
    Http::assertNothingSent();
});

it('still accepts an active legacy combined name/IP draft during rollout', function (): void {
    $actors = node01Actors();
    node01FakeProvider();
    config()->set('services.remnawave.node_ssh_setup_enabled', true);
    $key = TelegramBotContext::current()->cacheKey('nw01:draft:'.$actors['root']->id);
    Cache::put($key, ['stage' => 'identity'], now()->addMinutes(10));
    node01Bot()->hearText('Legacy-Test | 194.5.192.133')->reply();
    expect(Cache::get($key)['stage'])->toBe('port');
    Http::assertSent(static fn (Request $request): bool => $request->method() === 'GET');
});

it('rejects duplicate ready Nodes by name or management IP even on another port', function (): void {
    $actors = node01Actors();
    node01FakeProvider(existingAddress: '194.5.192.133');
    config()->set('services.remnawave.writes_enabled', true);
    $action = app(ManageAdminNodes::class);

    expect(fn () => $action->create(
        $actors['root']->id, 'Germany-01', '185.194.188.191', NODE01_PROFILE, [NODE01_INBOUND], 2222
    ))->toThrow(ValidationException::class);
    expect(fn () => $action->create(
        $actors['root']->id, 'Sydney-02', '194.5.192.133', NODE01_PROFILE, [NODE01_INBOUND], 2456
    ))->toThrow(ValidationException::class);
    expect(collect(Http::recorded())->filter(static fn (array $pair): bool => $pair[0]->method() === 'POST'))->toBeEmpty();
});

it('NW-04 allows private root to close a stale recent bookmark without a provider write', function (): void {
    $actors = node01Actors();
    config()->set('services.remnawave.node_ssh_setup_enabled', true);
    config()->set('services.remnawave.node_ssh_install_enabled', true);
    Http::preventStrayRequests();
    $id = str_repeat('b', 32);
    Cache::put('nw02:last:'.$actors['root']->id, $id, now()->addHours(3));
    Cache::put('nw02:status:'.$id, [
        'owner' => $actors['root']->id, 'name' => 'AU-Sydney-01', 'state' => 'failed',
    ], now()->addHours(3));

    node01Bot(951112)->hearCallbackQueryData('nw4:close:'.$id)->reply();
    expect(Cache::get('nw02:last:'.$actors['root']->id))->toBe($id);

    node01Bot()->hearCallbackQueryData('nw2:status:'.$id)->reply()->assertCalled('editMessageText');
    node01Bot()->hearCallbackQueryData('nw4:close:'.$id)->reply()->assertCalled('editMessageText');
    expect(Cache::get('nw02:last:'.$actors['root']->id))->toBeNull()
        ->and(Cache::get('nw02:status:'.$id)['state'])->toBe('failed');
    node01Bot()->hearCallbackQueryData('nw4:close:'.$id)->reply();
    Http::assertNothingSent();
});

it('accepts separator characters in a new server name without parsing them as part of its IP', function (): void {
    $actors = node01Actors();
    node01FakeProvider();
    config()->set('services.remnawave.node_ssh_setup_enabled', true);
    $key = TelegramBotContext::current()->cacheKey('nw01:draft:'.$actors['root']->id);
    $bot = node01Bot();

    $bot->hearCallbackQueryData('nw1:begin')->reply();
    $bot->hearText('Europe | Test')->reply();
    expect(Cache::get($key)['stage'])->toBe('ip');

    $bot->hearText('194.5.192.133')->reply();
    expect(Cache::get($key))->toMatchArray([
        'stage' => 'port',
        'name' => 'Europe | Test',
        'ip' => '194.5.192.133',
    ]);

    expect(collect(Http::recorded())->filter(static fn (array $pair): bool => $pair[0]->method() !== 'GET'))
        ->toBeEmpty();
});

it('preserves legacy identity input and rejects malformed separator counts', function (): void {
    $actors = node01Actors();
    node01FakeProvider();
    config()->set('services.remnawave.node_ssh_setup_enabled', true);
    $key = TelegramBotContext::current()->cacheKey('nw01:draft:'.$actors['root']->id);
    $bot = node01Bot();

    Cache::put($key, ['stage' => 'identity'], now()->addMinutes(10));
    $bot->hearText('Europe | Test | 194.5.192.133')->reply();
    expect(Cache::get($key)['stage'])->toBe('identity');

    $bot->hearText('Legacy-01 | 194.5.192.133')->reply();
    expect(Cache::get($key))->toMatchArray([
        'stage' => 'port',
        'name' => 'Legacy-01',
        'ip' => '194.5.192.133',
    ]);

    expect(collect(Http::recorded())->filter(static fn (array $pair): bool => $pair[0]->method() !== 'GET'))
        ->toBeEmpty();
});
