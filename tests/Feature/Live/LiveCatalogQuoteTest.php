<?php

declare(strict_types=1);

use App\Interfaces\Web\Live\Dashboard;
use App\Modules\Identity\Infrastructure\Models\TelegramAccount;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Sales\Application\CalculatePlanQuote;
use App\Modules\Sales\Application\ConfigureProduct;
use App\Modules\Sales\Application\ListQuotedPresets;
use App\Modules\Sales\Application\ListResellerBuilders;
use App\Modules\Sales\Application\ManagePlanPricing;
use App\Modules\Sales\Application\ManagePlans;
use App\Modules\Sales\Application\PlanDefinition;
use App\Modules\Sales\Application\PlanPricingDefinition;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->withoutVite();
    config()->set('denagate_live.enabled', true);
    config()->set('super_admin.telegram_ids', ['933301', '933302']);
    Role::findOrCreate('super-admin', 'web');
    Role::findOrCreate('reseller', 'web');
    Role::findOrCreate('member', 'web');
    Http::preventStrayRequests();
});

function live3aRoot(): User
{
    $root = User::factory()->create();
    $root->assignRole('super-admin');
    TelegramAccount::query()->create(['user_id' => $root->id, 'telegram_user_id' => 933301]);
    app(ConfigureProduct::class)->handle('live-three', 'سرویس نمایندگی');

    return $root;
}

function live3aReseller(int $telegramId): User
{
    $reseller = User::factory()->create();
    $reseller->assignRole('reseller');
    TelegramAccount::query()->create(['user_id' => $reseller->id, 'telegram_user_id' => $telegramId]);

    return $reseller;
}

function live3aPlan(User $root, string $slug, string $mode = 'preset', string $audience = 'both', int $discount = 35, int $maxGb = 100): int
{
    $plan = app(ManagePlans::class)->create($root->id, new PlanDefinition(
        productSlug: 'live-three',
        slug: $slug,
        name: 'پلن '.$slug,
        kind: 'hybrid',
        mode: $mode,
        audience: $audience,
        trafficGb: $mode === 'preset' ? 30 : null,
        durationDays: $mode === 'preset' ? 30 : null,
        minGb: 1,
        maxGb: $maxGb,
        minDays: 7,
        maxDays: 180,
    ));
    $manager = app(ManagePlans::class);
    $manager->confirmChange($root->id, $manager->requestChange($root->id, $plan->id, 1, 'activate'));

    $pricing = new PlanPricingDefinition(
        method: $mode === 'preset' ? 'fixed' : 'formula',
        fixedPriceRials: $mode === 'preset' ? 1_000_003 : null,
        basePriceRials: $mode === 'preset' ? 0 : 50_000,
        perGbRials: $mode === 'preset' ? 0 : 2_000,
        perDayRials: $mode === 'preset' ? 0 : 1_000,
        resellerDiscountPercent: $discount,
        minimumTotalRials: 1,
    );
    $prices = app(ManagePlanPricing::class);
    $priceRevision = $prices->configure($root->id, $plan->id, 2, 0, $pricing);
    $prices->confirmChange(
        $root->id,
        $prices->requestChange($root->id, $plan->id, 2, $priceRevision, 'activate'),
    );

    return $plan->id;
}

function live3aAssertNoCommerceWrites(): void
{
    foreach ([
        'sales_orders', 'sales_order_settlements', 'billing_journals', 'billing_postings',
        'sales_fulfillment_outbox', 'provisioning_operations', 'provisioning_subscriptions',
    ] as $table) {
        expect(DB::table($table)->count())->toBe(0);
    }
    Http::assertNothingSent();
}

it('offers published presets with the exact buyer-specific discount and no commerce writes', function (): void {
    $root = live3aRoot();
    $first = live3aReseller(933311);
    $second = live3aReseller(933312);
    $planId = live3aPlan($root, 'preset-thirty', discount: 35);
    $otherPlan = live3aPlan($root, 'other-discount', discount: 17);

    $this->actingAs($first)->withSession(['denagate_live.user_id' => $first->id]);

    Livewire::test(Dashboard::class)
        ->assertSee('خرید سرویس')
        ->call('showSection', 'shop')
        ->assertSee('پلن preset-thirty')
        ->assertSee('پلن other-discount')
        ->assertSee('پلن‌های آماده')
        ->assertDontSee('id="reseller-custom-plans"', false)
        ->assertSee('dg-plan-card', false)
        ->assertSee('data-tone="teal"', false)
        ->assertSee('data-tone="blue"', false)
        ->assertSee('text-sm font-extrabold leading-7 text-[#354C58]', false)
        ->call('selectPlan', $planId)
        ->assertSet('selectedPlanId', $planId)
        ->assertSet('quoteRequested', true)
        ->assertDontSee('wire:click="previewQuote"', false)
        ->assertSee('پیش‌فاکتور شما')
        ->assertSee('۱۰۰٬۰۰۰.۳')
        ->assertSee('۳۵٬۰۰۰.۱')
        ->assertSee('۶۵٬۰۰۰.۲')
        ->assertSee('۳۵٪')
        ->call('backToPlans')
        ->assertSet('selectedPlanId', null)
        ->call('selectPlan', $otherPlan)
        ->call('previewQuote')
        ->assertSee('۱۷٪')
        ->call('showSection', 'reports')
        ->assertSee('گزارش فروش')
        ->call('showSection', 'credit')
        ->assertSee('اعتبار من')
        ->call('showSection', 'services')
        ->assertSee('سرویس‌های من');

    $member = User::factory()->create();
    $publicQuote = app(CalculatePlanQuote::class)->handle($member->id, $planId, 30, 30);
    $resellerQuote = app(CalculatePlanQuote::class)->handle($second->id, $planId, 30, 30);
    expect($publicQuote->discountPercent)->toBe(0)
        ->and($publicQuote->totalPriceRials)->toBe(1_000_003)
        ->and($resellerQuote->discountPercent)->toBe(35)
        ->and($resellerQuote->totalPriceRials)->toBe(650_002);

    live3aAssertNoCommerceWrites();
});

it('prices custom reseller builders only for valid integer days and GB', function (): void {
    $root = live3aRoot();
    $reseller = live3aReseller(933313);
    $planId = live3aPlan($root, 'flexible-builder', 'builder', 'reseller', 10);

    $this->actingAs($reseller)->withSession(['denagate_live.user_id' => $reseller->id]);

    Livewire::test(Dashboard::class)
        ->call('showSection', 'shop')
        ->assertSee('پلن flexible-builder')
        ->assertSee('پلن سفارشی')
        ->assertDontSee('id="reseller-ready-plans"', false)
        ->assertSee('data-tone="builder"', false)
        ->assertSee('dg-plan-card', false)
        ->call('selectPlan', $planId)
        ->assertSet('quoteRequested', false)
        ->assertSet('confirmedQuoteHash', null)
        ->assertDontSee('پیش‌فاکتور شما')
        ->assertSet('daysInput', '7')
        ->set('daysInput', '45')
        ->set('gbInput', '70')
        ->call('previewQuote')
        ->assertSee('پیش‌فاکتور شما')
        ->assertSee('۲۱٬۱۵۰')
        ->set('daysInput', '0')
        ->call('previewQuote')
        ->assertSee('مقدار روز یا حجم معتبر نیست')
        ->assertDontSee('21,150')
        ->set('daysInput', '181')
        ->call('previewQuote')
        ->assertSee('برای این انتخاب قیمت قابل ارائه نیست')
        ->set('daysInput', '1e3')
        ->call('previewQuote')
        ->assertSee('مقدار روز یا حجم معتبر نیست')
        ->set('daysInput', '30')
        ->set('gbInput', '-1')
        ->call('previewQuote')
        ->assertSee('مقدار روز یا حجم معتبر نیست')
        ->set('gbInput', '101')
        ->call('previewQuote')
        ->assertSee('برای این انتخاب قیمت قابل ارائه نیست');

    live3aAssertNoCommerceWrites();
});

it('supports a 500-GB reseller builder preview in Live while rejecting 501 without writes', function (): void {
    $root = live3aRoot();
    app(ConfigureProduct::class)->handle('live-three', 'سرویس نمایندگی', 1, 500);
    $reseller = live3aReseller(933317);
    $planId = live3aPlan($root, 'builder-500-live', 'builder', 'reseller', 35, 500);

    $this->actingAs($reseller)->withSession(['denagate_live.user_id' => $reseller->id]);

    Livewire::test(Dashboard::class)
        ->call('showSection', 'shop')
        ->call('selectPlan', $planId)
        ->set('daysInput', '45')
        ->set('gbInput', '500')
        ->call('previewQuote')
        ->assertSee('پیش‌فاکتور شما')
        ->assertSee('۷۱٬۱۷۵')
        ->set('gbInput', '501')
        ->call('previewQuote')
        ->assertSee('برای این انتخاب قیمت قابل ارائه نیست');

    live3aAssertNoCommerceWrites();
});

it('rejects unpublished, inactive and stale quotes and never displays old prices', function (): void {
    $root = live3aRoot();
    $reseller = live3aReseller(933314);
    $active = live3aPlan($root, 'available-plan');
    $hidden = live3aPlan($root, 'withdrawn-plan');
    $unpriced = app(ManagePlans::class)->create($root->id, new PlanDefinition(
        'live-three', 'missing-price', 'بدون قیمت', 'hybrid', 'preset', 'both',
        30, 30, 1, 100, 7, 180,
    ));
    DB::table('sales_plans')->where('id', $unpriced->id)->update(['status' => 'active']);
    DB::table('sales_plan_prices')->where('plan_id', $hidden)->update(['status' => 'inactive']);

    $this->actingAs($reseller)->withSession(['denagate_live.user_id' => $reseller->id]);

    $page = Livewire::test(Dashboard::class)
        ->call('showSection', 'shop')
        ->assertSee('پلن available-plan')
        ->assertDontSee('پلن withdrawn-plan')
        ->assertDontSee('بدون قیمت')
        ->call('selectPlan', $hidden)
        ->assertSee('این پلن در دسترس نیست')
        ->call('selectPlan', $active)
        ->call('previewQuote')
        ->assertSee('۶۵٬۰۰۰.۲');

    DB::table('sales_plan_prices')->where('plan_id', $active)->update(['status' => 'draft']);
    $page->call('previewQuote')
        ->assertSee('این پلن دیگر قابل ارائه نیست')
        ->assertDontSee('65,000.2')
        ->call('backToPlans')
        ->assertSet('selectedPlanId', null);

    live3aAssertNoCommerceWrites();
});

it('rejects revoked, inactive, anonymous and non-reseller access', function (): void {
    $root = live3aRoot();
    $owner = live3aReseller(933315);
    live3aPlan($root, 'private-plan');

    $this->actingAs($owner)->withSession(['denagate_live.user_id' => $owner->id]);
    $component = Livewire::test(Dashboard::class)->call('showSection', 'shop')->assertSee('پلن private-plan');
    $owner->syncRoles(['member']);
    $component->call('previewQuote')->assertForbidden();

    $owner->assignRole('reseller');
    $owner->forceFill(['is_active' => false])->save();
    $this->actingAs($owner)->withSession(['denagate_live.user_id' => $owner->id])
        ->get('https://live.denagate.ir/dashboard')->assertForbidden();

    $member = User::factory()->create();
    $member->assignRole('member');
    TelegramAccount::query()->create(['user_id' => $member->id, 'telegram_user_id' => 933316]);
    $this->actingAs($member)->withSession(['denagate_live.user_id' => $member->id])
        ->get('https://live.denagate.ir/dashboard')->assertForbidden();

    live3aAssertNoCommerceWrites();
});

it('renders two local Alpine slider stages with valid shortcuts and safe quote transitions', function (): void {
    $root = live3aRoot();
    $reseller = live3aReseller(933318);
    $planId = live3aPlan($root, 'slider-builder', 'builder', 'reseller', 10);

    $this->actingAs($reseller)->withSession(['denagate_live.user_id' => $reseller->id]);

    $page = Livewire::test(Dashboard::class)
        ->call('showSection', 'shop')
        ->call('selectPlan', $planId)
        ->assertSet('builderStep', 'volume')
        ->assertSet('gbInput', '1')
        ->assertSee('مرحله ۱ از ۲')
        ->assertSee('type="range" name="volume_gb"', false)
        ->assertSee('x-model.number="value"', false)
        ->assertSee('x-on:click="$wire.$island(\'shop-catalog\').chooseBuilderVolume(value)"', false)
        ->assertSee('۲۰ گیگ')
        ->assertSee('۷۵ گیگ')
        ->assertDontSee('150 گیگ')
        ->assertDontSee('name="duration_days"', false)
        ->assertDontSee('پیش‌فاکتور شما');

    // A forged days action before volume confirmation has no effect.
    $page->call('chooseBuilderDays', 45)->assertSet('builderStep', 'volume');
    $page->call('chooseBuilderVolume', 75)
        ->assertSet('builderStep', 'days')
        ->assertSet('gbInput', '75')
        ->assertSee('مرحله ۲ از ۲')
        ->assertSee('name="duration_days"', false)
        ->assertSee('x-on:click="$wire.$island(\'shop-catalog\').chooseBuilderDays(value)"', false)
        ->assertSee('۱۵ روز')
        ->assertSee('۹۰ روز')
        ->assertDontSee('name="volume_gb"', false)
        ->assertDontSee('پیش‌فاکتور شما');

    $page->call('chooseBuilderDays', 45)
        ->assertSet('daysInput', '45')
        ->assertSet('builderStep', 'review')
        ->assertSee('پیش‌فاکتور شما')
        ->assertSee('۲۲٬۰۵۰')
        ->assertDontSee('name="volume_gb"', false)
        ->assertDontSee('name="duration_days"', false);

    $page->call('backToBuilderDays')
        ->assertSet('builderStep', 'days')
        ->assertSet('confirmedQuoteHash', null)
        ->assertSet('orderIntentKey', null)
        ->assertDontSee('پیش‌فاکتور شما')
        ->call('backToBuilderVolume')
        ->assertSet('builderStep', 'volume')
        ->assertSet('gbInput', '75')
        ->assertDontSee('پیش‌فاکتور شما');

    live3aAssertNoCommerceWrites();
});

it('validates every slider boundary server-side and keeps pricing untouched at 1000 GB', function (): void {
    $root = live3aRoot();
    app(ConfigureProduct::class)->handle('live-three', 'سرویس نمایندگی', 1, 1000);
    $reseller = live3aReseller(933319);
    $planId = live3aPlan($root, 'slider-1000', 'builder', 'reseller', 35, 1000);

    $this->actingAs($reseller)->withSession(['denagate_live.user_id' => $reseller->id]);

    $page = Livewire::test(Dashboard::class)
        ->call('showSection', 'shop')
        ->call('selectPlan', $planId)
        ->assertSee('۲۵۰ گیگ')
        ->assertSee('۱۰۰۰ گیگ')
        ->call('chooseBuilderVolume', 1001)
        ->assertSet('builderStep', 'volume')
        ->assertSee('حجم انتخابی خارج از محدوده')
        ->call('chooseBuilderVolume', 0)
        ->assertSet('builderStep', 'volume')
        ->call('chooseBuilderVolume', 1000)
        ->assertSet('builderStep', 'days')
        ->assertSet('gbInput', '1000')
        ->call('chooseBuilderDays', 181)
        ->assertSet('builderStep', 'days')
        ->assertSee('مدت انتخابی خارج از محدوده')
        ->assertSet('quoteRequested', false)
        ->call('chooseBuilderDays', 45)
        ->assertSet('builderStep', 'review')
        ->assertSee('۱۳۶٬۱۷۵');

    // Changing the published plan after quote does not authorize old-price purchase.
    DB::table('sales_plan_prices')->where('plan_id', $planId)->update(['status' => 'draft']);
    $page->call('confirmOrder')
        ->assertSet('createdOrderId', null)
        ->assertSet('confirmedQuoteHash', null)
        ->assertSet('orderIntentKey', null);

    live3aAssertNoCommerceWrites();
});

it('skips volume sliders for time-only builder and preserves explicit reseller authorization', function (): void {
    $root = live3aRoot();
    $reseller = live3aReseller(933320);
    $plan = app(ManagePlans::class)->create($root->id, new PlanDefinition(
        'live-three', 'slider-unlimited', 'سرویس نامحدود', 'time', 'builder', 'reseller',
        null, null, null, null, 7, 90,
    ));
    app(ManagePlans::class)->confirmChange(
        $root->id, app(ManagePlans::class)->requestChange($root->id, $plan->id, 1, 'activate'),
    );
    $priceRevision = app(ManagePlanPricing::class)->configure(
        $root->id, $plan->id, 2, 0,
        new PlanPricingDefinition('formula', null, 50_000, 0, 1_000, 10, 1),
    );
    app(ManagePlanPricing::class)->confirmChange(
        $root->id,
        app(ManagePlanPricing::class)->requestChange($root->id, $plan->id, 2, $priceRevision, 'activate'),
    );

    $this->actingAs($reseller)->withSession(['denagate_live.user_id' => $reseller->id]);

    $page = Livewire::test(Dashboard::class)
        ->call('showSection', 'shop')
        ->call('selectPlan', $plan->id)
        ->assertSet('builderStep', 'days')
        ->assertSet('gbInput', '')
        ->assertSee('حجم: نامحدود')
        ->assertDontSee('name="volume_gb"', false)
        ->assertSee('name="duration_days"', false)
        ->call('chooseBuilderVolume', 50)
        ->assertSet('builderStep', 'days')
        ->call('chooseBuilderDays', 30)
        ->assertSet('builderStep', 'review')
        ->assertSee('حجم نامحدود')
        ->assertSee('پیش‌فاکتور شما');

    $reseller->syncRoles(['member']);
    $page->call('backToBuilderDays')->assertForbidden();

    live3aAssertNoCommerceWrites();
});

it('keeps presets on the original immediate quote path and never displays builder sliders', function (): void {
    $root = live3aRoot();
    $reseller = live3aReseller(933321);
    $preset = live3aPlan($root, 'slider-preset');

    $this->actingAs($reseller)->withSession(['denagate_live.user_id' => $reseller->id]);

    Livewire::test(Dashboard::class)->call('showSection', 'shop')
        ->call('selectPlan', $preset)
        ->assertSet('builderStep', 'none')
        ->assertSee('پیش‌فاکتور شما')
        ->assertDontSee('name="volume_gb"', false)
        ->assertDontSee('name="duration_days"', false);
    live3aAssertNoCommerceWrites();
});

it('isolates plan selection and previews while order creation and payment keep the root render', function (): void {
    $catalog = file_get_contents(resource_path('views/live/partials/shop-catalog.blade.php'));
    $dashboard = file_get_contents(resource_path('views/live/dashboard.blade.php'));

    expect($catalog)->toContain("@island(name: 'shop-catalog', always: true)")
        ->toContain("@if (\$this->section === 'shop' && \$this->createdOrderId === null)")
        ->toContain('$catalog = $this->shopCatalog;')
        ->toContain('wire:click="selectPlan(')
        ->toContain('wire:click="previewQuote"')
        ->toContain('x-on:click="$wire.$island(\'shop-catalog\').chooseBuilderVolume(value)"')
        ->toContain('x-on:click="$wire.$island(\'shop-catalog\').chooseBuilderDays(value)"')
        ->toContain('x-on:click="$wire.confirmOrder()"')
        ->toContain('x-on:click="$wire.openOrder(')
        ->not->toContain('wire:click="confirmOrder"')
        ->not->toContain('confirmWalletPayment')
        ->not->toContain('prepareWalletPayment')
        ->and($dashboard)->toContain("@include('live.partials.shop-catalog')")
        ->toContain('wire:click="confirmWalletPayment"')
        ->toContain('wire:click="prepareWalletPayment"');

    expect((new ReflectionMethod(Dashboard::class, 'shopCatalog'))->getAttributes(Computed::class))
        ->toHaveCount(1);
});

it('does not read plan prices on unrelated section updates and refreshes the published catalog on return', function (): void {
    $root = live3aRoot();
    $reseller = live3aReseller(933319);
    $plan = live3aPlan($root, 'island-catalog');

    $this->actingAs($reseller)->withSession(['denagate_live.user_id' => $reseller->id]);
    $page = Livewire::test(Dashboard::class)->call('showSection', 'shop')
        ->assertSee('پلن island-catalog');

    foreach (['credit', 'services', 'reports'] as $section) {
        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $page->call('showSection', $section);
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        expect(array_filter(
            $queries,
            static fn (array $query): bool => str_contains($query['query'], 'sales_plan_prices'),
        ))->toBe([]);
    }

    DB::table('sales_plan_prices')->where('plan_id', $plan)->update(['status' => 'inactive']);
    $page->call('showSection', 'shop')->assertDontSee('پلن island-catalog');

    live3aAssertNoCommerceWrites();
});

it('keeps selected plan price reads bounded when unrelated offers grow', function (): void {
    $root = live3aRoot();
    $reseller = live3aReseller(933323);
    $preset = live3aPlan($root, 'targeted-preset');
    $builder = live3aPlan($root, 'targeted-builder', 'builder', 'reseller', 10);

    $this->actingAs($reseller)->withSession(['denagate_live.user_id' => $reseller->id]);
    $page = Livewire::test(Dashboard::class)->call('showSection', 'shop')
        ->call('selectPlan', $preset)
        ->assertSee('۶۵٬۰۰۰.۲');

    $countPriceReads = static function (Closure $operation): int {
        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $operation();

            return count(array_filter(
                DB::getQueryLog(),
                static fn (array $query): bool => str_contains($query['query'], 'sales_plan_prices'),
            ));
        } finally {
            DB::disableQueryLog();
        }
    };

    $measure = static fn (): array => [
        $countPriceReads(static fn () => app(ListQuotedPresets::class)->find($reseller->id, $preset)),
        $countPriceReads(static fn () => app(ListResellerBuilders::class)->find($reseller->id, $builder)),
        $countPriceReads(static fn () => $page->call('$refresh')->assertSee('۶۵٬۰۰۰.۲')),
    ];

    expect($measure())->toBe([1, 1, 2]);
    for ($i = 1; $i <= 3; $i++) {
        live3aPlan($root, 'extra-preset-'.$i);
        live3aPlan($root, 'extra-builder-'.$i, 'builder', 'reseller');
    }
    expect($measure())->toBe([1, 1, 2]);

    expect(app(ListQuotedPresets::class)->handle($reseller->id))->toHaveCount(4)
        ->and(app(ListResellerBuilders::class)->handle($reseller->id))->toHaveCount(4);

    $page->call('backToPlans')->call('selectPlan', $builder)
        ->call('chooseBuilderVolume', 75)
        ->call('chooseBuilderDays', 45)
        ->assertSee('۲۲٬۰۵۰');

    expect($countPriceReads(static fn () => $page->call('$refresh')->assertSee('۲۲٬۰۵۰')))->toBe(2);

    live3aAssertNoCommerceWrites();
});

it('preserves direct discovery authorization and fresh published-price gates', function (): void {
    $root = live3aRoot();
    $reseller = live3aReseller(933324);
    $member = User::factory()->create();
    $preset = live3aPlan($root, 'private-target', audience: 'reseller');
    $builder = live3aPlan($root, 'builder-target', 'builder', 'reseller');
    $presets = app(ListQuotedPresets::class);
    $builders = app(ListResellerBuilders::class);

    expect($presets->find($reseller->id, $preset))->toEqual($presets->handle($reseller->id)[0])
        ->and($builders->find($reseller->id, $builder))->toEqual($builders->handle($reseller->id)[0]);

    expect(fn () => $presets->find($member->id, $preset))->toThrow(ValidationException::class)
        ->and(fn () => $builders->find($member->id, $builder))->toThrow(AuthorizationException::class)
        ->and(fn () => $presets->find($reseller->id, $builder))->toThrow(ValidationException::class)
        ->and(fn () => $builders->find($reseller->id, $preset))->toThrow(ValidationException::class);

    DB::table('sales_plan_prices')->where('plan_id', $preset)->update(['status' => 'inactive']);
    DB::table('sales_plan_prices')->where('plan_id', $builder)->update(['configured_plan_revision' => 1]);
    expect(fn () => $presets->find($reseller->id, $preset))->toThrow(ValidationException::class)
        ->and(fn () => $builders->find($reseller->id, $builder))->toThrow(ValidationException::class);

    $reseller->forceFill(['is_active' => false])->save();
    expect(fn () => $presets->find($reseller->id, $preset))->toThrow(AuthorizationException::class)
        ->and(fn () => $builders->find($reseller->id, $builder))->toThrow(AuthorizationException::class);

    live3aAssertNoCommerceWrites();
});

it('batches active catalog prices by group without changing the exact quote or ordering', function (): void {
    $root = live3aRoot();
    $reseller = live3aReseller(933325);
    $member = User::factory()->create();
    $first = live3aPlan($root, 'batch-first', discount: 35);
    $second = live3aPlan($root, 'batch-second', discount: 35);
    $third = live3aPlan($root, 'batch-third', discount: 17);
    $builder = live3aPlan($root, 'batch-builder', 'builder', 'reseller', 10);

    $presets = app(ListQuotedPresets::class);
    $builders = app(ListResellerBuilders::class);
    $calculator = app(CalculatePlanQuote::class);

    $countReads = static function (Closure $operation): array {
        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $result = $operation();

            return [$result, count(array_filter(
                DB::getQueryLog(),
                static fn (array $query): bool => str_contains($query['query'], 'sales_plan_prices'),
            ))];
        } finally {
            DB::disableQueryLog();
        }
    };

    [$offers, $reads] = $countReads(static fn () => $presets->handle($reseller->id));
    expect($reads)->toBe(1)
        ->and(array_map(static fn ($offer): int => $offer->plan->id, $offers))->toBe([$first, $second, $third]);
    foreach ($offers as $offer) {
        expect($offer->quote)->toEqual($calculator->handle($reseller->id, $offer->plan->id, 30, 30));
    }

    [$availableBuilders, $reads] = $countReads(static fn () => $builders->handle($reseller->id));
    expect($reads)->toBe(1)
        ->and($availableBuilders)->toEqual([$builders->find($reseller->id, $builder)]);

    for ($i = 1; $i <= 3; $i++) {
        live3aPlan($root, 'batch-extra-preset-'.$i);
        live3aPlan($root, 'batch-extra-builder-'.$i, 'builder', 'reseller');
    }

    [$offers, $reads] = $countReads(static fn () => $presets->handle($reseller->id));
    expect($reads)->toBe(1)->and($offers)->toHaveCount(6);
    [$availableBuilders, $reads] = $countReads(static fn () => $builders->handle($reseller->id));
    expect($reads)->toBe(1)->and($availableBuilders)->toHaveCount(4);

    $this->actingAs($reseller)->withSession(['denagate_live.user_id' => $reseller->id]);
    $page = Livewire::test(Dashboard::class);
    [, $reads] = $countReads(static fn () => $page->call('showSection', 'shop'));
    expect($reads)->toBe(2);

    $public = $presets->handle($member->id);
    expect($public)->toHaveCount(6);
    foreach ($public as $offer) {
        expect($offer->quote->discountPercent)->toBe(0);
    }
    expect(fn () => $builders->handle($member->id))->toThrow(AuthorizationException::class);

    live3aAssertNoCommerceWrites();
});

it('filters unavailable or invalid batch tariffs and rechecks authorization without a cached catalog', function (): void {
    $root = live3aRoot();
    $reseller = live3aReseller(933326);
    $preset = live3aPlan($root, 'batch-draft');
    $stale = live3aPlan($root, 'batch-stale');
    $private = live3aPlan($root, 'batch-private', audience: 'reseller');
    $floor = live3aPlan($root, 'batch-floor', 'builder', 'reseller');
    $presets = app(ListQuotedPresets::class);
    $builders = app(ListResellerBuilders::class);

    expect($presets->handle($reseller->id))->toHaveCount(3)
        ->and($builders->handle($reseller->id))->toHaveCount(1);

    DB::table('sales_plan_prices')->where('plan_id', $preset)->update(['status' => 'draft']);
    DB::table('sales_plan_prices')->where('plan_id', $stale)->update(['configured_plan_revision' => 1]);
    DB::table('sales_plan_prices')->where('plan_id', $floor)->update(['minimum_total_rials' => 1_000_000]);

    expect($presets->handle($reseller->id))->toEqual([$presets->find($reseller->id, $private)])
        ->and($builders->handle($reseller->id))->toBe([]);

    $reseller->syncRoles(['member']);
    expect($presets->handle($reseller->id))->toBe([])
        ->and(fn () => $builders->handle($reseller->id))->toThrow(AuthorizationException::class);

    $reseller->forceFill(['is_active' => false])->save();
    expect(fn () => $presets->handle($reseller->id))->toThrow(AuthorizationException::class)
        ->and(fn () => $builders->handle($reseller->id))->toThrow(AuthorizationException::class);

    live3aAssertNoCommerceWrites();
});
