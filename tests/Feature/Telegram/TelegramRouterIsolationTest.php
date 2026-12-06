<?php

use App\Interfaces\Telegram\Processing\ProcessSalesTelegramUpdate;
use App\Interfaces\Telegram\Processing\SalesTelegramRuntime;
use App\Modules\Identity\Infrastructure\Models\TelegramAccount;
use App\Modules\Identity\Infrastructure\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use SergiX44\Nutgram\Handlers\Handler;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ChatType;
use SergiX44\Nutgram\Telegram\Types\Chat\Chat;
use SergiX44\Nutgram\Telegram\Types\User\User as TelegramUser;

uses(RefreshDatabase::class);

/** @return array<int, string> */
function mb03Registrations(string $path): array
{
    $bot = new class
    {
        /** @var array<int, string> */
        public array $routes = [];

        public function middleware(mixed $handler): void {}

        public function onCommand(string $pattern, mixed $handler): Handler
        {
            $this->routes[] = 'command:'.$pattern;

            return new Handler($handler, '/'.$pattern);
        }

        public function onCallbackQueryData(string $pattern, mixed $handler): Handler
        {
            $this->routes[] = 'callback:'.$pattern;

            return new Handler($handler, $pattern);
        }

        public function onPhoto(mixed $handler): void
        {
            $this->routes[] = 'photo:*';
        }

        public function onContact(mixed $handler): void
        {
            $this->routes[] = 'contact:*';
        }

        public function fallback(mixed $handler): void
        {
            $this->routes[] = 'fallback:*';
        }

        public function onText(string $pattern, mixed $handler): void
        {
            $this->routes[] = 'text:'.$pattern;
        }
    };

    require base_path($path);

    return $bot->routes;
}

it('registers exactly the audited MB-01 routes in distinct Admin, legacy Sales and shared registries', function (): void {
    $inventory = file_get_contents(base_path('docs/019-MB01-TELEGRAM-ROUTE-INVENTORY.md'));
    expect($inventory)->toBeString();

    preg_match_all(
        '/^\\| \\x60([^\\x60]+)\\x60 \\| (ADMIN|SALES|SHARED) \\| [^\\n]*\\| \\x60routes\\/telegram\\.php:(\\d+)\\x60 \\|$/m',
        $inventory,
        $matches,
        PREG_SET_ORDER,
    );

    $expected = ['ADMIN' => [], 'SALES' => [], 'SHARED' => []];

    foreach ($matches as $match) {
        $kind = (int) $match[3] < 100 ? 'command:' : 'callback:';
        $name = $kind === 'command:' ? ltrim($match[1], '/') : $match[1];
        $expected[$match[2]][] = $kind.$name;
    }

    expect(count($matches))->toBe(111); // Immutable MB-01 baseline

    // RW-BACKUP-01: private trusted-root settings screen and guarded operations.
    foreach (['list:{page}', 'view:{id}', 'prepare', 'apply:{token}',
        'download:{id}', 'delete:{id}', 'remove:{token}'] as $route) {
        $expected['ADMIN'][] = 'callback:admin:rwbackup:'.$route;
    }
    // Opt-in Admin-only notification topic. No Sales or shared handlers.
    $expected['ADMIN'][] = 'command:adminnotifications';
    $expected['ADMIN'][] = 'callback:admin:notice-topic:show';
    $expected['ADMIN'][] = 'callback:admin:notice-topic:enable';
    // SP-02: protected Sales Panel review queue, only on Admin.
    $expected['ADMIN'][] = 'command:panelrequests';
    $expected['ADMIN'][] = 'callback:sp:list:{page}';
    $expected['ADMIN'][] = 'callback:sp:detail:{id}';
    $expected['ADMIN'][] = 'callback:sp:prepare:{id}:{decision}';
    $expected['ADMIN'][] = 'callback:sp:apply:{token}';
    // CUS-360-02: private Admin customer service health and detail.
    $expected['ADMIN'][] = 'callback:c360:l:{id}:{userPage}:{mode}:{servicePage}';
    $expected['ADMIN'][] = 'callback:c360:v:{id}:{orderId}:{userPage}:{mode}:{servicePage}';
    // ADMIN service history and reason selection remain private Admin routes.
    $expected['ADMIN'][] = 'callback:full:service:history:{id}:{page}';
    $expected['ADMIN'][] = 'callback:full:service:reason:{token}:{reason}';
    $expected['ADMIN'][] = 'callback:full:service:resend:{id}';
    $expected['ADMIN'][] = 'callback:full:service:resend-confirm:{token}';
    // Root-only manual follow-up of unclaimed direct Sales orders.
    $expected['ADMIN'][] = 'callback:receipt:followup:list:{page}';
    $expected['ADMIN'][] = 'callback:receipt:followup:user:{user}:{page}';
    $expected['ADMIN'][] = 'callback:receipt:followup:view:{id}';
    $expected['ADMIN'][] = 'callback:receipt:followup:prepare:{id}';
    $expected['ADMIN'][] = 'callback:receipt:followup:apply:{token}';
    // CUS-360-01: user profile drilldown belongs to Admin only.
    $expected['ADMIN'][] = 'callback:users:profile:{id}:{page}:{mode}';
    // Admin-only user filter and pending-search cancellation; never on the Sales Bot.
    $expected['ADMIN'][] = 'callback:users:resellers:{page}';
    $expected['ADMIN'][] = 'callback:users:cancelsearch';
    $expected['ADMIN'][] = 'callback:users:filters:{mode}';
    // FLT-04: trusted-root filtering route inventory, Admin Bot only.
    $expected['ADMIN'][] = 'command:filtering';
    $expected['ADMIN'][] = 'callback:flt:home';
    $expected['ADMIN'][] = 'callback:flt:home:simple';
    $expected['ADMIN'][] = 'callback:flt:nodes:{page}';
    $expected['ADMIN'][] = 'callback:flt:nodes:simple:{page}';
    $expected['ADMIN'][] = 'callback:flt:access:{page}';
    $expected['ADMIN'][] = 'callback:flt:access:simple:{page}';
    $expected['ADMIN'][] = 'callback:flt:node:{uuid}';
    $expected['ADMIN'][] = 'callback:flt:node:simple:{uuid}';
    $expected['ADMIN'][] = 'callback:flt:history:{page}';
    $expected['ADMIN'][] = 'callback:flt:history:simple:{page}';
    $expected['ADMIN'][] = 'callback:flt:incident:{id}';
    $expected['ADMIN'][] = 'callback:flt:incident:simple:{id}';
    $expected['ADMIN'][] = 'callback:flt:recheck:{uuid}';
    // OPS-CMD-01: read-only root-only Denaban callback.
    $expected['ADMIN'][] = 'callback:denaban:show';
    $expected['ADMIN'][] = 'callback:denaban:simple';
    $expected['ADMIN'][] = 'callback:denaban:notifications:{page}';
    // HEALTH-UI-01: root-only stored health reads, never Sales routes.
    $expected['ADMIN'][] = 'callback:denaban:health';
    $expected['ADMIN'][] = 'callback:denaban:health:simple';
    $expected['ADMIN'][] = 'callback:denaban:health-log:{page}';
    $expected['ADMIN'][] = 'callback:denaban:health-log-simple:{page}';
    // STAT-01: scoped Admin read-only statistics routes.
    $expected['ADMIN'][] = 'command:stats';
    // STAT-02: bounded Admin-only business reports.
    $expected['ADMIN'][] = 'callback:stats:detail:{section}:{days}';
    $expected['ADMIN'][] = 'callback:stats:overview';
    $expected['ADMIN'][] = 'callback:stats:refresh';
    $expected['ADMIN'][] = 'callback:syslog:download';
    $expected['ADMIN'][] = 'callback:syslog:list:{filter}:{page}';
    $expected['ADMIN'][] = 'callback:syslog:view:{filter}:{page}:{id}';
    // KPI-UI-01: separate trusted-root read-only comparisons, never Sales Bot.
    $expected['ADMIN'][] = 'callback:kpi:period:{period}';
    // MB-05B adds one guarded, unadvertised Admin-only read command.
    $expected['ADMIN'][] = 'command:servers';
    // ADMIN-MENU-01: new private root-only navigation, old routes remain registered.
    $expected['ADMIN'][] = 'callback:menu:admin:control';
    // SRO-02 adds two guarded, read-only Admin callbacks without changing the MB-01 baseline.
    $expected['ADMIN'][] = 'callback:menu:admin:servers';
    $expected['ADMIN'][] = 'callback:servers:simple';
    $expected['ADMIN'][] = 'callback:servers:refresh';
    // IP-03: private Admin registry reads; never exposed in Sales or shared routes.
    $expected['ADMIN'][] = 'command:ipbank';
    $expected['ADMIN'][] = 'command:iplookup {address}';
    $expected['ADMIN'][] = 'command:ipadd {status} {addresses}';
    $expected['ADMIN'][] = 'callback:ipbank:add';
    $expected['ADMIN'][] = 'callback:ipbank:save:{token}:{status}';
    $expected['ADMIN'][] = 'callback:ipbank:list:{cursor}';
    $expected['ADMIN'][] = 'callback:ipbank:search';
    $expected['ADMIN'][] = 'callback:ipbank:view:{id}:{cursor}';
    // RW-04A adds three root-only read-only routes; immutable MB-01 baseline retained.
    $expected['ADMIN'][] = 'command:panelusers';
    $expected['ADMIN'][] = 'callback:menu:admin:panelusers';
    $expected['ADMIN'][] = 'callback:rw:users:page:{page}';
    $expected['ADMIN'][] = 'callback:rw:users:view:{id}:{page}';
    // OP-02 adds three Admin-only root-protected Squad callbacks.
    $expected['ADMIN'][] = 'callback:plan:squad:list:{id}';
    $expected['ADMIN'][] = 'callback:plan:squad:select:{id}:{choice}';
    $expected['ADMIN'][] = 'callback:plan:squad:apply:{token}';
    // OP-03 only exposes these operator-confirmed fulfillment callbacks on Admin.
    $expected['ADMIN'][] = 'command:fulfillment';
    $expected['ADMIN'][] = 'callback:menu:admin:fulfillment';
    $expected['ADMIN'][] = 'callback:full:list';
    $expected['ADMIN'][] = 'callback:full:completed';
    $expected['ADMIN'][] = 'callback:full:attention:{page}';
    $expected['ADMIN'][] = 'callback:full:view:{id}';
    $expected['ADMIN'][] = 'callback:full:prepare:{id}:{mode}';
    $expected['ADMIN'][] = 'callback:full:apply:{token}';
    $expected['ADMIN'][] = 'callback:bank:decide:{claim}:{decision}';
    $expected['ADMIN'][] = 'callback:bank:amount:{amount}';
    $expected['ADMIN'][] = 'callback:bank:reference:generate';
    $expected['ADMIN'][] = 'callback:bank:history:{page}';
    $expected['ADMIN'][] = 'callback:bank:inspect:{claim}';
    $expected['ADMIN'][] = 'callback:bank:reverse:{token}';
    $expected['ADMIN'][] = 'callback:bank:list:{page}';
    $expected['ADMIN'][] = 'callback:full:service:view:{id}';
    $expected['ADMIN'][] = 'callback:full:service:prepare:{id}:{mode}';
    $expected['ADMIN'][] = 'callback:full:service:apply:{token}';
    $expected['ADMIN'][] = 'callback:full:service:check:{id}';
    // FIN-CASH-01: verified incoming money report, Admin-only and read-only.
    $expected['ADMIN'][] = 'callback:finance:cash:{period}';
    // FIN-01 keeps photo finance routes private to the Admin Bot.
    $expected['ADMIN'][] = 'callback:finance:wallets:{page}';
    $expected['ADMIN'][] = 'callback:finance:wallet:{id}';
    $expected['ADMIN'][] = 'callback:finance:find-wallet';
    $expected['ADMIN'][] = 'callback:finance:topups:{page}';
    $expected['ADMIN'][] = 'callback:finance:topup:photo:{id}';
    $expected['ADMIN'][] = 'callback:finance:topup:decision:{id}:{decision}';
    $expected['ADMIN'][] = 'callback:finance:topup:amount:{amount}';
    $expected['ADMIN'][] = 'callback:finance:topup:reference:generate';
    $expected['ADMIN'][] = 'callback:finance:topup:apply:{token}';
    // ACC-01 adds private root-only accounting, no Sales routes.
    $expected['ADMIN'][] = 'callback:acc:home';
    $expected['ADMIN'][] = 'callback:acc:report:{period}';
    $expected['ADMIN'][] = 'callback:acc:begin:{kind}';
    $expected['ADMIN'][] = 'callback:acc:category:{category}';
    $expected['ADMIN'][] = 'callback:acc:apply:{token}';
    $expected['ADMIN'][] = 'callback:acc:history:{page}';
    $expected['ADMIN'][] = 'callback:acc:reverse:prepare:{id}';
    $expected['ADMIN'][] = 'callback:acc:reverse:apply:{id}:{token}';
    $expected['ADMIN'][] = 'callback:acc:cancel';
    // MET-01 adds only read-only private Super Admin routes.
    $expected['ADMIN'][] = 'command:metrics';
    $expected['ADMIN'][] = 'callback:metrics:refresh';
    $expected['ADMIN'][] = 'callback:metrics:simple';
    $expected['ADMIN'][] = 'callback:metrics:widget';
    // MET-02 keeps read-only history and node-user drilldown on Admin only.
    $expected['ADMIN'][] = 'command:traffic';
    $expected['ADMIN'][] = 'callback:metrics:range:{days}';
    $expected['ADMIN'][] = 'callback:metrics:node:{days}:{uuid}';
    $expected['ADMIN'][] = 'callback:metrics:page:{days}:{page}';
    // CFG-01 is read-only and private to Admin Bot.
    $expected['ADMIN'][] = 'command:profiles';
    $expected['ADMIN'][] = 'callback:cfg1:list:{page}';
    $expected['ADMIN'][] = 'callback:cfg1:view:{uuid}:{page}';
    // HOST-01 adds private read and guarded Host creation only on Admin.
    $expected['ADMIN'][] = 'command:hosts';
    $expected['ADMIN'][] = 'callback:host1:list:{page}';
    $expected['ADMIN'][] = 'callback:host1:view:{uuid}';
    $expected['ADMIN'][] = 'callback:host1:begin';
    $expected['ADMIN'][] = 'callback:host1:profile:{index}';
    $expected['ADMIN'][] = 'callback:host1:inbound:{index}';
    $expected['ADMIN'][] = 'callback:host1:apply:{token}';
    $expected['ADMIN'][] = 'callback:host1:cancel';
    // HOST-02 adds single-Host mutation and bounded bulk actions on Admin only.
    $expected['ADMIN'][] = 'callback:host2:prepare:{uuid}:{mode}';
    $expected['ADMIN'][] = 'callback:host2:remark:{token}:{country}';
    $expected['ADMIN'][] = 'callback:host2:apply:{token}';
    $expected['ADMIN'][] = 'callback:host2:cancel';
    $expected['ADMIN'][] = 'callback:host2:batch:begin';
    $expected['ADMIN'][] = 'callback:host2:batch:page:{page}';
    $expected['ADMIN'][] = 'callback:host2:batch:toggle:{index}';
    $expected['ADMIN'][] = 'callback:host2:batch:choose:{mode}';
    $expected['ADMIN'][] = 'callback:host2:batch:apply:{token}';
    $expected['ADMIN'][] = 'callback:host2:batch:cancel';
    // CFG-02 keeps guarded profile lifecycle isolated to Admin Bot.
    $expected['ADMIN'][] = 'callback:cfg2:begin';
    $expected['ADMIN'][] = 'callback:cfg2:prepare:{uuid}:{mode}';
    $expected['ADMIN'][] = 'callback:cfg2:apply:{token}';
    $expected['ADMIN'][] = 'callback:cfg2:cancel';
    // NW-04: resume one actor-owned installation from existing Admin Node menu.
    $expected['ADMIN'][] = 'callback:nw4:recent';
    $expected['ADMIN'][] = 'callback:nw4:close:{identifier}';
    // NW-05 adds root-only existing Node replacement and client-test acceptance.
    $expected['ADMIN'][] = 'callback:nw5:begin:{uuid}';
    $expected['ADMIN'][] = 'callback:nw5:install:{uuid}';
    $expected['ADMIN'][] = 'callback:nw5:ready:confirm:{token}';
    $expected['ADMIN'][] = 'callback:nw5:ready:{uuid}';
    $expected['ADMIN'][] = 'callback:nw5:resume:{identifier}';
    $expected['ADMIN'][] = 'callback:nw5:apply:{token}';
    $expected['ADMIN'][] = 'callback:nw5:accept:{identifier}';
    $expected['ADMIN'][] = 'callback:nw5:reconcile:{identifier}';
    // NW-03 retains Admin-only routing for confirmed Node/Host linking.
    $expected['ADMIN'][] = 'callback:nw3:resume:{identifier}';
    $expected['ADMIN'][] = 'callback:nw3:node:prepare:{identifier}';
    $expected['ADMIN'][] = 'callback:nw3:node:apply:{token}';
    $expected['ADMIN'][] = 'callback:nw3:dns:prepare:{identifier}';
    $expected['ADMIN'][] = 'callback:nw3:dns:apply:{token}';
    $expected['ADMIN'][] = 'callback:nw3:dns:reconcile:{identifier}';
    $expected['ADMIN'][] = 'callback:nw3:host:begin:{identifier}';
    $expected['ADMIN'][] = 'callback:nw3:host:apply:{token}';
    // NW-02 adds two separately gated private Admin-only installer callbacks.
    $expected['ADMIN'][] = 'callback:nw2:start:{token}';
    $expected['ADMIN'][] = 'callback:nw2:status:{identifier}';
    // NW-01 adds root-only read-only SSH readiness callbacks, no Sales routes.
    $expected['ADMIN'][] = 'callback:nw1:begin';
    $expected['ADMIN'][] = 'callback:nw1:step:back';
    $expected['ADMIN'][] = 'callback:nw1:default:{field}';
    $expected['ADMIN'][] = 'callback:nw1:auth:{mode}';
    $expected['ADMIN'][] = 'callback:nw1:dns:zones';
    $expected['ADMIN'][] = 'callback:nw1:dns:zone:{index}';
    $expected['ADMIN'][] = 'callback:nw1:dns:records:{page}';
    $expected['ADMIN'][] = 'callback:nw1:dns:record:{index}:{token}';
    $expected['ADMIN'][] = 'callback:nw1:dns:new';
    $expected['ADMIN'][] = 'callback:nw1:dns:skip';
    $expected['ADMIN'][] = 'callback:nw1:profile:{index}';
    $expected['ADMIN'][] = 'callback:nw1:inbound:{index}';
    $expected['ADMIN'][] = 'callback:nw1:scan:{token}';
    $expected['ADMIN'][] = 'callback:nw1:trust:{token}';
    $expected['ADMIN'][] = 'callback:nw1:cancel';
    $expected['ADMIN'][] = 'callback:menu:admin:reviews';
    $expected['ADMIN'][] = 'callback:rbac2:reports';
    $expected['ADMIN'][] = 'callback:rbac2:finance:{page}';
    $expected['ADMIN'][] = 'callback:rbac2:servers';
    // CF-02: bounded read and confirmed DNS management callbacks (Admin-only).
    $expected['ADMIN'][] = 'command:dns';
    $expected['ADMIN'][] = 'callback:cf2:zones';
    $expected['ADMIN'][] = 'callback:cf2:zone:{index}';
    $expected['ADMIN'][] = 'callback:cf2:list:{page}';
    $expected['ADMIN'][] = 'callback:cf2:view:{index}:{token}';
    $expected['ADMIN'][] = 'callback:cf2:create';
    $expected['ADMIN'][] = 'callback:cf2:edit:{mode}:{token}';
    $expected['ADMIN'][] = 'callback:cf2:apply:{token}';
    $expected['ADMIN'][] = 'callback:cf2:cancel';
    // NODE-01 adds only guarded Admin-only Node routes.
    $expected['ADMIN'][] = 'command:nodes';
    $expected['ADMIN'][] = 'callback:node1:list:{page}';
    $expected['ADMIN'][] = 'callback:node1:remarks:{uuid}';
    $expected['ADMIN'][] = 'callback:node1:view:{uuid}';
    $expected['ADMIN'][] = 'callback:node1:tags';
    $expected['ADMIN'][] = 'callback:node1:begin';
    $expected['ADMIN'][] = 'callback:node1:profile:{index}';
    $expected['ADMIN'][] = 'callback:node1:inbound:{index}';
    $expected['ADMIN'][] = 'callback:node1:preview';
    $expected['ADMIN'][] = 'callback:node1:apply:{token}';
    $expected['ADMIN'][] = 'callback:node1:cancel';
    // NODE-02 adds private Super Admin mutations, isolated from the Sales bot.
    $expected['ADMIN'][] = 'callback:node2:prepare:{uuid}:{mode}';
    $expected['ADMIN'][] = 'callback:node2:apply:{token}';
    $expected['ADMIN'][] = 'callback:node2:cancel';
    // NODE-03 is an isolated Admin-only group operations wizard.
    $expected['ADMIN'][] = 'callback:node3:list';
    $expected['ADMIN'][] = 'callback:node3:toggle:{index}';
    $expected['ADMIN'][] = 'callback:node3:choose:{mode}';
    $expected['ADMIN'][] = 'callback:node3:move:{index}:{direction}';
    $expected['ADMIN'][] = 'callback:node3:profile:{index}';
    $expected['ADMIN'][] = 'callback:node3:inbound:{index}';
    $expected['ADMIN'][] = 'callback:node3:field:{index}';
    $expected['ADMIN'][] = 'callback:node3:preview';
    $expected['ADMIN'][] = 'callback:node3:apply:{token}';
    $expected['ADMIN'][] = 'callback:node3:cancel';
    $expected['ADMIN'][] = 'callback:admin:welcome:show';
    $expected['ADMIN'][] = 'callback:admin:welcome:edit:{kind}';
    $expected['ADMIN'][] = 'callback:admin:welcome:cancel';
    // ANN-01: trusted-root management callbacks belong only to the Admin Bot.
    foreach ([
        'list:{page}', 'view:{id}', 'new', 'edit:{id}:{field}', 'save:{token}',
        'prepare-new:{token}', 'commit:{token}', 'prepare:{id}:{action}', 'apply:{token}', 'cancel',
        'reseller:new', 'reseller:prepare:{token}', 'reseller:commit:{token}',
    ] as $name) {
        $expected['ADMIN'][] = 'callback:admin:ann:'.$name;
    }
    // Root-only wallet corrections stay separated from wallet-detail wildcards.
    $expected['ADMIN'][] = 'callback:finance:reverse:list:{user}:{page}';
    $expected['ADMIN'][] = 'callback:finance:reverse:prepare:{user}:{topup}';
    $expected['ADMIN'][] = 'callback:finance:reverse:apply:{token}';
    // Root-only verified bank credits are isolated from Sales and customer callbacks.
    $expected['ADMIN'][] = 'callback:finance:credit:begin:{id}';
    $expected['ADMIN'][] = 'callback:finance:credit:apply:{token}';
    // Super Admin-only financial user directory: legacy routes remain registered.
    $expected['ADMIN'][] = 'callback:users:filtered:{mode}:{page}';
    $expected['ADMIN'][] = 'callback:users:sort:{mode}';
    // Deniz Business support policy only in trusted Admin settings.
    $expected['ADMIN'][] = 'callback:admin:deniz-support:show';
    $expected['ADMIN'][] = 'callback:admin:deniz-support:prepare:{state}';
    $expected['ADMIN'][] = 'callback:admin:deniz-support:apply:{token}';
    // Three operator settings, deliberately isolated from existing callbacks.
    $expected['ADMIN'][] = 'callback:admin:ops:show';
    $expected['ADMIN'][] = 'callback:admin:ops:edit:{kind}';
    $expected['ADMIN'][] = 'callback:admin:ops:trial:{state}';
    $expected['ADMIN'][] = 'callback:admin:ops:apply:{token}';
    // Context-preserving wallet navigation is Admin-only; the legacy callback remains.
    $expected['ADMIN'][] = 'callback:finance:wallet-detail:{id}:{origin}:{page}:{mode}';
    // Trusted-root-only local order-number lookup belongs exclusively to Admin.
    $expected['ADMIN'][] = 'callback:admin:order:start';
    $expected['ADMIN'][] = 'callback:admin:order:view:{id}';
    $expected['ADMIN'][] = 'callback:admin:order:cancel';
    // Root-only database-backed reseller status management, Admin Bot only.
    $expected['ADMIN'][] = 'callback:admin:reseller-status:show';
    $expected['ADMIN'][] = 'callback:admin:reseller-status:prepare:{state}';
    $expected['ADMIN'][] = 'callback:admin:reseller-status:apply:{token}';
    // Standalone GeoCheck root-only callbacks are restricted to the Admin registry.
    foreach ([
        'list:{page}', 'node:{uuid}', 'start:{uuid}', 'status:{uuid}',
        'section:{uuid}:{section}:{page}', 'route:{uuid}:{index}',
    ] as $name) {
        $expected['ADMIN'][] = 'callback:geoc:'.$name;
    }
    // ARI-05A: server operations are private Admin-only callbacks.
    foreach ([
        'menu:{id}:{page}', 'refresh:{id}:{page}', 'p:{id}:{page}:{operation}',
        'a:{id}:{page}:{token}', 'c:{id}:{page}:{token}',
        'choices:{id}:{page}:{operation}:{choicePage}', 'pick:{token}:{index}',
        'review:{id}:{page}', 'close:{id}:{page}:{token}', 'discard:{id}:{page}',
    ] as $name) {
        $expected['ADMIN'][] = 'callback:ari9:'.$name;
    }
    // ARI-04A: GET-only private quote; never a create or purchase callback.
    foreach (['begin', 'plans:{dc}:{page}', 'images:{dc}:{plan}',
        'image:{dc}:{plan}:{image}', 'keys:{page}', 'key:{id}:{page}', 'review', 'cancel'] as $name) {
        $expected['ADMIN'][] = 'callback:ari8:'.$name;
    }
    // ARI-04B: private Super Admin one-use paid purchase and GET-only status.
    foreach ([
        'prepare', 'apply:{id}:{token}', 'cancel:{id}:{token}',
        'status:{id}', 'reconcile:{id}', 'recent',
    ] as $name) {
        $expected['ADMIN'][] = 'callback:ari8:purchase:'.$name;
    }
    // ARI-04C: private readiness and supervised replacement handoff.
    $expected['ADMIN'][] = 'callback:ari8:ready:{id}:{page}';
    $expected['ADMIN'][] = 'callback:ari8:r:{id}:{uuid}';
    // ARI-03: one automatic Node/DNS flow; stale versioned callbacks are read-only.
    foreach ([
        'status:{id}:{page}',
        'continue:{id}:{page}:{operationId}', 'reconcile:{id}:{page}:{operationId}',
        'recover:{id}:{page}:{operationId}', 'recover-confirm:{id}:{page}:{token}',
        'plan:{id}:{page}:{operationId}:{version}', 'plan:{id}:{page}',
        'prepare:{id}:{page}',
        'continue:{id}:{page}:{operationId}:{version}', 'continue:{id}:{page}',
        'reconcile:{id}:{page}:{operationId}:{version}', 'reconcile:{id}:{page}',
        'step:{id}:{page}:{index}:{operationId}:{version}', 'step:{id}:{page}:{index}',
        'verify-manual:{id}:{page}:{operationId}:{version}',
        'accept:{id}:{page}:{operationId}:{version}', 'accept:{id}:{page}',
    ] as $name) {
        $expected['ADMIN'][] = 'callback:ari7:'.$name;
    }
    // ARI-03C: read-only Cloud/Node/Host/DNS impact audit, Admin Bot only.
    $expected['ADMIN'][] = 'callback:ari6:impact:{id}:{page}';
    // ARI-03B: staged, root-confirmed one-shot Cloud IPv4 change, never Sales.
    foreach ([
        'begin:{id}:{page}', 'apply:{id}:{page}:{token}',
        'cancel:{id}:{page}:{token}', 'status:{id}:{page}',
        'reconcile:{id}:{page}', 'review:{id}:{page}',
        'close:{id}:{page}:{token}',
    ] as $name) {
        $expected['ADMIN'][] = 'callback:ari5:'.$name;
    }
    // ARI-03A: private GET-only IPv4 change preview (no provider writes).
    $expected['ADMIN'][] = 'callback:ari4:preview:{id}:{page}';
    // ARI-02B: local Cloud-to-Node mapping confirmation is root-only.
    foreach ([
        'nodes:{id}:{parent}:{page}', 'pick:{id}:{parent}:{index}:{token}',
        'unlink:{id}:{parent}', 'apply:{token}', 'cancel:{token}:{id}:{parent}',
    ] as $name) {
        $expected['ADMIN'][] = 'callback:ari3:'.$name;
    }
    // ARI-02A: GET-only private trusted-root Cloud inventory/UI, Admin Bot only.
    foreach ([
        'list:{page}', 'view:{id}:{page}', 'cost:{id}:{page}',
        'history:{id}:{listPage}:{page}', 'dc', 'plans:{datacenter}:{page}',
    ] as $name) {
        $expected['ADMIN'][] = 'callback:ari2:'.$name;
    }
    // FIP-01: Cloud Floating IP reads are private Admin-only routes.
    $expected['ADMIN'][] = 'callback:fip:list:{page}';
    $expected['ADMIN'][] = 'callback:fip:view:{id}:{page}';
    $expected['ADMIN'][] = 'callback:fip:catalog:{page}';
    $expected['ADMIN'][] = 'callback:fip2:buy:{dc}';
    $expected['ADMIN'][] = 'callback:fip2:targets:{id}:{page}';
    $expected['ADMIN'][] = 'callback:fip2:assign:{id}:{server}';
    $expected['ADMIN'][] = 'callback:fip2:prepare:{id}:{operation}';
    $expected['ADMIN'][] = 'callback:fip2:confirm:{id}:{token}';
    $expected['ADMIN'][] = 'callback:fip2:cancel:{id}:{token}';
    $expected['ADMIN'][] = 'callback:fip2:history:{before}';
    $expected['ADMIN'][] = 'callback:fip2:status:{id}';
    $expected['ADMIN'][] = 'callback:fip2:check:{id}';
    $expected['ADMIN'][] = 'callback:fip2:review:{id}';
    $expected['ADMIN'][] = 'callback:fip2:close:{id}';
    $expected['ADMIN'][] = 'callback:fip3:guest:{id}:{operation}';
    $expected['ADMIN'][] = 'callback:f4:list:{uuid}:{page}';
    $expected['ADMIN'][] = 'callback:f4:pick:{uuid}:{id}';
    // Smart rotation is private Admin only.
    foreach (['begin:{uuid}', 'pick:{uuid}:{id}', 'confirm:{id}:{token}', 'cancel:{id}:{token}', 'status:{id}', 'resume:{id}', 'inspect:{id}', 'close:{id}', 'accept:{id}'] as $route) {
        $expected['ADMIN'][] = 'callback:f5:'.$route;
    }
    // SUP-DIAG-01: root-only, owner-verified customer diagnostics never register in Sales.
    $expected['ADMIN'][] = 'callback:sd:{kind}:{id}:{orderId}:{userPage}:{mode}:{servicePage}:{days}';
    $expected['SALES'][] = 'photo:*';
    $files = [
        'ADMIN' => 'app/Interfaces/Telegram/routes/admin.php',
        'SALES' => 'app/Interfaces/Telegram/routes/legacy_sales.php',
        'SHARED' => 'app/Interfaces/Telegram/routes/shared.php',
    ];

    // CLOSE-01 removes the legacy typed bank review routes from the Admin
    // registry while preserving the immutable historical MB-01 inventory.
    $expected['ADMIN'] = array_values(array_diff($expected['ADMIN'], [
        'command:bankconfirm {claim} {reference}',
        'callback:bank:choose:{claim}:{decision}',
    ]));

    foreach ($files as $owner => $path) {
        $actual = mb03Registrations($path);
        sort($expected[$owner]);
        sort($actual);

        expect($actual)->toBe($expected[$owner]);
    }

    expect(mb03Registrations('app/Interfaces/Telegram/routes/legacy_text.php'))
        ->toBe(['text:{volume}']);

    $legacy = mb03Registrations('routes/telegram.php');
    $all = array_merge($expected['ADMIN'], $expected['SALES'], $expected['SHARED'], ['text:{volume}']);
    sort($legacy);
    sort($all);

    expect($legacy)->toBe($all)
        ->and(count($legacy))->toBe(466)
        ->and(count(array_unique($legacy)))->toBe(466);
});

it('keeps Sales identity, navigation and buyer routes isolated from Admin callbacks', function (): void {
    expect(mb03Registrations('app/Interfaces/Telegram/routes/sales.php'))->toBe([
        'command:start {payload}',
        'command:start',
        'command:menu',
        'command:live',
        'callback:sales:live',
        'command:buy',
        'command:account',
        'command:link {code}',
        'callback:sales:ann:list',
        'callback:sales:ann:view:{id}',
        'callback:sales:home',
        'callback:sales:buy:simple:{page}',
        'callback:sales:buy',
        'callback:sales:home:{page}',
        'callback:sales:invite:simple',
        'callback:sales:invite',
        'command:invite',
        'callback:sales:support:simple',
        'callback:sales:support',
        'command:help',
        'command:cancel',
        'callback:sales:help:simple:{page}',
        'callback:sales:help:{page}',
        'callback:sales:health:simple:{cursor}',
        'callback:sales:health:{cursor}',
        'callback:sales:report:simple:{days}',
        'callback:sales:report:{days}',
        'callback:sales:wallet:simple',
        'callback:sales:wallet',
        'callback:sales:wallet:topup',
        'callback:sales:wallet:topup:shortfall:{id}',
        'callback:sales:wallet:topup:quick:{toman}',
        'callback:sales:wallet:topup:custom',
        'callback:sales:wallet:topup:new',
        'callback:sales:wallet:topup:resume:{id}',
        'callback:sales:wallet:topup:receipt:{id}',
        'callback:sales:wallet:topup:back:{id}',
        'callback:sales:wallet:topup:cancel',
        'callback:sales:panel:hub',
        'callback:sales:panel:request',
        'callback:sales:panel:accept',
        'callback:sales:panel:phone:show',
        'callback:sales:panel:confirm',
        'callback:sales:panel:cancel',
        'callback:sales:account:simple',
        'callback:sales:account',
        'callback:sales:join',
        'command:catalog',
        'command:reports',
        'command:builder',
        'callback:menu:home',
        'callback:menu:plan-catalog',
        'callback:sales:catalog:simple:{page}',
        'callback:sales:catalog:preview:simple:{id}:{page}',
        'callback:sales:catalog:preview:{id}:{page}',
        'callback:catalog:list:{page}',
        'callback:catalog:detail:{id}:{page}',
        'callback:menu:builder',
        'callback:builder:list:{page}',
        'callback:builder:detail:{id}:{page}',
        'callback:builder:days:{id}:{gb}:{page}',
        'callback:builder:customdays:{id}:{gb}:{page}',
        'callback:builder:quote:simple:{id}:{gb}:{days}:{page}',
        'callback:builder:quote:{id}:{gb}:{days}:{page}',
        'callback:builder:custom:{id}:{page}',
        'callback:builder:cancel',
        'command:trial',
        'callback:sales:trial:simple',
        'callback:sales:trial',
        'callback:sales:trial:contact',
        'callback:sales:trial:phone:show',
        'callback:sales:trial:confirm:{token}',
        'callback:sales:trial:cancel',
        'callback:sales:trial:link',
        'contact:*',
        'text:(?!/){volume}',
        'fallback:*',
        'command:orders',
        'callback:sales:checkout:preview:{id}:{days}:{gb}',
        'callback:sales:checkout:new:{source}',
        'callback:sales:checkout:commit:{token}',
        'callback:sales:walletpay:confirm:{id}:{token}',
        'callback:sales:walletpay:cancel:{id}',
        'callback:sales:checkout:wallet:{id}',
        'callback:sales:checkout:name:cancel',
        'callback:sales:checkout:phone:cancel',
        'callback:sales:checkout:orders:simple',
        'callback:sales:checkout:orders',
        'callback:sales:checkout:view:{id}',
        'callback:sales:payment:start:{id}',
        'callback:sales:payment:receipt:{id}',
        'photo:*',
        'command:subscriptions',
        'callback:sales:subs:list:{cursor}',
        'callback:sales:subs:similar-buy:{id}:{cursor}',
        'callback:sales:subs:similar:{id}:{cursor}',
        'callback:sales:subs:view:{id}:{cursor}',
        'callback:sales:subs:rich:{id}:{cursor}',
        'callback:sales:subs:simple:{id}:{cursor}',
        'callback:sales:subs:page:{id}:{cursor}',
        'callback:sales:subs:link:{id}:{cursor}',
        'callback:sales:subs:search:start',
        'callback:sales:subs:search:simple:{cursor}',
        'callback:sales:subs:search:page:{cursor}',
        'callback:sales:subs:search:detail:{id}:{cursor}:{mode}',
        'callback:sales:subs:search:cancel',
        'callback:sales:subs:phone:edit:{id}:{cursor}',
        'callback:sales:subs:phone:remove:{id}:{cursor}',
        'callback:sales:subs:phone:clear:{id}:{cursor}',
        'callback:sales:subs:phone:cancel',
        'callback:sales:subs:label:edit:{id}:{cursor}',
        'callback:sales:subs:label:remove:{id}:{cursor}',
        'callback:sales:subs:label:clear:{id}:{cursor}',
        'callback:sales:subs:label:cancel',
        'callback:sales:subs:renew:simple:{id}:{cursor}',
        'callback:sales:subs:renew:{id}:{cursor}',
        'callback:sales:subs:renew:checkout:{id}:{cursor}',
    ]);

    $runtime = file_get_contents(app_path('Interfaces/Telegram/Processing/SalesTelegramRuntime.php'));
    expect($runtime)->toContain("require __DIR__.'/../routes/sales.php'")
        ->not->toContain("require base_path('routes/telegram.php')");

    config()->set('telegram.sales.token', '12345678:sales-secret');
    $sales = app(SalesTelegramRuntime::class)->make();
    expect($sales->getBotId())->toBe(12345678);
});

it('does not execute forged Admin callbacks delivered to an enabled, isolated Sales webhook', function (): void {
    config()->set('telegram.webhook_secret', 'admin_secret_1234');
    config()->set('nutgram.token', '87654321:admin-secret');
    config()->set('telegram.sales.enabled', true);
    config()->set('telegram.sales.token', '12345678:sales-secret');
    config()->set('telegram.sales.webhook_secret', 'sales_secret_5678');

    $user = User::factory()->create();
    TelegramAccount::query()->create([
        'user_id' => $user->getKey(),
        'telegram_user_id' => 42424242,
    ]);

    $beforeRoles = $user->getRoleNames()->all();

    // Unknown callbacks now send safe guidance. Use the real Sales registry
    // with a fake Telegram transport rather than calling Telegram from CI.
    app()->instance(ProcessSalesTelegramUpdate::class, new class implements ProcessSalesTelegramUpdate
    {
        public function handle(): void
        {
            $bot = Nutgram::fake();
            require base_path('app/Interfaces/Telegram/routes/sales.php');
            $id = (int) request()->input('callback_query.from.id');
            $bot->setCommonUser(TelegramUser::make($id, false, 'Test'));
            $bot->setCommonChat(Chat::make($id, ChatType::PRIVATE));
            $bot->hearCallbackQueryData((string) request()->input('callback_query.data'))->reply()
                ->assertCalled('answerCallbackQuery')->assertCalled('editMessageText');
        }
    });

    foreach (['rbac:apply:aaaa', 'users:apply:bbbb', 'product:apply:cccc', 'bank:apply:dddd', 'menu:admin:servers', 'servers:refresh'] as $offset => $forged) {
        $this->postJson('/api/telegram/sales/webhook', [
            'update_id' => 92000 + $offset,
            'callback_query' => [
                'id' => 'forged-'.$offset,
                'from' => ['id' => 42424242, 'first_name' => 'Test', 'is_bot' => false],
                'message' => [
                    'message_id' => 5,
                    'date' => time(),
                    'chat' => ['id' => 42424242, 'type' => 'private'],
                ],
                'chat_instance' => 'test-instance',
                'data' => $forged,
            ],
        ], ['X-Telegram-Bot-Api-Secret-Token' => 'sales_secret_5678'])
            ->assertNoContent();
    }

    expect($user->fresh()->getRoleNames()->all())->toBe($beforeRoles)
        ->and(DB::table('telegram_updates')->where('bot_key', 'sales')->where('status', 'processed')->count())->toBe(6);
});
