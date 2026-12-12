<?php

declare(strict_types=1);

use App\Modules\Provisioning\Application\LogSanitizer;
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

it('preserves the original safe infrastructure cause and source location without exposing provider secrets', function (): void {
    Log::spy();
    $cause = new RuntimeException('Floating IP confirmation is invalid or consumed.');
    CriticalOperationLog::failure('cloud_operation', 'continuation', ['operation_id' => 10, 'server_id' => 90, 'child_id' => 11],
        new RuntimeException('Bearer private-provider-secret', 0, $cause));

    Log::shouldHaveReceived('error')->once()->withArgs(static function (string $message, array $context): bool {
        expect($message)->toBe('denagate.operation.cloud_operation')
            ->and($context['diagnostic'])->toBe('Floating IP confirmation is invalid or consumed.')
            ->and($context['exception_type'])->toBe(RuntimeException::class)
            ->and($context['exception_location'])->toMatch('~^tests/Feature/Runtime/CriticalOperationLogTest\.php:\d+$~')
            ->and($context['child_id'])->toBe(11)
            ->and(json_encode($context, JSON_THROW_ON_ERROR))->not->toContain('private-provider-secret');
        $rows = LogSanitizer::operationRows($context);
        expect(implode("\n", $rows))->toContain('Floating IP confirmation is invalid or consumed.', 'RuntimeException', 'CriticalOperationLogTest.php');
        $group = LogSanitizer::operationRows($context, includeDiagnostics: false);
        expect(implode("\n", $group))->not->toContain('Floating IP confirmation', 'RuntimeException', 'CriticalOperationLogTest.php');

        return true;
    });
});

it('never exports arbitrary infrastructure exception text or forged diagnostic fields', function (): void {
    Log::spy();
    CriticalOperationLog::failure('cloud_operation', 'continuation', ['operation_id' => 10],
        new ConnectionException('Bearer hidden-secret https://private.test/token'));
    Log::shouldHaveReceived('error')->once()->withArgs(static function (string $message, array $context): bool {
        expect($context['exception_type'])->toBe(ConnectionException::class)
            ->and($context)->not->toHaveKeys(['diagnostic', 'checkpoint'])
            ->and(json_encode($context, JSON_THROW_ON_ERROR))->not->toContain('hidden-secret', 'private.test', 'secret-checkpoint');

        return true;
    });
    $rows = LogSanitizer::operationRows([
        'diagnostic' => 'hidden-secret',
        'checkpoint' => 'hidden-secret',
        'exception_type' => 'Bearer hidden-secret',
        'exception_location' => '/private/hidden-secret.php:10',
    ]);
    expect($rows)->toBe([]);
});

it('projects only allowlisted trial transport details in private operation reports', function (): void {
    $context = ['reason_code' => 'provider_connection', 'transport_error' => 'timeout', 'curl_errno' => 28];
    $rows = LogSanitizer::operationRows($context);
    expect($rows['نوع اختلال ارتباط'])->toBe('اتمام زمان انتظار')
        ->and($rows['کد خطای ارتباط'])->toBe('28');
    expect(LogSanitizer::operationRows($context, includeDiagnostics: false))->toBe([
        'علت' => CriticalOperationLog::REASONS['provider_connection'],
    ]);
    foreach ([
        ['transport_error' => 'private-token', 'curl_errno' => 28],
        ['transport_error' => 'timeout', 'curl_errno' => '28'],
        ['transport_error' => 'timeout', 'curl_errno' => 999],
        ['transport_error' => 'dns_resolution', 'curl_errno' => 28],
    ] as $invalid) {
        expect(LogSanitizer::operationRows(['reason_code' => 'provider_connection'] + $invalid))->toBe([
            'علت' => CriticalOperationLog::REASONS['provider_connection'],
        ]);
    }
    expect(LogSanitizer::operationRows(['reason_code' => 'provider_connection', 'transport_error' => 'unknown']))
        ->toHaveKey('نوع اختلال ارتباط', 'نامشخص');
});
