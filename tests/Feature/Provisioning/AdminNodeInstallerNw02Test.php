<?php

declare(strict_types=1);

use App\Interfaces\Telegram\Processing\TelegramBotContext;
use App\Interfaces\Telegram\Support\AdminNodeSetupUi;
use App\Jobs\InstallRemnawaveNode;
use App\Modules\Identity\Infrastructure\Models\TelegramAccount;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Provisioning\Application\ManageAdminArianetOperations;
use App\Modules\Provisioning\Application\ManageNodeInstallation;
use App\Modules\Provisioning\Infrastructure\NodeSetup\NodeSshInstaller;
use App\Modules\Provisioning\Infrastructure\NodeSetup\NodeSshPreflight;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ChatType;
use SergiX44\Nutgram\Telegram\Types\Chat\Chat;
use SergiX44\Nutgram\Telegram\Types\User\User as TelegramUser;
use Symfony\Component\Process\Process;

uses(RefreshDatabase::class);

/** @return array{actor:User,other:User,ready:array<string,mixed>} */
function nw02Fixture(): array
{
    config()->set('super_admin.telegram_ids', ['981101', '981102']);
    config()->set('services.remnawave.url', 'https://rw.nw02.test');
    config()->set('services.remnawave.token', 'fake-token');
    config()->set('services.remnawave.writes_enabled', false);
    config()->set('services.remnawave.node_ssh_setup_enabled', true);
    config()->set('services.remnawave.node_ssh_install_enabled', true);
    config()->set('queue.default', 'database');

    $actor = User::factory()->create();
    $actor->syncRoles(['super-admin']);
    TelegramAccount::query()->create(['user_id' => $actor->id, 'telegram_user_id' => 981101]);
    $other = User::factory()->create();
    $other->syncRoles(['member']);

    return [
        'actor' => $actor,
        'other' => $other,
        'ready' => [
            'name' => 'Node-Test-02',
            'ip' => '194.5.192.133',
            'port' => 22,
            'username' => 'root',
            'secret' => Crypt::encryptString('not-a-real-password'),
            'host' => ['knownHost' => '194.5.192.133 ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIGFAKE'],
            'profile' => ['uuid' => '550e8400-e29b-41d4-a716-446655440001', 'name' => 'Main'],
            'inbound' => ['uuid' => '550e8400-e29b-41d4-a716-446655440002', 'name' => 'Shadowsocks'],
        ],
    ];
}

/** @param callable(string):mixed $callback */
function nw02WithFakeSsh(string $output, callable $callback): mixed
{
    $directory = sys_get_temp_dir().'/nw02-fake-ssh-'.bin2hex(random_bytes(6));
    if (! mkdir($directory, 0700, true)) {
        throw new RuntimeException('Could not create fake SSH directory.');
    }
    $capture = $directory.'/stdin';
    $binary = $directory.'/ssh';
    $script = "#!/bin/sh\n/bin/cat > ".escapeshellarg($capture)."\nprintf '%s\\n' ".escapeshellarg($output)."\n";
    if (file_put_contents($binary, $script) === false || ! chmod($binary, 0700)) {
        throw new RuntimeException('Could not create fake SSH executable.');
    }

    $originalPath = getenv('PATH') ?: '/usr/bin:/bin';
    $serverPath = $_SERVER['PATH'] ?? null;
    $envPath = $_ENV['PATH'] ?? null;
    $path = $directory.PATH_SEPARATOR.$originalPath;
    putenv('PATH='.$path);
    $_SERVER['PATH'] = $path;
    $_ENV['PATH'] = $path;

    try {
        return $callback($capture);
    } finally {
        putenv('PATH='.$originalPath);
        if ($serverPath === null) {
            unset($_SERVER['PATH']);
        } else {
            $_SERVER['PATH'] = $serverPath;
        }
        if ($envPath === null) {
            unset($_ENV['PATH']);
        } else {
            $_ENV['PATH'] = $envPath;
        }
        @unlink($capture);
        @unlink($binary);
        @rmdir($directory);
    }
}

it('NW-02 pins future installations to the approved Remnawave Node image', function (): void {
    $source = file_get_contents(base_path('app/Modules/Provisioning/Infrastructure/NodeSetup/NodeSshInstaller.php'));

    expect($source)
        ->toContain("private const NODE_IMAGE = 'remnawave/node:3.4.6';")
        ->toContain(".'    image: '.self::NODE_IMAGE.")
        ->not->toContain('remnawave/node:3.4.2');
});

it('NW-02 defaults off, queues opaque identifier only, and reserves a VPS once', function (): void {
    $fixture = nw02Fixture();
    Queue::fake();
    Http::preventStrayRequests();
    $manager = app(ManageNodeInstallation::class);
    config()->set('services.remnawave.node_ssh_install_enabled', false);

    expect(fn () => $manager->enqueue($fixture['actor']->id, $fixture['ready']))->toThrow(RuntimeException::class);
    Queue::assertNothingPushed();
    Http::assertNothingSent();

    config()->set('services.remnawave.node_ssh_install_enabled', true);
    $identifier = $manager->enqueue($fixture['actor']->id, $fixture['ready']);
    expect($identifier)->toMatch('/\A[a-f0-9]{32}\z/D');
    Queue::assertPushed(InstallRemnawaveNode::class, 1);
    Queue::assertPushed(InstallRemnawaveNode::class, fn (InstallRemnawaveNode $job): bool => $job->identifier === $identifier);
    $stored = Cache::get('nw02:access:'.$identifier);
    expect($stored)->toBeString()
        ->not->toContain('not-a-real-password')
        ->not->toContain('194.5.192.133');

    expect(fn () => $manager->enqueue($fixture['actor']->id, $fixture['ready']))->toThrow(RuntimeException::class);
    expect(fn () => $manager->status($fixture['other']->id, $identifier))->toThrow(AuthorizationException::class);
    Http::assertNothingSent();
});

it('NW-02 expires only the per-IP admission reservation after five minutes', function (): void {
    $fixture = nw02Fixture();
    Queue::fake();

    $identifier = app(ManageNodeInstallation::class)->enqueue($fixture['actor']->id, $fixture['ready']);
    $reservation = 'nw02:host:'.$fixture['ready']['ip'];
    $now = Carbon::now();

    expect(Cache::get($reservation))->toBe($identifier);

    Carbon::setTestNow($now->copy()->addMinutes(4)->addSeconds(59));
    try {
        expect(Cache::get($reservation))->toBe($identifier);

        Carbon::setTestNow($now->copy()->addMinutes(5)->addSecond());
        expect(Cache::get($reservation))->toBeNull()
            ->and(Cache::get('nw02:status:'.$identifier)['state'])->toBe('queued')
            ->and(Cache::get('nw02:last:'.$fixture['actor']->id))->toBe($identifier)
            ->and(Cache::get('nw02:active-host:'.$fixture['ready']['ip']))->toBe($identifier);
        expect(fn () => ManageAdminArianetOperations::assertHostAvailable($fixture['ready']['ip']))->toThrow(RuntimeException::class);
        ManageAdminArianetOperations::assertHostAvailable('194.5.192.134');
    } finally {
        Carbon::setTestNow();
    }
});

it('NW-02 persists only a validated selected Cloudflare A-record snapshot', function (): void {
    $fixture = nw02Fixture();
    Queue::fake();
    $ready = $fixture['ready'];
    $ready += [
        'dnsName' => 'uae.denagate.ir',
        'dnsZone' => 'denagate.ir',
        'dnsZoneId' => str_repeat('a', 32),
        'dnsRecordExpected' => [
            'id' => str_repeat('b', 32),
            'name' => 'uae.denagate.ir',
            'type' => 'A',
            'content' => '185.194.188.191',
            'proxied' => true,
            'proxiable' => true,
            'editable' => true,
            'modified' => '2026-11-17T08:00:00Z',
        ],
    ];

    $identifier = app(ManageNodeInstallation::class)->enqueue($fixture['actor']->id, $ready);
    $state = Cache::get('nw02:status:'.$identifier);
    expect($state['dnsName'])->toBe('uae.denagate.ir')
        ->and($state['dnsRecordExpected'])->toBe($ready['dnsRecordExpected']);

    $invalid = $fixture['ready'];
    $invalid['ip'] = '194.5.192.134';
    $invalid += [
        'dnsName' => 'uae.denagate.ir',
        'dnsZone' => 'denagate.ir',
        'dnsZoneId' => str_repeat('a', 32),
        'dnsRecordExpected' => [
            'id' => str_repeat('b', 32),
            'name' => 'uae.denagate.ir',
            'type' => 'A',
            'content' => '10.0.0.8',
            'proxied' => true,
            'proxiable' => true,
            'editable' => true,
            'modified' => null,
        ],
    ];
    expect(fn () => app(ManageNodeInstallation::class)->enqueue($fixture['actor']->id, $invalid))
        ->toThrow(RuntimeException::class);
    Queue::assertPushed(InstallRemnawaveNode::class, 1);
});

it('NW-02 launches once using GET keygen and never performs Provider POST', function (): void {
    $fixture = nw02Fixture();
    Queue::fake();
    $manager = app(ManageNodeInstallation::class);
    $identifier = $manager->enqueue($fixture['actor']->id, $fixture['ready']);
    Http::fake([
        'https://rw.nw02.test/api/keygen' => Http::response(['response' => ['secretKey' => str_repeat('A', 64)]], 200),
    ]);

    $fake = Mockery::mock(NodeSshInstaller::class);
    $fake->shouldReceive('start')->once()->withArgs(static fn (...$args): bool => $args[0] === '194.5.192.133'
        && $args[3] === 'not-a-real-password'
        && $args[5] === str_repeat('A', 64)
        && $args[6] === $identifier);
    app()->instance(NodeSshInstaller::class, $fake);
    $manager = app(ManageNodeInstallation::class);

    (new InstallRemnawaveNode($identifier))->handle($manager);
    (new InstallRemnawaveNode($identifier))->handle($manager);
    expect(Cache::get('nw02:status:'.$identifier)['state'])->toBe('started');
    Http::assertSentCount(1);
    Http::assertSent(static fn (Request $request): bool => $request->method() === 'GET'
        && $request->url() === 'https://rw.nw02.test/api/keygen');
});

it('NW-02 reports an uncertain operation on malformed keygen and never retries SSH', function (): void {
    $fixture = nw02Fixture();
    Queue::fake();
    $manager = app(ManageNodeInstallation::class);
    $identifier = $manager->enqueue($fixture['actor']->id, $fixture['ready']);
    Http::fake(['https://rw.nw02.test/api/keygen' => Http::response(['response' => []], 200)]);
    $fake = Mockery::mock(NodeSshInstaller::class);
    $fake->shouldNotReceive('start');
    app()->instance(NodeSshInstaller::class, $fake);
    $manager = app(ManageNodeInstallation::class);
    Log::spy();
    $manager->launch($identifier);
    $manager->launch($identifier);
    expect(Cache::get('nw02:status:'.$identifier)['state'])->toBe('uncertain');
    Http::assertSentCount(1);
    Log::shouldHaveReceived('error')->once()->with('denagate.operation.node_installation', Mockery::on(static fn (array $context): bool => array_diff_key($context, array_flip(['diagnostic', 'exception_type', 'exception_location'])) === [
        'stage' => 'key_generation', 'reason_code' => 'unexpected_failure',
    ]));
    Log::shouldHaveReceived('error')->once();
});

it('NW-02 status rechecks root identity and destroys credentials when Node runs', function (): void {
    $fixture = nw02Fixture();
    Queue::fake();
    $manager = app(ManageNodeInstallation::class);
    $identifier = $manager->enqueue($fixture['actor']->id, $fixture['ready']);
    $state = Cache::get('nw02:status:'.$identifier);
    $state['state'] = 'started';
    Cache::put('nw02:status:'.$identifier, $state, now()->addHour());

    $fake = Mockery::mock(NodeSshInstaller::class);
    $fake->shouldReceive('status')->once()
        ->withArgs(static fn (...$args): bool => $args[5] === $identifier)
        ->andReturn('running');
    app()->instance(NodeSshInstaller::class, $fake);
    $manager = app(ManageNodeInstallation::class);
    expect($manager->status($fixture['actor']->id, $identifier)['state'])->toBe('running')
        ->and(Cache::get('nw02:access:'.$identifier))->toBeNull();

    $fixture['actor']->syncRoles(['member']);
    expect(fn () => $manager->status($fixture['actor']->id, $identifier))->toThrow(AuthorizationException::class);
});

it('NW-02 never adopts another installation identifier remote status', function (): void {
    $fixture = nw02Fixture();
    Queue::fake();
    $manager = app(ManageNodeInstallation::class);
    $identifier = $manager->enqueue($fixture['actor']->id, $fixture['ready']);
    $state = Cache::get('nw02:status:'.$identifier);
    $state['state'] = 'uncertain';
    Cache::put('nw02:status:'.$identifier, $state, now()->addHour());

    $fake = Mockery::mock(NodeSshInstaller::class);
    $fake->shouldReceive('status')->once()
        ->withArgs(static fn (...$args): bool => $args[5] === $identifier)
        ->andReturn('unknown');
    app()->instance(NodeSshInstaller::class, $fake);

    expect(app(ManageNodeInstallation::class)->status($fixture['actor']->id, $identifier)['state'])->toBe('uncertain');
    expect(fn () => app(ManageNodeInstallation::class)->context($fixture['actor']->id, $identifier))
        ->toThrow(RuntimeException::class);
});

it('NW-02 keeps pre-deploy installation checkpoints compatible with unbound remote status', function (): void {
    $fixture = nw02Fixture();
    Queue::fake();
    $manager = app(ManageNodeInstallation::class);
    $identifier = $manager->enqueue($fixture['actor']->id, $fixture['ready']);
    $state = Cache::get('nw02:status:'.$identifier);
    unset($state['remoteStatusBound']);
    $state['state'] = 'started';
    Cache::put('nw02:status:'.$identifier, $state, now()->addHour());

    $fake = Mockery::mock(NodeSshInstaller::class);
    $fake->shouldReceive('status')->once()
        ->withArgs(static fn (...$args): bool => $args[5] === null)
        ->andReturn('running');
    app()->instance(NodeSshInstaller::class, $fake);

    expect(app(ManageNodeInstallation::class)->status($fixture['actor']->id, $identifier)['state'])->toBe('running');
});

it('NW-02 serializes remote bootstrap and binds remote status to the installation identifier', function (): void {
    $source = file_get_contents(base_path('app/Modules/Provisioning/Infrastructure/NodeSetup/NodeSshInstaller.php'));
    $manager = file_get_contents(base_path('app/Modules/Provisioning/Application/ManageNodeInstallation.php'));
    $lockPosition = strpos($source, 'flock -n 9');
    $markerPosition = strpos($source, 'test ! -e /opt/parsa-node-install/status');
    $identifierWritePosition = strpos($source, '/opt/parsa-node-install/installation-id');
    $identifierReadPosition = strpos($source, 'test \"$(cat /opt/parsa-node-install/installation-id)\"');

    expect($source)->toContain('command -v flock')
        ->toContain('/run/lock/parsa-node-bootstrap.lock');
    expect($manager)->toContain("'remoteStatusBound' => true");
    expect(is_int($lockPosition) && is_int($markerPosition) && $lockPosition < $markerPosition)->toBeTrue();
    expect(is_int($identifierWritePosition) && is_int($identifierReadPosition))->toBeTrue();
});

it('NW-02 fixed remote installer parses as POSIX shell and has no dynamic command template', function (): void {
    $installer = base_path('resources/scripts/nw02-install-remote.sh');
    $process = new Process(['sh', '-n', $installer]);
    $process->mustRun();

    $script = file_get_contents($installer);
    expect($script)->toContain('docker compose up -d --no-recreate')
        ->toContain('trap')
        ->not->toContain('eval ');
});

it('NW-04 resumes an actor-owned recent setup without extending an expired checkpoint', function (): void {
    $fixture = nw02Fixture();
    Queue::fake();
    Http::preventStrayRequests();
    $manager = app(ManageNodeInstallation::class);

    $id = $manager->enqueue($fixture['actor']->id, $fixture['ready']);
    expect($manager->recent($fixture['actor']->id))->toBe($id);
    expect(fn () => $manager->recent($fixture['other']->id))->toThrow(AuthorizationException::class);

    Cache::forget('nw02:status:'.$id);
    expect($manager->recent($fixture['actor']->id))->toBeNull()
        ->and(Cache::get('nw02:last:'.$fixture['actor']->id))->toBeNull();
    Http::assertNothingSent();
});

it('NW-04 recovers launching state with read-only SSH status and never replays an installer', function (): void {
    $fixture = nw02Fixture();
    Queue::fake();
    Http::preventStrayRequests();
    $manager = app(ManageNodeInstallation::class);
    $id = $manager->enqueue($fixture['actor']->id, $fixture['ready']);
    $state = Cache::get('nw02:status:'.$id);
    $state['state'] = 'launching';
    Cache::put('nw02:status:'.$id, $state, now()->addHour());

    $fake = Mockery::mock(NodeSshInstaller::class);
    $fake->shouldReceive('status')->once()->andReturn('running');
    $fake->shouldNotReceive('start');
    app()->instance(NodeSshInstaller::class, $fake);

    $result = app(ManageNodeInstallation::class)->status($fixture['actor']->id, $id);
    expect($result['state'])->toBe('running')
        ->and(Cache::get('nw02:access:'.$id))->toBeNull()
        ->and(app(ManageNodeInstallation::class)->recent($fixture['actor']->id))->toBe($id);
    Queue::assertPushed(InstallRemnawaveNode::class, 1);
    Http::assertNothingSent();
});

it('NW-04 retains the uncertain state when a recovery poll cannot reach the VPS', function (): void {
    $fixture = nw02Fixture();
    Queue::fake();
    Http::preventStrayRequests();
    $id = app(ManageNodeInstallation::class)->enqueue($fixture['actor']->id, $fixture['ready']);
    $state = Cache::get('nw02:status:'.$id);
    $state['state'] = 'uncertain';
    Cache::put('nw02:status:'.$id, $state, now()->addHour());

    $fake = Mockery::mock(NodeSshInstaller::class);
    $fake->shouldReceive('status')->once()->andThrow(new RuntimeException('SSH unavailable'));
    $fake->shouldNotReceive('start');
    app()->instance(NodeSshInstaller::class, $fake);

    expect(app(ManageNodeInstallation::class)->status($fixture['actor']->id, $id)['state'])->toBe('uncertain');
    Http::assertNothingSent();
});

it('NW-04 hides a completed ready-Node bookmark only after an exact connected RW match', function (): void {
    $fixture = nw02Fixture();
    Queue::fake();
    $manager = app(ManageNodeInstallation::class);
    $id = $manager->enqueue($fixture['actor']->id, $fixture['ready']);
    $state = Cache::get('nw02:status:'.$id);
    $state['state'] = 'running';
    Cache::put('nw02:status:'.$id, $state, now()->addHour());

    Http::fake([
        'https://rw.nw02.test/api/nodes' => Http::response(['response' => [[
            'uuid' => '550e8400-e29b-41d4-a716-446655440012',
            'name' => 'Node-Test-02',
            'address' => '194.5.192.133',
            'port' => 2222,
            'isConnected' => true,
            'isDisabled' => false,
        ]]], 200),
    ]);

    expect($manager->matchingConnectedNode($fixture['actor']->id, $id))->toBeTrue()
        ->and($manager->recent($fixture['actor']->id))->toBeNull()
        ->and(Cache::get('nw02:last:'.$fixture['actor']->id))->toBeNull()
        ->and(Cache::get('nw02:status:'.$id)['state'])->toBe('running');

    Http::assertSent(static fn (Request $r): bool => $r->method() === 'GET'
        && $r->url() === 'https://rw.nw02.test/api/nodes');
    expect(collect(Http::recorded())->filter(static fn (array $pair): bool => $pair[0]->method() !== 'GET'))->toBeEmpty();
});

it('NW-04 does not dismiss unmatched, disconnected or coordinator-owned recent installs', function (): void {
    $fixture = nw02Fixture();
    Queue::fake();
    $manager = app(ManageNodeInstallation::class);
    $id = $manager->enqueue($fixture['actor']->id, $fixture['ready']);
    $state = Cache::get('nw02:status:'.$id);
    $state['state'] = 'running';
    Cache::put('nw02:status:'.$id, $state, now()->addHour());

    Http::fake([
        'https://rw.nw02.test/api/nodes' => Http::response(['response' => [[
            'name' => 'Node-Test-02',
            'address' => '194.5.192.133',
            'port' => 2222,
            'isConnected' => false,
            'isDisabled' => false,
        ]]], 200),
    ]);
    expect($manager->recent($fixture['actor']->id))->toBe($id);

    $state['nodeStage'] = 'registered';
    Cache::put('nw02:status:'.$id, $state, now()->addHour());
    expect($manager->recent($fixture['actor']->id))->toBe($id);

    $state['nodeStage'] = null;
    Cache::put('nw02:status:'.$id, $state, now()->addHour());
    Http::fake(['https://rw.nw02.test/api/nodes' => Http::response([], 503)]);
    expect($manager->recent($fixture['actor']->id))->toBe($id);
});

it('NW-04 manually closes only the exact operator bookmark without clearing installation', function (): void {
    $fixture = nw02Fixture();
    Queue::fake();
    Http::preventStrayRequests();
    $manager = app(ManageNodeInstallation::class);
    $id = $manager->enqueue($fixture['actor']->id, $fixture['ready']);
    $otherId = str_repeat('b', 32);
    $state = Cache::get('nw02:status:'.$id);
    Cache::put('nw02:status:'.$otherId, $state, now()->addHour());

    expect($manager->closeRecent($fixture['actor']->id, $otherId))->toBeFalse()
        ->and(Cache::get('nw02:last:'.$fixture['actor']->id))->toBe($id)
        ->and(fn () => $manager->closeRecent($fixture['other']->id, $id))->toThrow(AuthorizationException::class)
        ->and($manager->closeRecent($fixture['actor']->id, $id))->toBeTrue()
        ->and(Cache::get('nw02:last:'.$fixture['actor']->id))->toBeNull()
        ->and(Cache::get('nw02:status:'.$id)['state'])->toBe('queued')
        ->and($manager->closeRecent($fixture['actor']->id, $id))->toBeFalse();
    Http::assertNothingSent();
});

it('NW-SSH-KEY-02 queues the key mode without any private key or password payload', function (): void {
    $fixture = nw02Fixture();
    Queue::fake();
    $ready = $fixture['ready'];
    unset($ready['secret']);
    $ready['authMode'] = 'key';

    $manager = app(ManageNodeInstallation::class);
    $identifier = $manager->enqueue($fixture['actor']->id, $ready);
    $ciphertext = Cache::get('nw02:access:'.$identifier);
    expect($ciphertext)->toBeString()
        ->not->toContain('BEGIN OPENSSH PRIVATE KEY', 'not-a-real-password');
    $credentials = json_decode(Crypt::decryptString($ciphertext), true, 512, JSON_THROW_ON_ERROR);
    expect($credentials['authMode'])->toBe('key')
        ->and($credentials['secret'])->toBeNull()
        ->and($credentials['username'])->toBe('root');
    Queue::assertPushed(InstallRemnawaveNode::class, 1);
});

it('NW-SSH-KEY-02 rejects ambiguous authentication and keeps password checkpoints compatible', function (): void {
    $fixture = nw02Fixture();
    Queue::fake();
    $ready = $fixture['ready'];
    foreach ([
        ['authMode' => 'key'],
        ['authMode' => 'anything'],
        ['authMode' => 'password', 'secret' => null],
    ] as $override) {
        $invalid = array_replace($ready, $override);
        expect(fn () => app(ManageNodeInstallation::class)->enqueue($fixture['actor']->id, $invalid))
            ->toThrow(RuntimeException::class);
    }
    $invalid = $ready;
    unset($invalid['secret']);
    $invalid['authMode'] = 'anything';
    expect(fn () => app(ManageNodeInstallation::class)->enqueue($fixture['actor']->id, $invalid))
        ->toThrow(RuntimeException::class);
    Queue::assertNothingPushed();

    $legacy = app(ManageNodeInstallation::class)->enqueue($fixture['actor']->id, $ready);
    $access = json_decode(Crypt::decryptString(Cache::get('nw02:access:'.$legacy)), true, 512, JSON_THROW_ON_ERROR);
    unset($access['authMode']);
    Cache::put('nw02:access:'.$legacy, Crypt::encryptString(json_encode($access, JSON_THROW_ON_ERROR)), now()->addHour());
    $status = Cache::get('nw02:status:'.$legacy);
    $status['state'] = 'started';
    Cache::put('nw02:status:'.$legacy, $status, now()->addHour());
    $fake = Mockery::mock(NodeSshInstaller::class);
    $fake->shouldReceive('status')->once()
        ->withArgs(static fn (...$args): bool => $args[3] === 'not-a-real-password'
            && $args[6] === 'password')
        ->andReturn('pending');
    app()->instance(NodeSshInstaller::class, $fake);
    expect(app(ManageNodeInstallation::class)->status($fixture['actor']->id, $legacy)['state'])->toBe('pending');
});

it('NW-SSH-KEY-02 launches only one key-mode job and keeps the remote identifier bound', function (): void {
    $fixture = nw02Fixture();
    Queue::fake();
    $ready = $fixture['ready'];
    unset($ready['secret']);
    $ready['authMode'] = 'key';
    $identifier = app(ManageNodeInstallation::class)->enqueue($fixture['actor']->id, $ready);
    Http::fake(['https://rw.nw02.test/api/keygen' => Http::response([
        'response' => ['secretKey' => str_repeat('A', 64)],
    ], 200)]);
    $fake = Mockery::mock(NodeSshInstaller::class);
    $fake->shouldReceive('start')->once()->withArgs(static fn (...$args): bool => $args[3] === '' && $args[6] === $identifier && $args[7] === 'key');
    app()->instance(NodeSshInstaller::class, $fake);
    $manager = app(ManageNodeInstallation::class);
    $manager->launch($identifier);
    $manager->launch($identifier);
    expect(Cache::get('nw02:status:'.$identifier)['state'])->toBe('started');
    Http::assertSentCount(1);

    $status = Cache::get('nw02:status:'.$identifier);
    $status['state'] = 'started';
    Cache::put('nw02:status:'.$identifier, $status, now()->addHour());
    $statusFake = Mockery::mock(NodeSshInstaller::class);
    $statusFake->shouldReceive('status')->once()->withArgs(static fn (...$args): bool => $args[3] === '' && $args[5] === $identifier && $args[6] === 'key')
        ->andReturn('running');
    app()->instance(NodeSshInstaller::class, $statusFake);
    expect(app(ManageNodeInstallation::class)->status($fixture['actor']->id, $identifier)['state'])->toBe('running')
        ->and(Cache::get('nw02:access:'.$identifier))->toBeNull();
});

it('NW-05 checks a prepared Node through Docker without probing management or client ports', function (): void {
    $ip = '194.5.192.133';
    $knownHost = $ip.' ssh-ed25519 '.base64_encode(str_repeat('x', 32));

    nw02WithFakeSsh('Linux|running|true|remnawave/node:3.4.6', function (string $capture) use ($ip, $knownHost): void {
        $result = app(NodeSshPreflight::class)->inspectReadyNode($ip, 22, 'root', 'test-password', $knownHost);

        $command = file_get_contents($capture);
        expect($result)->toBe(['status' => 'running', 'image' => 'remnawave/node:3.4.6', 'os' => 'Linux'])
            ->and($command)->toContain('docker info')
            ->toContain('docker inspect')
            ->not->toContain('nc ')
            ->not->toContain('ss -')
            ->not->toContain('curl ')
            ->not->toContain('2222')
            ->not->toContain('443')
            ->not->toContain('8443');
    });
});

it('NW-05 refuses a stopped or non-Remnawave container in the basic prepared Node check', function (): void {
    $ip = '194.5.192.133';
    $knownHost = $ip.' ssh-ed25519 '.base64_encode(str_repeat('x', 32));

    nw02WithFakeSsh('Linux|exited|false|remnawave/node:3.4.6', function () use ($ip, $knownHost): void {
        expect(fn () => app(NodeSshPreflight::class)->inspectReadyNode($ip, 22, 'root', 'test-password', $knownHost))
            ->toThrow(RuntimeException::class);
    });

    nw02WithFakeSsh('Linux|running|true|alpine:latest', function () use ($ip, $knownHost): void {
        expect(fn () => app(NodeSshPreflight::class)->inspectReadyNode($ip, 22, 'root', 'test-password', $knownHost))
            ->toThrow(RuntimeException::class);
    });
});

it('NW-SSH-KEY-02 fails closed on unavailable key and unsupported authentication', function (): void {
    $preflight = app(NodeSshPreflight::class);
    $ip = '194.5.192.133';
    $host = $ip.' ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIGFAKE';
    expect(fn () => $preflight->check($ip, 22, 'root', '', $host, 'invalid'))
        ->toThrow(RuntimeException::class);
    expect(fn () => $preflight->check($ip, 22, 'notroot', '', $host, 'key'))
        ->toThrow(RuntimeException::class);
    expect(fn () => $preflight->check($ip, 22, 'root', 'unexpected-password', $host, 'key'))
        ->toThrow(RuntimeException::class);
    if (! $preflight->keyAvailable()) {
        expect(fn () => $preflight->check($ip, 22, 'root', '', $host, 'key'))
            ->toThrow(RuntimeException::class);
    }
});

it('NW-SSH-KEY-02 preserves the private Admin wizard password route and rejects forged choices', function (): void {
    $fixture = nw02Fixture();
    $bot = Mockery::mock(Nutgram::class);
    $bot->shouldReceive('chat')->andReturn(Chat::make(981101, ChatType::PRIVATE));
    $bot->shouldReceive('user')->andReturn(TelegramUser::make(981101, false, 'Operator'));
    $bot->shouldReceive('isCallbackQuery')->andReturn(false);
    $bot->shouldReceive('sendMessage')->andReturnNull();

    $key = TelegramBotContext::current()->cacheKey('nw01:draft:'.$fixture['actor']->id);
    Cache::put($key, [
        'stage' => 'username', 'name' => 'Test', 'ip' => '194.5.192.133', 'port' => 22,
    ], now()->addMinutes(10));
    $ui = app(AdminNodeSetupUi::class);
    expect($ui->text($bot, 'root'))->toBeTrue()
        ->and(Cache::get($key)['stage'])->toBe('auth');
    $ui->chooseAuth($bot, 'forged');
    expect(Cache::get($key)['stage'])->toBe('auth');
    $ui->chooseAuth($bot, 'password');
    expect(Cache::get($key)['stage'])->toBe('password');
    $ui->stepBack($bot);
    expect(Cache::get($key)['stage'])->toBe('auth');
    $ui->stepBack($bot);
    expect(Cache::get($key)['stage'])->toBe('username');
});

it('NW-02 handles package readiness safely without touching a real host', function (string $scenario): void {
    $process = new Process([
        'sh',
        base_path('tests/Fixtures/nw02-installer-scenarios.sh'),
        base_path('resources/scripts/nw02-install-remote.sh'),
        $scenario,
    ]);
    $process->setTimeout(20);
    expect($process->mustRun()->getExitCode())->toBe(0);
})->with([
    'clean', 'debian', 'preinstalled', 'cloud-ok', 'cloud-degraded',
    'cloud-timeout', 'cloud-failed', 'incomplete', 'audit-busy',
    'lists-transient', 'lists-permanent', 'update-failed', 'install-lock',
]);

it('NW-02 reads only known remote failure reasons and preserves legacy status', function (string $reply, string $expected): void {
    nw02WithFakeSsh($reply, function (string $capture) use ($expected): void {
        $installer = app(NodeSshInstaller::class);
        $identifier = str_repeat('a', 32);
        expect($installer->status('194.5.192.133', 22, 'root', 'not-a-real-password', '194.5.192.133 ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIGFAKE', $identifier))->toBe($expected);
        expect(file_get_contents($capture))->toContain('/opt/parsa-node-install/installation-id')
            ->toContain($identifier)
            ->toContain('/opt/parsa-node-install/failure-reason');
    });
})->with([
    ['failed:apt_lock_timeout', 'failed:apt_lock_timeout'],
    ['failed:cloud_init_timeout', 'failed:cloud_init_timeout'],
    ['failed:private-payload', 'failed'],
    ['failed', 'failed'],
    ['running', 'running'],
    ['unrecognized', 'unknown'],
]);

it('NW-02 persists a known terminal failure without replaying SSH and logs it once', function (): void {
    $fixture = nw02Fixture();
    Queue::fake();
    Http::preventStrayRequests();
    $manager = app(ManageNodeInstallation::class);
    $identifier = $manager->enqueue($fixture['actor']->id, $fixture['ready']);
    $state = Cache::get('nw02:status:'.$identifier);
    $state['state'] = 'started';
    Cache::put('nw02:status:'.$identifier, $state, now()->addHour());

    $fake = Mockery::mock(NodeSshInstaller::class);
    $fake->shouldNotReceive('start');
    $fake->shouldReceive('status')->once()->andReturn('failed:cloud_init_timeout');
    app()->instance(NodeSshInstaller::class, $fake);
    $manager = app(ManageNodeInstallation::class);
    Log::spy();

    $status = $manager->status($fixture['actor']->id, $identifier);
    expect($status['state'])->toBe('failed')
        ->and($status['failureReason'])->toBe('cloud_init_timeout')
        ->and(Cache::get('nw02:active-host:'.$fixture['ready']['ip']))->toBeNull();
    expect($manager->status($fixture['actor']->id, $identifier))->toBe($status);
    Log::shouldHaveReceived('error')->once()->with('denagate.operation.node_installation', Mockery::on(static fn (array $context): bool => $context['stage'] === 'install_result'
        && $context['reason_code'] === 'cloud_init_timeout'));
    Http::assertNothingSent();
});

it('NW-02 releases only verified first-boot firewall dialogs and retains bounded readiness', function (): void {
    $process = new Process([
        'python3',
        base_path('tests/Fixtures/nw02-cloud-init-recovery.py'),
        base_path('resources/scripts/nw02-install-remote.sh'),
    ]);
    $process->setTimeout(20);
    expect($process->mustRun()->getExitCode())->toBe(0);
});
