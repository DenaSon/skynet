<?php

declare(strict_types=1);

use App\Interfaces\Telegram\Notifications\DispatchTelegramNotification;
use App\Interfaces\Telegram\Notifications\TelegramNotificationSender;
use App\Modules\Filtering\Application\FilteringFoundation;
use App\Modules\Filtering\Application\FilteringGroupDestination;
use App\Modules\Filtering\Application\FilteringIncidentAlerts;
use App\Modules\Filtering\Application\FilteringIncidentNotice;
use App\Modules\Filtering\Application\MonitorNodeFiltering;
use App\Modules\Filtering\Application\ScanRegionalFiltering;
use App\Modules\Identity\Infrastructure\Models\TelegramAccount;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Provisioning\Infrastructure\Remnawave\RemnawaveApiClientFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schedule;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

const FLT02_NODE = '550e8400-e29b-41d4-a716-446655440020';
const FLT02_OTHER = '550e8400-e29b-41d4-a716-446655440021';

beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-11-07 12:00:00 UTC'));
    config()->set('filtering.node_monitor_enabled', true);
    config()->set('filtering.node_alerts_enabled', false);
    config()->set('telegram_notifications.enabled', false);
    config()->set('services.remnawave.url', 'https://flt02.test');
    config()->set('services.remnawave.token', 'flt02-test-token');
    config()->set('nutgram.token', '12345:admin_test');
    Http::preventStrayRequests();
    $GLOBALS['flt02_nodes'] = [];
    $GLOBALS['flt02_provider_error'] = false;
    $GLOBALS['flt02_telegram_forbidden'] = false;
    $GLOBALS['flt02_telegram_status'] = 200;
    Http::fake(static function (Request $request) {
        if ($request->url() === 'https://flt02.test/api/nodes') {
            return $GLOBALS['flt02_provider_error']
                ? Http::response(['error' => true], 503)
                : Http::response(['response' => $GLOBALS['flt02_nodes']]);
        }
        if (str_starts_with($request->url(), 'https://api.telegram.org/')) {
            if ($GLOBALS['flt02_telegram_forbidden']) {
                return Http::response(['ok' => false], 403);
            }
            if ($GLOBALS['flt02_telegram_status'] === 429) {
                return Http::response(['ok' => false, 'parameters' => ['retry_after' => 37]], 429);
            }
            if ($GLOBALS['flt02_telegram_status'] !== 200) {
                return Http::response(['ok' => false], $GLOBALS['flt02_telegram_status']);
            }

            return Http::response(['ok' => true, 'result' => ['message_id' => 42]]);
        }

        return Http::response([], 503);
    });
    Queue::fake();
});

/** @return array<string, mixed> */
function flt02Node(
    ?int $online, ?int $rx, ?int $tx,
    string $uuid = FLT02_NODE, bool $disabled = false, bool $connected = true,
): array {
    $interface = [];
    if ($rx !== null) {
        $interface['rxBytesPerSec'] = $rx;
    }
    if ($tx !== null) {
        $interface['txBytesPerSec'] = $tx;
    }

    return [
        'uuid' => $uuid, 'name' => 'Node 02', 'isConnected' => $connected, 'isDisabled' => $disabled,
        'usersOnline' => $online, 'system' => ['stats' => ['interface' => $interface]],
    ];
}

/** @param list<array<string,mixed>> $nodes */
function flt02Feed(array $nodes): void
{
    $GLOBALS['flt02_nodes'] = $nodes;
    $GLOBALS['flt02_provider_error'] = false;
}

function flt02Step(?int $online, ?int $rx, ?int $tx, int $minutes = 2): void
{
    if ($minutes > 0) {
        Carbon::setTestNow(now()->addMinutes($minutes));
    }
    flt02Feed([flt02Node($online, $rx, $tx)]);
    app(MonitorNodeFiltering::class)->scan();
}

/** Open an actionable online-and-traffic incident against a 20-user / 1 MB/s baseline. */
function flt02OpenCombinedDrop(): int
{
    for ($i = 0; $i < 7; $i++) {
        flt02Step(20, 1000000, 1000000, $i === 0 ? 0 : 2);
    }
    flt02Step(10, 300000, 300000);
    flt02Step(10, 300000, 300000);

    $state = app(FilteringFoundation::class)->read(FLT02_NODE);
    expect($state['state'])->toBe('suspicious')
        ->and($state['affected_modules']['node']['causes'])->toBe(['online_drop', 'traffic_drop']);

    return (int) $state['incident_id'];
}

function flt02EnableRootNotifications(): void
{
    config()->set('filtering.notification_group_chat_id', '-1001234567890');
    config()->set('filtering.node_alerts_enabled', true);
    config()->set('telegram_notifications.enabled', true);
    config()->set('super_admin.telegram_ids', ['9980021', '9980022']);
    Role::findOrCreate('super-admin', 'web');

    $root = User::factory()->create();
    $root->syncRoles(['super-admin']);
    TelegramAccount::query()->create(['user_id' => $root->id, 'telegram_user_id' => 9980021]);
}

it('preserves low-activity incidents and sends early online-zero openings even at night', function (): void {
    flt02EnableRootNotifications();

    for ($cycle = 0; $cycle < 9; $cycle++) {
        flt02Step(1, null, null, $cycle === 0 ? 0 : 2);
        flt02Step(0, null, null);
        flt02Step(0, null, null);
        expect(app(FilteringFoundation::class)->read(FLT02_NODE)['state'])->toBe('disrupted');
        for ($i = 0; $i < 6; $i++) {
            flt02Step(1, null, null);
        }
        expect(app(FilteringFoundation::class)->read(FLT02_NODE)['incident_id'])->toBeNull();
    }

    expect(DB::table('filtering_incidents')->count())->toBe(9)
        ->and(DB::table('filtering_checks')->where('module', 'node')->count())->toBe(81)
        ->and(DB::table('telegram_notification_deliveries')->where('event_type', 'FilteringOpened')->count())->toBe(9);
});

it('sends a warning after a low-user zero regardless of a brief earlier spike in a low-activity window', function (): void {
    flt02EnableRootNotifications();
    flt02Step(1, null, null, 0);
    flt02Step(3, null, null);
    flt02Step(1, null, null);
    flt02Step(0, null, null);
    flt02Step(0, null, null);

    expect(DB::table('filtering_incidents')->count())->toBe(1)
        ->and(DB::table('telegram_notification_deliveries')->where('event_type', 'FilteringOpened')->count())->toBe(1);
});

it('does not duplicate an online warning when traffic evidence joins when an unrelated regional incident has notifications disabled', function (): void {
    flt02EnableRootNotifications();
    config()->set('filtering.regional_monitor_enabled', true);
    config()->set('filtering.regional_alerts_enabled', false);

    app(FilteringFoundation::class)->record(
        FLT02_NODE, 'regional', 'suspicious', now()->subMinutes(2)->startOfMinute(),
        ['causes' => ['regional_possible']],
    );
    flt02Step(1, 100, 100, 0);
    flt02Step(0, 100, 100);
    flt02Step(0, 100, 100);

    expect(DB::table('filtering_incidents')->count())->toBe(1)
        ->and(DB::table('telegram_notification_deliveries')->where('event_type', 'FilteringOpened')->count())->toBe(1);

    flt02Step(0, 0, 0);
    flt02Step(0, 0, 0);
    $opening = DB::table('telegram_notification_deliveries')->where('event_type', 'FilteringOpened')->first();
    expect($opening)->not->toBeNull()
        ->and(DB::table('telegram_notification_deliveries')->count())->toBe(1);
    expect(app(FilteringIncidentNotice::class)->messageFor($opening))
        ->toContain('کاربران آنلاین صفر')
        ->not->toContain('ترافیک صفر', 'دسترسی نامطمئن از ایران');
});

it('uses the Node signal time when an older regional incident predates strong online activity', function (): void {
    flt02EnableRootNotifications();
    config()->set('filtering.regional_monitor_enabled', true);
    config()->set('filtering.regional_alerts_enabled', false);

    $now = now();
    $this->travelTo($now->copy()->subHours(2));
    app(FilteringFoundation::class)->record(
        FLT02_NODE, 'regional', 'suspicious', now()->startOfMinute(),
        ['causes' => ['regional_possible']],
    );
    $this->travelTo($now);
    flt02Step(3, 100, 100, 0);
    flt02Step(4, 100, 100);
    flt02Step(0, 100, 100);
    flt02Step(0, 100, 100);

    expect(DB::table('filtering_incidents')->count())->toBe(1)
        ->and(DB::table('filtering_incidents')->value('opened_at'))
        ->toBe($now->copy()->subHours(2)->toDateTimeString())
        ->and(DB::table('telegram_notification_deliveries')
            ->where('event_type', 'FilteringOpened')->count())->toBe(1);

    $notice = app(FilteringIncidentNotice::class)->messageFor(
        DB::table('telegram_notification_deliveries')->first(),
    );
    expect($notice)->toContain('کاربران آنلاین صفر')
        ->not->toContain('دسترسی نامطمئن از ایران');
});

it('retains independent traffic-zero alerts on low-user nodes', function (): void {
    flt02EnableRootNotifications();
    flt02Step(1, 100, 100, 0);
    flt02Step(1, 0, 0);
    flt02Step(1, 0, 0);

    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['affected_modules']['node']['causes'])
        ->toBe(['traffic_zero'])
        ->and(DB::table('telegram_notification_deliveries')->where('event_type', 'FilteringOpened')->count())
        ->toBe(1);
});

it('keeps one group opening when traffic-zero joins an already notified online-zero incident', function (): void {
    flt02EnableRootNotifications();
    flt02Step(1, 100, 100, 0);
    flt02Step(0, 100, 100);
    flt02Step(0, 100, 100);

    expect(DB::table('filtering_incidents')->count())->toBe(1)
        ->and(DB::table('telegram_notification_deliveries')->where('event_type', 'FilteringOpened')->count())->toBe(1);

    flt02Step(0, 0, 0);
    flt02Step(0, 0, 0);

    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['affected_modules']['node']['causes'])
        ->toBe(['online_zero', 'traffic_zero'])
        ->and(DB::table('filtering_incidents')->count())->toBe(1)
        ->and(DB::table('telegram_notification_deliveries')->where('event_type', 'FilteringOpened')->count())
        ->toBe(1);
});

it('throttles repeated online-only openings for thirty minutes without suppressing new incidents', function (): void {
    flt02EnableRootNotifications();
    flt02Step(3, 10, 10, 0);
    flt02Step(4, 10, 10);
    flt02Step(0, 10, 10);
    flt02Step(0, 10, 10);
    expect(DB::table('telegram_notification_deliveries')->where('event_type', 'FilteringOpened')->count())
        ->toBe(1);

    $opening = DB::table('telegram_notification_deliveries')->where('event_type', 'FilteringOpened')->first();
    app(DispatchTelegramNotification::class, ['deliveryId' => (int) $opening->id])
        ->handle(app(TelegramNotificationSender::class));
    expect(DB::table('telegram_notification_deliveries')->where('id', $opening->id)->value('state'))
        ->toBe('sent');

    for ($i = 0; $i < 6; $i++) {
        flt02Step(4, 10, 10);
    }
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['incident_id'])->toBeNull();

    flt02Step(0, 10, 10);
    flt02Step(0, 10, 10);
    expect(DB::table('filtering_incidents')->count())->toBe(2)
        ->and(DB::table('telegram_notification_deliveries')->where('event_type', 'FilteringOpened')->count())
        ->toBe(1);

    for ($i = 0; $i < 6; $i++) {
        flt02Step(4, 10, 10);
    }
    $this->travel(20)->minutes();
    flt02Step(4, 10, 10, 0);
    flt02Step(4, 10, 10);
    flt02Step(0, 10, 10);
    flt02Step(0, 10, 10);
    expect(DB::table('filtering_incidents')->count())->toBe(3)
        ->and(DB::table('telegram_notification_deliveries')->where('event_type', 'FilteringOpened')->count())
        ->toBe(2);
});

it('does not hide a new opening after an older notification was only queued', function (): void {
    flt02EnableRootNotifications();
    flt02Step(3, 10, 10, 0);
    flt02Step(4, 10, 10);
    flt02Step(0, 10, 10);
    flt02Step(0, 10, 10);
    expect(DB::table('telegram_notification_deliveries')->where('event_type', 'FilteringOpened')
        ->where('state', 'pending')->count())->toBe(1);

    for ($i = 0; $i < 6; $i++) {
        flt02Step(4, 10, 10);
    }
    flt02Step(0, 10, 10);
    flt02Step(0, 10, 10);

    expect(DB::table('filtering_incidents')->count())->toBe(2)
        ->and(DB::table('telegram_notification_deliveries')->where('event_type', 'FilteringOpened')->count())
        ->toBe(2);
});

it('resets rapid zero recovery after unavailable observations and stale gaps', function (): void {
    flt02Step(3, 10, 10, 0);
    flt02Step(0, 10, 10);
    flt02Step(0, 10, 10);
    flt02Step(3, 10, 10);
    flt02Step(null, null, null);
    flt02Step(3, 10, 10);
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['state'])->toBe('disrupted');
    flt02Step(3, 10, 10, 4);
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['state'])->toBe('disrupted');
    flt02Step(3, 10, 10);
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['incident_id'])->toBeNull();
});

it('is OFF by default in deployment settings and registers two-minute scheduler with overlap lock', function (): void {
    $defaults = require base_path('config/filtering.php');
    expect($defaults['node_monitor_enabled'])->toBeFalse()
        ->and($defaults['node_alerts_enabled'])->toBeFalse();
    config()->set('filtering.node_monitor_enabled', false);
    flt02Feed([flt02Node(0, 0, 0)]);
    expect(app(MonitorNodeFiltering::class)->scan())->toBe(0);
    Http::assertNothingSent();

    Artisan::call('list', ['--raw' => true]);
    expect(Artisan::output())->toContain('filtering:nodes:scan');
    $event = collect(Schedule::events())->first(
        static fn ($event): bool => str_contains((string) $event->command, 'filtering:nodes:scan'),
    );
    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('*/2 * * * *')
        ->and($event->withoutOverlapping)->toBeTrue();
});

it('caches sanitized Remnawave names from the existing node GET without a second provider request', function (): void {
    config()->set('cache.default', 'array');
    Cache::flush();

    $named = flt02Node(3, 400, 200);
    $named['name'] = 'Amsterdam <NL>';
    $untrusted = flt02Node(2, 100, 50, uuid: FLT02_OTHER);
    $untrusted['name'] = "Invalid\nName";
    flt02Feed([$named, $untrusted]);

    expect(app(MonitorNodeFiltering::class)->scan())->toBe(2);
    $names = Cache::get(FilteringFoundation::NODE_NAME_CACHE_KEY);
    expect($names)->toBe([FLT02_NODE => 'Amsterdam <NL>']);
    Http::assertSentCount(1);
});

it('opens on two consecutive online zero samples with positive baseline even when traffic stays positive', function (): void {
    flt02Step(2, 100, 200, 0);
    flt02Step(0, 130, 140);
    expect(DB::table('filtering_incidents')->count())->toBe(0);

    flt02Step(0, 120, 110);
    $state = app(FilteringFoundation::class)->read(FLT02_NODE);
    expect($state['state'])->toBe('disrupted')
        ->and($state['affected_modules']['node']['causes'])->toBe(['online_zero'])
        ->and(DB::table('filtering_incidents')->count())->toBe(1);

    // A repeat call in the same minute cannot count as another valid sample.
    app(MonitorNodeFiltering::class)->scan();
    expect(DB::table('filtering_checks')->count())->toBe(3)
        ->and(DB::table('filtering_incidents')->count())->toBe(1);

    flt02Step(2, 100, 300);
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['state'])->toBe('disrupted');
    app(MonitorNodeFiltering::class)->scan();
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['state'])->toBe('disrupted');
    flt02Step(1, 110, 100);
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['incident_id'])->toBeNull()
        ->and(DB::table('filtering_incidents')->where('state', 'resolved')->count())->toBe(1);
});

it('opens on two consecutive zero traffic snapshots even while online is positive', function (): void {
    flt02Step(5, 100, 50, 0);
    flt02Step(4, 0, 0);
    flt02Step(3, 0, 0);
    $state = app(FilteringFoundation::class)->read(FLT02_NODE);
    expect($state['state'])->toBe('disrupted')
        ->and($state['affected_modules']['node']['causes'])->toBe(['traffic_zero']);

    flt02Step(2, 5, 0);
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['state'])->toBe('disrupted');
    flt02Step(2, 0, 3);
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['incident_id'])->toBeNull();
});

it('requires both affected signals to recover and never uses unknown as recovery', function (): void {
    flt02Step(4, 90, 30, 0);
    flt02Step(0, 0, 0);
    flt02Step(0, 0, 0);
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['affected_modules']['node']['causes'])
        ->toBe(['online_zero', 'traffic_zero']);
    flt02Step(null, null, null);
    flt02Step(2, 0, 0);
    flt02Step(1, 0, 0);
    for ($i = 0; $i < 4; $i++) {
        flt02Step(1, 0, 0);
    }
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['affected_modules']['node']['causes'])
        ->toBe(['traffic_zero']);
    for ($i = 0; $i < 6; $i++) {
        flt02Step(3, 50, 1);
    }
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['incident_id'])->toBeNull();
});

it('recovers a confirmed online signal even when unrelated traffic counters remain unknown', function (): void {
    flt02Step(2, null, null, 0);
    flt02Step(0, null, null);
    flt02Step(0, null, null);
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['affected_modules']['node']['causes'])
        ->toBe(['online_zero']);

    flt02Step(3, null, null);
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['state'])->toBe('disrupted');
    flt02Step(2, null, null);
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['incident_id'])->toBeNull();
});

it('recovers a confirmed traffic signal even when the unrelated online count is unknown', function (): void {
    flt02Step(null, 20, 10, 0);
    flt02Step(null, 0, 0);
    flt02Step(null, 0, 0);
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['affected_modules']['node']['causes'])
        ->toBe(['traffic_zero']);

    flt02Step(null, 30, 0);
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['state'])->toBe('disrupted');
    flt02Step(null, 30, 1);
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['incident_id'])->toBeNull();
});

it('breaks zero streak on failed provider read, stale interval and disabled node', function (): void {
    flt02Step(1, 100, 30, 0);
    flt02Step(0, 100, 30);
    $this->travel(1)->minutes();
    $GLOBALS['flt02_provider_error'] = true;
    expect(app(MonitorNodeFiltering::class)->scan())->toBe(0);
    expect(DB::table('filtering_incidents')->count())->toBe(0);

    flt02Step(0, 100, 30);
    expect(DB::table('filtering_incidents')->count())->toBe(0);
    flt02Step(0, 100, 30);
    expect(DB::table('filtering_incidents')->count())->toBe(1);

    flt02Feed([flt02Node(0, 0, 0, disabled: true)]);
    $this->travel(1)->minutes();
    expect(app(MonitorNodeFiltering::class)->scan())->toBe(0);
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['state'])->toBe('disrupted');
});

it('keeps never-active nodes and unknown rates from raising traffic-zero alerts', function (): void {
    flt02Step(0, 0, 0, 0);
    flt02Step(0, 0, 0);
    flt02Step(0, 0, 0);
    expect(DB::table('filtering_incidents')->count())->toBe(0);

    flt02Step(3, null, null);
    flt02Step(3, null, null);
    flt02Step(3, null, null);
    expect(DB::table('filtering_incidents')->count())->toBe(0);
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['latest']['node']['outcome'])->toBe('healthy');

    // No baseline inside the 30 minute window, even after consecutive zeros.
    $this->travel(31)->minutes();
    flt02Step(0, 0, 0, 0);
    flt02Step(0, 0, 0);
    expect(DB::table('filtering_incidents')->count())->toBe(0);
});

it('shows positive online activity as healthy with missing rates but retains independent zero-traffic alert', function (): void {
    flt02Step(5, null, null, 0);
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['latest']['node']['outcome'])->toBe('healthy');
    flt02Step(4, null, 0);
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['latest']['node']['outcome'])->toBe('healthy');
    flt02Step(3, 0, 0);
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['incident_id'])->toBeNull();
    flt02Step(2, 0, 0);
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['affected_modules']['node']['causes'])
        ->toBe(['traffic_zero']);
});

it('requires valid consecutive two-minute observations and resets after a four-minute gap', function (): void {
    flt02Step(5, 50, 50, 0);
    flt02Step(0, 50, 50);
    flt02Step(0, 50, 50, 4);
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['incident_id'])->toBeNull();
    flt02Step(0, 50, 50);
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['affected_modules']['node']['causes'])
        ->toBe(['online_zero']);
});

it('does not turn provider failures or disappeared Nodes into false recovery', function (): void {
    flt02Step(2, 10, 10, 0);
    flt02Step(0, 10, 10);
    flt02Step(0, 10, 10);
    $old = app(FilteringFoundation::class)->read(FLT02_NODE)['incident_id'];

    $this->travel(1)->minutes();
    flt02Feed([flt02Node(4, 40, 40, uuid: FLT02_OTHER)]);
    app(MonitorNodeFiltering::class)->scan();
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['incident_id'])->toBe($old);

    // Restarting the monitor instance cannot erase DB-owned active state.
    $fresh = new MonitorNodeFiltering(
        app(RemnawaveApiClientFactory::class),
        app(FilteringFoundation::class),
        app(FilteringIncidentAlerts::class),
        app(ScanRegionalFiltering::class),
    );
    flt02Feed([flt02Node(2, 10, 10)]);
    $this->travel(1)->minutes();
    $fresh->scan();
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['incident_id'])->toBe($old);
});

it('sends exactly one group notice per incident and protects recovery after root revocation', function (): void {
    config()->set('filtering.notification_group_chat_id', '-1001234567890');
    config()->set('filtering.node_alerts_enabled', true);
    config()->set('telegram_notifications.enabled', true);
    config()->set('super_admin.telegram_ids', ['9980021', '9980022']);
    Role::findOrCreate('super-admin', 'web');

    $root = User::factory()->create();
    $root->syncRoles(['super-admin']);
    TelegramAccount::query()->create(['user_id' => $root->id, 'telegram_user_id' => 9980021]);
    $otherRoot = User::factory()->create();
    $otherRoot->syncRoles(['super-admin']);
    TelegramAccount::query()->create(['user_id' => $otherRoot->id, 'telegram_user_id' => 9980022]);

    flt02Step(3, 10, 10, 0);
    flt02Step(4, 10, 10);
    flt02Step(0, 100, 100);
    flt02Step(0, 100, 100);

    $opened = DB::table('telegram_notification_deliveries')->where('event_type', 'FilteringOpened')->first();
    expect($opened)->not->toBeNull()
        ->and($opened->bot_key)->toBe('admin')
        ->and($opened->event_key)->toBe('flt:1:open:group:-1001234567890')
        ->and((int) $opened->recipient_user_id)->toBe($root->id)
        ->and(DB::table('telegram_notification_deliveries')->count())->toBe(1);

    $notice = app(FilteringIncidentNotice::class)->messageFor($opened);
    expect($notice)->toContain('⚠️ نیازمند بررسی —', 'نشانه: کاربران آنلاین صفر', '🕒', '(تهران)')
        ->not->toContain('شناسه:', 'UTC', 'گفتگوی خصوصی', 'اثبات', 'token', 'password');
    expect($notice)->toContain('👥 کاربران آنلاین: 0 نفر');
    expect(substr_count($notice, "\n"))->toBe(3);

    app(DispatchTelegramNotification::class, ['deliveryId' => (int) $opened->id])
        ->handle(app(TelegramNotificationSender::class));
    expect(DB::table('telegram_notification_deliveries')->where('id', $opened->id)->value('state'))->toBe('sent');
    Http::assertSent(static fn (Request $request): bool => $request->method() === 'POST'
        && str_contains($request->url(), '/bot12345:admin_test/sendMessage')
        && (string) $request->data()['chat_id'] === '-1001234567890'
        && ! array_key_exists('message_thread_id', $request->data()));
    Http::assertNotSent(static fn (Request $request): bool => str_contains($request->url(), '/sendMessage')
        && (string) $request->data()['chat_id'] === '9980021');

    $escalation = (object) [
        'event_type' => 'FilteringEscalated',
        'event_key' => 'flt:1:escalate:group:-1001234567890',
        'bot_key' => 'admin',
    ];
    $escalationNotice = app(FilteringIncidentNotice::class)->messageFor($escalation);
    expect($escalationNotice)->toContain('🚨 اختلال ثبت‌شده —', 'نشانه: کاربران آنلاین صفر', '🕒')
        ->not->toContain('شناسه:', 'UTC', 'اثبات');
    expect($escalationNotice)->toContain('👥 کاربران آنلاین: 0 نفر');
    expect(substr_count($escalationNotice, "\n"))->toBe(3);

    flt02Step(0, 100, 100);
    expect(DB::table('telegram_notification_deliveries')->where('event_type', 'FilteringOpened')->count())->toBe(1);

    flt02Step(3, 100, 100);
    for ($i = 0; $i < 5; $i++) {
        flt02Step(4, 100, 100);
    }
    $recovered = DB::table('telegram_notification_deliveries')->where('event_type', 'FilteringRecovered')->first();
    expect($recovered)->not->toBeNull()
        ->and(DB::table('telegram_notification_deliveries')->count())->toBe(2);

    $recoveryNotice = app(FilteringIncidentNotice::class)->messageFor($recovered);
    expect($recoveryNotice)->toContain('✅ پایان هشدار اختلال —', '🕒', '(تهران)')
        ->not->toContain('نشانه:', 'شناسه:', 'UTC', 'اثبات', 'گفتگوی خصوصی');
    expect($recoveryNotice)->toContain('👥 کاربران آنلاین: 4 نفر');
    expect(substr_count($recoveryNotice, "\n"))->toBe(2);

    $root->forceFill(['is_active' => false])->save();
    app(DispatchTelegramNotification::class, ['deliveryId' => (int) $recovered->id])
        ->handle(app(TelegramNotificationSender::class));
    expect(DB::table('telegram_notification_deliveries')->where('id', $recovered->id)->value('state'))
        ->toBe('unavailable');
});

it('fails closed with missing or malformed group ID and never falls back to private chats', function (): void {
    config()->set('filtering.node_alerts_enabled', true);
    config()->set('telegram_notifications.enabled', true);
    config()->set('super_admin.telegram_ids', ['9980021', '9980022']);
    Role::findOrCreate('super-admin', 'web');
    $root = User::factory()->create();
    $root->syncRoles(['super-admin']);
    TelegramAccount::query()->create(['user_id' => $root->id, 'telegram_user_id' => 9980021]);

    foreach ([null, '', '9980021', '100', '-1abc', '-999999999999999999999999'] as $invalid) {
        config()->set('filtering.notification_group_chat_id', $invalid);
        expect(FilteringGroupDestination::chatId())->toBeNull();
    }
    flt02Step(3, 10, 10, 0);
    flt02Step(4, 10, 10);
    flt02Step(0, 100, 100);
    flt02Step(0, 100, 100);

    expect(DB::table('filtering_incidents')->count())->toBe(1)
        ->and(DB::table('telegram_notification_deliveries')->count())->toBe(0);
    Http::assertNotSent(static fn (Request $request): bool => str_contains($request->url(), '/sendMessage'));
});

it('rejects old private filtering outbox intents and group destination changes before transport', function (): void {
    config()->set('filtering.notification_group_chat_id', '-1001234567890');
    config()->set('filtering.node_alerts_enabled', true);
    config()->set('telegram_notifications.enabled', true);
    config()->set('super_admin.telegram_ids', ['9980021', '9980022']);
    Role::findOrCreate('super-admin', 'web');
    $root = User::factory()->create();
    $root->syncRoles(['super-admin']);
    TelegramAccount::query()->create(['user_id' => $root->id, 'telegram_user_id' => 9980021]);

    flt02Step(3, 10, 10, 0);
    flt02Step(4, 10, 10);
    flt02Step(0, 100, 100);
    flt02Step(0, 100, 100);

    $group = DB::table('telegram_notification_deliveries')->where('event_type', 'FilteringOpened')->first();
    $legacyId = DB::table('telegram_notification_deliveries')->insertGetId([
        'event_key' => 'flt:1:open:root:'.$root->id,
        'event_type' => 'FilteringOpened',
        'recipient_user_id' => $root->id,
        'bot_key' => 'admin',
        'state' => 'pending',
        'available_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    app(DispatchTelegramNotification::class, ['deliveryId' => (int) $legacyId])
        ->handle(app(TelegramNotificationSender::class));
    expect(DB::table('telegram_notification_deliveries')->where('id', $legacyId)->value('state'))
        ->toBe('unavailable');

    config()->set('filtering.notification_group_chat_id', '-1009988776655');
    app(DispatchTelegramNotification::class, ['deliveryId' => (int) $group->id])
        ->handle(app(TelegramNotificationSender::class));
    expect(DB::table('telegram_notification_deliveries')->where('id', $group->id)->value('state'))
        ->toBe('unavailable');
    Http::assertNotSent(static fn (Request $request): bool => str_contains($request->url(), '/sendMessage'));
});

it('delivers group recovery only after a successfully sent group opening', function (): void {
    config()->set('filtering.notification_group_chat_id', '-1001234567890');
    config()->set('filtering.node_alerts_enabled', true);
    config()->set('telegram_notifications.enabled', true);
    config()->set('super_admin.telegram_ids', ['9980021', '9980022']);
    Role::findOrCreate('super-admin', 'web');
    $root = User::factory()->create();
    $root->syncRoles(['super-admin']);
    TelegramAccount::query()->create(['user_id' => $root->id, 'telegram_user_id' => 9980021]);

    flt02Step(3, 10, 10, 0);
    flt02Step(4, 10, 10);
    flt02Step(0, 100, 100);
    flt02Step(0, 100, 100);
    $opening = DB::table('telegram_notification_deliveries')->where('event_type', 'FilteringOpened')->first();
    app(DispatchTelegramNotification::class, ['deliveryId' => (int) $opening->id])
        ->handle(app(TelegramNotificationSender::class));

    for ($i = 0; $i < 6; $i++) {
        flt02Step(2, 100, 100);
    }
    $recovery = DB::table('telegram_notification_deliveries')->where('event_type', 'FilteringRecovered')->first();
    expect($recovery)->not->toBeNull()
        ->and($recovery->event_key)->toBe('flt:1:recover:group:-1001234567890');
    app(DispatchTelegramNotification::class, ['deliveryId' => (int) $recovery->id])
        ->handle(app(TelegramNotificationSender::class));

    expect(DB::table('telegram_notification_deliveries')->where('state', 'sent')->count())->toBe(2);
    $posts = Http::recorded(static fn (Request $r): bool => str_contains($r->url(), '/sendMessage'));
    expect($posts)->toHaveCount(2);
    foreach ($posts as [$request]) {
        expect((string) $request->data()['chat_id'])->toBe('-1001234567890');
    }
});

it('never sends an already queued group notice if the ENV destination is removed', function (): void {
    config()->set('filtering.notification_group_chat_id', '-1001234567890');
    config()->set('filtering.node_alerts_enabled', true);
    config()->set('telegram_notifications.enabled', true);
    config()->set('super_admin.telegram_ids', ['9980021', '9980022']);
    Role::findOrCreate('super-admin', 'web');
    $root = User::factory()->create();
    $root->syncRoles(['super-admin']);
    TelegramAccount::query()->create(['user_id' => $root->id, 'telegram_user_id' => 9980021]);

    flt02Step(3, 10, 10, 0);
    flt02Step(4, 10, 10);
    flt02Step(0, 100, 100);
    flt02Step(0, 100, 100);
    $opening = DB::table('telegram_notification_deliveries')->where('event_type', 'FilteringOpened')->first();

    config()->set('filtering.notification_group_chat_id', null);
    app(DispatchTelegramNotification::class, ['deliveryId' => (int) $opening->id])
        ->handle(app(TelegramNotificationSender::class));
    expect(DB::table('telegram_notification_deliveries')->where('id', $opening->id)->value('state'))
        ->toBe('unavailable');
    Http::assertNotSent(static fn (Request $request): bool => str_contains($request->url(), '/sendMessage'));
});

it('does not mark a private Admin contact blocked when the group rejects a message', function (): void {
    config()->set('filtering.notification_group_chat_id', '-1001234567890');
    config()->set('filtering.node_alerts_enabled', true);
    config()->set('telegram_notifications.enabled', true);
    config()->set('super_admin.telegram_ids', ['9980021', '9980022']);
    Role::findOrCreate('super-admin', 'web');
    $root = User::factory()->create();
    $root->syncRoles(['super-admin']);
    TelegramAccount::query()->create(['user_id' => $root->id, 'telegram_user_id' => 9980021]);
    DB::table('telegram_bot_contacts')->insert([
        'user_id' => $root->id,
        'bot_key' => 'admin',
        'chat_id' => 9980021,
        'delivery_status' => 'reachable',
        'last_seen_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    flt02Step(3, 10, 10, 0);
    flt02Step(4, 10, 10);
    flt02Step(0, 100, 100);
    flt02Step(0, 100, 100);
    $opening = DB::table('telegram_notification_deliveries')->where('event_type', 'FilteringOpened')->first();

    $GLOBALS['flt02_telegram_forbidden'] = true;
    app(DispatchTelegramNotification::class, ['deliveryId' => (int) $opening->id])
        ->handle(app(TelegramNotificationSender::class));

    expect(DB::table('telegram_notification_deliveries')->where('id', $opening->id)->value('state'))
        ->toBe('unavailable')
        ->and(DB::table('telegram_bot_contacts')->where('user_id', $root->id)->value('delivery_status'))
        ->toBe('reachable');
});

it('opens in the group for an existing incident previously notified only in private', function (): void {
    flt02EnableRootNotifications();
    $rootId = (int) DB::table('users')->value('id');

    config()->set('filtering.notification_group_chat_id', null);
    flt02Step(3, 100, 100, 0);
    flt02Step(4, 100, 100);
    flt02Step(0, 100, 100);
    flt02Step(0, 100, 100);
    expect(DB::table('filtering_incidents')->count())->toBe(1)
        ->and(DB::table('telegram_notification_deliveries')->count())->toBe(0);

    DB::table('filtering_incidents')->where('id', 1)->update([
        'last_notified_state' => 'disrupted', 'last_notified_at' => now(),
    ]);
    DB::table('telegram_notification_deliveries')->insert([
        'event_key' => 'flt:1:open:root:'.$rootId,
        'event_type' => 'FilteringOpened',
        'recipient_user_id' => $rootId,
        'bot_key' => 'admin',
        'state' => 'sent',
        'available_at' => now(),
        'sent_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    config()->set('filtering.notification_group_chat_id', '-1001234567890');
    flt02Step(0, 100, 100);
    $group = DB::table('telegram_notification_deliveries')
        ->where('event_key', 'flt:1:open:group:-1001234567890')->first();
    expect($group)->not->toBeNull()
        ->and(DB::table('telegram_notification_deliveries')->count())->toBe(2);
    app(DispatchTelegramNotification::class, ['deliveryId' => (int) $group->id])
        ->handle(app(TelegramNotificationSender::class));
    expect(DB::table('telegram_notification_deliveries')->where('id', $group->id)->value('state'))
        ->toBe('sent');
    Http::assertNotSent(static fn (Request $r): bool => str_contains($r->url(), '/sendMessage')
        && (string) $r->data()['chat_id'] === '9980021');
});

it('initializes a new group opening when group ID rotates during an active incident', function (): void {
    flt02EnableRootNotifications();
    flt02Step(3, 100, 100, 0);
    flt02Step(4, 100, 100);
    flt02Step(0, 100, 100);
    flt02Step(0, 100, 100);
    $old = DB::table('telegram_notification_deliveries')->where('event_type', 'FilteringOpened')->first();
    app(DispatchTelegramNotification::class, ['deliveryId' => (int) $old->id])
        ->handle(app(TelegramNotificationSender::class));

    config()->set('filtering.notification_group_chat_id', '-1009988776655');
    flt02Step(0, 100, 100);
    $new = DB::table('telegram_notification_deliveries')
        ->where('event_key', 'flt:1:open:group:-1009988776655')->first();
    expect($new)->not->toBeNull()
        ->and(DB::table('telegram_notification_deliveries')->where('event_type', 'FilteringOpened')->count())
        ->toBe(2);
    app(DispatchTelegramNotification::class, ['deliveryId' => (int) $new->id])
        ->handle(app(TelegramNotificationSender::class));
    expect(DB::table('telegram_notification_deliveries')->where('id', $new->id)->value('state'))
        ->toBe('sent');
    Http::assertSent(static fn (Request $r): bool => str_contains($r->url(), '/sendMessage')
        && (string) $r->data()['chat_id'] === '-1009988776655');
});

it('uses only one provider GET for Node snapshots and rejects malformed identities', function (): void {
    flt02Feed([flt02Node(1, 100, 10)]);
    expect(app(MonitorNodeFiltering::class)->scan())->toBe(1);
    Http::assertSentCount(1);
    Http::assertSent(static fn (Request $request): bool => $request->method() === 'GET'
        && $request->url() === 'https://flt02.test/api/nodes');

    $this->travel(1)->minutes();
    flt02Feed([flt02Node(0, 0, 0, uuid: 'unexpected')]);
    expect(app(MonitorNodeFiltering::class)->scan())->toBe(0);
    expect(DB::table('filtering_incidents')->count())->toBe(0);
});

it('does not flag two-user online fluctuations at the independent 40-percent threshold', function (): void {
    flt02EnableRootNotifications();
    for ($i = 0; $i < 7; $i++) {
        flt02Step(5, null, null, $i === 0 ? 0 : 2);
    }
    flt02Step(3, null, null);
    flt02Step(3, null, null);
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['incident_id'])->toBeNull()
        ->and(DB::table('telegram_notification_deliveries')->count())->toBe(0);
});

it('does not let the 30-percent combined threshold bypass the four-user loss floor', function (): void {
    flt02EnableRootNotifications();
    for ($i = 0; $i < 7; $i++) {
        flt02Step(10, 1000000, 1000000, $i === 0 ? 0 : 2);
    }
    flt02Step(7, 650000, 650000);
    flt02Step(7, 650000, 650000);
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['incident_id'])->toBeNull()
        ->and(DB::table('telegram_notification_deliveries')->count())->toBe(0);
});

it('still detects exactly four lost users with a valid combined thirty-percent decline', function (): void {
    for ($i = 0; $i < 7; $i++) {
        flt02Step(13, 1000000, 1000000, $i === 0 ? 0 : 2);
    }
    flt02Step(9, 650000, 650000);
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['incident_id'])->toBeNull();
    flt02Step(9, 650000, 650000);
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['state'])->toBe('suspicious')
        ->and(app(FilteringFoundation::class)->read(FLT02_NODE)['affected_modules']['node']['causes'])
        ->toBe(['online_drop', 'traffic_drop']);
});

it('still detects exactly four lost users with independent forty-percent online decline', function (): void {
    for ($i = 0; $i < 7; $i++) {
        flt02Step(10, null, null, $i === 0 ? 0 : 2);
    }
    flt02Step(6, null, null);
    flt02Step(6, null, null);
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['state'])->toBe('suspicious')
        ->and(app(FilteringFoundation::class)->read(FLT02_NODE)['affected_modules']['node']['causes'])
        ->toBe(['online_drop']);
});

it('requires the four-user loss in both triggering observations', function (): void {
    for ($i = 0; $i < 7; $i++) {
        flt02Step(10, 1000000, 1000000, $i === 0 ? 0 : 2);
    }
    flt02Step(7, 650000, 650000);
    flt02Step(6, 650000, 650000);
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['incident_id'])->toBeNull();
    flt02Step(6, 650000, 650000);
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['affected_modules']['node']['causes'])
        ->toBe(['online_drop', 'traffic_drop']);
});

it('keeps independent online-zero alerts even if only three users were online', function (): void {
    flt02EnableRootNotifications();
    flt02Step(3, 10000, 10000, 0);
    flt02Step(0, 10000, 10000);
    flt02Step(0, 10000, 10000);
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['state'])->toBe('disrupted')
        ->and(app(FilteringFoundation::class)->read(FLT02_NODE)['affected_modules']['node']['causes'])
        ->toBe(['online_zero'])
        ->and(DB::table('telegram_notification_deliveries')
            ->where('event_type', 'FilteringOpened')->count())->toBe(1);
});

it('recovers existing relative decline after two samples at the saved reference threshold', function (): void {
    app(FilteringFoundation::class)->record(FLT02_NODE, 'node', 'suspicious', now()->utc()->startOfMinute(), [
        'causes' => ['online_drop'], 'online_users' => 7, 'online_reference' => 10,
    ]);
    $id = app(FilteringFoundation::class)->read(FLT02_NODE)['incident_id'];
    flt02Step(7, null, null);
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['incident_id'])->toBe($id);
    flt02Step(8, null, null);
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['incident_id'])->toBe($id);
    flt02Step(8, null, null);
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['incident_id'])->toBeNull();
});

it('opens a suspicious relative-online incident after two drops without reaching zero', function (): void {
    flt02EnableRootNotifications();
    for ($i = 0; $i < 7; $i++) {
        flt02Step(20, null, null, $i === 0 ? 0 : 2);
    }
    flt02Step(11, null, null);
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['incident_id'])->toBeNull();
    flt02Step(10, null, null);
    $state = app(FilteringFoundation::class)->read(FLT02_NODE);
    expect($state['state'])->toBe('suspicious')
        ->and($state['affected_modules']['node']['causes'])->toBe(['online_drop'])
        ->and(DB::table('telegram_notification_deliveries')->where('event_type', 'FilteringOpened')->count())->toBe(1);

    flt02Step(19, null, null);
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['incident_id'])->not->toBeNull();
    flt02Step(19, null, null);
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['incident_id'])->toBeNull();
});

it('records stable-user traffic declines as evidence without opening an incident or notifying', function (): void {
    flt02EnableRootNotifications();
    for ($i = 0; $i < 7; $i++) {
        flt02Step(12, 1000000, 1000000, $i === 0 ? 0 : 2);
    }
    flt02Step(12, 400000, 420000);
    flt02Step(12, 390000, 410000);

    $state = app(FilteringFoundation::class)->read(FLT02_NODE);
    $evidence = json_decode((string) DB::table('filtering_checks')
        ->where('node_uuid', FLT02_NODE)->orderByDesc('id')->value('evidence'), true);
    expect($state['state'])->toBe('healthy')
        ->and($state['incident_id'])->toBeNull()
        ->and($evidence['traffic_reference'])->toBe(1000000)
        ->and($evidence['traffic_drop_percent'])->toBe(59)
        ->and($evidence)->not->toHaveKey('causes')
        ->and(DB::table('telegram_notification_deliveries')->count())->toBe(0);

    // A normal live-traffic rebound does not generate a recovery notification.
    flt02Step(12, 1000000, 1000000);
    expect(DB::table('filtering_incidents')->count())->toBe(0)
        ->and(DB::table('telegram_notification_deliveries')->count())->toBe(0);
});

it('detects the combined thirty-percent online and traffic decrease', function (): void {
    for ($i = 0; $i < 7; $i++) {
        flt02Step(20, 1000000, 1000000, $i === 0 ? 0 : 2);
    }
    flt02Step(13, 650000, 650000);
    flt02Step(13, 640000, 640000);

    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['state'])->toBe('suspicious')
        ->and(app(FilteringFoundation::class)->read(FLT02_NODE)['affected_modules']['node']['causes'])
        ->toBe(['online_drop', 'traffic_drop']);
});

it('ignores relative drops without six reliable baseline observations', function (): void {
    flt02Step(20, 1000000, 1000000, 0);
    flt02Step(7, 300000, 300000);
    flt02Step(7, 300000, 300000);
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['incident_id'])->toBeNull();
});

it('keeps combined incidents active during missing traffic and unrecovered online counts', function (): void {
    $id = flt02OpenCombinedDrop();
    flt02Step(10, null, null);
    for ($i = 0; $i < 4; $i++) {
        flt02Step(10, 1000000, 1000000);
    }
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['incident_id'])->toBe($id)
        ->and(app(FilteringFoundation::class)->read(FLT02_NODE)['affected_modules']['node']['causes'])
        ->toContain('online_drop');
});

it('labels night alerts by the Tehran event hour and daytime alerts separately', function (): void {
    flt02EnableRootNotifications();
    $cases = [
        ['2026-11-21 21:29:00 UTC', '📡 هشدار فعالیت غیرعادی'],
        ['2026-11-21 21:30:00 UTC', '🌙 هشدار شبانه'],
        ['2026-11-22 03:29:00 UTC', '🌙 هشدار شبانه'],
        ['2026-11-22 03:30:00 UTC', '📡 هشدار فعالیت غیرعادی'],
    ];
    foreach ($cases as [$instant, $expected]) {
        $this->travelTo(Carbon::parse($instant));
        $uuid = sprintf('550e8400-e29b-41d4-a716-%012d', (int) now()->timestamp);
        app(FilteringFoundation::class)->record(
            $uuid, 'node', 'suspicious', now()->utc()->startOfMinute(),
            ['causes' => ['online_drop'], 'online_users' => 4],
        );
        app(FilteringIncidentAlerts::class)->sync(
            (int) DB::table('filtering_incidents')->where('node_uuid', $uuid)->value('id'), 'node',
        );
        $opening = DB::table('telegram_notification_deliveries')
            ->where('event_type', 'FilteringOpened')->orderByDesc('id')->first();
        expect($opening)->not->toBeNull()
            ->and(app(FilteringIncidentNotice::class)->messageFor($opening))->toContain($expected);
    }
});

it('keeps combined-incident references through extended unknown checks then recovers on valid online activity', function (): void {
    $id = flt02OpenCombinedDrop();
    $incident = DB::table('filtering_incidents')->where('id', $id)->first();
    $modules = json_decode((string) $incident->affected_modules, true);
    expect($modules['node']['traffic_reference'])->toBe(1000000)
        ->and($modules['node']['online_reference'])->toBe(20);

    for ($i = 0; $i < 21; $i++) {
        Carbon::setTestNow(now()->addMinutes(2));
        flt02Feed([flt02Node(null, null, null, disabled: true)]);
        app(MonitorNodeFiltering::class)->scan();
    }

    $incident = DB::table('filtering_incidents')->where('id', $id)->first();
    $modules = json_decode((string) $incident->affected_modules, true);
    expect($modules['node']['traffic_reference'])->toBe(1000000)
        ->and($modules['node']['online_reference'])->toBe(20)
        ->and($incident->resolved_at)->toBeNull();

    flt02Step(20, 300000, 300000);
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['incident_id'])->toBe($id);
    flt02Step(20, 300000, 300000);
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['incident_id'])->toBeNull();
});

it('shows both validated declines at opening from immutable event-time evidence', function (): void {
    flt02EnableRootNotifications();
    flt02OpenCombinedDrop();

    $opening = DB::table('telegram_notification_deliveries')
        ->where('event_type', 'FilteringOpened')->first();
    expect($opening)->not->toBeNull();
    $notice = app(FilteringIncidentNotice::class)->messageFor($opening);

    expect($notice)->toContain(
        'افت غیرعادی ترافیک',
        'افت غیرعادی کاربران',
        '📉 افت ترافیک: 70٪',
        '📊 نرخ ترافیک: 976.6 KiB/s ← 293.0 KiB/s',
        '👥 کاربران آنلاین: 20 ← 10 نفر (50٪ کاهش)',
    );

    flt02Step(15, 850000, 850000);
    expect(app(FilteringIncidentNotice::class)->messageFor($opening))
        ->toContain('976.6 KiB/s ← 293.0 KiB/s', '20 ← 10 نفر')
        ->not->toContain('830.1 KiB/s', '👥 کاربران آنلاین: 15 نفر');
});

it('shows the online baseline and change when the online drop caused the warning', function (): void {
    flt02EnableRootNotifications();
    for ($i = 0; $i < 7; $i++) {
        flt02Step(20, null, null, $i === 0 ? 0 : 2);
    }
    flt02Step(11, null, null);
    flt02Step(10, null, null);

    $opening = DB::table('telegram_notification_deliveries')
        ->where('event_type', 'FilteringOpened')->first();
    expect($opening)->not->toBeNull();
    expect(app(FilteringIncidentNotice::class)->messageFor($opening))
        ->toContain('افت غیرعادی کاربران', '👥 کاربران آنلاین: 20 ← 10 نفر (50٪ کاهش)')
        ->not->toContain('افت ترافیک:');
});

it('shows online users from the recovery observation, not the triggering drop', function (): void {
    flt02EnableRootNotifications();
    for ($i = 0; $i < 7; $i++) {
        flt02Step(20, null, null, $i === 0 ? 0 : 2);
    }
    flt02Step(11, null, null);
    flt02Step(10, null, null);

    $opening = DB::table('telegram_notification_deliveries')
        ->where('event_type', 'FilteringOpened')->first();
    app(DispatchTelegramNotification::class, ['deliveryId' => (int) $opening->id])
        ->handle(app(TelegramNotificationSender::class));

    for ($i = 0; $i < 6; $i++) {
        flt02Step(20, null, null);
    }
    $recovery = DB::table('telegram_notification_deliveries')
        ->where('event_type', 'FilteringRecovered')->first();
    expect($recovery)->not->toBeNull();

    $notice = app(FilteringIncidentNotice::class)->messageFor($recovery);
    expect($notice)->toContain('✅ پایان هشدار اختلال', '👥 کاربران آنلاین: 20 نفر')
        ->not->toContain('20 ← 10', 'نشانه:', 'افت ترافیک:');
});

it('uses unknown instead of fabricated zero for absent historic Node samples', function (): void {
    flt02EnableRootNotifications();
    app(FilteringFoundation::class)->record(FLT02_NODE, 'node', 'suspicious', now()->startOfMinute(), [
        'causes' => ['traffic_drop'],
    ]);
    $id = (int) DB::table('filtering_incidents')->value('id');
    app(FilteringIncidentAlerts::class)->sync($id, 'node');
    $opening = DB::table('telegram_notification_deliveries')
        ->where('event_type', 'FilteringOpened')->first();

    $notice = app(FilteringIncidentNotice::class)->messageFor($opening);
    expect($notice)->toContain(
        '📉 افت ترافیک: نامشخص',
        '📊 نرخ ترافیک: نامشخص ← نامشخص',
        '👥 کاربران آنلاین: نامشخص',
    )->not->toContain('👥 کاربران آنلاین: 0 نفر', 'افت ترافیک: 100٪');

    // Once the historical causes are gone, suppress the obsolete message
    // rather than fabricating a cause from a later incident observation.
    DB::table('filtering_checks')->where('module', 'node')->delete();
    flt02Step(30, 2000000, 2000000);
    expect(app(FilteringIncidentNotice::class)->messageFor($opening))->toBeNull();
});

it('keeps later traffic-zero escalation and its original event evidence intact', function (): void {
    flt02EnableRootNotifications();
    flt02OpenCombinedDrop();

    $opening = DB::table('telegram_notification_deliveries')
        ->where('event_type', 'FilteringOpened')->first();
    app(DispatchTelegramNotification::class, ['deliveryId' => (int) $opening->id])
        ->handle(app(TelegramNotificationSender::class));

    flt02Step(10, 0, 0);
    flt02Step(10, 0, 0);
    $escalation = DB::table('telegram_notification_deliveries')
        ->where('event_type', 'FilteringEscalated')->first();
    expect($escalation)->not->toBeNull();

    $original = app(FilteringIncidentNotice::class)->messageFor($escalation);
    expect($original)->toContain(
        '🚨 اختلال ثبت‌شده',
        '👥 کاربران آنلاین: 20 ← 10 نفر',
        '📉 افت ترافیک: 100٪',
        '📊 نرخ ترافیک: 976.6 KiB/s ← 0 B/s',
    );
    flt02Step(18, 100000, 100000);
    expect(app(FilteringIncidentNotice::class)->messageFor($escalation))
        ->toBe($original)
        ->not->toContain('👥 کاربران آنلاین: 18 نفر', '97.7 KiB/s');
});

it('can clear supporting traffic decline while online decline still requires its own recovery', function (): void {
    $id = flt02OpenCombinedDrop();

    foreach ([1000000, 800000, 500000, 1000000, 1000000] as $rate) {
        flt02Step(10, $rate, $rate);
    }
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['affected_modules']['node']['causes'])
        ->toBe(['online_drop', 'traffic_drop']);

    flt02Step(10, 1000000, 1000000);
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['incident_id'])->toBe($id)
        ->and(app(FilteringFoundation::class)->read(FLT02_NODE)['affected_modules']['node']['causes'])
        ->toBe(['online_drop']);
});

it('keeps supporting traffic decline if only four of six rate samples recover', function (): void {
    $id = flt02OpenCombinedDrop();
    foreach ([1000000, 500000, 1000000, 500000, 1000000, 1000000] as $rate) {
        flt02Step(10, $rate, $rate);
    }
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['incident_id'])->toBe($id)
        ->and(app(FilteringFoundation::class)->read(FLT02_NODE)['affected_modules']['node']['causes'])
        ->toBe(['online_drop', 'traffic_drop']);
});

it('keeps supporting traffic decline until the two newest rate samples recover', function (): void {
    $id = flt02OpenCombinedDrop();
    foreach ([1000000, 1000000, 1000000, 1000000, 500000, 1000000] as $rate) {
        flt02Step(10, $rate, $rate);
    }
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['affected_modules']['node']['causes'])
        ->toBe(['online_drop', 'traffic_drop']);

    flt02Step(10, 1000000, 1000000);
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['incident_id'])->toBe($id)
        ->and(app(FilteringFoundation::class)->read(FLT02_NODE)['affected_modules']['node']['causes'])
        ->toBe(['online_drop']);
});

it('does not credit unknown traffic or timing gaps as sustained recovery of a supporting signal', function (): void {
    $id = flt02OpenCombinedDrop();
    flt02Step(10, 1000000, 1000000);
    flt02Step(10, null, null);
    foreach ([1000000, 1000000, 1000000, 1000000, 1000000] as $rate) {
        flt02Step(10, $rate, $rate);
    }
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['affected_modules']['node']['causes'])
        ->toBe(['online_drop', 'traffic_drop']);

    flt02Step(10, 1000000, 1000000);
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['incident_id'])->toBe($id)
        ->and(app(FilteringFoundation::class)->read(FLT02_NODE)['affected_modules']['node']['causes'])
        ->toBe(['online_drop']);

    // Two subsequent low-rate samples re-attach corroborating evidence, but
    // the incident remains online-owned; a four-minute gap is not recovery.
    flt02Step(10, 300000, 300000);
    flt02Step(10, 300000, 300000);
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['affected_modules']['node']['causes'])
        ->toContain('traffic_drop');

    for ($i = 0; $i < 4; $i++) {
        flt02Step(10, 1000000, 1000000);
    }
    flt02Step(10, 1000000, 1000000, 4);
    flt02Step(10, 1000000, 1000000);
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['affected_modules']['node']['causes'])
        ->toContain('traffic_drop');

    for ($i = 0; $i < 5; $i++) {
        flt02Step(10, 1000000, 1000000);
    }
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['affected_modules']['node']['causes'])
        ->toBe(['online_drop']);
});

it('keeps online-drop recovery strict when traffic alone has recovered', function (): void {
    for ($i = 0; $i < 7; $i++) {
        flt02Step(20, 1000000, 1000000, $i === 0 ? 0 : 2);
    }
    flt02Step(10, 300000, 300000);
    flt02Step(10, 300000, 300000);
    $id = app(FilteringFoundation::class)->read(FLT02_NODE)['incident_id'];
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['affected_modules']['node']['causes'])
        ->toBe(['online_drop', 'traffic_drop']);

    foreach ([1000000, 1000000, 500000, 1000000, 1000000, 1000000] as $rate) {
        flt02Step(10, $rate, $rate);
    }
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['incident_id'])->toBe($id)
        ->and(app(FilteringFoundation::class)->read(FLT02_NODE)['affected_modules']['node']['causes'])
        ->toBe(['online_drop']);
});

it('opens a second incident only for a renewed online decline, not for stable-user rate fluctuation', function (): void {
    flt02EnableRootNotifications();
    $firstId = flt02OpenCombinedDrop();
    $opening = DB::table('telegram_notification_deliveries')
        ->where('event_type', 'FilteringOpened')->first();
    expect($opening)->not->toBeNull();

    app(DispatchTelegramNotification::class, ['deliveryId' => (int) $opening->id])
        ->handle(app(TelegramNotificationSender::class));
    for ($i = 0; $i < 6; $i++) {
        flt02Step(20, 1000000, 1000000);
    }
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['incident_id'])->toBeNull()
        ->and(DB::table('telegram_notification_deliveries')
            ->where('event_type', 'FilteringRecovered')->count())->toBe(1);

    flt02Step(20, 300000, 300000);
    flt02Step(20, 300000, 300000);
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['incident_id'])->toBeNull()
        ->and(DB::table('telegram_notification_deliveries')
            ->where('event_type', 'FilteringOpened')->count())->toBe(1);

    flt02Step(10, 300000, 300000);
    flt02Step(10, 300000, 300000);
    $second = app(FilteringFoundation::class)->read(FLT02_NODE);
    expect($second['incident_id'])->not->toBeNull()->not->toBe($firstId)
        ->and($second['affected_modules']['node']['causes'])->toContain('online_drop')
        ->and(DB::table('telegram_notification_deliveries')
            ->where('event_type', 'FilteringOpened')->count())->toBe(2);
});

it('requires a full ten-minute span for supporting traffic recovery despite fast scans', function (): void {
    $id = flt02OpenCombinedDrop();
    for ($i = 0; $i < 6; $i++) {
        flt02Step(10, 1000000, 1000000, 1);
    }
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['incident_id'])->toBe($id)
        ->and(app(FilteringFoundation::class)->read(FLT02_NODE)['affected_modules']['node']['causes'])
        ->toContain('traffic_drop');
});

it('stops refreshing removed Node unknown observations after the last real sample ages out', function (): void {
    flt02Step(5, 1000, 1000, 0);
    expect(Cache::get(FilteringFoundation::NODE_INVENTORY_CACHE_KEY))->toBe([FLT02_NODE]);

    flt02Feed([]);
    for ($i = 0; $i < 20; $i++) {
        $this->travel(2)->minutes();
        expect(app(MonitorNodeFiltering::class)->scan())->toBe(0);
    }

    $checks = DB::table('filtering_checks')->where('node_uuid', FLT02_NODE)->where('module', 'node');
    expect((clone $checks)->where('outcome', 'unknown')->count())->toBe(15)
        ->and((clone $checks)->count())->toBe(16)
        ->and(Cache::get(FilteringFoundation::NODE_INVENTORY_CACHE_KEY))->toBe([])
        ->and(DB::table('filtering_incidents')->count())->toBe(0);

    // A future legitimate provider return reintroduces the Node immediately.
    flt02Feed([flt02Node(5, 1000, 1000)]);
    $this->travel(2)->minutes();
    expect(app(MonitorNodeFiltering::class)->scan())->toBe(1)
        ->and(Cache::get(FilteringFoundation::NODE_INVENTORY_CACHE_KEY))->toBe([FLT02_NODE]);
});

it('preserves a real incident and the last successful inventory through provider failure and removal', function (): void {
    flt02Step(3, 100, 100, 0);
    flt02Step(0, 100, 100);
    flt02Step(0, 100, 100);
    $id = app(FilteringFoundation::class)->read(FLT02_NODE)['incident_id'];
    expect($id)->not->toBeNull();

    $GLOBALS['flt02_provider_error'] = true;
    $this->travel(2)->minutes();
    expect(app(MonitorNodeFiltering::class)->scan())->toBe(0)
        ->and(Cache::get(FilteringFoundation::NODE_INVENTORY_CACHE_KEY))->toBe([FLT02_NODE])
        ->and(app(FilteringFoundation::class)->read(FLT02_NODE)['incident_id'])->toBe($id);

    flt02Feed([]);
    $this->travel(2)->minutes();
    app(MonitorNodeFiltering::class)->scan();
    expect(Cache::get(FilteringFoundation::NODE_INVENTORY_CACHE_KEY))->toBe([])
        ->and(app(FilteringFoundation::class)->read(FLT02_NODE)['incident_id'])->toBe($id)
        ->and(DB::table('filtering_incidents')->where('id', $id)->value('resolved_at'))->toBeNull();

    $count = DB::table('filtering_checks')->where('node_uuid', FLT02_NODE)->count();
    $this->travel(35)->minutes();
    app(MonitorNodeFiltering::class)->scan();
    expect(DB::table('filtering_checks')->where('node_uuid', FLT02_NODE)->count())->toBe($count)
        ->and(DB::table('filtering_incidents')->where('id', $id)->value('resolved_at'))->toBeNull();
});

it('declassifies a preexisting traffic-only incident only after valid positive checks', function (): void {
    flt02EnableRootNotifications();
    app(FilteringFoundation::class)->record(
        FLT02_NODE, 'node', 'suspicious', now()->utc()->startOfMinute(), [
            'causes' => ['traffic_drop'],
            'online_users' => 12,
            'rx_bytes_per_sec' => 300000,
            'tx_bytes_per_sec' => 300000,
            'traffic_reference' => 1000000,
        ],
    );
    $id = (int) DB::table('filtering_incidents')->value('id');
    app(FilteringIncidentAlerts::class)->sync($id, 'node');

    flt02Step(12, null, null);
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['incident_id'])->toBe($id);
    flt02Step(12, 300000, 300000);
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['incident_id'])->toBe($id);
    flt02Step(12, 300000, 300000);
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['incident_id'])->toBeNull()
        ->and(DB::table('filtering_incidents')->where('id', $id)->value('state'))->toBe('resolved')
        ->and(DB::table('filtering_checks')->where('node_uuid', FLT02_NODE)->count())->toBe(4);
});

it('replays the observed 2120 pattern: traffic falls first, online corroborates later', function (): void {
    flt02EnableRootNotifications();
    for ($i = 0; $i < 7; $i++) {
        flt02Step(20, 1000000, 1000000, $i === 0 ? 0 : 2);
    }
    flt02Step(20, 300000, 300000);
    flt02Step(20, 300000, 300000);
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['incident_id'])->toBeNull()
        ->and(DB::table('telegram_notification_deliveries')->count())->toBe(0);

    flt02Step(10, 300000, 300000);
    flt02Step(10, 300000, 300000);
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['affected_modules']['node']['causes'])
        ->toContain('online_drop')
        ->and(DB::table('telegram_notification_deliveries')
            ->where('event_type', 'FilteringOpened')->count())->toBe(1);
});

it('replays representative 1653 samples: extreme online collapse still escalates at 03:42 Tehran', function (): void {
    flt02EnableRootNotifications();
    $this->travelTo(Carbon::parse('2026-11-23 03:04:00', 'Asia/Tehran'));
    for ($i = 0; $i < 7; $i++) {
        flt02Step(16, 6526054, 6526054, $i === 0 ? 0 : 2);
    }
    // Field-derived representative samples: online user counts and maximum
    // RX/TX rates observed 03:20–03:44 Tehran; not a full raw 24h replay.
    $samples = [
        [4, 157.5], [4, 473.2], [3, 315.6], [3, 460.3],
        [2, 815.7], [1, 271.7], [1, 10.0], [1, 8.4],
        [4, 9.6], [2, 134.2], [0, 6.9], [0, 7.0],
        [1, 11.6],
    ];
    foreach ($samples as $index => [$online, $kib]) {
        flt02Step($online, (int) round($kib * 1024), (int) round($kib * 1024), $index === 0 ? 4 : 2);
        $at = now()->setTimezone('Asia/Tehran')->format('H:i');
        if ($at === '03:22') {
            expect(app(FilteringFoundation::class)->read(FLT02_NODE)['state'])->toBe('suspicious')
                ->and(app(FilteringFoundation::class)->read(FLT02_NODE)['affected_modules']['node']['causes'])
                ->toContain('online_drop');
        }
        if ($at === '03:42') {
            expect(app(FilteringFoundation::class)->read(FLT02_NODE)['state'])->toBe('disrupted')
                ->and(app(FilteringFoundation::class)->read(FLT02_NODE)['affected_modules']['node']['causes'])
                ->toContain('online_zero');
        }
    }
    expect(DB::table('telegram_notification_deliveries')
        ->where('event_type', 'FilteringOpened')->count())->toBe(1)
        ->and(DB::table('telegram_notification_deliveries')
            ->where('event_type', 'FilteringEscalated')->count())->toBe(1);
});

it('keeps the observed 1594-type online-zero warning independent of traffic load', function (): void {
    flt02EnableRootNotifications();
    flt02Step(5, 150000, 180000, 0);
    flt02Step(0, 150000, 180000);
    flt02Step(0, 150000, 180000);

    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['affected_modules']['node']['causes'])
        ->toBe(['online_zero'])
        ->and(DB::table('telegram_notification_deliveries')
            ->where('event_type', 'FilteringOpened')->count())->toBe(1);
});

it('ends a lower stable relative warning only with consecutive current qualified regional observations', function (): void {
    $id = flt02OpenCombinedDrop();
    config()->set('filtering.regional_monitor_enabled', true);
    $clear = [
        'completed_probes' => 4, 'failed_probes' => 0, 'pending_probes' => 0,
        'asn_count' => 4, 'city_count' => 2, 'failed_asn_count' => 0, 'failed_city_count' => 0,
        'endpoint_fingerprint' => str_repeat('a', 64),
    ];
    $foundation = app(FilteringFoundation::class);
    $foundation->record(FLT02_NODE, 'regional', 'healthy', now(), $clear);
    for ($i = 0; $i < 6; $i++) {
        flt02Step(10, 300000, 300000);
        if ($i === 4) {
            $foundation->record(FLT02_NODE, 'regional', 'healthy', now(), $clear);
        }
    }
    expect($foundation->read(FLT02_NODE)['incident_id'])->toBe($id);
    flt02Step(10, 300000, 300000);
    expect($foundation->read(FLT02_NODE)['incident_id'])->toBeNull()
        ->and(DB::table('filtering_incidents')->count())->toBe(1);

    flt02Step(10, 300000, 300000);
    expect($foundation->read(FLT02_NODE)['incident_id'])->toBeNull();
});

it('does not rebase a relative warning using incomplete, different-endpoint or stale regional results', function (): void {
    $id = flt02OpenCombinedDrop();
    config()->set('filtering.regional_monitor_enabled', true);
    $foundation = app(FilteringFoundation::class);
    $clear = [
        'completed_probes' => 4, 'failed_probes' => 0, 'pending_probes' => 0,
        'asn_count' => 4, 'city_count' => 2,
        'endpoint_fingerprint' => str_repeat('a', 64),
    ];
    $foundation->record(FLT02_NODE, 'regional', 'healthy', now(), $clear);
    for ($i = 0; $i < 7; $i++) {
        flt02Step(10, 300000, 300000);
    }
    expect($foundation->read(FLT02_NODE)['incident_id'])->toBe($id);
    $foundation->record(FLT02_NODE, 'regional', 'unknown', now(), []);
    flt02Step(10, 300000, 300000);
    expect($foundation->read(FLT02_NODE)['incident_id'])->toBe($id);

    $foundation->record(FLT02_NODE, 'regional', 'healthy', now(), $clear);
    flt02Step(10, 300000, 300000);
    $foundation->record(FLT02_NODE, 'regional', 'healthy', now(), [
        ...$clear, 'endpoint_fingerprint' => str_repeat('b', 64),
    ]);
    flt02Step(10, 300000, 300000);
    expect($foundation->read(FLT02_NODE)['incident_id'])->toBe($id);
});

it('administratively closes only stale incidents absent from two successful inventories without a recovery notice', function (): void {
    flt02EnableRootNotifications();
    flt02Step(3, 100, 100, 0);
    flt02Step(0, 100, 100);
    flt02Step(0, 100, 100);
    $id = app(FilteringFoundation::class)->read(FLT02_NODE)['incident_id'];
    $this->travel(35)->minutes();
    flt02Feed([flt02Node(4, 100, 100, uuid: FLT02_OTHER)]);
    app(MonitorNodeFiltering::class)->scan();
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['incident_id'])->toBe($id);

    $GLOBALS['flt02_provider_error'] = true;
    $this->travel(2)->minutes();
    app(MonitorNodeFiltering::class)->scan();
    expect(app(FilteringFoundation::class)->read(FLT02_NODE)['incident_id'])->toBe($id);

    flt02Feed([flt02Node(4, 100, 100, uuid: FLT02_OTHER)]);
    $this->travel(2)->minutes();
    app(MonitorNodeFiltering::class)->scan();
    $row = DB::table('filtering_incidents')->where('id', $id)->first();
    expect($row->state)->toBe('resolved')
        ->and(FilteringFoundation::isAdministrativeClosure($row->affected_modules))->toBeTrue()
        ->and(app(FilteringFoundation::class)->read(FLT02_NODE)['incident_id'])->toBeNull()
        ->and(DB::table('telegram_notification_deliveries')->where('event_type', 'FilteringRecovered')->count())->toBe(0);
    app(FilteringIncidentAlerts::class)->sync((int) $id, 'node');
    expect(DB::table('telegram_notification_deliveries')->where('event_type', 'FilteringRecovered')->count())->toBe(0);
});

it('defers a queued escalation without spending an attempt and marks only confirmed sends', function (): void {
    flt02EnableRootNotifications();
    $id = flt02OpenCombinedDrop();
    $opening = DB::table('telegram_notification_deliveries')->where('event_type', 'FilteringOpened')->first();
    expect(DB::table('filtering_incidents')->where('id', $id)->value('last_notified_state'))->toBeNull();

    flt02Step(10, 0, 0);
    flt02Step(10, 0, 0);
    $escalation = DB::table('telegram_notification_deliveries')->where('event_type', 'FilteringEscalated')->first();
    expect($escalation)->not->toBeNull();
    app(DispatchTelegramNotification::class, ['deliveryId' => (int) $escalation->id])
        ->handle(app(TelegramNotificationSender::class));
    $waiting = DB::table('telegram_notification_deliveries')->where('id', $escalation->id)->first();
    expect($waiting->state)->toBe('pending')->and((int) $waiting->attempts)->toBe(0);
    Http::assertNotSent(static fn (Request $r): bool => str_contains($r->url(), '/sendMessage'));

    app(DispatchTelegramNotification::class, ['deliveryId' => (int) $opening->id])
        ->handle(app(TelegramNotificationSender::class));
    expect(DB::table('filtering_incidents')->where('id', $id)->value('last_notified_state'))->toBe('suspicious');
    $this->travel(11)->seconds();
    app(DispatchTelegramNotification::class, ['deliveryId' => (int) $escalation->id])
        ->handle(app(TelegramNotificationSender::class));
    expect(DB::table('filtering_incidents')->where('id', $id)->value('last_notified_state'))->toBe('disrupted')
        ->and(DB::table('telegram_notification_deliveries')->where('state', 'sent')->count())->toBe(2);

    $posts = Http::recorded(static fn (Request $r): bool => str_contains($r->url(), '/sendMessage'))->values();
    expect($posts)->toHaveCount(2)
        ->and($posts[0][0]->data()['text'])->toContain('نیازمند بررسی')
        ->not->toContain('ترافیک صفر')
        ->and($posts[1][0]->data()['text'])->toContain('اختلال ثبت‌شده', 'ترافیک صفر');
});

it('does not send a recovery when a queued opening became obsolete before delivery', function (): void {
    flt02EnableRootNotifications();
    flt02Step(3, 100, 100, 0);
    flt02Step(0, 100, 100);
    flt02Step(0, 100, 100);
    flt02Step(3, 100, 100);
    flt02Step(3, 100, 100);

    $opening = DB::table('telegram_notification_deliveries')->where('event_type', 'FilteringOpened')->first();
    $recovery = DB::table('telegram_notification_deliveries')->where('event_type', 'FilteringRecovered')->first();
    expect($recovery)->not->toBeNull();
    app(DispatchTelegramNotification::class, ['deliveryId' => (int) $recovery->id])
        ->handle(app(TelegramNotificationSender::class));
    app(DispatchTelegramNotification::class, ['deliveryId' => (int) $opening->id])
        ->handle(app(TelegramNotificationSender::class));
    $this->travel(11)->seconds();
    app(DispatchTelegramNotification::class, ['deliveryId' => (int) $recovery->id])
        ->handle(app(TelegramNotificationSender::class));
    expect(DB::table('telegram_notification_deliveries')->where('state', 'unavailable')->count())->toBe(2)
        ->and(DB::table('filtering_incidents')->value('last_notified_state'))->toBeNull();
    Http::assertNotSent(static fn (Request $r): bool => str_contains($r->url(), '/sendMessage'));
});

it('honors explicit Telegram rate limiting and retries the same intent', function (): void {
    flt02EnableRootNotifications();
    flt02Step(3, 100, 100, 0);
    flt02Step(0, 100, 100);
    flt02Step(0, 100, 100);
    $id = (int) DB::table('telegram_notification_deliveries')->value('id');
    $job = app(DispatchTelegramNotification::class, ['deliveryId' => $id]);
    $GLOBALS['flt02_telegram_status'] = 429;
    $job->handle(app(TelegramNotificationSender::class));
    $delivery = DB::table('telegram_notification_deliveries')->find($id);
    expect($delivery->state)->toBe('pending')
        ->and($delivery->last_failure)->toBe('filtering_rate_limited')
        ->and((int) $delivery->attempts)->toBe(1)
        ->and($delivery->available_at)->toBe(now()->addSeconds(37)->toDateTimeString())
        ->and(DB::table('filtering_incidents')->value('last_notified_state'))->toBeNull();

    $GLOBALS['flt02_telegram_status'] = 200;
    $job->handle(app(TelegramNotificationSender::class));
    expect(DB::table('telegram_notification_deliveries')->find($id)->state)->toBe('pending');
    $this->travel(37)->seconds();
    $job->handle(app(TelegramNotificationSender::class));
    expect(DB::table('telegram_notification_deliveries')->find($id)->state)->toBe('sent')
        ->and(DB::table('telegram_notification_deliveries')->count())->toBe(1)
        ->and(DB::table('filtering_incidents')->value('last_notified_state'))->toBe('disrupted');
});

it('rearms a definitively rejected active opening after the bounded cooldown', function (): void {
    flt02EnableRootNotifications();
    flt02Step(3, 100, 100, 0);
    flt02Step(0, 100, 100);
    flt02Step(0, 100, 100);
    $id = (int) DB::table('telegram_notification_deliveries')->value('id');
    $job = app(DispatchTelegramNotification::class, ['deliveryId' => $id]);
    $GLOBALS['flt02_telegram_forbidden'] = true;
    $job->handle(app(TelegramNotificationSender::class));
    expect(DB::table('telegram_notification_deliveries')->find($id)->state)->toBe('unavailable')
        ->and(DB::table('filtering_incidents')->value('last_notified_state'))->toBeNull();

    $GLOBALS['flt02_telegram_forbidden'] = false;
    flt02Step(0, 100, 100);
    flt02Step(0, 100, 100);
    expect(DB::table('telegram_notification_deliveries')->find($id)->state)->toBe('unavailable');
    flt02Step(0, 100, 100);
    expect(DB::table('telegram_notification_deliveries')->find($id)->state)->toBe('pending');
    $job->handle(app(TelegramNotificationSender::class));
    expect(DB::table('telegram_notification_deliveries')->find($id)->state)->toBe('sent')
        ->and((int) DB::table('telegram_notification_deliveries')->find($id)->attempts)->toBe(2)
        ->and(DB::table('telegram_notification_deliveries')->count())->toBe(1);
});

it('does not replay an ambiguous group transport result or an abandoned sending lease', function (): void {
    flt02EnableRootNotifications();
    flt02Step(3, 100, 100, 0);
    flt02Step(0, 100, 100);
    flt02Step(0, 100, 100);
    $id = (int) DB::table('telegram_notification_deliveries')->value('id');
    $job = app(DispatchTelegramNotification::class, ['deliveryId' => $id]);
    $GLOBALS['flt02_telegram_status'] = 503;
    $job->handle(app(TelegramNotificationSender::class));
    expect(DB::table('telegram_notification_deliveries')->find($id)->state)->toBe('unavailable')
        ->and(DB::table('telegram_notification_deliveries')->find($id)->last_failure)->toBe('filtering_delivery_uncertain')
        ->and(DB::table('filtering_incidents')->value('last_notified_state'))->toBeNull();
    $GLOBALS['flt02_telegram_status'] = 200;
    flt02Step(0, 100, 100, 6);
    $job->handle(app(TelegramNotificationSender::class));
    expect(Artisan::call('telegram:notifications:dispatch', ['--retry-id' => (string) $id]))->toBe(1);
    expect(DB::table('telegram_notification_deliveries')->count())->toBe(1);

    // Model a worker dying after claiming its one-shot send fence.
    DB::table('telegram_notification_deliveries')->where('id', $id)->update([
        'state' => 'sending', 'leased_until' => now()->subSecond(),
    ]);
    expect(Artisan::call('telegram:notifications:dispatch'))->toBe(0);
    expect(DB::table('telegram_notification_deliveries')->find($id)->state)->toBe('unavailable')
        ->and(DB::table('telegram_notification_deliveries')->find($id)->last_failure)->toBe('filtering_delivery_uncertain');
    $job->handle(app(TelegramNotificationSender::class));
    expect(Http::recorded(static fn (Request $r): bool => str_contains($r->url(), '/sendMessage')))->toHaveCount(1);
});
