<?php

declare(strict_types=1);

use App\Interfaces\Telegram\Processing\ClaimState;
use App\Interfaces\Telegram\Processing\ProcessSalesTelegramUpdate;
use App\Interfaces\Telegram\Processing\ProcessTelegramUpdate;
use App\Interfaces\Telegram\Processing\TelegramUpdateReceipts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('nutgram.token', '123:admin');
    config()->set('telegram.webhook_secret', 'admin-secret');
    config()->set('telegram.sales.enabled', true);
    config()->set('telegram.sales.token', '321:sales');
    config()->set('telegram.sales.webhook_secret', 'sales-secret');
    config()->set('telegram.sales.performance_enabled', true);

    $this->app->instance(ProcessSalesTelegramUpdate::class, new class implements ProcessSalesTelegramUpdate
    {
        public function handle(): void
        {
            DB::select('select 1');
            DB::select('select 2');
        }
    });
});

function salesPerformanceUpdate(int $id, string $callback = 'sales:subs:search:page:SECRET', string $chatType = 'private'): array
{
    return [
        'update_id' => $id,
        'callback_query' => [
            'id' => 'SECRET_CALLBACK_ID',
            'data' => $callback,
            'message' => ['chat' => ['id' => 123456789, 'type' => $chatType]],
        ],
    ];
}

function salesPerformanceHeaders(): array
{
    return ['X-Telegram-Bot-Api-Secret-Token' => 'sales-secret'];
}

it('records only bounded timings and fixed route categories for newly processed private sales updates', function (): void {
    Log::spy();

    $payload = salesPerformanceUpdate(9101);
    $this->postJson('/api/telegram/sales/webhook', $payload, salesPerformanceHeaders())->assertNoContent();
    $this->postJson('/api/telegram/sales/webhook', $payload, salesPerformanceHeaders())->assertNoContent();

    Log::shouldHaveReceived('info')->once()->withArgs(function (string $event, array $context): bool {
        expect($event)->toBe('denagate_sales.performance')
            ->and(array_keys($context))->toBe(['area', 'server_ms', 'db_queries', 'db_ms'])
            ->and($context['area'])->toBe('customer_search')
            ->and($context['db_queries'])->toBeGreaterThanOrEqual(2)
            ->and($context['db_ms'])->toBeGreaterThanOrEqual(0)
            ->and($context['server_ms'])->toBeGreaterThanOrEqual(0)
            ->and(json_encode($context))->not->toContain('SECRET', '123456789');

        return true;
    });

    expect(request()->attributes->has('denagate_sales.performance_counter'))->toBeFalse();
    DB::select('select 3');
    Log::shouldHaveReceived('info')->once();
});

it('classifies known reply menu captions without retaining arbitrary message text', function (): void {
    Log::spy();

    foreach ([9102 => '💰 اعتبار من', 9103 => 'SECRET_PRIVATE_TEXT'] as $id => $text) {
        $this->postJson('/api/telegram/sales/webhook', [
            'update_id' => $id,
            'message' => ['chat' => ['type' => 'private'], 'text' => $text],
        ], salesPerformanceHeaders())->assertNoContent();
    }

    Log::shouldHaveReceived('info')->once()->with('denagate_sales.performance', Mockery::on(
        fn (array $context): bool => $context['area'] === 'wallet',
    ));
    Log::shouldHaveReceived('info')->once()->with('denagate_sales.performance', Mockery::on(
        fn (array $context): bool => $context['area'] === 'other_message'
            && ! str_contains((string) json_encode($context), 'SECRET'),
    ));
});

it('excludes disabled diagnostics, non-private updates, forbidden requests and busy receipts', function (): void {
    Log::spy();

    $this->postJson('/api/telegram/sales/webhook', salesPerformanceUpdate(9104))->assertForbidden();
    $this->postJson('/api/telegram/sales/webhook', salesPerformanceUpdate(9105, chatType: 'group'), salesPerformanceHeaders())->assertNoContent();

    expect(app(TelegramUpdateReceipts::class)->claim(9106, 'sales'))->toBe(ClaimState::Claimed);
    $this->postJson('/api/telegram/sales/webhook', salesPerformanceUpdate(9106), salesPerformanceHeaders())->assertServiceUnavailable();

    config()->set('telegram.sales.performance_enabled', false);
    $this->postJson('/api/telegram/sales/webhook', salesPerformanceUpdate(9107), salesPerformanceHeaders())->assertNoContent();

    Log::shouldNotHaveReceived('info', ['denagate_sales.performance', Mockery::any()]);
    expect(request()->attributes->has('denagate_sales.performance_counter'))->toBeFalse();
});

it('does not measure admin or failed sales updates', function (): void {
    Log::spy();
    $this->app->instance(ProcessTelegramUpdate::class, new class implements ProcessTelegramUpdate
    {
        public function handle(): void
        {
            DB::select('select 1');
        }
    });
    $this->postJson('/api/telegram/admin/webhook', salesPerformanceUpdate(9108), [
        'X-Telegram-Bot-Api-Secret-Token' => 'admin-secret',
    ])->assertNoContent();

    $this->app->instance(ProcessSalesTelegramUpdate::class, new class implements ProcessSalesTelegramUpdate
    {
        public function handle(): void
        {
            throw new RuntimeException('simulated failure');
        }
    });
    $this->postJson('/api/telegram/sales/webhook', salesPerformanceUpdate(9109), salesPerformanceHeaders())->assertInternalServerError();

    Log::shouldNotHaveReceived('info', ['denagate_sales.performance', Mockery::any()]);
    expect(request()->attributes->has('denagate_sales.performance_counter'))->toBeFalse();
});

it('keeps a completed update successful if performance logging fails', function (): void {
    Log::spy();
    Log::shouldReceive('info')->once()->with('denagate_sales.performance', Mockery::any())
        ->andThrow(new RuntimeException('log unavailable'));

    $this->postJson('/api/telegram/sales/webhook', salesPerformanceUpdate(9110), salesPerformanceHeaders())->assertNoContent();

    expect(DB::table('telegram_updates')->where('bot_key', 'sales')->where('update_id', 9110)->value('status'))->toBe('processed')
        ->and(request()->attributes->has('denagate_sales.performance_counter'))->toBeFalse();
});
