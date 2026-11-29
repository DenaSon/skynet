<?php

declare(strict_types=1);

use App\Interfaces\Web\Live\Dashboard;
use App\Modules\Identity\Infrastructure\Models\TelegramAccount;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Support\Network\ReadIranNetworkSummary;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Attributes\Json;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->withoutVite();
    $this->travelTo(Carbon::parse('2026-11-15 10:00:00 UTC'));
    config()->set('denagate_live.enabled', true);
    config()->set('services.cloudflare_radar.token', 'safe-radar-test-token');
    config()->set('cache.default', 'array');
    Cache::flush();
    Role::findOrCreate('reseller', 'web');
    Role::findOrCreate('member', 'web');
    Http::preventStrayRequests();
});

/** @return array<string,mixed> */
function radarLiveTraffic(string $status): array
{
    return ['success' => true, 'result' => ['trafficAnomalies' => $status === 'NONE' ? [] : [[
        'status' => $status,
        'startDate' => '2026-11-15T08:00:00Z',
        'endDate' => '2026-11-15T09:00:00Z',
    ]]]];
}

/** @return array<string,mixed> */
function radarLiveSeries(string $lastUpdated = '2026-11-15T09:00:00Z'): array
{
    return ['success' => true, 'result' => [
        'meta' => ['lastUpdated' => $lastUpdated, 'normalization' => 'MIN0_MAX'],
        'serie_0' => [
            'timestamps' => ['2026-11-15T09:00:00Z'],
            'values' => ['73'],
        ],
    ]];
}

/** @return array<string,mixed> */
function radarLiveOutages(bool $withOutage = false): array
{
    return ['success' => true, 'result' => ['annotations' => $withOutage ? [[
        'eventType' => 'OUTAGE',
        'asns' => [44244],
        'startDate' => '2026-11-15T07:00:00Z',
        'endDate' => '2026-11-15T09:00:00Z',
    ]] : []]];
}

function radarLiveOwner(): User
{
    $owner = User::factory()->create();
    $owner->assignRole('reseller');
    TelegramAccount::query()->create(['user_id' => $owner->id, 'telegram_user_id' => 879999]);

    return $owner;
}

it('returns the Radar summary as a non-rendering JSON action after the report section is opened', function (): void {
    $this->actingAs(radarLiveOwner());
    Http::fake(function (Request $request) {
        $url = $request->url();
        if (str_contains($url, '/annotations/outages')) {
            return Http::response(radarLiveOutages());
        }
        if (str_contains($url, '/netflows/timeseries')) {
            return Http::response(radarLiveSeries());
        }
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $status = match ((string) ($query['asn'] ?? 'IR')) {
            '197207' => 'UNVERIFIED',
            '57218' => 'TP',
            default => 'NONE',
        };

        return Http::response(radarLiveTraffic($status));
    });

    $initialJournalCount = DB::table('billing_journals')->count();
    $component = Livewire::test(Dashboard::class)
        ->assertDontSee('وضعیت اینترنت ایران')
        ->call('showSection', 'reports')
        ->assertSee('مجموع خرید و تمدید از دناگیت')
        ->assertSee('وضعیت اینترنت ایران')
        ->assertSee('x-intersect.once')
        ->assertSee('$wire.getNetworkStatus()')
        ->assertSee('گزارش فروش');
    expect($component->html())->toMatch('/<button\\b(?=[^>]*x-show="failed")(?=[^>]*type="button")(?=[^>]*x-on:click="load\\(\\)")/s');

    $component
        ->assertSee('خریدهای جدید');
    Http::assertNothingSent();

    $expected = [
        'country' => [
            'code' => 'healthy',
            'label' => 'سالم',
            'detail' => 'در داده‌های به‌روز بررسی‌شده، نشانه‌ای از اختلال ثبت نشده است.',
        ],
        'operators' => [
            [
                'name' => 'همراه اول',
                'code' => 'suspected',
                'label' => 'احتمال اختلال',
                'detail' => 'نشانه‌ای از اختلال احتمالی در ۲۴ ساعت اخیر دیده شده است.',
            ],
            [
                'name' => 'ایرانسل',
                'code' => 'healthy',
                'label' => 'سالم',
                'detail' => 'در داده‌های به‌روز بررسی‌شده، نشانه‌ای از اختلال ثبت نشده است.',
            ],
            [
                'name' => 'رایتل',
                'code' => 'confirmed',
                'label' => 'اختلال شبکه',
                'detail' => 'در ۲۴ ساعت اخیر، گزارش اختلال در داده‌های پایش ثبت شده است.',
            ],
        ],
        'checkedAt' => '۱۳:۳۰',
    ];

    expect((new ReflectionMethod(Dashboard::class, 'getNetworkStatus'))->getAttributes(Json::class))->toHaveCount(1);
    expect($component->instance()->getNetworkStatus())->toBe($expected);

    $component->call('getNetworkStatus')
        ->assertRenderSkipped()
        ->assertSee('گزارش فروش')
        ->assertSee('وضعیت اینترنت ایران')
        ->assertDontSee('Cloudflare Radar')
        ->assertDontSee('AS197207')
        ->assertDontSee('MIN0_MAX')
        ->assertDontSee('safe-radar-test-token')
        ->call('selectReportDays', 7)
        ->assertSet('reportDays', 7)
        ->assertSee('گزارش فروش');

    expect($component->instance()->getNetworkStatus())->toBe($expected);
    Http::assertSentCount(9);
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/traffic_anomalies')
        && str_contains($request->url(), 'asn=197207')
        && str_contains($request->url(), 'dateRange=1d'));
    expect(DB::table('billing_journals')->count())->toBe($initialJournalCount);
});

it('keeps incomplete provider failures neutral without breaking the sales report JSON response', function (): void {
    $this->actingAs(radarLiveOwner());
    Http::fake(function (Request $request) {
        if (str_contains($request->url(), '/annotations/outages')
            || str_contains($request->url(), 'asn=197207')) {
            return Http::response(['success' => false], 503);
        }

        return Http::response(str_contains($request->url(), '/netflows/timeseries')
            ? radarLiveSeries()
            : radarLiveTraffic('NONE'));
    });

    $expectedUnknown = [
        'code' => 'unknown',
        'label' => 'اطلاعات کافی نیست',
        'detail' => 'اطلاعات کافی برای ارزیابی وضعیت در دسترس نیست.',
    ];
    $expected = [
        'country' => $expectedUnknown,
        'operators' => [
            ['name' => 'همراه اول', ...$expectedUnknown],
            ['name' => 'ایرانسل', ...$expectedUnknown],
            ['name' => 'رایتل', ...$expectedUnknown],
        ],
        'checkedAt' => '۱۳:۳۰',
    ];

    $component = Livewire::test(Dashboard::class)
        ->call('showSection', 'reports')
        ->assertSee('گزارش فروش');

    expect($component->instance()->getNetworkStatus())->toBe($expected);

    Http::assertSentCount(9);
});

it('uses actual recent outage data for ISP status and ignores old or malformed anomaly timestamps', function (): void {
    Http::fake(function (Request $request) {
        if (str_contains($request->url(), '/annotations/outages')) {
            return Http::response(radarLiveOutages(true));
        }
        if (str_contains($request->url(), '/netflows/timeseries')) {
            return Http::response(radarLiveSeries());
        }
        if (str_contains($request->url(), 'asn=197207')) {
            return Http::response(['success' => true, 'result' => ['trafficAnomalies' => [[
                'status' => 'VERIFIED',
                'startDate' => '2026-11-11T00:00:00Z',
                'endDate' => '2026-11-12T00:00:00Z',
            ]]]]);
        }
        if (str_contains($request->url(), 'asn=57218')) {
            return Http::response(['success' => true, 'result' => ['trafficAnomalies' => [[
                'status' => 'VERIFIED',
                'startDate' => 'not-a-timestamp',
            ]]]]);
        }

        return Http::response(radarLiveTraffic('NONE'));
    });

    $snapshot = app(ReadIranNetworkSummary::class)->handle();
    expect($snapshot['country']['code'])->toBe('confirmed')
        ->and($snapshot['operators'][0]['code'])->toBe('healthy')
        ->and($snapshot['operators'][1]['code'])->toBe('confirmed')
        ->and($snapshot['operators'][2]['code'])->toBe('unknown');
});

it('denies a non-reseller even if the JSON network action is invoked directly', function (): void {
    $owner = radarLiveOwner();
    $this->actingAs($owner);
    Http::fake();

    $session = Livewire::test(Dashboard::class)->call('showSection', 'reports');
    $owner->syncRoles(['member']);

    expect(fn () => $session->instance()->getNetworkStatus())
        ->toThrow(AuthorizationException::class);

    Http::assertNothingSent();
});

it('allows the Radar JSON action only while the report section is active', function (): void {
    $this->actingAs(radarLiveOwner());
    Http::fake();

    $component = Livewire::test(Dashboard::class);

    expect(fn () => $component->instance()->getNetworkStatus())
        ->toThrow(HttpException::class);

    $component->call('showSection', 'reports')
        ->assertSee('وضعیت اینترنت ایران')
        ->call('showSection', 'services')
        ->assertDontSee('وضعیت اینترنت ایران');

    Http::assertNothingSent();
});

it('never paints a green status when Cloudflare traffic timestamps are stale or malformed', function (): void {
    Http::fake(function (Request $request) {
        if (str_contains($request->url(), '/annotations/outages')) {
            return Http::response(radarLiveOutages());
        }
        if (str_contains($request->url(), '/netflows/timeseries')) {
            return Http::response(radarLiveSeries('2026-11-14T01:00:00Z'));
        }

        return Http::response(radarLiveTraffic('NONE'));
    });

    $snapshot = app(ReadIranNetworkSummary::class)->handle();
    expect($snapshot['country']['code'])->toBe('unknown')
        ->and($snapshot['operators'][0]['code'])->toBe('unknown')
        ->and($snapshot['operators'][1]['code'])->toBe('unknown')
        ->and($snapshot['operators'][2]['code'])->toBe('unknown');
});

it('keeps suspect anomalies orange even when the traffic freshness signal is unavailable', function (): void {
    Http::fake(function (Request $request) {
        if (str_contains($request->url(), '/annotations/outages')) {
            return Http::response(radarLiveOutages());
        }
        if (str_contains($request->url(), '/netflows/timeseries')) {
            return Http::response(['success' => false], 503);
        }

        return Http::response(radarLiveTraffic('UNVERIFIED'));
    });

    $snapshot = app(ReadIranNetworkSummary::class)->handle();
    expect($snapshot['operators'][0]['code'])->toBe('suspected')
        ->and($snapshot['country']['code'])->toBe('suspected');
});
