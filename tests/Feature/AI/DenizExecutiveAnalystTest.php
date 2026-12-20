<?php

declare(strict_types=1);

use App\Interfaces\Telegram\Jobs\AnswerDenixMessage;
use App\Interfaces\Telegram\Jobs\SendDenizNightlyDigest;
use App\Interfaces\Telegram\Processing\DenixConversationState;
use App\Interfaces\Telegram\Processing\DenixGroupAccess;
use App\Interfaces\Telegram\Processing\DenixMessageSender;
use App\Modules\AI\Application\AskAssistant;
use App\Modules\AI\Application\DenixAssistant;
use App\Modules\AI\Application\DenizExecutiveAssistant;
use App\Modules\AI\Application\DenizExecutiveKnowledge;
use App\Modules\AI\Application\PrepareDenizExecutiveAnalysis;
use App\Modules\AI\Application\ReadDenizExecutiveSnapshot;
use App\Modules\Identity\Application\ReadCrmAnalytics;
use App\Modules\Identity\Infrastructure\Models\TelegramAccount;
use App\Modules\Identity\Infrastructure\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Attributes\MaxTokens;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-11-10 15:30', 'Asia/Tehran')->utc());
    config()->set('denagate_ai.enabled', true);
    config()->set('telegram.denix.enabled', true);
    config()->set('cache.default', 'database');
    config()->set('telegram.denix.token', '100003:denix-executive-test');
    config()->set('telegram.denix.webhook_secret', 'exec-secret');
    config()->set('nutgram.token', '100001:admin');
    config()->set('telegram.webhook_secret', 'admin-secret');
    config()->set('telegram.sales.token', '100002:sales');
    config()->set('telegram.sales.webhook_secret', 'sales-secret');
    config()->set('telegram.denix.group_chat_id', -100987654321);
    config()->set('ai.providers.gapgpt.key', 'test-only-key');
    config()->set('ai.providers.gapgpt.url', 'https://api.gapgpt.app/v1');
    config()->set('super_admin.telegram_ids', ['180001', '180002']);
    Cache::flush();
    Http::preventStrayRequests();
});

function executive02Root(): User
{
    Role::findOrCreate('super-admin', 'web');
    $root = User::factory()->create(['is_active' => true]);
    $root->syncRoles(['super-admin']);
    TelegramAccount::query()->create(['user_id' => $root->id, 'telegram_user_id' => 180001]);

    return $root;
}

function executive02Sale(User $root, int $amount, string $product = 'Private plan name', string $slug = 'executive02', ?User $reseller = null, ?Carbon $settledAt = null): void
{
    $buyer = $reseller ?? User::factory()->create(['name' => 'Never Export This Name']);
    $order = (int) DB::table('sales_orders')->insertGetId([
        'buyer_user_id' => $buyer->id,
        'buyer_category' => $reseller !== null ? 'reseller' : 'direct',
        'idempotency_key' => bin2hex(random_bytes(16)),
        'product_slug' => $slug,
        'product_name' => $product,
        'duration_days' => 30,
        'traffic_gb' => 20,
        'public_price_rials' => $amount,
        'discount_percent' => 0,
        'discount_rials' => 0,
        'total_price_rials' => $amount,
        'status' => 'fulfilled',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $journal = (int) DB::table('billing_journals')->insertGetId([
        'kind' => 'direct_bank_sale',
        'idempotency_key' => 'executive02:bank:'.$order,
        'created_at' => now(),
    ]);
    $at = $settledAt ?? Carbon::parse('2026-11-08 10:00:00', 'Asia/Tehran')->utc();
    $claim = (int) DB::table('sales_bank_payment_claims')->insertGetId([
        'sales_order_id' => $order,
        'buyer_user_id' => $buyer->id,
        'photo_encrypted' => 'private-receipt',
        'photo_fingerprint' => hash('sha256', 'exec02-'.$order),
        'telegram_message_key' => 'exec02-'.$order,
        'status' => 'approved',
        'reviewed_by' => $root->id,
        'reviewed_at' => $at,
        'created_at' => $at,
        'updated_at' => $at,
    ]);
    DB::table('sales_bank_settlements')->insert([
        'sales_order_id' => $order,
        'payment_claim_id' => $claim,
        'billing_journal_id' => $journal,
        'verified_by' => $root->id,
        'payment_reference' => 'PRIVATEBANKREFERENCE'.$order,
        'amount_rials' => $amount,
        'settled_at' => $at,
    ]);
}

function executive02Response(string $text = '🧠 تحلیل: فروش قابل بررسی است. 💡 اقدام پیشنهادی: روند خرید مجدد را پایش کنید.'): array
{
    return [
        'id' => 'executive02-chat',
        'object' => 'chat.completion',
        'model' => 'gpt-6-luna',
        'choices' => [
            ['index' => 0, 'message' => ['role' => 'assistant', 'content' => $text], 'finish_reason' => 'stop'],
        ],
        'usage' => ['prompt_tokens' => 50, 'completion_tokens' => 30],
    ];
}

function executive02Job(int $messageId, string $question): void
{
    (new AnswerDenixMessage(-100987654321, 180001, $messageId, 12, $question))->handle(
        app(DenixGroupAccess::class),
        app(AskAssistant::class),
        app(DenixMessageSender::class),
        app(DenixConversationState::class),
    );
}

it('selects only explicit trusted executive requests with correct temporal semantics', function (): void {
    executive02Root();
    $prepare = app(PrepareDenizExecutiveAnalysis::class);

    foreach ([
        ['تحلیل فروش امروز', '"dataset":"sales","period":"day"'],
        ['گزارش فروش امروز و دیروز', '"dataset":"sales","period":"day"'],
        ['رشد فروش امروز نسبت به دیروز', '"dataset":"sales","period":"day"'],
        ['تحلیل فروش دیروز', '"dataset":"sales","period":"day"'],
        ['گزارش نقدینگی امروز', '"dataset":"cash","period":"day"'],
        ['گزارش دریافتی‌ها دیروز تا همین ساعت', '"dataset":"cash","period":"day"'],
        ['تحلیل فروش ۲۴ ساعت اخیر', '"dataset":"sales","period":"24h"'],
        ['گزارش نمایندگی هفتگی', '"dataset":"sales","period":"week"'],
        ['تحلیل فروش ماهانه', '"dataset":"sales","period":"month"'],
        ['گزارش نقدینگی ۳۰ روز', '"dataset":"cash","period":"30"'],
        ['گزارش دریافتی‌ها از ابتدا', '"dataset":"cash","period":"all"'],
        ['تحلیل شارژ کیف پول', '"dataset":"cash","period":"7"'],
        ['گزارش حسابداری ۷ روز', '"dataset":"accounting","period":"7"'],
        ['تحلیل مالی ماه جاری', '"dataset":"accounting","period":"month"'],
        ['گزارش کیف پول', '"dataset":"wallet","period":"current"'],
    ] as [$question, $expected]) {
        $prepared = $prepare->handle(180001, $question);
        expect($prepared)->not->toBeNull()
            ->and($prepared['prompt'])->toContain($expected)
            ->and(mb_strlen($prepared['prompt']))->toBeLessThanOrEqual(2000)
            ->and($prepared['headline'])->toContain('🕒');
    }

    expect($prepare->handle(180001, 'سلام به دنیز'))->toBeNull()
        ->and($prepare->handle(180001, 'اینترنت قطع شده'))->toBeNull();
    Http::assertNothingSent();
});

it('rejects misleading time ranges instead of silently mapping current-month sales or cash to a different period', function (): void {
    executive02Root();
    $prepare = app(PrepareDenizExecutiveAnalysis::class);

    foreach (['تحلیل فروش این ماه', 'گزارش فروش ماه جاری', 'گزارش نقدینگی این ماه', 'تحلیل کیف پول ماه قبل'] as $question) {
        expect(fn () => $prepare->handle(180001, $question))
            ->toThrow(InvalidArgumentException::class);
    }

    Http::assertNothingSent();
});

it('sends canonical sales evidence plus an executive-only prompt and never exports customer details', function (): void {
    $root = executive02Root();
    executive02Sale($root, 2_500_000);
    Http::fake([
        'https://api.gapgpt.app/*' => Http::response(executive02Response()),
        'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 900]]),
    ]);

    executive02Job(101, 'تحلیل فروش هفتگی');

    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.gapgpt.app/v1/chat/completions'
        && $request['model'] === 'gpt-6-luna'
        && str_contains($request['messages'][0]['content'], 'مشاور ارشد مالی')
        && str_contains($request['messages'][1]['content'], '"revenueRials":2500000')
        && str_contains($request['messages'][1]['content'], '"reseller"')
        && ! str_contains(json_encode($request['messages'], JSON_THROW_ON_ERROR), 'PRIVATEBANKREFERENCE')
        && ! str_contains(json_encode($request['messages'], JSON_THROW_ON_ERROR), 'Never Export This Name')
        && ! str_contains(json_encode($request['messages'], JSON_THROW_ON_ERROR), 'buyerUserId')
        && ! str_contains(json_encode($request['messages'], JSON_THROW_ON_ERROR), 'Private plan name'));
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/sendMessage')
        && $request['chat_id'] === -100987654321
        && $request['message_thread_id'] === 12
        && str_contains($request['text'], '250,000 تومان')
        && str_contains($request['text'], '🧠 تحلیل')
        && str_contains($request['text'], '۷ روز کامل')
        && ! str_contains($request['text'], 'PRIVATEBANKREFERENCE'));

    // Finance is deliberately absent from the ordinary group conversation cache.
    expect(app(DenixConversationState::class)->history(-100987654321, 12, 180001))->toBeEmpty();
});

it('delivers a verified day-vs-yesterday cash answer through the existing trusted Deniz group job', function (): void {
    executive02Root();
    Http::fake([
        'https://api.gapgpt.app/*' => Http::response(executive02Response('📊 واریزی ثبت‌شده امروز بررسی شد.')),
        'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 903]]),
    ]);

    executive02Job(108, 'امروز چقدر پول واریز شده؟');

    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.gapgpt.app/v1/chat/completions'
        && str_contains($request['messages'][1]['content'], '"dataset":"cash","period":"day"')
        && str_contains($request['messages'][0]['content'], 'گزارش فروش و واریزی امروز و دیروز')
        && ! str_contains(json_encode($request['messages'], JSON_THROW_ON_ERROR), 'payment_reference'));
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/sendMessage')
        && $request['chat_id'] === -100987654321
        && str_contains($request['text'], 'واریزی تأییدشده')
        && str_contains($request['text'], 'بدون مبنا')
        && str_contains($request['text'], 'واریزی ثبت‌شده امروز بررسی شد.'));

    $state = app(DenixConversationState::class);
    expect($state->executiveSelection(-100987654321, 12, 180001))->toBe(['dataset' => 'cash', 'period' => 'day'])
        ->and($state->history(-100987654321, 12, 180001))->toBeEmpty();
});

it('keeps ordinary group chat and customer-support prompts distinct', function (): void {
    executive02Root();
    Http::fake([
        'https://api.gapgpt.app/*' => Http::response(executive02Response('جواب عادی')),
        'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 902]]),
    ]);

    executive02Job(102, 'سلام');
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.gapgpt.app/v1/chat/completions'
        && $request['messages'][1]['content'] === 'سلام'
        && ! str_contains($request['messages'][0]['content'], 'مشاور ارشد حسابداری')
        && str_contains($request['messages'][0]['content'], 'دستیار هوش مصنوعی دناگیت'));

    expect(app(DenixConversationState::class)->history(-100987654321, 12, 180001))->toHaveCount(2);

    expect(app(DenixAssistant::class)->instructions())->not->toContain('مشاور ارشد حسابداری');
    expect((new DenixAssistant(customerSupport: true))->instructions())
        ->toContain('اکنون در گفتگوی خصوصی حساب پشتیبانی')
        ->not->toContain('مشاور ارشد حسابداری');

    expect(fn () => app(AskAssistant::class)->handle('سؤال', customerSupport: true, executive: true))
        ->toThrow(ValidationException::class);
});

it('does not issue paid AI calls on unsupported financial windows or denied identities', function (): void {
    executive02Root();
    Http::fake([
        'https://api.gapgpt.app/*' => Http::response(executive02Response()),
        'https://api.telegram.org/*' => Http::response(['ok' => true]),
    ]);

    executive02Job(103, 'تحلیل فروش این ماه');
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/sendMessage')
        && str_contains($request['text'], 'آخرین ماه کامل'));

    DB::table('users')->where('id', TelegramAccount::query()->where('telegram_user_id', 180001)->firstOrFail()->user_id)
        ->update(['is_active' => false]);
    executive02Job(104, 'تحلیل فروش هفتگی');

    Http::assertSentCount(1);
    expect(app(DenixConversationState::class)->history(-100987654321, 12, 180001))->toBeEmpty();
});

it('does not repeat paid executive requests or cache financial evidence after an uncertain send', function (): void {
    $root = executive02Root();
    executive02Sale($root, 1_000_000);
    Http::fake([
        'https://api.gapgpt.app/*' => Http::response(executive02Response()),
        'https://api.telegram.org/*' => Http::response(['ok' => false], 503),
    ]);

    expect(fn () => executive02Job(105, 'تحلیل فروش هفتگی'))->toThrow(RuntimeException::class, 'Denix response delivery failed.');
    executive02Job(105, 'تحلیل فروش هفتگی');
    Http::assertSentCount(2);
    expect(app(DenixConversationState::class)->history(-100987654321, 12, 180001))->toBeEmpty();
});

it('provides an exact rolling 24-hour statement to the Deniz executive model and group reply', function (): void {
    $this->travelTo(Carbon::parse('2026-11-08 15:30:00', 'Asia/Tehran')->utc());
    $root = executive02Root();
    executive02Sale($root, 2_500_000); // settled at 10:00 Tehran today

    Http::fake([
        'https://api.gapgpt.app/*' => Http::response(executive02Response()),
        'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 907]]),
    ]);

    executive02Job(107, 'تحلیل فروش ۲۴ ساعت اخیر');

    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.gapgpt.app/v1/chat/completions'
        && str_contains($request['messages'][1]['content'], '"period":"24h"')
        && str_contains($request['messages'][1]['content'], '"from":"2026-11-07 15:30:00"')
        && str_contains($request['messages'][1]['content'], '"until":"2026-11-08 15:30:00"')
        && str_contains($request['messages'][1]['content'], '"revenueRials":2500000'));
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/sendMessage')
        && str_contains($request['text'], '۲۴ ساعت اخیر')
        && str_contains($request['text'], '250,000 تومان')
        && ! str_contains($request['text'], 'PRIVATEBANKREFERENCE'));

    expect(app(DenixConversationState::class)->history(-100987654321, 12, 180001))->toBeEmpty();
});

it('answers natural sales questions and same-topic follow-ups from freshly re-read settlement data', function (): void {
    $this->travelTo(Carbon::parse('2026-11-08 15:30:00', 'Asia/Tehran')->utc());
    $root = executive02Root();
    executive02Sale($root, 1_000_000);
    Http::fake([
        'https://api.gapgpt.app/*' => Http::response(executive02Response('🧠 تحلیل: مقایسه ثبت شده است.')),
        'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 925]]),
    ]);

    executive02Job(220, 'فروش ۲۴ ساعت اخیر چطور بوده؟');
    $state = app(DenixConversationState::class);
    expect($state->executiveSelection(-100987654321, 12, 180001))
        ->toBe(['dataset' => 'sales', 'period' => '24h'])
        ->and($state->history(-100987654321, 12, 180001))->toBeEmpty();

    // New settlement after the first analysis: do not reuse a cached number.
    executive02Sale($root, 700_000);
    executive02Job(221, 'چرا بیشتر شده؟');

    $calls = Http::recorded()->map(fn (array $pair): Request => $pair[0])
        ->filter(fn (Request $request): bool => str_contains($request->url(), 'gapgpt.app/v1/chat/completions'))
        ->values();
    expect($calls)->toHaveCount(2)
        ->and($calls[0]['messages'][1]['content'])->toContain('"revenueRials":1000000')
        ->and($calls[1]['messages'][1]['content'])->toContain('"revenueRials":1700000')
        ->and($calls[1]['messages'][1]['content'])->toContain('چرا بیشتر شده؟');

    Http::assertSentCount(4);
    expect($state->history(-100987654321, 12, 180001))->toBeEmpty();
});

it('selects common natural-language finance intents and refuses mixed evidence without charging AI', function (): void {
    executive02Root();
    $prepare = app(PrepareDenizExecutiveAnalysis::class);

    foreach ([
        ['امروز فروش چقدر شده؟', '"dataset":"sales","period":"day"'],
        ['فروش دیروز چقدر بود؟', '"dataset":"sales","period":"day"'],
        ['امروز چقدر پول واریز شده؟', '"dataset":"cash","period":"day"'],
        ['واریزی امروز نسبت به دیروز چطور بوده؟', '"dataset":"cash","period":"day"'],
        ['نمایندگی‌ها چطور فروش داشتن؟', '"dataset":"sales","period":"week"'],
        ['در ۳۰ روز اخیر چقدر شارژ داشتیم؟', '"dataset":"cash","period":"30"'],
        ['موجودی کیف پول‌ها چقدره؟', '"dataset":"wallet","period":"current"'],
        ['هزینه‌های این ماه چطور بوده؟', '"dataset":"accounting","period":"month"'],
    ] as [$question, $expected]) {
        expect($prepare->handle(180001, $question)['prompt'])->toContain($expected);
    }

    foreach ([
        'فروش و شارژ کیف پول را باهم تحلیل کن',
        'میزان فروش در برابر سود چقدر است؟',
        'فروش این ماه چطور بوده؟',
        'فروش کل روز دیروز چقدر بود؟',
        'واریزی امروز و ۳۰ روز اخیر را مقایسه کن',
        'واریزی تمام دیروز چقدر بود؟',
    ] as $question) {
        expect(fn () => $prepare->handle(180001, $question))
            ->toThrow(InvalidArgumentException::class);
    }

    Http::assertNothingSent();
});

it('exposes a compact daily verified-cash report with deterministic time and a safe daily follow-up', function (): void {
    executive02Root();
    $prepare = app(PrepareDenizExecutiveAnalysis::class);
    $report = $prepare->handle(180001, 'امروز چقدر پول واریز شده؟');

    expect($report['dataset'])->toBe('cash')
        ->and($report['period'])->toBe('day')
        ->and($report['prompt'])->toContain('"dataset":"cash","period":"day"')
        ->and($report['prompt'])->toContain('"sameTehranTime":"15:30"')
        ->and($report['prompt'])->toContain('"growthPercent":null')
        ->and($report['prompt'])->toContain('"cashGrowthPercent":null')
        ->and($report['prompt'])->not->toContain('payment_reference', 'PRIVATEBANKREFERENCE', 'Never Export This Name', 'pointInTime')
        ->and(mb_strlen($report['prompt']))->toBeLessThanOrEqual(2000)
        ->and($report['headline'])->toContain('واریزی تأییدشده', 'امروز و دیروز تا ساعت یکسان', 'بدون مبنا');

    $followup = $prepare->handle(180001, 'چرا کمتر شده؟', ['dataset' => 'cash', 'period' => 'day']);
    expect($followup['dataset'])->toBe('cash')
        ->and($followup['period'])->toBe('day')
        ->and($followup['prompt'])->toContain('"dataset":"cash","period":"day"');

    $state = app(DenixConversationState::class);
    $state->rememberExecutiveSelection(-100987654321, 12, 180001, 'cash', 'day');
    expect($state->executiveSelection(-100987654321, 12, 180001))
        ->toBe(['dataset' => 'cash', 'period' => 'day'])
        ->and($state->executiveSelection(-100987654321, 13, 180001))->toBeNull();

    $prompt = app(DenizExecutiveKnowledge::class)->instructions();
    expect($prompt)->toContain('گزارش فروش و واریزی امروز و دیروز', 'بدون مبنا');

    Http::assertNothingSent();
});

it('stores only a per-actor per-topic report selector and clears it on reset or model change', function (): void {
    executive02Root();
    $state = app(DenixConversationState::class);
    $state->rememberExecutiveSelection(-100987654321, 12, 180001, 'sales', 'week');

    expect($state->executiveSelection(-100987654321, 12, 180001))
        ->toBe(['dataset' => 'sales', 'period' => 'week'])
        ->and($state->executiveSelection(-100987654321, 13, 180001))->toBeNull()
        ->and($state->executiveSelection(-100987654321, 12, 180002))->toBeNull();

    expect(app(PrepareDenizExecutiveAnalysis::class)->handle(
        180001, 'سلام', $state->executiveSelection(-100987654321, 12, 180001),
    ))->toBeNull();

    $state->clearHistory(-100987654321, 12, 180001);
    expect($state->executiveSelection(-100987654321, 12, 180001))->toBeNull();

    $state->rememberExecutiveSelection(-100987654321, 12, 180001, 'sales', 'week');
    expect($state->selectModel(-100987654321, 12, 180001, 2))
        ->toBe('gapgpt-deepseek-v4.1-flash')
        ->and($state->executiveSelection(-100987654321, 12, 180001))->toBeNull();

    Http::assertNothingSent();
});

it('does not remember executive follow-ups when Telegram delivery is uncertain', function (): void {
    $this->travelTo(Carbon::parse('2026-11-08 15:30:00', 'Asia/Tehran')->utc());
    $root = executive02Root();
    executive02Sale($root, 600_000);

    Http::fake([
        'https://api.gapgpt.app/*' => Http::response(executive02Response()),
        'https://api.telegram.org/*' => Http::response(['ok' => false], 503),
    ]);

    expect(fn () => executive02Job(223, 'فروش ۲۴ ساعت اخیر چطوره؟'))
        ->toThrow(RuntimeException::class, 'Denix response delivery failed.');

    expect(app(DenixConversationState::class)->executiveSelection(-100987654321, 12, 180001))
        ->toBeNull();
    Http::assertSentCount(2);
});

it('reads registered and active users only from local Identity and settled Sales data, never Remnawave', function (): void {
    $root = executive02Root();
    User::factory()->create(['is_active' => true]);
    $localCount = User::query()->count();

    $prepared = app(PrepareDenizExecutiveAnalysis::class)->handle(180001, 'تعداد کاربران چند نفر است؟');
    expect($prepared['dataset'])->toBe('users')
        ->and($prepared['period'])->toBe('current')
        ->and($prepared['headline'])->toContain('کاربران محلی دناگیت', 'ثبت‌شده: '.$localCount)
        ->and($prepared['prompt'])->toContain('"dataset":"users","period":"current"')
        ->and($prepared['prompt'])->toContain('"registeredUsers":'.$localCount)
        ->and($prepared['prompt'])->toContain('"activeAccounts":2')
        ->and($prepared['prompt'])->not->toContain('Never Export This Name', 'PRIVATEBANKREFERENCE');

    $last30 = app(PrepareDenizExecutiveAnalysis::class)->handle(180001, 'ثبت نام ۳۰ روز اخیر چقدر بوده؟');
    expect($last30['dataset'])->toBe('users');

    foreach (['کاربران آنلاین چقدرند؟', 'تعداد اشتراک فعال چنده؟', 'گزارش کاربران این ماه'] as $question) {
        // Online and RW subscription metrics cannot be inferred from local users.
        if ($question === 'تعداد اشتراک فعال چنده؟') {
            expect(app(PrepareDenizExecutiveAnalysis::class)->handle(180001, $question))->toBeNull();

            continue;
        }

        expect(fn () => app(PrepareDenizExecutiveAnalysis::class)->handle(180001, $question))
            ->toThrow(InvalidArgumentException::class);
    }

    Http::assertNothingSent();
});

it('maps full money received to corrected cash-all report rather than stale accounting context', function (): void {
    $root = executive02Root();
    executive02Sale($root, 2_500_000);

    $prepared = app(PrepareDenizExecutiveAnalysis::class)->handle(
        180001, 'کل ورود پول چقدر بوده؟', ['dataset' => 'accounting', 'period' => 'month'],
    );

    expect($prepared['dataset'])->toBe('cash')
        ->and($prepared['period'])->toBe('all')
        ->and($prepared['prompt'])->toContain('"dataset":"cash","period":"all"')
        ->and($prepared['prompt'])->toContain('"cashInRials":2500000')
        ->and($prepared['headline'])->toContain('ورودی نقدی: 250,000 تومان')
        ->and($prepared['headline'])->not->toContain('سود برآوردی');

    Http::assertNothingSent();
});

it('renders canonical Jalali report boundaries and deterministic insight signals without model conversion', function (): void {
    $root = executive02Root();
    executive02Sale($root, 3_000_000);

    $accounting = app(PrepareDenizExecutiveAnalysis::class)->handle(180001, 'تحلیل مالی ماه جاری');
    expect($accounting['headline'])->toContain('بازه شمسی: ۱۴۰۵/۰۸/۰۱ تا ۱۴۰۵/۰۸/۱۹')
        ->and($accounting['prompt'])->toContain('"windowFa":{"start":"۱۴۰۵/۰۸/۰۱","endInclusive":"۱۴۰۵/۰۸/۱۹"}')
        ->and($accounting['prompt'])->toContain('"recordedExpenseSharePercent":0');

    $sales = app(PrepareDenizExecutiveAnalysis::class)->handle(180001, 'تحلیل فروش هفتگی');
    expect($sales['prompt'])->toContain('"averageOrderRials":3000000')
        ->and($sales['prompt'])->toContain('"renewalSharePercent":0')
        ->and($sales['prompt'])->toContain('"windowFa"')
        ->and(mb_strlen($sales['prompt']))->toBeLessThanOrEqual(2000);

    Http::assertNothingSent();
});

it('keeps the higher token allowance executive-only and does not grant tools or new models', function (): void {
    $executive = new ReflectionClass(DenizExecutiveAssistant::class);
    $standard = new ReflectionClass(DenixAssistant::class);
    $attribute = MaxTokens::class;

    expect($executive->getAttributes($attribute))->toHaveCount(1)
        ->and($standard->getAttributes($attribute))->toHaveCount(1)
        ->and($executive->getAttributes($attribute)[0]->getArguments()[0])->toBe(1100)
        ->and($standard->getAttributes($attribute)[0]->getArguments()[0])->toBe(700)
        ->and(iterator_to_array((new DenizExecutiveAssistant)->tools()))->toBeEmpty()
        ->and((new DenizExecutiveAssistant)->instructions())->toContain('مشاور ارشد مالی');

    Http::assertNothingSent();
});

it('builds evidence-led cost-quality risk insight instead of merely repeating dashboard totals', function (): void {
    $root = executive02Root();
    executive02Sale($root, 229_717_500);

    DB::table('accounting_entries')->insert([
        'kind' => 'expense',
        'category' => 'server',
        'amount_rials' => 300_000,
        'created_by' => $root->id,
        'idempotency_key' => 'executive-decision-expense',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $prepared = app(PrepareDenizExecutiveAnalysis::class)->handle(
        180001, 'بزرگ‌ترین ریسک مالی دناگیت چیست و اولویت بررسی کدام است؟',
    );

    expect($prepared['dataset'])->toBe('decision')
        ->and($prepared['period'])->toBe('current')
        ->and($prepared['headline'])->toContain('بررسی راهبردی')
        ->and($prepared['prompt'])->toContain('"focus":"risk"')
        ->and($prepared['prompt'])->toContain('"type":"cost_recording"')
        ->and($prepared['prompt'])->toContain('ثبت هزینه‌های عملیاتی ممکن است ناقص')
        ->and($prepared['prompt'])->toContain('تکمیل ثبت هزینه‌ها')
        ->and($prepared['prompt'])->toContain('"recordedExpenseSharePercent":0.1')
        ->and($prepared['prompt'])->toContain('"sales":"۷ روز کامل')
        ->and($prepared['prompt'])->toContain('"wallet":"مانده لحظه‌ای')
        ->and(mb_strlen($prepared['prompt']))->toBeLessThanOrEqual(2000);

    Http::assertNothingSent();
});

it('routes growth and sales channel investment questions to multi-KPI evidence without choosing an invented winner', function (): void {
    $root = executive02Root();
    executive02Sale($root, 3_000_000);

    $prepare = app(PrepareDenizExecutiveAnalysis::class);
    foreach ([
        ['اگر فقط یک اقدام برای افزایش فروش هفته آینده پیشنهاد بدهی چیست و چرا؟', 'growth'],
        ['بهتر است روی فروش مستقیم سرمایه‌گذاری کنیم یا نمایندگان فعلی؟', 'channel'],
        ['برای توسعه کسب‌وکار چه اولویتی داریم؟', 'general'],
    ] as [$question, $focus]) {
        $prepared = $prepare->handle(180001, $question);

        expect($prepared['dataset'])->toBe('decision')
            ->and($prepared['prompt'])->toContain('"focus":"'.$focus.'"')
            ->and($prepared['prompt'])->toContain('"directRials":3000000')
            ->and($prepared['prompt'])->toContain('"resellerRials":0')
            ->and($prepared['prompt'])->toContain('"orders":1')
            ->and($prepared['prompt'])->toContain('بازه گزارش‌ها متفاوت است')
            ->and(mb_strlen($prepared['prompt']))->toBeLessThanOrEqual(2000);
    }

    // A number-only question still uses the original short, single-source report.
    expect($prepare->handle(180001, 'تحلیل فروش هفتگی')['dataset'])->toBe('sales');

    $prompt = app(DenizExecutiveKnowledge::class)->instructions();
    expect($prompt)->toContain('یک اقدام اولویت‌دار', 'برنده سرمایه‌گذاری قطعی اعلام نکن');

    Http::assertNothingSent();
});

it('does not fabricate opportunities or risk flags when the existing reports have no supporting activity', function (): void {
    executive02Root();

    $prepared = app(PrepareDenizExecutiveAnalysis::class)->handle(180001, 'بزرگترین ریسک مالی چیست؟');
    expect($prepared['dataset'])->toBe('decision')
        ->and($prepared['prompt'])->toContain('"candidates":[]')
        ->and($prepared['prompt'])->toContain('"salesGrowthPercent":null')
        ->and($prepared['prompt'])->toContain('"recordedExpenseSharePercent":null')
        ->and($prepared['prompt'])->not->toContain('PRIVATEBANKREFERENCE');

    Http::assertNothingSent();
});

it('answers strategic manager questions through the existing root-only group job and refreshes the evidence on follow-ups', function (): void {
    $root = executive02Root();
    executive02Sale($root, 1_100_000);

    Http::fake([
        'https://api.gapgpt.app/*' => Http::response(executive02Response(
            'یافته: سهم خریدهای مستقیم بالاتر است؛ اقدام: نرخ خرید مجدد دو کانال را بسنجید.',
        )),
        'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 960]]),
    ]);

    executive02Job(310, 'برای رشد فروش چه اقدامی را پیشنهاد می‌دی؟');
    $state = app(DenixConversationState::class);
    expect($state->executiveSelection(-100987654321, 12, 180001))
        ->toBe(['dataset' => 'decision', 'period' => 'current'])
        ->and($state->history(-100987654321, 12, 180001))->toBeEmpty();

    executive02Sale($root, 900_000);
    executive02Job(311, 'چرا این اقدام اولویت دارد؟');

    $requests = Http::recorded()->map(fn (array $pair): Request => $pair[0])
        ->filter(fn (Request $request): bool => str_contains($request->url(), 'gapgpt.app/v1/chat/completions'))
        ->values();

    expect($requests)->toHaveCount(2)
        ->and($requests[0]['messages'][1]['content'])->toContain('"revenueRials":1100000')
        ->and($requests[1]['messages'][1]['content'])->toContain('"revenueRials":2000000')
        ->and($requests[1]['messages'][1]['content'])->toContain('چرا این اقدام اولویت دارد؟');

    foreach ($requests as $request) {
        expect(json_encode($request['messages'], JSON_THROW_ON_ERROR))
            ->not->toContain('PRIVATEBANKREFERENCE', 'Never Export This Name', 'buyerUserId');
    }

    expect($state->history(-100987654321, 12, 180001))->toBeEmpty();
    Http::assertSentCount(4);
});

it('rejects ordinary or untrusted users before constructing any multi-report strategic evidence', function (): void {
    executive02Root();
    $reader = app(PrepareDenizExecutiveAnalysis::class);
    foreach ([180002, 180003] as $telegramId) {
        expect(fn () => $reader->handle($telegramId, 'بزرگترین ریسک مالی دناگیت چیست؟'))
            ->toThrow(AuthorizationException::class);
    }

    Http::assertNothingSent();
});

it('routes CRM questions and bounded follow-ups to fresh aggregate evidence without changing legacy finance routing', function (): void {
    executive02Root();
    $prepare = app(PrepareDenizExecutiveAnalysis::class);

    foreach ([
        ['تحلیل CRM امروز', 'today'],
        ['نرخ تبدیل ثبت‌نام به خرید در ۷ روز اخیر چقدر بوده؟', '7'],
        ['چرا ثبت‌نام زیاد شده ولی فروش رشد نکرده؟', '30'],
        ['نرخ تبدیل سرویس آزمایشی به خرید در ۹۰ روز اخیر', '90'],
        ['خرید مجدد ۳۰ روز اخیر تا امروز', '30'],
    ] as [$question, $period]) {
        $prepared = $prepare->handle(180001, $question);
        expect($prepared['dataset'])->toBe('crm')
            ->and($prepared['period'])->toBe($period)
            ->and($prepared['prompt'])->toContain('"trialPercent":', '"repeatBuyerPercent":', '"registeredConverted":', 'ReadCrmAnalytics')
            ->and(mb_strlen($prepared['prompt']))->toBeLessThanOrEqual(2000)
            ->and($prepared['headline'])->toContain('تحلیل رفتار مشتریان');
    }

    $context = ['dataset' => 'crm', 'period' => '7'];
    expect($prepare->handle(180001, 'حالا ۹۰ روز چطور؟', $context)['period'])->toBe('90')
        ->and($prepare->handle(180001, 'چرا؟', $context)['period'])->toBe('7')
        ->and($prepare->handle(180001, 'تحلیل فروش هفتگی', $context)['dataset'])->toBe('sales')
        ->and($prepare->handle(180001, 'CRM یعنی چی؟'))->toBeNull();

    foreach (['گزارش CRM ۱۴ روز', 'گزارش CRM دیروز', 'گزارش CRM ۷ روز و ۳۰ روز', 'گزارش CRM از ابتدا'] as $question) {
        expect(fn () => $prepare->handle(180001, $question))->toThrow(InvalidArgumentException::class);
    }
    expect(fn () => $prepare->handle(180003, 'گزارش CRM'))->toThrow(AuthorizationException::class);
    Http::assertNothingSent();
});

it('sends CRM aggregates in the trusted group job and stores only an authorized selector for follow-up', function (): void {
    $root = executive02Root();
    executive02Sale($root, 2_500_000);
    Http::fake([
        'https://api.gapgpt.app/*' => Http::response(executive02Response('نرخ تبدیل و خرید مجدد بر اساس شواهد قابل بررسی است.')),
        'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 901]]),
    ]);

    executive02Job(1201, 'گزارش CRM ۷ روز');
    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/chat/completions')
        && str_contains($request['messages'][0]['content'], 'در dataset=crm')
        && str_contains($request['messages'][1]['content'], '"dataset":"crm","period":"7"')
        && str_contains($request['messages'][1]['content'], '"salesRials":2500000')
        && ! str_contains(json_encode($request['messages'], JSON_THROW_ON_ERROR), 'Never Export This Name')
        && ! str_contains(json_encode($request['messages'], JSON_THROW_ON_ERROR), 'Private plan name')
        && ! str_contains(json_encode($request['messages'], JSON_THROW_ON_ERROR), 'PRIVATEBANKREFERENCE')
        && ! isset($request['tools']));

    $state = app(DenixConversationState::class);
    expect($state->executiveSelection(-100987654321, 12, 180001))->toBe(['dataset' => 'crm', 'period' => '7'])
        ->and($state->executiveSelection(-100987654321, 13, 180001))->toBeNull()
        ->and($state->history(-100987654321, 12, 180001))->toBeEmpty();

    executive02Sale($root, 500_000);
    executive02Job(1202, 'حالا ۳۰ روز چطور؟');
    Http::assertSentCount(4);
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/chat/completions')
        && str_contains($request['messages'][1]['content'], '"dataset":"crm","period":"30"')
        && str_contains($request['messages'][1]['content'], '"salesRials":3000000'));
    expect($state->executiveSelection(-100987654321, 12, 180001))->toBe(['dataset' => 'crm', 'period' => '30']);
});

it('ranks observed products by canonical settled order counts with no labels in model evidence', function (): void {
    $root = executive02Root();
    executive02Sale($root, 100_000, 'Private product A', 'product-a');
    executive02Sale($root, 200_000, 'Private product A', 'product-a');
    executive02Sale($root, 3_000_000, 'Private product B', 'product-b');
    executive02Sale($root, 400_000, 'Private product C', 'product-c');
    executive02Sale($root, 500_000, 'Private product D', 'product-d');
    $prepare = app(PrepareDenizExecutiveAnalysis::class);

    $report = $prepare->handle(180001, 'پرفروش‌ترین محصولات ۷ روز اخیر');
    expect($report['dataset'])->toBe('products')
        ->and($report['period'])->toBe('7')
        ->and($report['headline'])->toContain('1. Private product A · 2 سفارش · 30,000 تومان', '1. Private product D · 1 سفارش')
        ->and($report['prompt'])->toContain('"orders":5', '"salesRials":4200000', '"top":[{"rank":1,"purchases":2,"revenueRials":300000,"orderSharePercent":40}', '"bottom":[{"rank":1,"purchases":1,"revenueRials":500000')
        ->and($report['prompt'])->not->toContain('Private product', 'product-a', 'Never Export This Name', 'PRIVATEBANKREFERENCE')
        ->and(mb_strlen($report['prompt']))->toBeLessThanOrEqual(2000);

    $context = ['dataset' => 'products', 'period' => '7'];
    expect($prepare->handle(180001, 'حالا امروز چطور؟', $context)['prompt'])->toContain('"orders":0', '"top":[]', '"bottom":[]')
        ->and($prepare->handle(180001, 'تحلیل CRM ۷ روز', $context)['dataset'])->toBe('crm');
    expect(fn () => $prepare->handle(180001, 'محصولات بدون فروش'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $prepare->handle(180001, 'رتبه‌بندی فروش محصولات ۱۴ روز'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $prepare->handle(180003, 'رتبه‌بندی محصولات'))->toThrow(AuthorizationException::class);

    Http::assertNothingSent();
});

it('delivers named product rankings only to the trusted group and remembers just the selector', function (): void {
    $root = executive02Root();
    executive02Sale($root, 1_000_000);
    Http::fake([
        'https://api.gapgpt.app/*' => Http::response(executive02Response('رتبه ۱ پرفروش را بررسی کنید.')),
        'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 902]]),
    ]);

    executive02Job(1301, 'رتبه‌بندی فروش محصولات ۷ روز');
    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/chat/completions')
        && str_contains($request['messages'][1]['content'], '"dataset":"products","period":"7"')
        && ! str_contains(json_encode($request['messages'], JSON_THROW_ON_ERROR), 'Private plan name')
        && ! isset($request['tools']));
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'api.telegram.org')
        && str_contains($request['text'], 'Private plan name'));

    $state = app(DenixConversationState::class);
    expect($state->executiveSelection(-100987654321, 12, 180001))->toBe(['dataset' => 'products', 'period' => '7'])
        ->and($state->history(-100987654321, 12, 180001))->toBeEmpty();
});

it('compares canonical reseller purchases over equal elapsed windows including stopped buyers', function (): void {
    $root = executive02Root();
    Role::findOrCreate('reseller', 'web');
    $growing = User::factory()->create(['name' => 'Private Growing Reseller']);
    $stopped = User::factory()->create(['name' => 'Private Stopped Reseller']);
    $growing->assignRole('reseller');
    $stopped->assignRole('reseller');
    $previous = Carbon::parse('2026-11-01 10:00', 'Asia/Tehran')->utc();
    executive02Sale($root, 1_000_000, reseller: $growing, settledAt: $previous);
    executive02Sale($root, 3_000_000, reseller: $growing);
    executive02Sale($root, 2_000_000, reseller: $stopped, settledAt: $previous);
    executive02Sale($root, 9_000_000);
    // Later activity in the previous final day must not leak past the equal-time cutoff.
    executive02Sale($root, 8_000_000, reseller: $stopped,
        settledAt: Carbon::parse('2026-11-03 16:00', 'Asia/Tehran')->utc());

    $prepare = app(PrepareDenizExecutiveAnalysis::class);
    $report = $prepare->handle(180001, 'عملکرد نمایندگان ۷ روز اخیر');
    expect($report['dataset'])->toBe('resellers')
        ->and($report['period'])->toBe('7')
        ->and($report['headline'])->toContain('Private Growing Reseller', 'Private Stopped Reseller', '300,000 تومان', '200,000')
        ->and($report['prompt'])->toContain('"revenueRials":3000000,"previousRials":1000000,"orders":1,"renewals":0,"growthPercent":200',
            '"revenueRials":0,"previousRials":2000000,"orders":0,"renewals":0,"growthPercent":-100')
        ->and($report['prompt'])->not->toContain('Private Growing', 'Private Stopped', '9000000', '8000000', 'PRIVATEBANKREFERENCE')
        ->and(mb_strlen($report['prompt']))->toBeLessThanOrEqual(2000);
    $context = ['dataset' => 'resellers', 'period' => '7'];
    expect($prepare->handle(180001, 'حالا امروز چطور؟', $context)['period'])->toBe('today')
        ->and($prepare->handle(180001, 'چرا؟', $context)['dataset'])->toBe('resellers')
        ->and($prepare->handle(180001, 'گزارش فروش هفتگی', $context)['dataset'])->toBe('sales');
    expect(fn () => $prepare->handle(180003, 'عملکرد نمایندگان'))->toThrow(AuthorizationException::class)
        ->and(fn () => $prepare->handle(180001, 'عملکرد نمایندگان ۱۴ روز'))->toThrow(InvalidArgumentException::class);
    Http::assertNothingSent();
});

it('sends anonymous reseller evidence and refreshes selector-only follow-ups in the trusted group', function (): void {
    $root = executive02Root();
    Role::findOrCreate('reseller', 'web');
    $reseller = User::factory()->create(['name' => 'Private Named Reseller']);
    $reseller->assignRole('reseller');
    executive02Sale($root, 500_000, reseller: $reseller);
    Http::fake([
        'https://api.gapgpt.app/*' => Http::response(executive02Response('رتبه اول را پیگیری کنید.')),
        'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 903]]),
    ]);
    executive02Job(1401, 'عملکرد نمایندگان ۷ روز');
    $state = app(DenixConversationState::class);
    expect($state->executiveSelection(-100987654321, 12, 180001))->toBe(['dataset' => 'resellers', 'period' => '7'])
        ->and($state->executiveSelection(-100987654321, 13, 180001))->toBeNull()
        ->and($state->history(-100987654321, 12, 180001))->toBeEmpty();
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/chat/completions')
        && str_contains($request['messages'][1]['content'], '"growthPercent":null')
        && ! str_contains(json_encode($request['messages'], JSON_THROW_ON_ERROR), 'Private Named Reseller'));
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'api.telegram.org')
        && str_contains($request['text'], 'Private Named Reseller'));
    executive02Sale($root, 500_000, reseller: $reseller);
    executive02Job(1402, 'چرا؟');
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/chat/completions')
        && str_contains($request['messages'][1]['content'], '"revenueRials":1000000'));
    Http::assertSentCount(4);
});

it('keeps empty reseller rankings explicit without inventing zero-baseline growth', function (): void {
    executive02Root();
    $report = app(PrepareDenizExecutiveAnalysis::class)->handle(180001, 'رتبه نمایندگان ۳۰ روز');
    expect($report['prompt'])->toContain('"top":[],"growth":[],"decline":[]')
        ->and($report['headline'])->toContain('موردی در این بازه ثبت نشده است.');
    Http::assertNothingSent();
});

it('resolves explicit financial subjects before inheriting reseller follow-up context', function (): void {
    executive02Root();
    $prepare = app(PrepareDenizExecutiveAnalysis::class);
    $context = ['dataset' => 'resellers', 'period' => '7'];
    foreach ([
        ['حالا واریزی امروز چطور؟', 'cash', 'day'],
        ['دریافتی امروز چقدر است؟', 'cash', 'day'],
        ['شارژ امروز چقدر است؟', 'cash', 'day'],
        ['هزینه ۷ روز چقدر است؟', 'accounting', '7'],
        ['مانده اعتبار چقدر است؟', 'wallet', 'current'],
        ['تعداد اعضا چقدر است؟', 'users', 'current'],
    ] as [$question, $dataset, $period]) {
        $prepared = $prepare->handle(180001, $question, $context);
        expect($prepared['dataset'])->toBe($dataset)
            ->and($prepared['period'])->toBe($period);
    }
    expect($prepare->handle(180001, 'حالا ۳۰ روز چطور؟', $context)['dataset'])->toBe('resellers');
    Http::assertNothingSent();
});

it('builds a bounded overview from canonical CRM customer product and reseller evidence', function (): void {
    $root = executive02Root();
    Role::findOrCreate('reseller', 'web');
    $reseller = User::factory()->create(['name' => 'Private Overview Reseller']);
    $reseller->assignRole('reseller');
    executive02Sale($root, 1_000_000);
    executive02Sale($root, 2_000_000, 'Private Overview Product', 'overview', $reseller);
    $growing = User::factory()->create(['name' => 'Private Overview Growing']);
    $growing->assignRole('reseller');
    executive02Sale($root, 500_000, 'Private Overview Product', 'overview', $growing);
    executive02Sale($root, 4_000_000, reseller: $reseller,
        settledAt: Carbon::parse('2026-10-01 10:00', 'Asia/Tehran')->utc());
    $report = app(PrepareDenizExecutiveAnalysis::class)->handle(180001, 'وضعیت کسب‌وکار در ۳۰ روز اخیر چطوره و الان چه کاری اولویت داره؟');
    $json = json_decode(substr($report['prompt'], strpos($report['prompt'], '{')), true, flags: JSON_THROW_ON_ERROR);
    $canonical = app(ReadCrmAnalytics::class)->handle(
        $root->id, ['period' => '30', 'channel' => 'all'], includeProductRanking: true);
    expect($report['dataset'])->toBe('overview')
        ->and($report['period'])->toBe('30')
        ->and($json['data']['metrics']['salesRials'])->toBe($canonical['salesRials'])
        ->and($json['data']['metrics']['orders'])->toBe($canonical['newPurchases'] + $canonical['renewals'])
        ->and($json['data']['metrics']['registered'])->toBe($canonical['conversion']['registered'])
        ->and($json['data']['channels'])->toBe($canonical['channels'])
        ->and($json['data']['products'][0]['purchases'])->toBe((int) $canonical['products'][0]->purchases)
        ->and($json['data']['resellers']['decline'][0]['previousRials'])->toBe(4_000_000)
        ->and($report['headline'])->toContain('بینش مدیریتی', '350,000 تومان', 'Private Overview Reseller', 'Private Overview Product')
        ->and($report['prompt'])->not->toContain('Private Overview', 'Private plan name', 'Never Export This Name', 'PRIVATEBANKREFERENCE', '"label"', '"buyer_id"')
        ->and(mb_strlen($report['prompt']))->toBeLessThanOrEqual(2000);
    Http::assertNothingSent();
});

it('keeps overview periods aligned when the server clock advances between source reads', function (): void {
    $root = executive02Root();
    Role::findOrCreate('reseller', 'web');
    $reseller = User::factory()->create(['name' => 'Private Cutoff Reseller']);
    $reseller->assignRole('reseller');
    executive02Sale($root, 2_000_000, reseller: $reseller,
        settledAt: Carbon::parse('2026-11-10 14:00', 'Asia/Tehran')->utc());
    executive02Sale($root, 99_000_000, reseller: $reseller,
        settledAt: Carbon::parse('2026-11-11 10:00', 'Asia/Tehran')->utc());
    $advanced = false;
    DB::listen(function (QueryExecuted $query) use (&$advanced): void {
        if (! $advanced && str_contains($query->sql, 'sales_orders')) {
            $advanced = true;
            Carbon::setTestNow(Carbon::parse('2026-11-11 15:30', 'Asia/Tehran')->utc());
        }
    });
    $snapshot = app(ReadDenizExecutiveSnapshot::class)->handle($root->id, 'overview', 'today');
    expect($advanced)->toBeTrue()
        ->and($snapshot['window']['start'])->toBe('2026-11-10 00:00:00')
        ->and($snapshot['window']['until'])->toBe('2026-11-10 15:30:01')
        ->and($snapshot['window']['previousUntil'])->toBe('2026-11-09 15:30:01')
        ->and($snapshot['metrics']['salesRials'])->toBe(2_000_000)
        ->and($snapshot['products'][0]['revenueRials'])->toBe(2_000_000)
        ->and($snapshot['resellers']['top'][0]['revenueRials'])->toBe(2_000_000);
    Http::assertNothingSent();
});

it('routes overview intent and fresh follow-ups without hijacking explicit financial subjects', function (): void {
    executive02Root();
    $prepare = app(PrepareDenizExecutiveAnalysis::class);
    foreach ([
        ['گزارش جامع ۷ روز', '7'],
        ['بینش‌های مدیریتی ۹۰ روز', '90'],
        ['تحلیل یکپارچه امروز', 'today'],
        ['گزارش وضعیت کسب و کار', '30'],
    ] as [$question, $period]) {
        $report = $prepare->handle(180001, $question);
        expect($report['dataset'])->toBe('overview')->and($report['period'])->toBe($period);
    }
    $context = ['dataset' => 'overview', 'period' => '7'];
    expect($prepare->handle(180001, 'چرا این اولویت؟', $context)['dataset'])->toBe('overview')
        ->and($prepare->handle(180001, 'حالا ۳۰ روز چطور؟', $context)['period'])->toBe('30')
        ->and($prepare->handle(180001, 'حالا واریزی امروز چطور؟', $context)['dataset'])->toBe('cash')
        ->and($prepare->handle(180001, 'عملکرد نمایندگان ۷ روز', $context)['dataset'])->toBe('resellers')
        ->and($prepare->handle(180001, 'گزارش CRM ۷ روز', $context)['dataset'])->toBe('crm')
        ->and($prepare->handle(180001, 'تحلیل فروش هفتگی', $context)['dataset'])->toBe('sales');
    foreach (['گزارش جامع ۱۴ روز', 'گزارش جامع این ماه', 'گزارش جامع از ابتدا', 'گزارش جامع واریزی امروز', 'گزارش جامع مالی ۷ روز', 'گزارش جامع مانده اعتبار', 'گزارش جامع ورود پول'] as $question) {
        expect(fn () => $prepare->handle(180001, $question))->toThrow(InvalidArgumentException::class);
    }
    expect(fn () => $prepare->handle(180003, 'گزارش جامع'))->toThrow(AuthorizationException::class);
    Http::assertNothingSent();
});

it('preserves unknown conversion and growth in an empty overview and guards the existing prompt budget', function (): void {
    executive02Root();
    $prepare = app(PrepareDenizExecutiveAnalysis::class);
    $report = $prepare->handle(180001, 'گزارش جامع ۳۰ روز');
    expect($report['prompt'])->toContain('"growthPercent":null', '"registrationPercent":null', '"trialPercent":null',
        '"products":[]', '"resellers":{"top":[],"growth":[],"decline":[]}')
        ->and($report['headline'])->toContain('0 تومان · 0 سفارش');
    $knowledge = app(DenizExecutiveKnowledge::class)->instructions();
    expect($knowledge)->toContain('حداکثر سه یافته', 'اولویت اصلی', 'معیار پیگیری', 'داده خالی یا ناکافی');
    config()->set('denagate_ai.max_input_chars', 100);
    expect(fn () => $prepare->handle(180001, 'گزارش جامع'))->toThrow(InvalidArgumentException::class);
    Http::assertNothingSent();
});

it('sends one anonymous overview inference and retains only the selector after certain delivery', function (): void {
    $root = executive02Root();
    executive02Sale($root, 1_000_000);
    Http::fake([
        'https://api.gapgpt.app/*' => Http::response(executive02Response('اولویت اصلی: خرید مجدد را پایش کنید.')),
        'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 904]]),
    ]);
    executive02Job(1501, 'گزارش جامع ۷ روز');
    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/chat/completions')
        && str_contains($request['messages'][0]['content'], 'در dataset=overview')
        && str_contains($request['messages'][1]['content'], '"dataset":"overview"')
        && ! str_contains(json_encode($request['messages'], JSON_THROW_ON_ERROR), 'Private plan name')
        && ! isset($request['tools']));
    $state = app(DenixConversationState::class);
    expect($state->executiveSelection(-100987654321, 12, 180001))->toBe(['dataset' => 'overview', 'period' => '7'])
        ->and($state->executiveSelection(-100987654321, 13, 180001))->toBeNull()
        ->and($state->history(-100987654321, 12, 180001))->toBeEmpty();
    executive02Sale($root, 500_000);
    executive02Job(1502, 'چرا این اولویت؟');
    Http::assertSentCount(4);
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/chat/completions')
        && str_contains($request['messages'][1]['content'], '"salesRials":1500000'));
});

it('does not cache an overview when group delivery is uncertain', function (): void {
    executive02Root();
    Http::fake([
        'https://api.gapgpt.app/*' => Http::response(executive02Response()),
        'https://api.telegram.org/*' => Http::response(['ok' => false], 503),
    ]);
    expect(fn () => executive02Job(1503, 'گزارش جامع'))->toThrow(RuntimeException::class, 'Denix response delivery failed.');
    expect(app(DenixConversationState::class)->executiveSelection(-100987654321, 12, 180001))->toBeNull();
    Http::assertSentCount(2);
});

it('caps every overview source at the same civil midnight boundary', function (): void {
    $this->travelTo(Carbon::parse('2026-11-10 23:59:59.500000', 'Asia/Tehran')->utc());
    $root = executive02Root();
    Role::findOrCreate('reseller', 'web');
    $reseller = User::factory()->create(['name' => 'Private Midnight Reseller']);
    $reseller->assignRole('reseller');
    executive02Sale($root, 2_000_000, reseller: $reseller,
        settledAt: Carbon::parse('2026-11-10 23:59:59', 'Asia/Tehran')->utc());
    executive02Sale($root, 99_000_000, reseller: $reseller,
        settledAt: Carbon::parse('2026-11-11 00:00:00', 'Asia/Tehran')->utc());
    $snapshot = app(ReadDenizExecutiveSnapshot::class)->handle($root->id, 'overview', 'today');
    expect($snapshot['window']['until'])->toBe('2026-11-11 00:00:00')
        ->and($snapshot['metrics']['salesRials'])->toBe(2_000_000)
        ->and($snapshot['products'][0]['revenueRials'])->toBe(2_000_000)
        ->and($snapshot['resellers']['top'][0]['revenueRials'])->toBe(2_000_000);
    Http::assertNothingSent();
});

function executiveNightlyConfig(): void
{
    config()->set('denagate_ai.nightly_digest.enabled', true);
    config()->set('denagate_ai.nightly_digest.thread_id', null);
    config()->set('queue.default', 'database');
    config()->set('queue.connections.database.retry_after', 90);
}

function executiveNightlyJob(string $date = '2026-11-09'): void
{
    (new SendDenizNightlyDigest($date))->handle(
        app(DenixGroupAccess::class),
        app(PrepareDenizExecutiveAnalysis::class),
        app(AskAssistant::class),
        app(DenixMessageSender::class),
    );
}

it('prepares closed-day and full-week nightly evidence excluding the new day after queue delay', function (): void {
    $root = executive02Root();
    executive02Sale($root, 1_000_000);
    executive02Sale($root, 2_000_000, settledAt: Carbon::parse('2026-11-09 23:59:59', 'Asia/Tehran')->utc());
    executive02Sale($root, 99_000_000, settledAt: Carbon::parse('2026-11-10 00:00:00', 'Asia/Tehran')->utc());
    $report = app(PrepareDenizExecutiveAnalysis::class)->nightly(180001, '2026-11-09');
    $json = json_decode(substr($report['prompt'], strpos($report['prompt'], '{')), true, flags: JSON_THROW_ON_ERROR);
    expect($json['data']['metrics']['salesRials'])->toBe(3_000_000)
        ->and($json['data']['daily']['salesRials'])->toBe(2_000_000)
        ->and($json['data']['daily']['previousSalesRials'])->toBe(1_000_000)
        ->and($json['data']['daily']['growthPercent'])->toBe(100)
        ->and($json['data']['daily']['orders'])->toBe(1)
        ->and($report['headline'])->toContain('گزارش شبانه', '200,000 تومان', '300,000 تومان', 'فروش هفت روز کامل')
        ->and($report['headline'])->not->toContain('امروز ناقص')
        ->and($report['prompt'])->not->toContain('Private plan name', 'Never Export This Name', 'PRIVATEBANKREFERENCE', '99000000')
        ->and(mb_strlen($report['prompt']))->toBeLessThanOrEqual(2000);
    expect(fn () => app(PrepareDenizExecutiveAnalysis::class)->nightly(180001, '2026-11-08'))->toThrow(ValidationException::class)
        ->and(fn () => app(PrepareDenizExecutiveAnalysis::class)->nightly(180003, '2026-11-09'))->toThrow(AuthorizationException::class);
    Http::assertNothingSent();
});

it('schedules the default-enabled nightly dispatcher exactly at Tehran midnight and only queues on ai', function (): void {
    expect(config('denagate_ai.nightly_digest.enabled'))->toBeTrue();
    executive02Root();
    executiveNightlyConfig();
    Queue::fake();
    $this->travelTo(Carbon::parse('2026-11-10 00:00', 'Asia/Tehran')->utc());
    $this->artisan('schedule:list')->assertExitCode(0);
    $event = collect(app(Schedule::class)->events())->first(
        fn ($event): bool => $event->description === 'deniz:nightly-digest');
    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('0 0 * * *')
        ->and($event->timezone)->toBe('Asia/Tehran')
        ->and($event->isDue(app()))->toBeTrue();
    SendDenizNightlyDigest::dispatchDue();
    Queue::assertPushed(SendDenizNightlyDigest::class,
        fn (SendDenizNightlyDigest $job): bool => $job->reportDate === '2026-11-09' && $job->queue === 'ai');
    $this->travelTo(Carbon::parse('2026-11-10 00:01', 'Asia/Tehran')->utc());
    expect($event->isDue(app()))->toBeFalse();
    Http::assertNothingSent();
});

it('keeps the nightly dispatcher disabled after explicit opt-out or without a real asynchronous queue', function (): void {
    executive02Root();
    executiveNightlyConfig();
    Queue::fake();
    config()->set('denagate_ai.nightly_digest.enabled', false);
    SendDenizNightlyDigest::dispatchDue();
    config()->set('denagate_ai.nightly_digest.enabled', true);
    config()->set('queue.default', 'sync');
    SendDenizNightlyDigest::dispatchDue();
    config()->set('queue.default', 'database');
    config()->set('queue.connections.database.retry_after', 40);
    SendDenizNightlyDigest::dispatchDue();
    Queue::assertNothingPushed();
    Http::assertNothingSent();
});

it('sends only one nightly report per group and report date without reply metadata or cached financial text', function (): void {
    $root = executive02Root();
    executiveNightlyConfig();
    executive02Sale($root, 1_000_000);
    config()->set('denagate_ai.nightly_digest.thread_id', 12);
    Http::fake([
        'https://api.gapgpt.app/*' => Http::response(executive02Response('اولویت اصلی: خرید مجدد را پایش کنید.')),
        'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 950]]),
    ]);
    executiveNightlyJob();
    executiveNightlyJob();
    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/chat/completions')
        && str_contains($request['messages'][1]['content'], '"daily":')
        && ! str_contains(json_encode($request['messages'], JSON_THROW_ON_ERROR), 'Private plan name')
        && ! isset($request['tools']));
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'api.telegram.org')
        && (int) $request['chat_id'] === -100987654321 && (int) $request['message_thread_id'] === 12
        && ! isset($request['reply_parameters']) && str_contains($request['text'], 'گزارش شبانه'));
    expect(Cache::get('deniz:nightly:-100987654321:2026-11-09'))->toBe('sent')
        ->and(RateLimiter::attempts('denix:group:-100987654321'))->toBe(1)
        ->and(RateLimiter::attempts('denix:user:180001'))->toBe(0)
        ->and(app(DenixConversationState::class)->history(-100987654321, 12, 180001))->toBeEmpty()
        ->and(app(DenixConversationState::class)->executiveSelection(-100987654321, 12, 180001))->toBeNull();
});

it('does not replay uncertain nightly delivery or repeat its paid inference', function (): void {
    executive02Root();
    executiveNightlyConfig();
    Http::fake([
        'https://api.gapgpt.app/*' => Http::response(executive02Response()),
        'https://api.telegram.org/*' => Http::response(['ok' => false], 503),
    ]);
    executiveNightlyJob();
    executiveNightlyJob();
    expect(Cache::get('deniz:nightly:-100987654321:2026-11-09'))->toBe('delivery_uncertain');
    Http::assertSentCount(2);
});

it('does not buy nightly inference without a trusted reader or for stale dates or invalid topics', function (): void {
    $root = executive02Root();
    executiveNightlyConfig();
    executiveNightlyJob('2026-11-08');
    config()->set('denagate_ai.nightly_digest.thread_id', -1);
    executiveNightlyJob();
    config()->set('denagate_ai.nightly_digest.thread_id', null);
    DB::table('users')->where('id', $root->id)->update(['is_active' => false]);
    executiveNightlyJob();
    expect(Cache::get('deniz:nightly:-100987654321:2026-11-09'))->toBeNull();
    Http::assertNothingSent();
});

it('rechecks current trust after nightly inference and suppresses delivery after revocation', function (): void {
    $root = executive02Root();
    executiveNightlyConfig();
    Http::fake([
        'https://api.gapgpt.app/*' => function () use ($root) {
            DB::table('users')->where('id', $root->id)->update(['is_active' => false]);

            return Http::response(executive02Response());
        },
    ]);
    executiveNightlyJob();
    expect(Cache::get('deniz:nightly:-100987654321:2026-11-09'))->toBe('revoked');
    Http::assertSentCount(1);
});

it('keeps nightly inference within existing group quota and skips unsupported evidence without billing', function (): void {
    executive02Root();
    executiveNightlyConfig();
    config()->set('denagate_ai.group_requests_per_day', 1);
    RateLimiter::hit('denix:group:-100987654321', 86400);
    executiveNightlyJob();
    expect(Cache::get('deniz:nightly:-100987654321:2026-11-09'))->toBe('quota_exhausted')
        ->and(RateLimiter::attempts('denix:user:180001'))->toBe(0);
    Http::assertNothingSent();
});

it('records nightly evidence failure without fabricating zeros sending messages or spending quota', function (): void {
    executive02Root();
    executiveNightlyConfig();
    config()->set('denagate_ai.max_input_chars', 100);
    executiveNightlyJob();
    expect(Cache::get('deniz:nightly:-100987654321:2026-11-09'))->toBe('read_failed')
        ->and(RateLimiter::attempts('denix:group:-100987654321'))->toBe(0);
    Http::assertNothingSent();
});

it('suppresses nightly sends if the configured group topic changes during inference', function (): void {
    executive02Root();
    executiveNightlyConfig();
    Http::fake([
        'https://api.gapgpt.app/*' => function () {
            config()->set('denagate_ai.nightly_digest.thread_id', 13);

            return Http::response(executive02Response());
        },
    ]);
    executiveNightlyJob();
    expect(Cache::get('deniz:nightly:-100987654321:2026-11-09'))->toBe('revoked');
    Http::assertSentCount(1);
});

it('does not retry a nightly paid inference when the model response is unusable', function (): void {
    executive02Root();
    executiveNightlyConfig();
    Http::fake(['https://api.gapgpt.app/*' => Http::response(executive02Response(''))]);
    executiveNightlyJob();
    executiveNightlyJob();
    expect(Cache::get('deniz:nightly:-100987654321:2026-11-09'))->toBe('ai_failed');
    Http::assertSentCount(1);
});

it('automatically selects an existing trusted reader without any personal nightly setting or personal quota', function (): void {
    $root = executive02Root();
    executiveNightlyConfig();
    // First designated root is no longer active; the other trusted root is eligible.
    DB::table('users')->where('id', $root->id)->update(['is_active' => false]);
    $other = User::factory()->create(['is_active' => true]);
    $other->syncRoles(['super-admin']);
    TelegramAccount::query()->create(['user_id' => $other->id, 'telegram_user_id' => 180002]);
    config()->set('denagate_ai.user_requests_per_10_minutes', 1);
    RateLimiter::hit('denix:user:180002', 600);
    Http::fake([
        'https://api.gapgpt.app/*' => Http::response(executive02Response()),
        'https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 952]]),
    ]);
    executiveNightlyJob();
    expect(Cache::get('deniz:nightly:-100987654321:2026-11-09'))->toBe('sent')
        ->and(RateLimiter::attempts('denix:user:180002'))->toBe(1)
        ->and(RateLimiter::attempts('denix:user:180001'))->toBe(0)
        ->and(RateLimiter::attempts('denix:group:-100987654321'))->toBe(1);
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'api.telegram.org')
        && (int) $request['chat_id'] === -100987654321
        && ! isset($request['reply_parameters']) && ! isset($request['message_thread_id']));
    Http::assertSentCount(2);
});

it('never sends a queued nightly report without an enabled, valid existing management group', function (): void {
    executive02Root();
    executiveNightlyConfig();
    config()->set('denagate_ai.nightly_digest.enabled', false);
    executiveNightlyJob();
    config()->set('denagate_ai.nightly_digest.enabled', true);
    config()->set('telegram.denix.group_chat_id', 12345);
    executiveNightlyJob();
    config()->set('telegram.denix.group_chat_id', -100987654321);
    config()->set('telegram.denix.enabled', false);
    executiveNightlyJob();
    config()->set('telegram.denix.enabled', true);
    config()->set('denagate_ai.enabled', false);
    executiveNightlyJob();
    expect(Cache::get('deniz:nightly:-100987654321:2026-11-09'))->toBeNull();
    Http::assertNothingSent();
});

it('cancels a pending nightly send if the authorized group changes during inference', function (): void {
    executive02Root();
    executiveNightlyConfig();
    Http::fake([
        'https://api.gapgpt.app/*' => function () {
            config()->set('telegram.denix.group_chat_id', -100555555555);

            return Http::response(executive02Response());
        },
    ]);
    executiveNightlyJob();
    expect(Cache::get('deniz:nightly:-100987654321:2026-11-09'))->toBe('revoked');
    Http::assertSentCount(1);
});

it('supports a standalone Deniz group message without reply or topic metadata', function (): void {
    Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 951]])]);
    app(DenixMessageSender::class)->send(-100987654321, null, null, 'گزارش شبانه');
    Http::assertSent(fn (Request $request): bool => (int) $request['chat_id'] === -100987654321
        && ! isset($request['reply_parameters']) && ! isset($request['message_thread_id']));
    Http::assertSentCount(1);
});
