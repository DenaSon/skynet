<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

beforeEach(function (): void {
    config()->set('denagate_live.enabled', true);
    config()->set('denagate_live.performance_enabled', true);

    // A disposable route exercises the actual web middleware and query event listener,
    // without running real payments, Provider operations or customer requests.
    Route::middleware('web')->post('/livewire-perf-test/update', function () {
        session()->put('denagate_live.user_id', 1);
        DB::select('select 1');
        DB::select('select 2');

        return response()->json(['private' => 'RESPONSE_SECRET']);
    });
});

it('records bounded request timing and query totals without storing payload contents', function (): void {
    Log::spy();

    $response = $this->withHeader('X-Livewire', 'true')
        ->postJson('https://live.denagate.ir/livewire-perf-test/update', [
            'components' => [
                [
                    'snapshot' => 'SNAPSHOT_SECRET',
                    'calls' => [
                        ['method' => 'showSection', 'params' => ['credit']],
                        ['method' => 'openService', 'params' => [123456]],
                        ['method' => 'CUSTOMER_SECRET', 'params' => ['PARAM_SECRET']],
                    ],
                ],
            ],
        ])->assertOk()->assertHeader('X-DenaGate-Perf-Id');

    $trace = $response->headers->get('X-DenaGate-Perf-Id');

    Log::shouldHaveReceived('info')->once()->withArgs(function (string $event, array $context) use ($trace): bool {
        expect($event)->toBe('denagate_live.performance')
            ->and($context['trace'])->toBe($trace)
            ->and($context['kind'])->toBe('update')
            ->and($context['requested_actions'])->toBe(['showSection:credit', 'openService', 'other'])
            ->and($context['db_queries'])->toBeGreaterThanOrEqual(2)
            ->and($context['db_ms'])->toBeGreaterThanOrEqual(0)
            ->and($context['server_ms'])->toBeGreaterThanOrEqual(0)
            ->and($context['request_bytes'])->toBeGreaterThan(0)
            ->and($context['response_bytes'])->toBe(strlen('{"private":"RESPONSE_SECRET"}'))
            ->and(json_encode($context))->not->toContain('SECRET', '123456');

        return true;
    });

    expect($response->headers->get('Server-Timing'))->toContain('live;dur=');
});

it('does not instrument other hosts or disabled diagnostics', function (): void {
    Log::spy();

    $this->withHeader('X-Livewire', 'true')
        ->postJson('https://crm.denagate.ir/livewire-perf-test/update')
        ->assertOk()->assertHeaderMissing('X-DenaGate-Perf-Id');

    config()->set('denagate_live.performance_enabled', false);

    $this->postJson('https://live.denagate.ir/livewire-perf-test/update')
        ->assertOk()->assertHeaderMissing('X-DenaGate-Perf-Id');

    Log::shouldNotHaveReceived('info')->withArgs(fn (string $event): bool => $event === 'denagate_live.performance');
});

it('does not count queries outside the instrumented request', function (): void {
    Log::spy();

    $this->withHeader('X-Livewire', 'true')
        ->postJson('https://live.denagate.ir/livewire-perf-test/update')
        ->assertOk();

    expect(request()->attributes->has('denagate_live.performance_counter'))->toBeFalse();

    DB::select('select 3');
    Log::shouldHaveReceived('info')->once();
});
