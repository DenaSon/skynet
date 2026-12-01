<?php

declare(strict_types=1);

use App\Support\CriticalOperationLog;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

it('records a nested financial failure once at the outer boundary and preserves the same exception', function (): void {
    Log::spy();
    $failure = new RuntimeException('hidden bank reference and payload');
    try {
        CriticalOperationLog::financial('admin_credit', 'credit', ['user_id' => 8], static function () use ($failure): void {
            CriticalOperationLog::financial('wallet_topup', 'credit', ['topup_id' => 9], static function () use ($failure): never {
                throw $failure;
            });
        });
        test()->fail('The original exception must propagate.');
    } catch (RuntimeException $exception) {
        expect($exception)->toBe($failure);
        expect(CriticalOperationLog::reported($exception))->toBeTrue();
        report($exception);
    }

    Log::shouldHaveReceived('error')->once()->with('denagate.operation.admin_credit', [
        'stage' => 'credit', 'reason_code' => 'unexpected_failure', 'user_id' => 8,
    ]);
    Log::shouldHaveReceived('error')->once();
});

it('classifies a wrapped connection failure without the provider message or unapproved identifiers', function (): void {
    Log::spy();
    $error = new RuntimeException('private upstream details', 0, new ConnectionException('private connection URL'));
    CriticalOperationLog::failure('activation', 'provider_create', ['order_id' => 854, 'telegram_id' => 123456], $error);
    CriticalOperationLog::failure('activation', 'provider_create', ['order_id' => 854], new RuntimeException('wrapper', 0, $error));

    Log::shouldHaveReceived('error')->once()->with('denagate.operation.activation', [
        'stage' => 'provider_create', 'reason_code' => 'provider_connection', 'order_id' => 854,
    ]);
    Log::shouldHaveReceived('error')->once();
});

it('does not log ordinary validation or change the result of a successful operation', function (): void {
    Log::spy();
    expect(CriticalOperationLog::financial('wallet_purchase', 'settlement', ['order_id' => 3], static fn (): int => 7))->toBe(7);
    expect(fn () => CriticalOperationLog::financial('wallet_purchase', 'settlement', ['order_id' => 3],
        static fn () => throw ValidationException::withMessages(['wallet' => 'Insufficient funds.'])))
        ->toThrow(ValidationException::class);
    Log::shouldNotHaveReceived('error');
});

it('does not replace the original exception if the logging channel is unavailable', function (): void {
    Log::shouldReceive('error')->once()->andThrow(new RuntimeException('log sink unavailable'));
    $error = new RuntimeException('original operation failure');
    try {
        CriticalOperationLog::financial('wallet_topup', 'credit', ['topup_id' => 9], static fn () => throw $error);
        test()->fail('The original exception must propagate.');
    } catch (RuntimeException $exception) {
        expect($exception)->toBe($error)
            ->and(CriticalOperationLog::reported($exception))->toBeFalse();
    }
});
