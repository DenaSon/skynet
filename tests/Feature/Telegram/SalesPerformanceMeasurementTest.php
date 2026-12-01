<?php

declare(strict_types=1);

use App\Interfaces\Telegram\Processing\ProcessSalesTelegramUpdate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set([
        'nutgram.token' => '123:admin-bot',
        'telegram.webhook_secret' => 'admin-secret',
        'telegram.sales.enabled' => true,
        'telegram.sales.token' => '321:sales-bot',
        'telegram.sales.webhook_secret' => 'sales-secret',
        'telegram.sales.performance_enabled' => true,
    ]);

    $this->app->instance(ProcessSalesTelegramUpdate::class, new class implements ProcessSalesTelegramUpdate
    {
        public function handle(): void
        {
            DB::select('select 1');
            DB::select('select 2');
        }
    });
});

it('measures claimed sales processing once without logging callback arguments or identity', function (): void {
    Log::spy();
    $headers = ['X-Telegram-Bot-Api-Secret-Token' => 'sales-secret'];
    $payload = [
        'update_id' => 987654321,
        'callback_query' => ['data' => 'sales:subs:search:page:SECRET-CURSOR'],
    ];

    $this->postJson('/api/telegram/sales/webhook', $payload, $headers)->assertNoContent();
    $this->postJson('/api/telegram/sales/webhook', $payload, $headers)->assertNoContent();

    Log::shouldHaveReceived('info')->once()->withArgs(function (string $event, array $context): bool {
        expect($event)->toBe('denagate_sales.performance')
            ->and($context['area'])->toBe('customer_search')
            ->and($context['outcome'])->toBe('processed')
            ->and($context['db_queries'])->toBeGreaterThanOrEqual(2)
            ->and($context['db_ms'])->toBeGreaterThanOrEqual(0)
            ->and($context['server_ms'])->toBeGreaterThanOrEqual(0)
            ->and(json_encode($context))->not->toContain('SECRET', '987654321');

        return true;
    });

    expect(request()->attributes->has('denagate_sales.performance_counter'))->toBeFalse();
    DB::select('select 3');
    Log::shouldHaveReceived('info')->once();
});

it('does not measure rejected updates or disabled diagnostics', function (): void {
    Log::spy();

    $this->postJson('/api/telegram/sales/webhook', ['update_id' => 101])->assertForbidden();

    config()->set('telegram.sales.performance_enabled', false);
    $this->postJson('/api/telegram/sales/webhook', ['update_id' => 102], [
        'X-Telegram-Bot-Api-Secret-Token' => 'sales-secret',
    ])->assertNoContent();

    Log::shouldNotHaveReceived('info', ['denagate_sales.performance', Mockery::any()]);
});

it('records failed processing without leaking free text and clears the counter', function (): void {
    $this->app->instance(ProcessSalesTelegramUpdate::class, new class implements ProcessSalesTelegramUpdate
    {
        public function handle(): void
        {
            throw new RuntimeException('PRIVATE-ERROR');
        }
    });
    Log::spy();

    $this->postJson('/api/telegram/sales/webhook', [
        'update_id' => 103,
        'message' => ['text' => 'PRIVATE-TEXT'],
    ], ['X-Telegram-Bot-Api-Secret-Token' => 'sales-secret'])->assertInternalServerError();

    Log::shouldHaveReceived('info')->once()->with('denagate_sales.performance', Mockery::on(
        fn (array $context): bool => $context['area'] === 'other_update'
            && $context['outcome'] === 'failed'
            && ! str_contains(json_encode($context, JSON_THROW_ON_ERROR), 'PRIVATE'),
    ));
    expect(request()->attributes->has('denagate_sales.performance_counter'))->toBeFalse();
});

it('preserves the processed receipt when performance logging fails', function (): void {
    Log::shouldReceive('info')->with('denagate_sales.performance', Mockery::any())->once()
        ->andThrow(new RuntimeException('diagnostic sink unavailable'));

    $this->postJson('/api/telegram/sales/webhook', ['update_id' => 104], [
        'X-Telegram-Bot-Api-Secret-Token' => 'sales-secret',
    ])->assertNoContent();

    expect(DB::table('telegram_updates')->where('update_id', 104)->value('status'))->toBe('processed');
});
