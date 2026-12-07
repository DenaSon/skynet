<?php

use App\Modules\Provisioning\Infrastructure\Arianet\ArianetCloudReadClient;
use App\Modules\Provisioning\Infrastructure\Arianet\ArianetCloudWriteClient;
use App\Modules\Provisioning\Infrastructure\Arianet\ArianetCloudWriteUncertain;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;

beforeEach(function (): void {
    config()->set('services.arianet_cloud.purchase_enabled', false);
    config()->set('services.arianet_cloud.read_token', 'read-only-secret');
    config()->set('services.arianet_cloud.timeout', 10);
    Http::preventStrayRequests();
});

it('never calls the provider while the independent Cloud purchase switch is off', function (): void {
    Http::fake();
    $cloud = app(ArianetCloudWriteClient::class);

    expect(fn () => $cloud->createServer('denagate-test', 'ovh', 8, 'ubuntu-24.04', 7))
        ->toThrow(RuntimeException::class, 'disabled');
    Http::assertNothingSent();
});

it('refuses absent or invalid one-token write configuration before any request', function (): void {
    Http::fake();
    config()->set('services.arianet_cloud.purchase_enabled', true);
    $cloud = app(ArianetCloudWriteClient::class);

    config()->set('services.arianet_cloud.read_token', null);
    expect(fn () => $cloud->createServer('node', 'ovh', 8, 'ubuntu-24.04', 9))->toThrow(RuntimeException::class, 'not configured');

    config()->set('services.arianet_cloud.read_token', 'read-only-secret');
    config()->set('services.arianet_cloud.timeout', 0);
    expect(fn () => $cloud->createServer('node', 'ovh', 8, 'ubuntu-24.04', 9))->toThrow(RuntimeException::class, 'timeout');

    Http::assertNothingSent();
});

it('validates all Cloud create inputs and forbids generic or bulk requests', function (): void {
    Http::fake();
    config()->set('services.arianet_cloud.purchase_enabled', true);
    $cloud = app(ArianetCloudWriteClient::class);

    foreach ([
        ['bad/name', 'ovh', 8, 'ubuntu-24.04', 7],
        ['node', 'OVH', 8, 'ubuntu-24.04', 7],
        ['node', 'ovh/../x', 8, 'ubuntu-24.04', 7],
        ['node', 'ovh', 0, 'ubuntu-24.04', 7],
        ['node', 'ovh', 8, 'snapshot:22', 7],
        ['node', 'ovh', 8, 'ubuntu-24.04', 0],
        [str_repeat('x', 64), 'ovh', 8, 'ubuntu-24.04', 7],
    ] as $args) {
        expect(fn () => $cloud->createServer(...$args))->toThrow(InvalidArgumentException::class);
    }
    Http::assertNothingSent();
});

it('posts exactly one single-server create and never exposes root password', function (): void {
    config()->set('services.arianet_cloud.purchase_enabled', true);
    Http::fake(['https://api.ariaservice.net/cloud/v1/servers' => Http::response([
        'data' => ['id' => 123, 'status' => 'building'],
        'servers' => [['data' => ['id' => 123], 'action_id' => 77]],
        'action_id' => 77,
        'root_password' => 'one-time-private-root-password',
    ], 201)]);

    $result = app(ArianetCloudWriteClient::class)->createServer(
        'denagate-01', 'ovh', 8, 'ubuntu-24.04', 9,
    );

    expect($result)->toBe(['server_id' => 123, 'action_id' => 77])
        ->not->toHaveKey('root_password');

    Http::assertSent(static fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === 'https://api.ariaservice.net/cloud/v1/servers'
        && $request->hasHeader('Authorization', 'Bearer read-only-secret')
        && $request['count'] === 1
        && $request['name'] === 'denagate-01'
        && $request['datacenter'] === 'ovh'
        && $request['plan_id'] === 8
        && $request['image'] === 'ubuntu-24.04'
        && $request['ssh_key_ids'] === [9]
        && array_keys($request->data()) === ['name', 'datacenter', 'plan_id', 'image', 'ssh_key_ids', 'count']);
    Http::assertSentCount(1);
});

it('rejects confirmed status with invalid or mismatched action receipts as uncertain', function (): void {
    config()->set('services.arianet_cloud.purchase_enabled', true);
    Http::fakeSequence()
        ->push(['data' => ['id' => 10], 'servers' => [], 'action_id' => 5, 'root_password' => 'secret'], 201)
        ->push(['data' => ['id' => 10], 'servers' => [['data' => ['id' => 11], 'action_id' => 5]], 'action_id' => 5, 'root_password' => 'secret'], 201);

    $cloud = app(ArianetCloudWriteClient::class);
    expect(fn () => $cloud->createServer('node', 'ovh', 8, 'ubuntu-24.04', 9))
        ->toThrow(ArianetCloudWriteUncertain::class);
    expect(fn () => $cloud->createServer('node', 'ovh', 8, 'ubuntu-24.04', 9))
        ->toThrow(ArianetCloudWriteUncertain::class);
    Http::assertSentCount(2);
});

it('distinguishes definite upstream rejections from ambiguous outcomes without replay', function (): void {
    config()->set('services.arianet_cloud.purchase_enabled', true);
    $secret = 'one-time-private-root-password';
    Http::fakeSequence()
        ->push(['error' => $secret], 402)
        ->push(['error' => $secret], 409)
        ->push(['error' => $secret], 422)
        ->push(['error' => $secret], 429, ['Retry-After' => '10'])
        ->push(['error' => $secret], 503, ['Retry-After' => '15'])
        ->push('', 302, ['Location' => 'https://evil.invalid/collect'])
        ->push('not-json', 201);

    $cloud = app(ArianetCloudWriteClient::class);
    foreach ([402, 409, 422] as $status) {
        try {
            $cloud->createServer('node', 'ovh', 8, 'ubuntu-24.04', 9);
            test()->fail('Expected HTTP '.$status.' rejection.');
        } catch (RuntimeException $e) {
            expect($e)->not->toBeInstanceOf(ArianetCloudWriteUncertain::class);
            expect($e->getMessage())->not->toContain($secret);
        }
    }

    foreach (range(1, 4) as $attempt) {
        expect(fn () => $cloud->createServer('node', 'ovh', 8, 'ubuntu-24.04', 9))->toThrow(ArianetCloudWriteUncertain::class);
    }

    Http::assertSentCount(7);
});

it('treats connection failures as ambiguous and never automatically retries', function (): void {
    config()->set('services.arianet_cloud.purchase_enabled', true);
    $attempts = 0;
    Http::fake(static function () use (&$attempts): never {
        $attempts++;
        throw new ConnectionException('Authorization: Bearer read-only-secret');
    });

    expect(fn () => app(ArianetCloudWriteClient::class)->createServer('node', 'ovh', 8, 'ubuntu-24.04', 9))
        ->toThrow(ArianetCloudWriteUncertain::class, 'outcome is unknown');

    expect($attempts)->toBe(1);
    Http::assertNothingSent();
});

it('keeps GET reads available while the Cloud purchase switch is disabled', function (): void {
    Http::fake(['https://api.ariaservice.net/cloud/v1/*' => Http::response(['data' => []])]);
    config()->set('services.arianet_cloud.purchase_enabled', false);

    expect(app(ArianetCloudReadClient::class)->servers()['data'])->toBe([]);
    Http::assertSent(static fn (Request $request): bool => $request->method() === 'GET'
        && $request->hasHeader('Authorization', 'Bearer read-only-secret'));
    Http::assertSentCount(1);
});

it('loads independent floating mutation gates as default-off without inheriting a dotenv file', function (bool|string $provider, bool|string $guest, array $expected): void {
    // A fresh PHP process loads the actual config before Laravel dotenv boot.
    // Symfony's false env value removes inherited variables for this child only.
    $process = new Process([
        PHP_BINARY,
        '-r',
        'require "vendor/autoload.php"; $cloud = (require "config/services.php")["arianet_cloud"]; echo json_encode([$cloud["floating_operations_enabled"], $cloud["floating_guest_enabled"]], JSON_THROW_ON_ERROR);',
    ], base_path(), [
        'ARIANET_CLOUD_FLOATING_OPERATIONS_ENABLED' => $provider,
        'ARIANET_CLOUD_FLOATING_GUEST_ENABLED' => $guest,
    ]);
    $process->mustRun();

    expect(json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR))->toBe($expected);
})->with([
    'absent' => [false, false, [false, false]],
    'explicitly disabled' => ['false', 'false', [false, false]],
    'provider only' => ['true', false, [true, false]],
    'guest only' => [false, 'true', [false, true]],
    'both enabled' => ['true', 'true', [true, true]],
]);
