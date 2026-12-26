<?php

declare(strict_types=1);

use App\Interfaces\Telegram\Notifications\CampaignMessage;
use App\Interfaces\Telegram\Notifications\CrmCampaign;
use App\Interfaces\Telegram\Notifications\CrmPrivateCampaignPilot;
use App\Interfaces\Telegram\Notifications\DispatchTelegramNotification;
use App\Interfaces\Telegram\Notifications\QueueCrmCampaignBatch;
use App\Interfaces\Telegram\Notifications\TelegramNotificationSender;
use App\Interfaces\Telegram\Processing\ProcessSalesTelegramUpdate;
use App\Interfaces\Telegram\Processing\ProcessTelegramUpdate;
use App\Interfaces\Web\CRM\Analytics;
use App\Modules\Billing\Application\BrowseCustomerWallets;
use App\Modules\Billing\Application\CreditVerifiedAdminBankTopup;
use App\Modules\Billing\Application\ReadAdminCashReceipts;
use App\Modules\Billing\Application\ReadAdminWalletSummary;
use App\Modules\Billing\Application\ReadWalletDailyAverage;
use App\Modules\Identity\Application\ExportCrmDirectory;
use App\Modules\Identity\Application\ManageCrmSavedFilters;
use App\Modules\Identity\Application\PreviewCrmCampaignAudience;
use App\Modules\Identity\Application\ReadCrmAnalytics;
use App\Modules\Identity\Application\ReadCrmDirectory;
use App\Modules\Identity\Application\ReadCrmInteractions;
use App\Modules\Identity\Application\ReadCrmProfile;
use App\Modules\Identity\Application\ReadCrmResellerPerformance;
use App\Modules\Identity\Application\RecordIdentityAudit;
use App\Modules\Identity\Infrastructure\Models\TelegramAccount;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Sales\Application\ReadAdminBusinessReport;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Livewire\Mechanisms\HandleRequests\HandleRequests;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->withoutVite();
    $this->travelTo(Carbon::parse('2026-11-27 12:00:00', 'Asia/Tehran')->utc());
    config()->set('denagate_crm.host', 'crm.denagate.ir');
    config()->set('super_admin.telegram_ids', ['997101', '997102']);
    foreach (['member', 'reseller', 'admin', 'super-admin'] as $role) {
        Role::findOrCreate($role, 'web');
    }
    Http::preventStrayRequests();
});

function crm01bUser(string $role, array $attributes = []): User
{
    $user = User::factory()->create($attributes);
    $user->syncRoles([$role]);
    if ($role === 'super-admin') {
        TelegramAccount::query()->create(['user_id' => $user->id, 'telegram_user_id' => 997101]);
    }

    return $user;
}

/** @return array<string, mixed> */
function crm01bSecondFactor(User $user): array
{
    return [
        'identity.telegram_second_factor' => [
            'user_id' => $user->id,
            'telegram_user_id' => '997101',
            'method' => 'telegram_oidc',
            'verified_at' => now()->timestamp,
        ],
    ];
}

function crm01bFilters(array $overrides = []): array
{
    return array_replace([
        'period' => 'all',
        'search' => '',
        'status' => 'all',
        'telegram' => 'all',
        'purchase' => 'all',
        'phone' => 'all',
        'orderStatus' => 'all',
        'sort' => 'revenue_rials',
        'direction' => 'desc',
        'page' => 1,
    ], $overrides);
}

function crm01bOrder(User $buyer, ?string $category, int $rials, string $status = 'fulfilled', bool $settle = true): int
{
    $order = (int) DB::table('sales_orders')->insertGetId([
        'buyer_user_id' => $buyer->id,
        'buyer_category' => $category,
        'idempotency_key' => bin2hex(random_bytes(16)),
        'product_slug' => 'crm-fixture',
        'product_name' => 'CRM fixture',
        'duration_days' => 30,
        'traffic_gb' => 20,
        'public_price_rials' => $rials,
        'discount_percent' => 0,
        'discount_rials' => 0,
        'total_price_rials' => $rials,
        'status' => $status,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    if ($settle) {
        $journal = DB::table('billing_journals')->insertGetId([
            'kind' => 'purchase',
            'idempotency_key' => 'crm-fixture-'.$order,
            'created_at' => now(),
        ]);
        DB::table('sales_order_settlements')->insert([
            'sales_order_id' => $order,
            'billing_journal_id' => $journal,
            'method' => 'wallet',
            'amount_rials' => $rials,
            'settled_at' => now(),
        ]);
    }

    return $order;
}

it('shows verified cash separately from sales and current ledger balances across CRM date filters', function (): void {
    config()->set('billing.topups_enabled', true);
    $root = crm01bUser('super-admin');
    $member = crm01bUser('member');
    $reseller = crm01bUser('reseller');
    $reseller->assignRole('member');
    $credit = app(CreditVerifiedAdminBankTopup::class);
    $topup = $credit->handle($root->id, $member->id, 1_000_000, 'CRMFINMEMBER', 'Fixture verified credit');
    $this->travelTo(Carbon::parse('2026-11-26 23:59:59', 'Asia/Tehran')->utc());
    $credit->handle($root->id, $reseller->id, 2_000_000, 'CRMFINRESELLER', 'Fixture verified credit');
    $this->travelTo(Carbon::parse('2026-11-27 12:00:00', 'Asia/Tehran')->utc());
    $reseller->forceFill(['is_active' => false])->save();

    $wallet = (int) DB::table('billing_wallets')->where('user_id', $member->id)->value('id');
    $correction = DB::table('billing_journals')->insertGetId([
        'wallet_id' => $wallet, 'kind' => 'topup_amount_correction',
        'idempotency_key' => 'topup_amount_correction:'.$topup, 'created_at' => now(),
    ]);
    DB::table('billing_postings')->insert([
        ['journal_id' => $correction, 'wallet_id' => $wallet, 'account_code' => 'wallet_liability', 'side' => 'debit', 'amount_rials' => 100_000],
        ['journal_id' => $correction, 'wallet_id' => null, 'account_code' => 'cash_clearing', 'side' => 'credit', 'amount_rials' => 100_000],
    ]);
    DB::table('billing_topup_amount_corrections')->insert([
        'topup_id' => $topup, 'billing_journal_id' => $correction,
        'verified_amount_rials' => 900_000, 'adjustment_amount_rials' => 100_000,
        'corrected_by' => $root->id, 'reason' => 'Fixture correction', 'created_at' => now(),
    ]);
    $order = crm01bOrder($member, 'direct', 300_000);
    $journal = DB::table('sales_order_settlements')->where('sales_order_id', $order)->value('billing_journal_id');
    DB::table('billing_postings')->insert([
        ['journal_id' => $journal, 'wallet_id' => $wallet, 'account_code' => 'wallet_liability', 'side' => 'debit', 'amount_rials' => 300_000],
        ['journal_id' => $journal, 'wallet_id' => null, 'account_code' => 'order_liability', 'side' => 'credit', 'amount_rials' => 300_000],
    ]);
    DB::table('billing_topups')->insert([
        'wallet_id' => $wallet, 'request_key' => 'crm-fin-pending', 'amount_rials' => 500_000,
        'status' => 'submitted', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $reader = app(ReadCrmDirectory::class);
    $today = $reader->handle($root->id, 'dashboard', crm01bFilters(['period' => 'today']));
    $yesterday = $reader->handle($root->id, 'dashboard', crm01bFilters(['period' => 'yesterday']));
    $custom = $reader->handle($root->id, 'dashboard', crm01bFilters(['period' => 'custom', 'from' => '2026-11-26', 'until' => '2026-11-27']));
    $legacy = app(ReadAdminCashReceipts::class)->handle($root->id, '7');
    expect($today['cash']['cashInRials'])->toBe(900_000)
        ->and($today['cash']['topupsRials'])->toBe(900_000)
        ->and($today['totalRials'])->toBe(300_000)
        ->and($yesterday['cash']['cashInRials'])->toBe(2_000_000)
        ->and($yesterday['totalRials'])->toBe(0)
        ->and($custom['cash']['cashInRials'])->toBe(2_900_000)
        ->and($custom['cash']['cashInRials'])->toBe($legacy['cashInRials'])
        ->and($custom['totalRials'])->toBe($legacy['salesRials'])
        ->and($today['wallets']['balanceRials'])->toBe(2_600_000)
        ->and($today['wallets']['memberBalanceRials'])->toBe(600_000)
        ->and($today['wallets']['resellerBalanceRials'])->toBe(2_000_000)
        ->and($today['wallets'])->toBe($yesterday['wallets'])
        ->and($today['wallets'])->toBe(app(ReadAdminWalletSummary::class)->handle($root->id));
    $this->actingAs($root, 'web')->withSession(crm01bSecondFactor($root))->get('https://crm.denagate.ir/admin/crm')
        ->assertOk()->assertSee('مجموع واریزی‌های تأییدشده')
        ->assertSee('۲۹۰٬۰۰۰ تومان')->assertSee('۲۶۰٬۰۰۰ تومان')->assertSee('اعتبار نمایندگان');
    expect(fn () => app(ReadAdminCashReceipts::class)->incomingTotalsBetween($member->id, now()->subDay(), now()))
        ->toThrow(AuthorizationException::class);
    Http::assertNothingSent();
});

it('separates commercial account cohorts, canonical sales and downstream contact counts', function (): void {
    $root = crm01bUser('super-admin');
    $member = crm01bUser('member');
    $reseller = crm01bUser('reseller');
    $reseller->assignRole('member');
    $other = crm01bUser('reseller', ['is_active' => false]);
    $admin = crm01bUser('admin');
    $admin->assignRole('reseller');

    crm01bOrder($member, 'direct', 100_000);
    $first = crm01bOrder($reseller, 'reseller', 200_000);
    $second = crm01bOrder($reseller, 'reseller', 300_000);
    $unknown = crm01bOrder($other, null, 900_000);
    $pending = crm01bOrder($reseller, 'reseller', 800_000, 'pending_payment', false);
    crm01bOrder($reseller, 'reseller', 700_000, 'refunded');
    foreach ([$first, $second, $unknown] as $order) {
        DB::table('sales_service_customer_labels')->insert(['sales_order_id' => $order, 'phone' => '+989121234567', 'label' => 'مشتری']);
    }
    DB::table('sales_service_customer_labels')->insert(['sales_order_id' => $pending, 'phone' => null, 'label' => 'بدون شماره']);

    $reader = app(ReadCrmDirectory::class);
    $dashboard = $reader->handle($root->id, 'dashboard', crm01bFilters());
    expect($dashboard['customers'])->toBe(1)
        ->and($dashboard['resellers'])->toBe(2)
        ->and($dashboard['phones'])->toBe(2)
        ->and($dashboard['nameOnly'])->toBe(1)
        ->and($dashboard['purchasedPhones'])->toBe(2)
        ->and($dashboard['purchasedNameOnly'])->toBe(0)
        ->and($dashboard['totalRials'])->toBe(1_500_000)
        ->and($dashboard['channels']['unknown']['revenueRials'])->toBe(900_000)
        ->and((int) $dashboard['top']->first()->revenue_rials)->toBe(500_000);

    $canonical = app(ReadAdminBusinessReport::class)->settledTotalsBetween($root->id, Carbon::parse('1970-01-01', 'UTC'), Carbon::now('UTC')->addDay());
    expect($dashboard['totalRials'])->toBe($canonical['revenueRials']);

    $members = $reader->handle($root->id, 'customers', crm01bFilters())['rows'];
    expect($members->total())->toBe(1)->and((int) $members->items()[0]->id)->toBe($member->id);
    $rank = $reader->handle($root->id, 'resellers', crm01bFilters())['rows'];
    expect($rank->total())->toBe(2)
        ->and((int) $rank->items()[0]->id)->toBe($reseller->id)
        ->and((int) $rank->items()[1]->revenue_rials)->toBe(0);
    $contacts = $reader->handle($root->id, 'contacts', crm01bFilters(['reseller' => $reseller->id, 'purchase' => 'no']))['rows'];
    expect($contacts->total())->toBe(1)->and((int) $contacts->items()[0]->order_id)->toBe($pending);
    $grouped = $reader->handle($root->id, 'contacts', crm01bFilters(['groupContacts' => true]))['rows'];
    expect($grouped->total())->toBe(3)
        ->and((int) collect($grouped->items())->firstWhere('reseller_id', $reseller->id)->reseller_id)->toBe($reseller->id);
    expect(collect($grouped->items())->filter(fn ($row) => $row->phone === '+989121234567')->count())->toBe(2)
        ->and((int) collect($grouped->items())->max('records_count'))->toBe(2);
    Http::assertNothingSent();
});

it('requires a freshly trusted root for every CRM read and every page', function (): void {
    $root = crm01bUser('super-admin');
    $member = crm01bUser('member');
    foreach (['', '/customers', '/resellers', '/reseller-customers'] as $path) {
        $url = 'https://crm.denagate.ir/admin/crm'.$path;
        $this->actingAs($member, 'web')->get($url)->assertForbidden();
        $this->actingAs($root, 'web')->withSession(crm01bSecondFactor($root))->get($url)->assertOk();
    }

    $root->syncRoles(['reseller']);
    expect(fn () => app(ReadCrmDirectory::class)->handle($root->id, 'dashboard', crm01bFilters()))
        ->toThrow(AuthorizationException::class);
});

it('applies bounded server-side search and pagination to direct accounts', function (): void {
    $root = crm01bUser('super-admin');
    foreach (range(1, 51) as $index) {
        crm01bUser('member', ['name' => 'Fixture '.$index]);
    }
    crm01bUser('member', ['name' => 'Different', 'is_active' => false]);
    $reader = app(ReadCrmDirectory::class);
    $filters = crm01bFilters(['search' => 'Fixture', 'status' => 'active', 'sort' => 'id']);
    $first = $reader->handle($root->id, 'customers', $filters)['rows'];
    $second = $reader->handle($root->id, 'customers', [...$filters, 'page' => 2])['rows'];
    expect($first->total())->toBe(51)
        ->and($first->perPage())->toBe(50)
        ->and($first->count())->toBe(50)
        ->and($first->lastPage())->toBe(2)
        ->and($second->count())->toBe(1)
        ->and(collect($first->items())->pluck('id')->intersect(collect($second->items())->pluck('id'))->isEmpty())->toBeTrue();
    expect($reader->handle($root->id, 'customers', [...$filters, 'search' => 'No matching account'])['rows']->total())->toBe(0);
    expect(fn () => $reader->handle($root->id, 'customers', crm01bFilters(['sort' => 'invalid'])))
        ->toThrow(ValidationException::class);
});

it('rechecks authority on real Livewire requests from all three new directories', function (): void {
    $root = crm01bUser('super-admin');
    $this->actingAs($root, 'web')->withSession(crm01bSecondFactor($root));
    $updateUrl = 'https://crm.denagate.ir'.app(HandleRequests::class)->getUpdateUri();
    foreach (['customers', 'resellers', 'reseller-customers'] as $path) {
        $html = $this->get('https://crm.denagate.ir/admin/crm/'.$path)->assertOk()->getContent() ?: '';
        expect(preg_match('/wire:snapshot="([^"]+)"/', $html, $matches))->toBe(1);
        $snapshot = htmlspecialchars_decode($matches[1], ENT_QUOTES);
        $payload = ['components' => [['snapshot' => $snapshot, 'updates' => ['search' => 'Fixture'], 'calls' => []]]];
        $this->postJson($updateUrl, $payload, ['X-Livewire' => 'true'])->assertOk();
        config()->set('super_admin.telegram_ids', ['997102', '997103']);
        $this->postJson($updateUrl, $payload, ['X-Livewire' => 'true'])->assertForbidden();
        config()->set('super_admin.telegram_ids', ['997101', '997102']);
    }
});

/** @return array<string, mixed> */
function crm01cFilters(array $overrides = []): array
{
    return array_replace([
        'tab' => 'overview',
        'period' => 'all',
        'status' => 'all',
        'search' => '',
        'phone' => 'all',
        'purchase' => 'all',
        'groupContacts' => false,
        'page' => 1,
    ], $overrides);
}

it('scopes CRM profiles, canonical settlement history and contacts to their account', function (): void {
    $root = crm01bUser('super-admin');
    $member = crm01bUser('member');
    $reseller = crm01bUser('reseller');
    $other = crm01bUser('reseller');
    $order = crm01bOrder($reseller, 'reseller', 200_000);
    $unknown = crm01bOrder($reseller, null, 100_000);
    $pending = crm01bOrder($reseller, 'reseller', 900_000, 'pending_payment', false);
    $foreign = crm01bOrder($other, 'reseller', 500_000);
    foreach ([$order, $pending, $foreign] as $id) {
        DB::table('sales_service_customer_labels')->insert(['sales_order_id' => $id, 'label' => 'Fixture', 'phone' => '+989121234567']);
    }
    $reader = app(ReadCrmProfile::class);
    $overview = $reader->handle($root->id, $reseller->id, true, crm01cFilters());
    expect($overview['summary']['reseller'])->toBe(200_000)
        ->and($overview['summary']['unknown'])->toBe(100_000)
        ->and($overview['summary']['noContact'])->toBe(1)
        ->and($overview['summary']['phones'])->toBe(1)
        ->and($overview['walletState'])->toBe('missing')
        ->and($overview['wallet'])->toBeNull();
    $orders = $reader->handle($root->id, $reseller->id, true, crm01cFilters(['tab' => 'orders', 'status' => 'pending_payment']))['rows'];
    expect($orders->total())->toBe(1)->and((int) $orders->items()[0]->id)->toBe($pending);
    $payments = $reader->handle($root->id, $reseller->id, true, crm01cFilters(['tab' => 'payments']))['rows'];
    expect($payments->total())->toBe(2)
        ->and(collect($payments->items())->pluck('order_id')->map(fn ($id) => (int) $id)->all())->toContain($order, $unknown);
    $contacts = $reader->handle($root->id, $reseller->id, true, crm01cFilters(['tab' => 'contacts', 'groupContacts' => true]))['rows'];
    expect($contacts->total())->toBe(1)->and((int) $contacts->items()[0]->records_count)->toBe(2);
    expect(fn () => $reader->handle($root->id, $reseller->id, false, crm01cFilters()))->toThrow(NotFoundHttpException::class);
    expect(fn () => $reader->handle($member->id, $reseller->id, true, crm01cFilters()))->toThrow(AuthorizationException::class);
    Http::assertNothingSent();
});

it('renders CRM account profiles only for trusted roots and rejects incorrect cohorts', function (): void {
    $root = crm01bUser('super-admin');
    $member = crm01bUser('member');
    $reseller = crm01bUser('reseller');
    $base = 'https://crm.denagate.ir/admin/crm';
    $this->actingAs($member, 'web')->get($base.'/customers/'.$member->id)->assertForbidden();
    $this->actingAs($root, 'web')->withSession(crm01bSecondFactor($root))->get($base.'/customers/'.$member->id)->assertOk()->assertSee('پرونده مشتری');
    $this->get($base.'/resellers/'.$reseller->id)->assertOk()->assertSee('پرونده نماینده');
    $this->get($base.'/customers/'.$reseller->id)->assertNotFound();
    $this->get($base.'/resellers/'.$member->id)->assertNotFound();
    $this->get($base.'/customers/'.$root->id)->assertNotFound();
    $this->get($base.'/customers/99999999')->assertNotFound();
    Http::assertNothingSent();
});

it('rejects profile snapshot tampering and rechecks the trusted root on updates', function (): void {
    $root = crm01bUser('super-admin');
    $member = crm01bUser('member');
    $page = $this->actingAs($root, 'web')->withSession(crm01bSecondFactor($root))->get('https://crm.denagate.ir/admin/crm/customers/'.$member->id)->assertOk();
    $html = $page->getContent() ?: '';
    expect(preg_match('/wire:snapshot="([^"]+)"/', $html, $matches))->toBe(1);
    $snapshot = htmlspecialchars_decode($matches[1], ENT_QUOTES);
    $url = 'https://crm.denagate.ir'.app(HandleRequests::class)->getUpdateUri();
    $payload = ['components' => [['snapshot' => $snapshot, 'updates' => ['tab' => 'orders'], 'calls' => []]]];
    $this->postJson($url, $payload, ['X-Livewire' => 'true'])->assertOk();
    config()->set('app.debug', false);
    $tampered = json_decode($snapshot, true, flags: JSON_THROW_ON_ERROR);
    $tampered['data']['subjectId'] = $root->id;
    $this->postJson($url, ['components' => [['snapshot' => json_encode($tampered, JSON_THROW_ON_ERROR), 'updates' => [], 'calls' => []]]], ['X-Livewire' => 'true'])->assertStatus(419);
    config()->set('super_admin.telegram_ids', ['997102', '997103']);
    $this->postJson($url, $payload, ['X-Livewire' => 'true'])->assertForbidden();
    Http::assertNothingSent();
});

it('returns only local linked services for the selected customer and never calls the provider', function (): void {
    $root = crm01bUser('super-admin');
    $member = crm01bUser('member');
    $other = crm01bUser('member');
    $own = crm01bOrder($member, 'direct', 100_000);
    $foreign = crm01bOrder($other, 'direct', 200_000);
    foreach ([$own, $foreign] as $order) {
        $subscription = DB::table('provisioning_subscriptions')->insertGetId([
            'reference' => 'crm-local-'.$order,
            'remote_username' => 'crm-local-'.$order,
            'state' => 'active',
            'last_operation_key' => 'crm-local-'.$order,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('provisioning_order_links')->insert([
            'sales_order_id' => $order,
            'provisioning_subscription_id' => $subscription,
        ]);
    }
    $rows = app(ReadCrmProfile::class)->handle($root->id, $member->id, false, crm01cFilters(['tab' => 'services']))['rows'];
    expect($rows->total())->toBe(1)
        ->and((int) $rows->items()[0]->id)->toBe($own)
        ->and($rows->items()[0]->state)->toBe('active')
        ->and((array) $rows->items()[0])->not->toHaveKey('remote_username');
    Http::assertNothingSent();
});

it('renders real profile links for populated directories and dashboard', function (): void {
    $root = crm01bUser('super-admin');
    $member = crm01bUser('member');
    $reseller = crm01bUser('reseller');
    crm01bOrder($reseller, 'reseller', 100_000);
    $base = 'https://crm.denagate.ir/admin/crm';
    $this->actingAs($root, 'web')->withSession(crm01bSecondFactor($root))->get($base.'/customers')->assertOk()->assertSee($base.'/customers/'.$member->id, false);
    $this->get($base.'/resellers')->assertOk()->assertSee($base.'/resellers/'.$reseller->id, false);
    $this->get($base)->assertOk()->assertSee($base.'/resellers/'.$reseller->id, false);
});

it('restores customer and reseller directory criteria and page through an explicit profile return link', function (): void {
    $root = crm01bUser('super-admin');
    $member = crm01bUser('member', ['name' => 'Return fixture customer']);
    $reseller = crm01bUser('reseller', ['name' => 'Return fixture reseller']);
    crm01bOrder($member, 'direct', 100_000);
    crm01bOrder($reseller, 'reseller', 200_000);
    $base = 'https://crm.denagate.ir/admin/crm';
    $url = 'https://crm.denagate.ir'.app(HandleRequests::class)->getUpdateUri();
    $this->actingAs($root, 'web')->withSession(crm01bSecondFactor($root));
    foreach (['customers' => $member, 'resellers' => $reseller] as $section => $account) {
        $html = $this->get($base.'/'.$section)->assertOk()->getContent() ?: '';
        expect(preg_match('/wire:snapshot="([^"]+)"/', $html, $matches))->toBe(1);
        $response = $this->postJson($url, ['components' => [[
            'snapshot' => htmlspecialchars_decode($matches[1], ENT_QUOTES),
            'updates' => [
                'period' => 'custom', 'from' => '2026-11-27', 'until' => '2026-11-27',
                'registeredFrom' => '2026-11-27', 'search' => 'Return fixture', 'status' => 'active',
                'purchase' => 'yes', 'advancedMode' => 'or',
                'advancedConditions' => [['field' => 'orders', 'operator' => 'gte', 'value' => '1']],
                'sortBy' => ['column' => 'name', 'direction' => 'asc'],
            ],
            'calls' => [['path' => '', 'method' => 'setPage', 'params' => [2]]],
        ]]], ['X-Livewire' => 'true'])->assertOk();
        $response = $this->postJson($url, ['components' => [[
            'snapshot' => $response->json('components.0.snapshot'),
            'updates' => [],
            'calls' => [['path' => '', 'method' => 'openProfile', 'params' => [$account->id]]],
        ]]], ['X-Livewire' => 'true'])->assertOk();
        $redirect = $response->json('components.0.effects.redirect');
        expect($redirect)->toStartWith($base.'/'.$section.'/'.$account->id.'?return=')
            ->not->toContain('Return fixture');
        $token = substr($redirect, strrpos($redirect, '=') + 1);
        $returnUrl = $base.'/'.$section.'?return='.$token;
        $this->get($redirect)->assertOk()->assertSee($returnUrl, false)->assertSee('خط زمانی');
        $html = $this->get($returnUrl)->assertOk()->getContent() ?: '';
        expect(preg_match('/wire:snapshot="([^"]+)"/', $html, $matches))->toBe(1);
        $state = json_decode(htmlspecialchars_decode($matches[1], ENT_QUOTES), true, flags: JSON_THROW_ON_ERROR)['data'];
        expect($state['period'])->toBe('custom')
            ->and($state['from'])->toBe('2026-11-27')
            ->and($state['until'])->toBe('2026-11-27')
            ->and($state['registeredFrom'])->toBe('2026-11-27')
            ->and($state['search'])->toBe('Return fixture')
            ->and($state['status'])->toBe('active')
            ->and($state['purchase'])->toBe('yes')
            ->and($state['advancedMode'])->toBe('or')
            ->and($state['advancedConditions'][0][0][0])->toBe(['field' => 'orders', 'operator' => 'gte', 'value' => '1'])
            ->and($state['sortBy'][0]['column'])->toBe('name')
            ->and($state['sortBy'][0]['direction'])->toBe('asc')
            ->and($state['paginators'][0]['page'])->toBe(2);

        $plain = $this->get($base.'/'.$section.'/'.$account->id)->assertOk()->getContent() ?: '';
        expect($plain)->not->toContain($returnUrl);
        $html = $this->get($base.'/'.$section.'?return=invalid')->assertOk()->getContent() ?: '';
        expect(preg_match('/wire:snapshot="([^"]+)"/', $html, $matches))->toBe(1);
        $state = json_decode(htmlspecialchars_decode($matches[1], ENT_QUOTES), true, flags: JSON_THROW_ON_ERROR)['data'];
        expect($state['period'])->toBe('all')->and($state['search'])->toBe('')->and($state['paginators'][0]['page'])->toBe(1);
    }
    Http::assertNothingSent();
});

it('keeps local services available when the reporting period on another tab is incomplete', function (): void {
    $root = crm01bUser('super-admin');
    $member = crm01bUser('member');
    $reader = app(ReadCrmProfile::class);
    $filters = crm01cFilters(['period' => 'custom', 'from' => '2026-11-27', 'until' => null]);
    expect(fn () => $reader->handle($root->id, $member->id, false, $filters))->toThrow(ValidationException::class);
    $data = $reader->handle($root->id, $member->id, false, array_replace($filters, ['tab' => 'services']));
    expect($data['rows']->total())->toBe(0);
    Http::assertNothingSent();
});

it('matches canonical bank and wallet purchases and excludes voided claims across Tehran date boundaries', function (): void {
    $root = crm01bUser('super-admin');
    $member = crm01bUser('member');
    $reseller = crm01bUser('reseller');
    $bank = crm01bOrder($reseller, 'reseller', 200_000, settle: false);
    $voided = crm01bOrder($reseller, 'reseller', 900_000, settle: false);
    foreach ([$bank, $voided] as $id) {
        $journal = DB::table('billing_journals')->insertGetId([
            'kind' => 'purchase',
            'idempotency_key' => 'crm-bank-'.$id,
            'created_at' => now(),
        ]);
        $claim = DB::table('sales_bank_payment_claims')->insertGetId([
            'sales_order_id' => $id,
            'buyer_user_id' => $reseller->id,
            'photo_encrypted' => 'fixture',
            'photo_fingerprint' => hash('sha256', 'crm-bank-'.$id),
            'telegram_message_key' => 'crm-bank-'.$id,
            'status' => $id === $voided ? 'voided' : 'approved',
            'reviewed_by' => $root->id,
            'reviewed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('sales_bank_settlements')->insert([
            'sales_order_id' => $id,
            'payment_claim_id' => $claim,
            'billing_journal_id' => $journal,
            'verified_by' => $root->id,
            'payment_reference' => 'CRMBANK'.$id,
            'amount_rials' => $id === $voided ? 900_000 : 200_000,
            'settled_at' => now(),
        ]);
    }
    crm01bOrder($member, 'direct', 100_000);
    $previous = crm01bOrder($member, 'direct', 400_000);
    DB::table('sales_order_settlements')->where('sales_order_id', $previous)
        ->update(['settled_at' => Carbon::parse('2026-11-26 23:59:59', 'Asia/Tehran')->utc()]);
    crm01bOrder($reseller, 'reseller', 300_000, 'refunded');

    $reader = app(ReadCrmDirectory::class);
    $current = $reader->handle($root->id, 'dashboard', crm01bFilters(['period' => 'today']));
    $yesterday = $reader->handle($root->id, 'dashboard', crm01bFilters(['period' => 'yesterday']));
    $analytics = app(ReadCrmAnalytics::class)->handle($root->id, ['period' => 'today', 'channel' => 'all']);
    expect($analytics['salesRials'])->toBe(300_000)
        ->and($analytics['cashRials'])->toBe(200_000)
        ->and($analytics['previousSalesRials'])->toBe(0);
    expect($current['totalRials'])->toBe(300_000)
        ->and($current['channels']['reseller']['revenueRials'])->toBe(200_000)
        ->and($yesterday['totalRials'])->toBe(400_000)
        ->and($current['cash']['bankSalesRials'])->toBe(200_000)
        ->and($current['cash']['cashInRials'])->toBe(200_000)
        ->and($yesterday['cash']['cashInRials'])->toBe(0);
    $rows = app(ReadCrmProfile::class)->handle($root->id, $reseller->id, true, crm01cFilters(['tab' => 'payments']))['rows'];
    expect($rows->total())->toBe(1)
        ->and((int) $rows->items()[0]->order_id)->toBe($bank)
        ->and($rows->items()[0]->payment_method)->toBe('bank');
    Http::assertNothingSent();
});

it('keeps directory queries bounded as accounts grow and performs no business writes', function (): void {
    $root = crm01bUser('super-admin');
    crm01bUser('member');
    $reader = app(ReadCrmDirectory::class);
    $filters = crm01bFilters();
    $measure = static function () use ($reader, $root, $filters): array {
        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $result = $reader->handle($root->id, 'customers', $filters)['rows'];
            $queries = DB::getQueryLog();

            return [$result, $queries];
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    };
    [$small, $before] = $measure();
    foreach (range(1, 60) as $index) {
        crm01bUser('member', ['name' => 'Growth '.$index]);
    }
    [$large, $after] = $measure();
    expect($small->total())->toBe(1)
        ->and($large->total())->toBe(61)
        ->and($large->count())->toBe(50)
        ->and(count($after))->toBeLessThanOrEqual(count($before) + 2)
        ->and(count($after))->toBeLessThan(25);
    foreach ($after as $query) {
        expect(preg_match('/^\s*(select|with)\b/i', $query['query']))->toBe(1);
    }
    Http::assertNothingSent();
});

it('records only verified commercial private Sales Bot interactions without retaining payloads', function (): void {
    config()->set('telegram.sales.enabled', true);
    config()->set('telegram.sales.token', '12345678:crm-sales');
    config()->set('telegram.sales.webhook_secret', 'crm-sales-secret');
    config()->set('telegram.webhook_secret', 'crm-admin-secret');
    config()->set('nutgram.token', '87654321:crm-admin');
    $this->app->instance(ProcessSalesTelegramUpdate::class, new class implements ProcessSalesTelegramUpdate
    {
        public function handle(): void {}
    });
    $this->app->instance(ProcessTelegramUpdate::class, new class implements ProcessTelegramUpdate
    {
        public function handle(): void {}
    });

    $root = crm01bUser('super-admin');
    $member = crm01bUser('member');
    $other = crm01bUser('member');
    TelegramAccount::query()->create(['user_id' => $member->id, 'telegram_user_id' => 997110]);
    $headers = ['X-Telegram-Bot-Api-Secret-Token' => 'crm-sales-secret'];
    $url = '/api/telegram/sales/webhook';
    $message = ['update_id' => 60201, 'message' => [
        'from' => ['id' => 997110],
        'chat' => ['id' => 997110, 'type' => 'private'],
        'text' => 'PRIVATE-CONTENT',
    ]];

    $this->postJson($url, $message)->assertForbidden();
    $this->postJson('/api/telegram/admin/webhook', $message, ['X-Telegram-Bot-Api-Secret-Token' => 'crm-admin-secret'])->assertNoContent();
    expect(DB::table('sales_bot_interactions')->count())->toBe(0);
    $reader = app(ReadCrmInteractions::class);
    expect($reader->handle($root->id, $member->id)['recordedCount'])->toBeNull();

    $this->postJson($url, $message, $headers)->assertNoContent();
    $this->postJson($url, $message, $headers)->assertNoContent();
    $first = DB::table('sales_bot_interactions')->first();
    $this->travel(8)->days();
    $this->artisan('telegram:prune-updates')->assertSuccessful();
    $this->postJson($url, $message, $headers)->assertNoContent();
    expect(DB::table('sales_bot_interactions')->count())->toBe(1)
        ->and(DB::table('sales_bot_interactions')->value('recorded_at'))->toBe($first->recorded_at);

    $callback = ['update_id' => 60202, 'callback_query' => [
        'from' => ['id' => 997110],
        'message' => ['chat' => ['id' => 997110, 'type' => 'private']],
        'data' => 'PRIVATE-CALLBACK',
    ]];
    $this->postJson($url, $callback, $headers)->assertNoContent();
    $group = $message;
    $group['update_id'] = 60203;
    $group['message']['chat']['type'] = 'group';
    $this->postJson($url, $group, $headers)->assertNoContent();
    $member->forceFill(['is_active' => false])->save();
    $message['update_id'] = 60204;
    $this->postJson($url, $message, $headers)->assertNoContent();
    expect(DB::table('sales_bot_interactions')->count())->toBe(2)
        ->and(DB::table('sales_bot_interactions')->orderBy('id')->pluck('kind')->all())->toBe(['message', 'callback']);
    $data = $reader->handle($root->id, $member->id);
    expect($data['recordedCount'])->toBe(2)
        ->and($data['firstObservedAt'])->toBe($first->recorded_at)
        ->and($reader->handle($root->id, $other->id)['recordedCount'])->toBe(0)
        ->and($reader->handle($root->id, $other->id)['lastSeenAt'])->toBeNull();
    expect(fn () => $reader->handle($other->id, $member->id))->toThrow(AuthorizationException::class);
    expect(json_encode(DB::table('sales_bot_interactions')->get(), JSON_THROW_ON_ERROR))->not->toContain('PRIVATE');
    Http::assertNothingSent();
});

it('distinguishes valid purchase orders from settlement transactions and trial requests from activation', function (): void {
    $root = crm01bUser('super-admin');
    $member = crm01bUser('member');
    crm01bOrder($member, 'direct', 100_000);
    crm01bOrder($member, 'direct', 300_000, 'pending_payment', false);
    crm01bOrder($member, 'direct', 200_000, 'refunded');
    DB::table('trial_claims')->insert([
        'user_id' => $member->id,
        'telegram_user_id' => 997111,
        'phone_fingerprint' => hash('sha256', 'crm-trial-fixture'),
        'state' => 'reserved',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $reader = app(ReadCrmProfile::class);
    $data = $reader->handle($root->id, $member->id, false, crm01cFilters());
    expect($data['summary']['purchases'])->toBe(1)
        ->and($data['summary']['renewals'])->toBe(0)
        ->and($data['summary']['firstPurchaseAt'])->not->toBeNull()
        ->and($data['summary']['lastPurchaseAt'])->toBe($data['summary']['firstPurchaseAt'])
        ->and($data['trial']['claimed'])->toBeTrue()
        ->and($data['trial']['activatedAt'])->toBeNull();
    DB::table('trial_claims')->where('user_id', $member->id)->update(['activated_at' => now(), 'state' => 'active']);
    expect($reader->handle($root->id, $member->id, false, crm01cFilters())['trial']['activatedAt'])->not->toBeNull();
    Http::assertNothingSent();
});

it('renders Persian dates and numbers and resets directory filters without changing the cohort', function (): void {
    $root = crm01bUser('super-admin');
    $member = crm01bUser('member');
    crm01bUser('reseller');
    crm01bOrder($member, 'direct', 123_450);
    $base = 'https://crm.denagate.ir/admin/crm';
    $this->actingAs($root, 'web')->withSession(crm01bSecondFactor($root))->get($base.'/customers/'.$member->id)
        ->assertOk()->assertSee('۱۴۰۵/۰۹/۰۶')->assertSee('۱۲٬۳۴۵ تومان');
    $html = $this->get($base.'/customers')->assertOk()->assertSee('پاک‌کردن فیلترها')->assertSee('تعداد نتایج: ۱')->getContent() ?: '';
    expect(preg_match('/wire:snapshot="([^"]+)"/', $html, $matches))->toBe(1);
    $response = $this->postJson('https://crm.denagate.ir'.app(HandleRequests::class)->getUpdateUri(), [
        'components' => [[
            'snapshot' => htmlspecialchars_decode($matches[1], ENT_QUOTES),
            'updates' => ['search' => 'Not a real customer', 'purchase' => 'no', 'period' => '7'],
            'calls' => [['path' => '', 'method' => 'resetFilters', 'params' => []]],
        ]],
    ], ['X-Livewire' => 'true'])->assertOk();
    $state = json_decode($response->json('components.0.snapshot'), true, flags: JSON_THROW_ON_ERROR)['data'];
    expect($state['section'])->toBe('customers')
        ->and($state['period'])->toBe('all')
        ->and($state['search'])->toBe('')
        ->and($state['purchase'])->toBe('all');
    Http::assertNothingSent();
});

it('charts only the selected recent Tehran days using canonical settlements and commercial account cohorts', function (): void {
    $root = crm01bUser('super-admin');
    $member = crm01bUser('member');
    $reseller = crm01bUser('reseller');
    $reseller->assignRole('member');
    crm01bOrder($member, 'direct', 100_000);
    crm01bOrder($reseller, 'reseller', 200_000);
    crm01bOrder($member, 'direct', 800_000, 'refunded');
    crm01bOrder($member, 'direct', 500_000, 'pending_payment', false);
    $reader = app(ReadCrmDirectory::class);
    $data = $reader->handle($root->id, 'dashboard', crm01bFilters(['period' => 'today']));
    expect($data['trend'])->toBe([['date' => '2026-11-27', 'revenueRials' => 300_000, 'registrations' => 2, 'directRegistrations' => 1, 'resellerRegistrations' => 1]])
        ->and($data['totalRials'])->toBe(300_000);
    $seven = $reader->handle($root->id, 'dashboard', crm01bFilters())['trend'];
    expect($seven)->toHaveCount(7)
        ->and(array_sum(array_column($seven, 'directRegistrations')))->toBe(1)
        ->and(array_sum(array_column($seven, 'resellerRegistrations')))->toBe(1);
    expect($reader->handle($root->id, 'dashboard', crm01bFilters(['period' => 'custom', 'from' => '2026-11-28', 'until' => '2026-11-30']))['trend'])->toBe([]);
    $html = $this->actingAs($root, 'web')->withSession(crm01bSecondFactor($root))->get('https://crm.denagate.ir/admin/crm')
        ->assertOk()->assertSee('crm-chart-cleanup', false)->assertSee('خریدهای تسویه‌شده (تومان)')
        ->assertDontSee('<progress', false)->getContent() ?: '';
    expect(preg_match('/wire:snapshot="([^"]+)"/', $html, $matches))->toBe(1);
    $response = $this->postJson('https://crm.denagate.ir'.app(HandleRequests::class)->getUpdateUri(), [
        'components' => [[
            'snapshot' => htmlspecialchars_decode($matches[1], ENT_QUOTES),
            'updates' => ['period' => 'today'],
            'calls' => [],
        ]],
    ], ['X-Livewire' => 'true'])->assertOk();
    $state = json_decode($response->json('components.0.snapshot'), true, flags: JSON_THROW_ON_ERROR)['data'];
    expect($state['period'])->toBe('today')
        ->and($response->json('components.0.effects.html'))->toContain('۱۴۰۵/۰۹/۰۶')
        ->and($response->json('components.0.effects.html'))->toContain('crm-chart-cleanup');
    Http::assertNothingSent();
});

it('paginates reseller accounts and all CRM contact and profile tables at fifty rows', function (): void {
    $root = crm01bUser('super-admin');
    $reseller = crm01bUser('reseller');
    foreach (range(1, 50) as $index) {
        crm01bUser('reseller', ['name' => 'Reseller '.$index]);
    }
    foreach (range(1, 51) as $index) {
        $order = crm01bOrder($reseller, 'reseller', 100_000);
        DB::table('sales_service_customer_labels')->insert([
            'sales_order_id' => $order,
            'phone' => null,
            'label' => 'Customer '.$index,
        ]);
        $subscription = DB::table('provisioning_subscriptions')->insertGetId([
            'reference' => 'crm-page-'.$order,
            'remote_username' => 'crm-page-'.$order,
            'state' => 'active',
            'last_operation_key' => 'crm-page-'.$order,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('provisioning_order_links')->insert([
            'sales_order_id' => $order,
            'provisioning_subscription_id' => $subscription,
        ]);
    }

    $directory = app(ReadCrmDirectory::class);
    $profile = app(ReadCrmProfile::class);
    $assertPages = static function (callable $read): void {
        $first = $read(1);
        $second = $read(2);
        expect($first->perPage())->toBe(50)
            ->and($first->total())->toBe(51)
            ->and($first->lastPage())->toBe(2)
            ->and($first->count())->toBe(50)
            ->and($second->count())->toBe(1)
            ->and(collect($first->items())->pluck('id')->intersect(collect($second->items())->pluck('id'))->isEmpty())->toBeTrue();
    };

    $assertPages(fn (int $page) => $directory->handle($root->id, 'resellers', crm01bFilters(['page' => $page]))['rows']);
    foreach ([false, true] as $grouped) {
        $assertPages(fn (int $page) => $directory->handle($root->id, 'contacts', crm01bFilters(['groupContacts' => $grouped, 'page' => $page]))['rows']);
        $assertPages(fn (int $page) => $profile->handle($root->id, $reseller->id, true, crm01cFilters(['tab' => 'contacts', 'groupContacts' => $grouped, 'page' => $page]))['rows']);
    }
    foreach (['orders', 'payments', 'services'] as $tab) {
        $assertPages(fn (int $page) => $profile->handle($root->id, $reseller->id, true, crm01cFilters(['tab' => $tab, 'page' => $page]))['rows']);
    }
    Http::assertNothingSent();
});

it('aggregates bounded analytics with independent cash, distinct buyers, historical channels and reseller filters', function (): void {
    config()->set('billing.topups_enabled', true);
    $root = crm01bUser('super-admin');
    $member = crm01bUser('member');
    $reseller = crm01bUser('reseller');
    $reseller->assignRole('member');
    $other = crm01bUser('reseller');

    $this->travelTo(Carbon::parse('2026-11-26 10:00:00', 'Asia/Tehran')->utc());
    $previous = crm01bOrder($member, 'direct', 400_000);
    app(CreditVerifiedAdminBankTopup::class)->handle($root->id, $reseller->id, 1_000_000, 'CRM-ANALYTICS-PREV', 'Fixture verified credit');
    $this->travelTo(Carbon::parse('2026-11-26 19:00:00', 'Asia/Tehran')->utc());
    crm01bOrder($member, 'direct', 900_000);
    $this->travelTo(Carbon::parse('2026-11-27 12:00:00', 'Asia/Tehran')->utc());
    $topup = app(CreditVerifiedAdminBankTopup::class)->handle($root->id, $member->id, 2_000_000, 'CRM-ANALYTICS-NOW', 'Fixture verified credit');
    $journal = DB::table('billing_journals')->insertGetId([
        'kind' => 'topup_amount_correction',
        'idempotency_key' => 'topup_amount_correction:'.$topup,
        'created_at' => now(),
    ]);
    DB::table('billing_topup_amount_corrections')->insert([
        'topup_id' => $topup, 'billing_journal_id' => $journal,
        'verified_amount_rials' => 1_800_000, 'adjustment_amount_rials' => 200_000,
        'corrected_by' => $root->id, 'reason' => 'Fixture correction', 'created_at' => now(),
    ]);

    crm01bOrder($member, 'direct', 100_000);
    crm01bOrder($member, 'direct', 200_000);
    $renewal = crm01bOrder($member, 'direct', 300_000);
    crm01bOrder($reseller, 'reseller', 500_000);
    crm01bOrder($other, 'reseller', 200_000);
    crm01bOrder($reseller, null, 700_000);
    crm01bOrder($member, 'direct', 900_000, 'refunded');
    crm01bOrder($member, 'direct', 800_000, 'pending_payment', false);
    $subscription = DB::table('provisioning_subscriptions')->insertGetId([
        'reference' => 'crm-analytics-renewal',
        'remote_username' => 'crm-analytics-renewal',
        'state' => 'active',
        'last_operation_key' => 'crm-analytics-renewal',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::table('sales_renewal_orders')->insert([
        'sales_order_id' => $renewal, 'source_order_id' => $previous,
        'provisioning_subscription_id' => $subscription, 'created_at' => now(), 'updated_at' => now(),
    ]);

    $reader = app(ReadCrmAnalytics::class);
    $filters = ['period' => 'today', 'channel' => 'all'];
    $all = $reader->handle($root->id, $filters);
    expect($all['salesRials'])->toBe(2_000_000)
        ->and($all['cashRials'])->toBe(1_800_000)
        ->and($all['previousSalesRials'])->toBe(400_000)
        ->and($all['previousCashRials'])->toBe(1_000_000)
        ->and($all['buyers'])->toBe(3)
        ->and($all['newPurchases'])->toBe(5)
        ->and($all['renewals'])->toBe(1)
        ->and($all['channels'])->toBe(['direct' => 600_000, 'reseller' => 700_000, 'unknown' => 700_000])
        ->and($all['trend'])->toHaveCount(1)
        ->and($all['trend'][0]['directRegistrations'])->toBe(1)
        ->and($all['trend'][0]['resellerRegistrations'])->toBe(2)
        ->and((int) $all['products']->first()->purchases)->toBe(6)
        ->and((int) $all['top']->first()->id)->toBe($reseller->id);
    $filtered = $reader->handle($root->id, [...$filters, 'channel' => 'reseller', 'reseller' => $reseller->id]);
    expect($filtered['selectedRials'])->toBe(500_000)
        ->and($filtered['buyers'])->toBe(1)
        ->and($filtered['newPurchases'])->toBe(1)
        ->and($filtered['cashRials'])->toBe($all['cashRials'])
        ->and($filtered['salesRials'])->toBe($all['salesRials'])
        ->and($filtered['channels'])->toBe($all['channels'])
        ->and($filtered['trend'][0]['resellerRegistrations'])->toBe(2)
        ->and((int) $filtered['products']->first()->purchases)->toBe(1);
    $unknown = $reader->handle($root->id, [...$filters, 'channel' => 'unknown']);
    expect($unknown['selectedRials'])->toBe(700_000)
        ->and($unknown['buyers'])->toBe(1);
    $custom = $reader->handle($root->id, ['period' => 'custom', 'from' => '2026-11-26', 'until' => '2026-11-27', 'channel' => 'all']);
    expect($custom['salesRials'])->toBe(3_300_000)
        ->and($custom['cashRials'])->toBe(2_800_000)
        ->and($custom['buyers'])->toBe(3)
        ->and(array_sum(array_column($custom['trend'], 'buyers')))->toBe(4)
        ->and($custom['trend'])->toHaveCount(2);
    $ninety = $reader->handle($root->id, ['period' => '90', 'channel' => 'all']);
    expect(count($ninety['trend']))->toBeLessThanOrEqual(60)
        ->and($ninety['salesRials'])->toBe($custom['salesRials']);
    $history = $reader->handle($root->id, ['period' => 'all', 'channel' => 'all']);
    expect($history['salesRials'])->toBe($custom['salesRials'])
        ->and($history['previousSalesRials'])->toBeNull()
        ->and($history['start'])->toBe('2026-11-26');
    expect(fn () => $reader->handle($member->id, $filters))->toThrow(AuthorizationException::class);
    expect(fn () => $reader->handle($root->id, [...$filters, 'reseller' => $member->id]))->toThrow(ValidationException::class);
    expect(fn () => $reader->handle($root->id, [...$filters, 'channel' => 'direct', 'reseller' => $reseller->id]))->toThrow(ValidationException::class);
    Http::assertNothingSent();
});

it('measures recorded conversion cohorts and repeat purchases with explicit cutoffs and empty denominators', function (): void {
    $root = crm01bUser('super-admin');
    $registeredAt = now()->subDays(2);
    $converted = crm01bUser('member', ['created_at' => $registeredAt]);
    $preTrialBuyer = crm01bUser('member', ['created_at' => $registeredAt]);
    $unconverted = crm01bUser('member', ['created_at' => $registeredAt]);
    $futureBuyer = crm01bUser('member', ['created_at' => $registeredAt]);
    $oldBuyer = crm01bUser('member', ['created_at' => now()->subDays(30)]);
    $reseller = crm01bUser('reseller', ['created_at' => $registeredAt]);
    $at = static fn (string $value): Carbon => Carbon::parse($value, 'Asia/Tehran')->utc();

    foreach ([[$converted, '2026-11-25 13:00:00'], [$preTrialBuyer, '2026-11-26 12:00:00'], [$unconverted, '2026-11-26 12:00:00'], [$futureBuyer, '2026-11-26 12:00:00'], [$oldBuyer, '2026-11-26 12:00:00'], [$reseller, '2026-11-26 12:00:00']] as [$user, $activation]) {
        DB::table('trial_claims')->insert([
            'user_id' => $user->id,
            'telegram_user_id' => 990000 + $user->id,
            'phone_fingerprint' => hash('sha256', 'crm-f11-'.$user->id),
            'state' => 'ended',
            'activated_at' => $at($activation),
            'ended_at' => $at($activation)->addHours(2),
            'end_reason' => 'time',
            'created_at' => $at($activation),
            'updated_at' => $at($activation),
        ]);
    }

    $this->travelTo($at('2026-11-20 12:00:00'));
    crm01bOrder($oldBuyer, 'direct', 900_000);
    $this->travelTo($at('2026-11-26 12:00:00'));
    crm01bOrder($converted, 'direct', 100_000);
    crm01bOrder($preTrialBuyer, 'direct', 200_000);
    $this->travelTo($at('2026-11-27 11:00:00'));
    crm01bOrder($converted, 'direct', 300_000);
    crm01bOrder($reseller, 'reseller', 400_000);
    crm01bOrder($unconverted, 'direct', 800_000, 'refunded');
    crm01bOrder($unconverted, 'direct', 700_000, 'pending_payment', false);
    $this->travelTo($at('2026-11-27 13:00:00'));
    crm01bOrder($futureBuyer, 'direct', 500_000);
    $this->travelTo($at('2026-11-27 12:00:00'));

    $reader = app(ReadCrmAnalytics::class);
    $all = $reader->handle($root->id, ['period' => '7', 'channel' => 'all']);
    expect($all['conversion'])->toBe([
        'registered' => 4,
        'registeredConverted' => 2,
        'registrationPercent' => 50.0,
        'trialEligible' => 3,
        'trialConverted' => 1,
        'trialPercent' => 1 / 3 * 100.0,
        'averageFirstPurchaseHours' => 24.0,
    ])
        ->and($all['averageOrderRials'])->toBe(250_000)
        ->and($all['repeatBuyers'])->toBe(1)
        ->and($all['repeatBuyerPercent'])->toBe(1 / 3 * 100.0);

    $selected = $reader->handle($root->id, ['period' => '7', 'channel' => 'reseller', 'reseller' => $reseller->id]);
    expect($selected['conversion'])->toBe($all['conversion'])
        ->and($selected['averageOrderRials'])->toBe(400_000)
        ->and($selected['repeatBuyers'])->toBe(0)
        ->and($selected['repeatBuyerPercent'])->toBe(0.0);

    $empty = $reader->handle($root->id, ['period' => 'custom', 'from' => '2026-11-01', 'until' => '2026-11-02', 'channel' => 'direct']);
    expect($empty['conversion']['registrationPercent'])->toBeNull()
        ->and($empty['conversion']['trialPercent'])->toBeNull()
        ->and($empty['conversion']['averageFirstPurchaseHours'])->toBeNull()
        ->and($empty['averageOrderRials'])->toBeNull()
        ->and($empty['repeatBuyerPercent'])->toBeNull();
    Http::assertNothingSent();
});

it('adds a seven complete day sales moving average only to daily financial charts', function (): void {
    $root = crm01bUser('super-admin');
    $buyer = crm01bUser('member');
    foreach (['19' => 70_000, '21' => 140_000, '25' => 280_000, '26' => 350_000, '27' => 900_000] as $day => $rials) {
        $this->travelTo(Carbon::parse('2026-11-'.$day.' 10:00:00', 'Asia/Tehran')->utc());
        crm01bOrder($buyer, 'direct', $rials);
    }
    $this->travelTo(Carbon::parse('2026-11-27 12:00:00', 'Asia/Tehran')->utc());
    $this->actingAs($root, 'web')->withSession(crm01bSecondFactor($root));

    $component = new Analytics;
    $component->period = 'custom';
    $component->from = '2026-11-19';
    $component->until = '2026-11-27';
    $component->render();
    $datasets = $component->charts['financial']['data']['datasets'];
    expect($datasets)->toHaveCount(3)
        ->and($datasets[0]['data'])->toEqual([7000, 0, 14000, 0, 0, 0, 28000, 35000, 90000])
        ->and($datasets[2]['label'])->toBe('میانگین متحرک ۷ روزه فروش (تومان)')
        ->and($datasets[2]['data'])->toEqual([null, null, null, null, null, null, 7000, 11000, null])
        ->and($datasets[2]['borderDash'])->toBe([6, 4])
        ->and($datasets[2]['spanGaps'])->toBeFalse()
        ->and($component->charts['selected']['data']['datasets'])->toHaveCount(1);

    $component->until = '2026-11-25';
    $component->render();
    expect($component->charts['financial']['data']['datasets'][2]['data'])->toEqual([null, null, null, null, null, null, 7000]);

    foreach (['today', '7', '90'] as $period) {
        $component->period = $period;
        $component->render();
        expect($component->charts['financial']['data']['datasets'])->toHaveCount(2);
    }

    $html = $this->get('https://crm.denagate.ir/admin/crm/analytics')->assertOk()
        ->assertSee('فروش امروز در میانگین لحاظ نمی‌شود.')->getContent() ?: '';
    expect(preg_match('/wire:snapshot="([^"]+)"/', $html, $matches))->toBe(1);
    $state = json_decode(htmlspecialchars_decode($matches[1], ENT_QUOTES), true, flags: JSON_THROW_ON_ERROR)['data'];
    $financial = $state['charts'][0]['financial'][0]['data'][0]['datasets'][0];
    expect($financial)->toHaveCount(3)
        ->and($financial[2][0]['label'])->toBe('میانگین متحرک ۷ روزه فروش (تومان)')
        ->and($financial[2][0]['data'][0])->toHaveCount(30)
        ->and($financial[2][0]['data'][0][28])->toEqual(11_000)
        ->and($financial[2][0]['data'][0][29])->toBeNull();
    Http::assertNothingSent();
});

it('renders analytics and resets filters through Livewire while rechecking host and root access', function (): void {
    $root = crm01bUser('super-admin');
    $member = crm01bUser('member');
    $reseller = crm01bUser('reseller');
    crm01bOrder($member, 'direct', 100_000);
    crm01bOrder($reseller, 'reseller', 200_000);

    $url = 'https://crm.denagate.ir/admin/crm/analytics';
    $this->get($url)->assertRedirect('https://crm.denagate.ir/login');
    $this->actingAs($member, 'web')->get($url)->assertForbidden();
    $html = $this->actingAs($root, 'web')->withSession(crm01bSecondFactor($root))->get($url)->assertOk()
        ->assertSee('تحلیل و آمار')->assertSee('خریداران یکتای کل بازه')
        ->assertSee('تبدیل ثبت‌نام به اولین خرید')->assertSee('تبدیل تست به اولین خرید')->assertSee('نرخ خرید مجدد در بازه')
        ->assertSee('analytics-financial', false)->assertSee('analytics-products', false)
        ->getContent() ?: '';
    expect(preg_match('/wire:snapshot="([^"]+)"/', $html, $matches))->toBe(1);
    $payload = ['components' => [[
        'snapshot' => htmlspecialchars_decode($matches[1], ENT_QUOTES),
        'updates' => ['period' => 'today', 'channel' => 'reseller', 'reseller' => (string) $reseller->id],
        'calls' => [],
    ]]];
    $update = app(HandleRequests::class)->getUpdateUri();
    $response = $this->postJson('https://crm.denagate.ir'.$update, $payload, ['X-Livewire' => 'true'])->assertOk();
    expect($response->json('components.0.effects.html'))->toContain('۲۰٬۰۰۰ تومان');
    $snapshot = $response->json('components.0.snapshot');
    $payload = ['components' => [[
        'snapshot' => $snapshot,
        'updates' => [],
        'calls' => [['path' => '', 'method' => 'resetFilters', 'params' => []]],
    ]]];
    $reset = $this->postJson('https://crm.denagate.ir'.$update, $payload, ['X-Livewire' => 'true'])->assertOk();
    $state = json_decode($reset->json('components.0.snapshot'), true, flags: JSON_THROW_ON_ERROR)['data'];
    expect($state['period'])->toBe('30')->and($state['channel'])->toBe('all')->and($state['reseller'])->toBe('');
    $this->postJson('https://example.test'.$update, $payload, ['X-Livewire' => 'true'])->assertNotFound();
    config()->set('super_admin.telegram_ids', ['997102', '997103']);
    $this->postJson('https://crm.denagate.ir'.$update, $payload, ['X-Livewire' => 'true'])->assertForbidden();
    Http::assertNothingSent();
});

it('calculates daily wallet balances from opening postings and compensating journals without writes', function (): void {
    $root = crm01bUser('super-admin');
    $member = crm01bUser('member');
    $empty = crm01bUser('member');
    $negative = crm01bUser('reseller');
    $absent = crm01bUser('reseller');
    $opening = Carbon::parse('2026-10-27 23:59:59', 'Asia/Tehran')->utc();
    $wallet = DB::table('billing_wallets')->insertGetId(['user_id' => $member->id, 'created_at' => $opening, 'updated_at' => $opening]);
    $negativeWallet = DB::table('billing_wallets')->insertGetId(['user_id' => $negative->id, 'created_at' => $opening, 'updated_at' => $opening]);
    DB::table('billing_wallets')->insert(['user_id' => $empty->id, 'created_at' => $opening, 'updated_at' => $opening]);
    $post = static function (int $walletId, string $kind, string $side, int $amount, Carbon $at): void {
        $journal = DB::table('billing_journals')->insertGetId([
            'wallet_id' => $walletId, 'kind' => $kind, 'idempotency_key' => bin2hex(random_bytes(16)), 'created_at' => $at,
        ]);
        DB::table('billing_postings')->insert([
            'journal_id' => $journal, 'wallet_id' => $walletId,
            'account_code' => 'wallet_liability', 'side' => $side, 'amount_rials' => $amount,
        ]);
    };
    $post($wallet, 'topup', 'credit', 900_000, $opening);
    $post($wallet, 'purchase', 'debit', 300_000, Carbon::parse('2026-10-28 00:00:00', 'Asia/Tehran')->utc());
    $post($wallet, 'referral_reward', 'credit', 60_000, Carbon::parse('2026-11-25 12:00:00', 'Asia/Tehran')->utc());
    $post($wallet, 'topup_amount_correction', 'debit', 30_000, Carbon::parse('2026-11-26 12:00:00', 'Asia/Tehran')->utc());
    $post($wallet, 'topup_reversal', 'debit', 30_000, Carbon::parse('2026-11-26 23:59:59', 'Asia/Tehran')->utc());
    $post($negativeWallet, 'purchase', 'debit', 30_000, $opening);
    $reader = app(ReadWalletDailyAverage::class);
    $cutoff = Carbon::parse('2026-11-27 00:00:00', 'Asia/Tehran');
    $ids = [$member->id, $empty->id, $negative->id, $absent->id];

    $rows = $reader->handle($root->id, $ids, $cutoff);
    expect($rows[$member->id]['averageRials'])->toBe(602_000.0)
        ->and($rows[$member->id]['closingRials'])->toBe(600_000)
        ->and($rows[$empty->id]['averageRials'])->toBe(0.0)
        ->and($rows[$negative->id]['averageRials'])->toBe(-30_000.0)
        ->and($rows)->not->toHaveKey($absent->id);
    expect($rows[$member->id]['closingRials'])->toBe((int) ReadAdminWalletSummary::walletBalancesQuery()->where('w.user_id', $member->id)->first()->balance_rials);
    $post($wallet, 'topup', 'credit', 100_000, $cutoff->copy()->utc());
    DB::enableQueryLog();
    DB::flushQueryLog();
    try {
        expect($reader->handle($root->id, $ids, $cutoff))->toBe($rows);
        $queries = DB::getQueryLog();
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }
    foreach ($queries as $query) {
        expect(preg_match('/^\s*(select|with)\b/i', $query['query']))->toBe(1);
    }
    expect(fn () => $reader->handle($member->id, $ids, $cutoff))->toThrow(AuthorizationException::class);
    Http::assertNothingSent();
});

it('ranks the same complete commercial cohort across filters and records missing role evidence honestly', function (): void {
    config()->set('billing.topups_enabled', true);
    $this->travelTo(Carbon::parse('2026-09-01 10:00:00', 'Asia/Tehran')->utc());
    $root = crm01bUser('super-admin');
    $a = crm01bUser('reseller', ['name' => 'Rank A']);
    $b = crm01bUser('reseller', ['name' => 'Rank B']);
    $c = crm01bUser('reseller', ['name' => 'Rank C']);
    $inactive = crm01bUser('reseller');
    $staff = crm01bUser('reseller');
    $staff->assignRole('admin');
    $a->assignRole('member');
    $audit = app(RecordIdentityAudit::class);
    foreach ([$a, $b, $c, $inactive, $staff] as $user) {
        $audit->handle($root, 'identity.roles.assigned', 'user', $user->id, ['before' => ['member'], 'after' => ['reseller']]);
    }
    $unknown = crm01bUser('reseller');
    $recent = crm01bUser('reseller');

    $this->travelTo(Carbon::parse('2026-10-10 10:00:00', 'Asia/Tehran')->utc());
    crm01bOrder($a, 'reseller', 200_000);
    $this->travelTo(Carbon::parse('2026-10-27 23:59:59', 'Asia/Tehran')->utc());
    app(CreditVerifiedAdminBankTopup::class)->handle($root->id, $a->id, 1_000_000, 'CRM-RANK-A', 'Fixture verified credit');
    app(CreditVerifiedAdminBankTopup::class)->handle($root->id, $b->id, 2_000_000, 'CRM-RANK-B', 'Fixture verified credit');

    $this->travelTo(Carbon::parse('2026-11-15 10:00:00', 'Asia/Tehran')->utc());
    $audit->handle($root, 'identity.roles.assigned', 'user', $recent->id, ['before' => ['reseller'], 'after' => ['member']]);
    $audit->handle($root, 'identity.roles.assigned', 'user', $recent->id, ['before' => ['member'], 'after' => ['reseller']]);
    $audit->handle($root, 'identity.roles.assigned', 'user', $a->id, ['before' => ['reseller'], 'after' => ['reseller', 'member']]);
    crm01bOrder($a, 'reseller', 200_000);
    $this->travelTo(Carbon::parse('2026-11-26 23:59:59', 'Asia/Tehran')->utc());
    crm01bOrder($a, 'reseller', 300_000);
    crm01bOrder($a, null, 900_000);
    crm01bOrder($a, 'reseller', 800_000, 'refunded');
    crm01bOrder($b, 'reseller', 700_000, 'pending_payment', false);
    $this->travelTo(Carbon::parse('2026-11-27 12:00:00', 'Asia/Tehran')->utc());
    crm01bOrder($a, 'reseller', 1_000_000);
    $inactive->forceFill(['is_active' => false])->save();

    $reader = app(ReadCrmResellerPerformance::class);
    $measure = static function (bool $includePreviousRank) use ($reader, $root): array {
        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            $result = $reader->handle($root->id, $includePreviousRank);

            return [$result, count(DB::getQueryLog())];
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    };
    [$result, $fullQueries] = $measure(true);
    [$currentOnly, $currentQueries] = $measure(false);
    $rows = $result['rows'];
    $expectedCurrent = $result;
    foreach ($expectedCurrent['rows'] as &$row) {
        $row['previousRank'] = null;
    }
    unset($row);
    expect($currentOnly)->toBe($expectedCurrent)
        ->and($currentQueries)->toBeLessThan($fullQueries);
    expect($result['eligibleCount'])->toBe(3)
        ->and($result['start'])->toBe('2026-10-28')
        ->and($result['end'])->toBe('2026-11-26')
        ->and($rows[$a->id]['rank'])->toBe(1)
        ->and($rows[$a->id]['score'])->toBe(81.0)
        ->and($rows[$a->id]['tier'])->toBe('gold')
        ->and($rows[$a->id]['revenueRials'])->toBe(500_000)
        ->and($rows[$a->id]['purchases'])->toBe(2)
        ->and($rows[$a->id]['purchaseDays'])->toBe(2)
        ->and($rows[$a->id]['growthPercent'])->toBe(150.0)
        ->and($rows[$a->id]['points']['wallet'])->toBe(5.0)
        ->and($rows[$a->id]['previousRank'])->toBe(1)
        ->and($rows[$b->id]['score'])->toBe(0.0)
        ->and($rows[$c->id]['averageWalletRials'])->toBeNull()
        ->and($rows[$b->id]['rank'])->toBe($rows[$c->id]['rank'])
        ->and($rows[$inactive->id]['state'])->toBe('inactive')
        ->and($rows[$unknown->id]['state'])->toBe('unknown')
        ->and($rows[$recent->id]['state'])->toBe('evaluating')
        ->and($rows)->not->toHaveKey($staff->id);

    $directory = app(ReadCrmDirectory::class);
    $ranked = $directory->handle($root->id, 'resellers', crm01bFilters(['sort' => 'performance_rank', 'direction' => 'asc']))['rows'];
    expect((int) $ranked->items()[0]->id)->toBe($a->id)
        ->and($ranked->items()[0]->performance['rank'])->toBe(1)
        ->and($ranked->items()[0]->performance['previousRank'])->toBeNull();
    $filtered = $directory->handle($root->id, 'resellers', crm01bFilters(['search' => 'Rank B', 'period' => 'today', 'sort' => 'performance_rank']))['rows'];
    expect($filtered->total())->toBe(1)
        ->and($filtered->items()[0]->performance['rank'])->toBe($rows[$b->id]['rank']);
    foreach ([
        ['field' => 'performance_tier', 'operator' => 'eq', 'value' => 'gold'],
        ['field' => 'performance_rank', 'operator' => 'eq', 'value' => '1'],
        ['field' => 'growth_percent', 'operator' => 'between', 'value' => '149', 'valueTo' => '151'],
    ] as $condition) {
        $criteria = crm01bFilters(['period' => 'today', 'advancedConditions' => [$condition]]);
        $page = $directory->handle($root->id, 'resellers', $criteria)['rows'];
        expect($page->total())->toBe(1)
            ->and((int) $page->items()[0]->id)->toBe($a->id)
            ->and($page->items()[0]->performance['rank'])->toBe(1);
    }
    $criteria = crm01bFilters(['advancedConditions' => [['field' => 'growth_percent', 'operator' => 'neq', 'value' => '0']]]);
    expect($directory->handle($root->id, 'resellers', $criteria)['rows']->total())->toBe(1);
    $criteria = crm01bFilters(['advancedConditions' => [['field' => 'performance_state', 'operator' => 'eq', 'value' => 'unknown']]]);
    $page = $directory->handle($root->id, 'resellers', $criteria)['rows'];
    expect($page->total())->toBe(1)->and((int) $page->items()[0]->id)->toBe($unknown->id);
    $profile = app(ReadCrmProfile::class)->handle($root->id, $a->id, true, crm01cFilters(['tab' => 'overview', 'period' => 'today']));
    expect($profile['performance']['row']['score'])->toBe($rows[$a->id]['score'])
        ->and($profile['performance']['row']['previousRank'])->toBe(1);
    $this->actingAs($root, 'web')->withSession(crm01bSecondFactor($root))->get('https://crm.denagate.ir/admin/crm/resellers')
        ->assertOk()->assertSee('رتبه عملکرد');
    $this->get('https://crm.denagate.ir/admin/crm/resellers/'.$a->id)
        ->assertOk()->assertSee('میانگین مانده پایان روز کیف پول')->assertSee('طلایی');
    expect(fn () => $reader->handle($b->id))->toThrow(AuthorizationException::class);
    expect(fn () => $reader->handle($b->id, includePreviousRank: false))->toThrow(AuthorizationException::class);
    Http::assertNothingSent();
});

it('shows evaluation only for current active resellers with valid recent role evidence', function (): void {
    $root = crm01bUser('super-admin');
    $unknown = crm01bUser('reseller');
    $recent = crm01bUser('reseller');
    $inactive = crm01bUser('reseller');
    $former = crm01bUser('member');
    $staff = crm01bUser('reseller');
    $staff->assignRole('admin');
    $future = crm01bUser('reseller');
    $audit = app(RecordIdentityAudit::class);
    foreach ([$recent, $inactive, $former, $staff, $future] as $user) {
        $audit->handle($root, 'identity.roles.assigned', 'user', $user->id, ['before' => ['member'], 'after' => ['reseller']]);
    }
    $inactive->forceFill(['is_active' => false])->save();
    DB::table('identity_audit_events')->where('subject_type', 'user')->where('subject_id', $future->id)
        ->update(['created_at' => now()->addDay()]);

    $rows = app(ReadCrmResellerPerformance::class)->handle($root->id)['rows'];
    expect($rows[$recent->id]['state'])->toBe('evaluating')
        ->and($rows[$recent->id]['rank'])->toBeNull()
        ->and($rows[$unknown->id]['state'])->toBe('unknown')
        ->and($rows[$inactive->id]['state'])->toBe('inactive')
        ->and($rows[$future->id]['state'])->toBe('unknown')
        ->and($rows)->not->toHaveKey($former->id)
        ->and($rows)->not->toHaveKey($staff->id);

    $page = $this->actingAs($root, 'web')->withSession(crm01bSecondFactor($root))->get('https://crm.denagate.ir/admin/crm/resellers')
        ->assertOk()->assertSee('در حال ارزیابی')->assertSee('تعداد نتایج')
        ->assertDontSee('مبلغ خرید نماینده نزد دناگیت بر اساس کانال ثبت‌شده سفارش است.');
    $html = $page->getContent() ?: '';
    expect(substr_count($html, 'در حال ارزیابی'))->toBe(1);
    $this->get('https://crm.denagate.ir/admin/crm/customers')
        ->assertOk()->assertDontSee('در حال ارزیابی');
    $this->get('https://crm.denagate.ir/admin/crm/resellers/'.$former->id)->assertNotFound();
    Http::assertNothingSent();
});

it('combines advanced filters within the direct account cohort and preserves basic filters', function (): void {
    $root = crm01bUser('super-admin');
    $buyer = crm01bUser('member');
    $inactive = crm01bUser('member', ['is_active' => false]);
    $empty = crm01bUser('member');
    $reseller = crm01bUser('reseller');
    $reseller->assignRole('member');
    $staff = crm01bUser('admin');
    $staff->assignRole('member');
    crm01bOrder($buyer, 'direct', 100_000);
    crm01bOrder($buyer, 'direct', 500_000, 'refunded');
    crm01bOrder($inactive, 'direct', 200_000);
    crm01bOrder($reseller, 'reseller', 300_000);
    crm01bOrder($staff, 'direct', 400_000);

    $reader = app(ReadCrmDirectory::class);
    $conditions = [
        ['field' => 'orders', 'operator' => 'gte', 'value' => '1'],
        ['field' => 'active', 'operator' => 'eq', 'value' => '0'],
    ];
    $filters = crm01bFilters(['advancedConditions' => $conditions, 'advancedMode' => 'and']);
    expect($reader->handle($root->id, 'customers', $filters)['rows']->total())->toBe(1)
        ->and((int) $reader->handle($root->id, 'customers', $filters)['rows']->items()[0]->id)->toBe($inactive->id);
    $filters['advancedMode'] = 'or';
    expect($reader->handle($root->id, 'customers', $filters)['rows']->total())->toBe(2);
    $filters['status'] = 'active';
    expect((int) $reader->handle($root->id, 'customers', $filters)['rows']->items()[0]->id)->toBe($buyer->id)
        ->and($reader->handle($root->id, 'customers', $filters)['rows']->total())->toBe(1);
    $filters = crm01bFilters(['advancedConditions' => [['field' => 'revenue', 'operator' => 'eq', 'value' => '10000']]]);
    expect((int) $reader->handle($root->id, 'customers', $filters)['rows']->items()[0]->id)->toBe($buyer->id)
        ->and($reader->handle($root->id, 'customers', [...$filters, 'period' => 'yesterday'])['rows']->total())->toBe(0);
    expect($reader->handle($root->id, 'customers', crm01bFilters())['rows']->total())->toBe(3);
    expect(fn () => $reader->handle($empty->id, 'customers', $filters))->toThrow(AuthorizationException::class);
    expect(fn () => $reader->handle($root->id, 'contacts', $filters))->toThrow(ValidationException::class);
    Http::assertNothingSent();
});

it('filters direct customers by local paid service evidence without claiming live availability', function (): void {
    $root = crm01bUser('super-admin');
    $buyer = crm01bUser('member');
    $review = crm01bUser('member');
    $empty = crm01bUser('member');
    $reseller = crm01bUser('reseller');
    $reseller->assignRole('member');

    foreach ([
        [crm01bOrder($buyer, 'direct', 100_000), 'active'],
        [crm01bOrder($buyer, 'direct', 100_000), 'needs_review'],
        [crm01bOrder($review, 'direct', 100_000, 'paid'), 'needs_review'],
        [crm01bOrder($empty, 'direct', 100_000, 'refunded'), 'active'],
        [crm01bOrder($empty, 'direct', 100_000, 'pending_payment', false), 'active'],
        [crm01bOrder($reseller, 'reseller', 100_000), 'active'],
    ] as [$order, $state]) {
        $subscription = DB::table('provisioning_subscriptions')->insertGetId([
            'reference' => 'crm-service-filter-'.$order,
            'remote_username' => 'crm-service-filter-'.$order,
            'state' => $state,
            'last_operation_key' => 'crm-service-filter-'.$order,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('provisioning_order_links')->insert([
            'sales_order_id' => $order,
            'provisioning_subscription_id' => $subscription,
        ]);
    }

    // A paid order without a linked service is not recorded service evidence.
    crm01bOrder($empty, 'direct', 100_000, 'paid');

    $reader = app(ReadCrmDirectory::class);
    $criteria = crm01bFilters([
        'period' => 'yesterday',
        'segment' => 'off',
        'advancedMode' => 'and',
        'advancedConditions' => [['field' => 'service_count', 'operator' => 'gte', 'value' => '2']],
    ]);
    $rows = $reader->handle($root->id, 'customers', $criteria)['rows'];
    expect($rows->total())->toBe(1)
        ->and((int) $rows->items()[0]->id)->toBe($buyer->id);

    $active = ['field' => 'service_active_count', 'operator' => 'gte', 'value' => '1'];
    $needsReview = ['field' => 'service_review_count', 'operator' => 'gte', 'value' => '1'];
    $criteria['advancedConditions'] = [$active, $needsReview];
    expect($reader->handle($root->id, 'customers', $criteria)['rows']->total())->toBe(1);
    $criteria['advancedMode'] = 'or';
    expect($reader->handle($root->id, 'customers', $criteria)['rows']->total())->toBe(2);

    $criteria['advancedConditions'] = [['field' => 'service_count', 'operator' => 'eq', 'value' => '0']];
    $rows = $reader->handle($root->id, 'customers', $criteria)['rows'];
    expect($rows->total())->toBe(1)
        ->and((int) $rows->items()[0]->id)->toBe($empty->id);
    $manager = app(ManageCrmSavedFilters::class);
    $preset = $manager->save($root->id, 'Local service evidence', $criteria);
    expect($manager->load($root->id, $preset)['criteria']['advancedConditions'])->toBe($criteria['advancedConditions']);
    $export = json_decode(app(ExportCrmDirectory::class)->handle($root->id, 'customers', $criteria, 'json')['content'], true, flags: JSON_THROW_ON_ERROR);
    expect($export['rows'])->toHaveCount(1)
        ->and($export['rows'][0]['id'])->toBe($empty->id);

    expect(fn () => $reader->handle($buyer->id, 'customers', $criteria))->toThrow(AuthorizationException::class);
    expect(fn () => $reader->handle($root->id, 'contacts', $criteria))->toThrow(ValidationException::class);
    Http::assertNothingSent();
});

it('rejects malformed advanced conditions instead of falling back to an unfiltered list', function (): void {
    $root = crm01bUser('super-admin');
    $reader = app(ReadCrmDirectory::class);
    $valid = ['field' => 'orders', 'operator' => 'gte', 'value' => '1'];
    foreach ([
        ['advancedMode' => 'xor'],
        ['advancedConditions' => array_fill(0, 6, $valid)],
        ['advancedConditions' => [['field' => 'users.password', 'operator' => 'eq', 'value' => '1']]],
        ['advancedConditions' => [[...$valid, 'operator' => 'OR 1=1']]],
        ['advancedConditions' => [[...$valid, 'value' => ['1']]]],
        ['advancedConditions' => [[...$valid, 'value' => '1 OR 1=1']]],
        ['advancedConditions' => [['field' => 'trial', 'operator' => 'gte', 'value' => '1']]],
        ['advancedConditions' => [['field' => 'service_count', 'operator' => 'gte', 'value' => '-1']]],
        ['advancedConditions' => [['field' => 'service_active_count', 'operator' => 'eq', 'value' => '1.5']]],
        ['advancedConditions' => [['field' => 'last_seen', 'operator' => 'eq', 'value' => '2026-02-30']]],
    ] as $invalid) {
        expect(fn () => $reader->handle($root->id, 'customers', crm01bFilters($invalid)))->toThrow(ValidationException::class);
    }
});

it('distinguishes missing wallet and trial evidence from recorded values in advanced filters', function (): void {
    config()->set('billing.topups_enabled', true);
    $root = crm01bUser('super-admin');
    $buyer = crm01bUser('member');
    $unknown = crm01bUser('member');
    app(CreditVerifiedAdminBankTopup::class)->handle($root->id, $buyer->id, 100_000, 'CRMADVANCEWALLET', 'Fixture credit');
    DB::table('trial_claims')->insert([
        'user_id' => $buyer->id,
        'telegram_user_id' => 997112,
        'phone_fingerprint' => hash('sha256', 'crm-advanced-trial'),
        'state' => 'active',
        'activated_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $reader = app(ReadCrmDirectory::class);
    $conditions = [
        ['field' => 'wallet', 'operator' => 'gte', 'value' => '10000'],
        ['field' => 'trial', 'operator' => 'eq', 'value' => '1'],
    ];
    $filters = crm01bFilters(['advancedConditions' => $conditions]);
    expect($reader->handle($root->id, 'customers', $filters)['rows']->total())->toBe(1)
        ->and((int) $reader->handle($root->id, 'customers', $filters)['rows']->items()[0]->id)->toBe($buyer->id);
    $filters = crm01bFilters(['advancedConditions' => [['field' => 'wallet', 'operator' => 'eq', 'value' => '0']]]);
    expect($reader->handle($root->id, 'customers', $filters)['rows']->total())->toBe(0);
    $filters = crm01bFilters(['advancedConditions' => [['field' => 'wallet_known', 'operator' => 'eq', 'value' => '0']]]);
    expect((int) $reader->handle($root->id, 'customers', $filters)['rows']->items()[0]->id)->toBe($unknown->id);
    $this->actingAs($root, 'web')->withSession(crm01bSecondFactor($root))->get('https://crm.denagate.ir/admin/crm/customers')->assertOk()->assertSee('فیلتر پیشرفته')->assertSee('افزودن شرط');
    $this->get('https://crm.denagate.ir/admin/crm/resellers')->assertOk()->assertSee('افزودن شرط');
    Http::assertNothingSent();
});

it('filters only observed Sales Bot dates at Tehran day boundaries and excludes unknown dates', function (): void {
    $root = crm01bUser('super-admin');
    $seen = crm01bUser('member');
    $adminOnly = crm01bUser('member');
    $unknown = crm01bUser('member');
    foreach ([[$seen, 'sales', 997113], [$adminOnly, 'admin', 997114]] as [$user, $bot, $chat]) {
        DB::table('telegram_bot_contacts')->insert([
            'user_id' => $user->id,
            'bot_key' => $bot,
            'chat_id' => $chat,
            'delivery_status' => 'reachable',
            'last_seen_at' => Carbon::parse('2026-11-27 00:00:00', 'Asia/Tehran')->utc(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
    $reader = app(ReadCrmDirectory::class);
    $filters = crm01bFilters(['advancedConditions' => [['field' => 'last_seen', 'operator' => 'eq', 'value' => '2026-11-27']]]);
    expect($reader->handle($root->id, 'customers', $filters)['rows']->total())->toBe(1)
        ->and((int) $reader->handle($root->id, 'customers', $filters)['rows']->items()[0]->id)->toBe($seen->id);
    $filters = crm01bFilters(['advancedConditions' => [['field' => 'last_seen', 'operator' => 'lte', 'value' => '2026-11-26']]]);
    expect($reader->handle($root->id, 'customers', $filters)['rows']->total())->toBe(0);
    $filters = crm01bFilters(['advancedConditions' => [['field' => 'seen', 'operator' => 'eq', 'value' => '0']]]);
    $ids = collect($reader->handle($root->id, 'customers', $filters)['rows']->items())->pluck('id')->map(fn ($id) => (int) $id);
    expect($ids->all())->toContain($adminOnly->id, $unknown->id)->not->toContain($seen->id);
    Http::assertNothingSent();
});

it('adds and removes advanced conditions through real Livewire requests', function (): void {
    $root = crm01bUser('super-admin');
    $member = crm01bUser('member');
    crm01bOrder($member, 'direct', 100_000);
    crm01bUser('member');
    $html = $this->actingAs($root, 'web')->withSession(crm01bSecondFactor($root))->get('https://crm.denagate.ir/admin/crm/customers')->assertOk()->getContent() ?: '';
    expect(preg_match('/wire:snapshot="([^"]+)"/', $html, $matches))->toBe(1);
    $snapshot = htmlspecialchars_decode($matches[1], ENT_QUOTES);
    $url = 'https://crm.denagate.ir'.app(HandleRequests::class)->getUpdateUri();
    $response = $this->postJson($url, ['components' => [[
        'snapshot' => $snapshot, 'updates' => [],
        'calls' => [['path' => '', 'method' => 'addAdvancedCondition', 'params' => []]],
    ]]], ['X-Livewire' => 'true'])->assertOk();
    expect($response->json('components.0.effects.html'))->toContain('حذف شرط', 'تعداد نتایج: ۱');
    $response = $this->postJson($url, ['components' => [[
        'snapshot' => $response->json('components.0.snapshot'), 'updates' => [],
        'calls' => [['path' => '', 'method' => 'removeAdvancedCondition', 'params' => [0]]],
    ]]], ['X-Livewire' => 'true'])->assertOk();
    expect($response->json('components.0.effects.html'))->toContain('تعداد نتایج: ۲')->not->toContain('حذف شرط');
    Http::assertNothingSent();
});

it('scores canonical lifetime purchases and groups only active direct customers independently of report filters', function (): void {
    config()->set('billing.topups_enabled', true);
    $root = crm01bUser('super-admin');
    $valuable = crm01bUser('member');
    $old = crm01bUser('member', ['created_at' => now()->subMonths(3)]);
    $boundary = crm01bUser('member');
    $trial = crm01bUser('member');
    $unknown = crm01bUser('member');
    $inactive = crm01bUser('member', ['is_active' => false]);
    $reseller = crm01bUser('reseller');
    $reseller->assignRole('member');
    $staff = crm01bUser('admin');
    $staff->assignRole('member');

    foreach ([$valuable, $inactive, $reseller, $staff] as $user) {
        foreach (range(1, 3) as $index) {
            crm01bOrder($user, 'direct', 2_000_000);
        }
    }
    crm01bOrder($valuable, 'direct', 9_000_000, 'refunded');
    crm01bOrder($trial, 'direct', 9_000_000, 'pending_payment', false);
    $this->travelTo(Carbon::parse('2026-10-28 23:59:59', 'Asia/Tehran')->utc());
    crm01bOrder($old, 'direct', 1_000_000);
    $this->travelTo(Carbon::parse('2026-10-29 00:00:00', 'Asia/Tehran')->utc());
    crm01bOrder($boundary, null, 3_000_000);
    $this->travelTo(Carbon::parse('2026-11-27 12:00:00', 'Asia/Tehran')->utc());
    app(CreditVerifiedAdminBankTopup::class)->handle($root->id, $trial->id, 100_000, 'CRMSEGMENTWALLET', 'Fixture credit');
    DB::table('trial_claims')->insert([
        'user_id' => $trial->id, 'telegram_user_id' => 997115,
        'phone_fingerprint' => hash('sha256', 'crm-segment-trial'),
        'state' => 'active', 'activated_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    foreach ([[$old, 'sales', 997116], [$unknown, 'admin', 997117]] as [$user, $bot, $chat]) {
        DB::table('telegram_bot_contacts')->insert([
            'user_id' => $user->id, 'bot_key' => $bot, 'chat_id' => $chat,
            'delivery_status' => 'reachable', 'last_seen_at' => now()->subDays(31),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    $reader = app(ReadCrmDirectory::class);
    $data = $reader->handle($root->id, 'customers', crm01bFilters(['segment' => 'all', 'period' => 'yesterday']));
    $counts = array_map('intval', $data['segments']);
    expect($counts)->toBe([
        'total' => 6, 'valuable' => 1, 'loyal' => 1, 'new_customer' => 4,
        'trial_only' => 1, 'wallet_positive' => 1, 'at_risk' => 1,
        'old_interaction' => 1, 'unknown_interaction' => 4,
    ]);
    $rows = collect($data['rows']->items())->keyBy('id');
    $v = $rows[$valuable->id];
    expect([(int) $v->r_score, (int) $v->f_score, (int) $v->m_score, (int) $v->lifetime_orders, (int) $v->lifetime_rials])
        ->toBe([5, 3, 4, 3, 6_000_000])
        ->and((int) $v->revenue_rials)->toBe(0)
        ->and((int) $rows[$old->id]->r_score)->toBe(2)
        ->and((int) $rows[$boundary->id]->r_score)->toBe(3)
        ->and($rows[$trial->id]->r_score)->toBeNull()
        ->and($rows[$trial->id]->f_score)->toBeNull()
        ->and($rows[$trial->id]->m_score)->toBeNull();
    foreach (['valuable' => $valuable, 'loyal' => $valuable, 'trial_only' => $trial, 'wallet_positive' => $trial, 'at_risk' => $old, 'old_interaction' => $old] as $key => $user) {
        $selected = $reader->handle($root->id, 'customers', crm01bFilters(['segment' => $key]));
        expect($selected['rows']->total())->toBe(1)
            ->and((int) $selected['rows']->items()[0]->id)->toBe($user->id);
    }
    $filtered = $reader->handle($root->id, 'customers', crm01bFilters([
        'segment' => 'valuable',
        'advancedConditions' => [['field' => 'orders', 'operator' => 'eq', 'value' => '0']],
    ]));
    expect($filtered['rows']->total())->toBe(0)
        ->and((int) $filtered['segments']['valuable'])->toBe(1);
    expect($reader->handle($root->id, 'customers', crm01bFilters())['segments'])->toBeNull();
    expect(fn () => $reader->handle($trial->id, 'customers', crm01bFilters(['segment' => 'all'])))->toThrow(AuthorizationException::class);
    expect(fn () => $reader->handle($root->id, 'resellers', crm01bFilters(['segment' => 'all'])))->toThrow(ValidationException::class);
    expect(fn () => $reader->handle($root->id, 'customers', crm01bFilters(['segment' => 'invalid'])))->toThrow(ValidationException::class);
    Http::assertNothingSent();
});

it('renders optional customer segmentation and selects groups using real Livewire updates', function (): void {
    $root = crm01bUser('super-admin');
    $member = crm01bUser('member');
    crm01bOrder($member, 'direct', 100_000);
    crm01bUser('member');
    $html = $this->actingAs($root, 'web')->withSession(crm01bSecondFactor($root))->get('https://crm.denagate.ir/admin/crm/customers')->assertOk()
        ->assertSee('نمایش گروه‌ها')->assertDontSee('امتیاز RFM (کل سابقه)')->getContent() ?: '';
    expect(preg_match('/wire:snapshot="([^"]+)"/', $html, $matches))->toBe(1);
    $snapshot = htmlspecialchars_decode($matches[1], ENT_QUOTES);
    $url = 'https://crm.denagate.ir'.app(HandleRequests::class)->getUpdateUri();
    $response = $this->postJson($url, ['components' => [[
        'snapshot' => $snapshot, 'updates' => ['segment' => 'all'], 'calls' => [],
    ]]], ['X-Livewire' => 'true'])->assertOk();
    expect($response->json('components.0.effects.html'))->toContain('امتیاز RFM (کل سابقه)', 'بدون خرید معتبر', 'تعداد نتایج: ۲');
    $response = $this->postJson($url, ['components' => [[
        'snapshot' => $response->json('components.0.snapshot'), 'updates' => ['segment' => 'loyal'], 'calls' => [],
    ]]], ['X-Livewire' => 'true'])->assertOk();
    expect($response->json('components.0.effects.html'))->toContain('تعداد نتایج: ۰');
    $this->get('https://crm.denagate.ir/admin/crm/resellers')->assertOk()->assertDontSee('نمایش گروه‌ها');
    Http::assertNothingSent();
});

it('stores personal validated filter criteria without search text or result snapshots and denies foreign preset IDs', function (): void {
    $root = crm01bUser('super-admin');
    $other = User::factory()->create();
    $other->syncRoles(['super-admin']);
    TelegramAccount::query()->create(['user_id' => $other->id, 'telegram_user_id' => 997102]);
    $member = crm01bUser('member');
    $manager = app(ManageCrmSavedFilters::class);
    $criteria = crm01bFilters([
        'period' => '7', 'search' => 'private-search', 'segment' => 'wallet_positive',
        'advancedMode' => 'or',
        'advancedConditions' => [['field' => 'wallet', 'operator' => 'gte', 'value' => '10000']],
        'page' => 4, 'from' => '2026-11-01', 'until' => '2026-11-05',
    ]);
    $id = $manager->save($root->id, 'اعتبار مشتریان', $criteria);
    $saved = $manager->load($root->id, $id);
    expect($manager->list($root->id))->toBe([['id' => (string) $id, 'name' => 'اعتبار مشتریان']])
        ->and($manager->list($other->id))->toBe([])
        ->and($saved['criteria']['period'])->toBe('7')
        ->and($saved['criteria']['from'])->toBeNull()
        ->and($saved['criteria']['until'])->toBeNull()
        ->and($saved['criteria']['advancedConditions'])->toBe($criteria['advancedConditions'])
        ->and($saved['criteria']['segment'])->toBe('wallet_positive')
        ->and($saved['criteria'])->not->toHaveKeys(['search', 'page', 'phone', 'orderStatus']);
    expect((string) DB::table('crm_saved_filters')->where('id', $id)->value('criteria'))->not->toContain('private-search');
    expect(fn () => $manager->load($other->id, $id))->toThrow(ValidationException::class);
    expect(fn () => $manager->save($other->id, 'foreign', $criteria, $id))->toThrow(ValidationException::class);
    expect(fn () => $manager->delete($other->id, $id))->toThrow(ValidationException::class);
    expect(fn () => $manager->list($member->id))->toThrow(AuthorizationException::class);
    expect(fn () => $manager->load($member->id, $id))->toThrow(AuthorizationException::class);
    expect(fn () => $manager->save($member->id, 'denied', $criteria))->toThrow(AuthorizationException::class);
    expect(fn () => $manager->delete($member->id, $id))->toThrow(AuthorizationException::class);
    expect(fn () => $manager->save($root->id, 'اعتبار مشتریان', $criteria))->toThrow(ValidationException::class);
    expect(fn () => $manager->save($root->id, 'invalid', [...$criteria, 'segment' => 'unknown']))->toThrow(ValidationException::class);
    expect(fn () => $manager->save($root->id, 'invalid', [...$criteria, 'advancedConditions' => [['field' => 'wallet', 'operator' => 'gte', 'value' => 'bad']]]))->toThrow(ValidationException::class);
    expect($manager->save($root->id, 'نام جدید', [...$criteria, 'period' => 'custom', 'from' => '2026-11-01', 'until' => '2026-11-05'], $id))->toBe($id);
    expect($manager->load($root->id, $id)['criteria']['from'])->toBe('2026-11-01');
    expect($manager->list($root->id))->toBe([['id' => (string) $id, 'name' => 'نام جدید']]);
    DB::table('crm_saved_filters')->where('id', $id)->update(['criteria' => json_encode(['period' => 'invalid'], JSON_THROW_ON_ERROR)]);
    expect(fn () => $manager->load($root->id, $id))->toThrow(ValidationException::class);
    $manager->delete($root->id, $id);
    expect($manager->list($root->id))->toBe([]);
    expect(DB::table('crm_saved_filters')->count())->toBe(0);
    Http::assertNothingSent();
});

it('bounds saved filter count per owner and permits editing an existing filter at capacity', function (): void {
    $root = crm01bUser('super-admin');
    $manager = app(ManageCrmSavedFilters::class);
    $criteria = crm01bFilters(['segment' => 'off', 'advancedMode' => 'and', 'advancedConditions' => []]);
    $ids = [];
    for ($i = 1; $i <= 30; $i++) {
        $ids[] = $manager->save($root->id, 'Filter '.$i, $criteria);
    }
    expect($manager->list($root->id))->toHaveCount(30);
    expect(fn () => $manager->save($root->id, 'Overflow', $criteria))->toThrow(ValidationException::class);
    expect($manager->save($root->id, 'Renamed', $criteria, $ids[0]))->toBe($ids[0]);
    $manager->delete($root->id, $ids[0]);
    expect($manager->save($root->id, 'Replacement', $criteria))->toBeGreaterThan(0);
    expect($manager->list($root->id))->toHaveCount(30);
});

it('saves applies updates and deletes customer presets through real Livewire requests', function (): void {
    $root = crm01bUser('super-admin');
    $buyer = crm01bUser('member');
    crm01bOrder($buyer, 'direct', 100_000);
    crm01bUser('member');
    $html = $this->actingAs($root, 'web')->withSession(crm01bSecondFactor($root))->get('https://crm.denagate.ir/admin/crm/customers')->assertOk()
        ->assertSee('فیلترهای ذخیره‌شده')->getContent() ?: '';
    expect(preg_match('/wire:snapshot="([^"]+)"/', $html, $matches))->toBe(1);
    $snapshot = htmlspecialchars_decode($matches[1], ENT_QUOTES);
    $url = 'https://crm.denagate.ir'.app(HandleRequests::class)->getUpdateUri();
    $response = $this->postJson($url, ['components' => [[
        'snapshot' => $snapshot, 'updates' => ['purchase' => 'yes', 'savedFilterName' => 'خریداران'],
        'calls' => [['path' => '', 'method' => 'createSavedFilter', 'params' => []]],
    ]]], ['X-Livewire' => 'true'])->assertOk();
    expect($response->json('components.0.effects.html'))->toContain('فیلتر ذخیره شد.', 'تعداد نتایج: ۱');
    $id = (string) DB::table('crm_saved_filters')->where('owner_user_id', $root->id)->value('id');
    $response = $this->postJson($url, ['components' => [[
        'snapshot' => $response->json('components.0.snapshot'), 'updates' => ['purchase' => 'all', 'search' => 'no-match', 'savedFilterId' => $id],
        'calls' => [['path' => '', 'method' => 'applySavedFilter', 'params' => []]],
    ]]], ['X-Livewire' => 'true'])->assertOk();
    expect($response->json('components.0.effects.html'))->toContain('فیلتر اعمال شد.', 'تعداد نتایج: ۱');
    $response = $this->postJson($url, ['components' => [[
        'snapshot' => $response->json('components.0.snapshot'), 'updates' => ['purchase' => 'all', 'savedFilterName' => 'همه مشتریان'],
        'calls' => [['path' => '', 'method' => 'updateSavedFilter', 'params' => []]],
    ]]], ['X-Livewire' => 'true'])->assertOk();
    expect($response->json('components.0.effects.html'))->toContain('فیلتر ذخیره شد.', 'تعداد نتایج: ۲');
    expect(app(ManageCrmSavedFilters::class)->load($root->id, (int) $id)['criteria']['purchase'])->toBe('all');
    $response = $this->postJson($url, ['components' => [[
        'snapshot' => $response->json('components.0.snapshot'), 'updates' => [],
        'calls' => [['path' => '', 'method' => 'deleteSavedFilter', 'params' => []]],
    ]]], ['X-Livewire' => 'true'])->assertOk();
    expect($response->json('components.0.effects.html'))->toContain('فیلتر ذخیره‌شده حذف شد.');
    expect(DB::table('crm_saved_filters')->count())->toBe(0);
    $this->get('https://crm.denagate.ir/admin/crm/resellers')->assertOk()->assertSee('فیلترهای ذخیره‌شده');
    Http::assertNothingSent();
});

it('logs optional dashboard database failures with safe diagnostics only', function (): void {
    $root = crm01bUser('super-admin');
    $thrown = false;
    DB::connection()->beforeExecuting(static function (string $query, array $bindings, Connection $connection) use (&$thrown): void {
        if ($thrown || ! str_contains($query, 'billing_verified_receipts')) {
            return;
        }

        $thrown = true;
        $previous = new PDOException('sensitive database detail');
        $previous->errorInfo = ['HY000', 1, 'sensitive database detail'];

        throw new QueryException($connection->getName(), $query, $bindings, $previous);
    });
    Log::spy();

    $data = app(ReadCrmDirectory::class)->handle($root->id, 'dashboard', crm01bFilters());

    expect($data['cash'])->toBeNull();
    Log::shouldHaveReceived('warning')->once()->withArgs(static function (string $message, array $context): bool {
        return $message === 'CRM dashboard cash source unavailable'
            && ($context['exception_class'] ?? null) === QueryException::class
            && ($context['sql_state'] ?? null) === 'HY000'
            && array_keys($context) === ['exception_class', 'sql_state'];
    });
    Http::assertNothingSent();
});

it('exports all matching customer rows with canonical values and safe encodings regardless of current page', function (): void {
    $root = crm01bUser('super-admin');
    $buyer = crm01bUser('member', ['name' => '=1+1']);
    $markup = crm01bUser('member', ['name' => '<img src=x>|[link](https://example.test)']);
    $excluded = crm01bUser('member');
    $reseller = crm01bUser('reseller');
    $reseller->assignRole('member');
    crm01bOrder($buyer, 'direct', 100_000);
    crm01bOrder($buyer, 'direct', 900_000, 'refunded');
    crm01bOrder($markup, 'direct', 200_000);
    crm01bOrder($excluded, 'direct', 900_000, 'pending_payment', false);
    crm01bOrder($reseller, 'reseller', 900_000);
    $filters = crm01bFilters([
        'page' => 999, 'segment' => 'all',
        'advancedConditions' => [['field' => 'orders', 'operator' => 'gte', 'value' => '1']],
    ]);
    $export = app(ExportCrmDirectory::class);
    $json = $export->handle($root->id, 'customers', $filters, 'json');
    $payload = json_decode($json['content'], true, flags: JSON_THROW_ON_ERROR);
    expect(array_column($payload['rows'], 'id'))->toBe([$markup->id, $buyer->id])
        ->and(array_column($payload['rows'], 'revenue_rials'))->toBe([200_000, 100_000])
        ->and($payload['rows'][1]['name'])->toBe('=1+1')
        ->and($payload['rows'][1]['r_score'])->toBe(5)
        ->and($payload['rows'][1])->not->toHaveKeys(['email', 'password', 'telegram_user_id']);
    $csv = $export->handle($root->id, 'customers', $filters, 'csv')['content'];
    expect($csv)->toStartWith("\xEF\xBB\xBF")->toContain("'=1+1");
    $markdown = $export->handle($root->id, 'customers', $filters, 'md')['content'];
    expect($markdown)->toContain('&lt;img', '&#124;', '&#91;link&#93;')->not->toContain('<img');
    $empty = $export->handle($root->id, 'customers', [...$filters, 'search' => 'no matching account'], 'json');
    expect(json_decode($empty['content'], true, flags: JSON_THROW_ON_ERROR)['rows'])->toBe([]);
    expect(fn () => $export->handle($buyer->id, 'customers', $filters, 'csv'))->toThrow(AuthorizationException::class);
    expect(fn () => $export->handle($root->id, 'dashboard', $filters, 'csv'))->toThrow(ValidationException::class);
    expect(fn () => $export->handle($root->id, 'customers', $filters, 'exe'))->toThrow(ValidationException::class);
    expect(fn () => $export->handle($root->id, 'customers', [...$filters, 'segment' => 'unknown'], 'json'))->toThrow(ValidationException::class);
    Http::assertNothingSent();
});

it('exports bounded trial and Sales Bot evidence without exposing private identifiers or payloads', function (): void {
    $root = crm01bUser('super-admin');
    $buyer = crm01bUser('member');
    $noEvidence = crm01bUser('member');
    $otherEvidence = crm01bUser('member');
    $reseller = crm01bUser('reseller');

    $telegramId = 998901;
    TelegramAccount::query()->create(['user_id' => $buyer->id, 'telegram_user_id' => $telegramId]);
    DB::table('telegram_bot_contacts')->insert([
        'user_id' => $buyer->id,
        'bot_key' => 'sales',
        'chat_id' => $telegramId,
        'delivery_status' => 'reachable',
        'last_seen_at' => now()->subHours(2),
        'created_at' => now()->subDays(3),
        'updated_at' => now(),
    ]);
    DB::table('trial_claims')->insert([
        'user_id' => $buyer->id,
        'telegram_user_id' => $telegramId,
        'phone_fingerprint' => hash('sha256', 'crm-f09-trial-evidence'),
        'state' => 'ended',
        'activated_at' => now()->subDays(2),
        'ended_at' => now()->subDay(),
        'end_reason' => 'traffic',
        'created_at' => now()->subDays(2),
        'updated_at' => now(),
    ]);

    expect(app(ReadCrmDirectory::class)->customerExportEvidence($root->id, [$reseller->id]))->toBe([]);

    $exporter = app(ExportCrmDirectory::class);
    $filters = crm01bFilters();
    $beforeEvidence = json_decode($exporter->handle($root->id, 'customers', $filters, 'json')['content'], true, flags: JSON_THROW_ON_ERROR);
    $beforeRows = collect($beforeEvidence['rows'])->keyBy('id');
    expect($beforeRows[$buyer->id]['interaction_count'])->toBeNull()
        ->and($beforeRows[$buyer->id]['interaction_evidence_since_utc'])->toBeNull();

    foreach ([[$otherEvidence, 9920000, 3], [$buyer, 9920001, 2], [$buyer, 9920002, 1]] as [$user, $updateId, $days]) {
        DB::table('sales_bot_interactions')->insert([
            'user_id' => $user->id,
            'update_id' => $updateId,
            'kind' => 'callback',
            'recorded_at' => now()->subDays($days),
        ]);
    }

    $json = $exporter->handle($root->id, 'customers', $filters, 'json')['content'];
    $payload = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    $rows = collect($payload['rows'])->keyBy('id');

    expect($rows[$buyer->id])->toMatchArray([
        'trial_state' => 'ended',
        'trial_end_reason' => 'traffic',
        'sales_bot_status' => 'reachable',
        'interaction_count' => 2,
    ])
        ->and($rows[$buyer->id]['trial_activated_at_utc'])->not->toBeNull()
        ->and($rows[$buyer->id]['trial_ended_at_utc'])->not->toBeNull()
        ->and($rows[$buyer->id]['sales_bot_last_seen_at_utc'])->not->toBeNull()
        ->and($rows[$buyer->id]['interaction_first_recorded_at_utc'])->not->toBeNull()
        ->and($rows[$buyer->id]['interaction_last_recorded_at_utc'])->not->toBeNull()
        ->and($rows[$buyer->id]['interaction_first_recorded_at_utc'])->not->toBe($rows[$buyer->id]['interaction_last_recorded_at_utc'])
        ->and($rows[$buyer->id]['interaction_evidence_since_utc'])->toBe($rows[$otherEvidence->id]['interaction_first_recorded_at_utc'])
        ->and($rows[$noEvidence->id])->toMatchArray([
            'trial_state' => 'none',
            'trial_end_reason' => null,
            'sales_bot_status' => 'unknown',
            'interaction_count' => 0,
        ])
        ->and($rows[$noEvidence->id]['interaction_first_recorded_at_utc'])->toBeNull()
        ->and($rows[$noEvidence->id]['interaction_evidence_since_utc'])->toBe($rows[$buyer->id]['interaction_evidence_since_utc'])
        ->and(array_keys($rows[$buyer->id]))->toContain('trial_activated_at_utc', 'sales_bot_status', 'interaction_count')
        ->and($json)->not->toContain((string) $telegramId, '9920000', '9920001', '9920002', 'chat_id', 'update_id', 'phone_fingerprint');

    $csv = $exporter->handle($root->id, 'customers', $filters, 'csv')['content'];
    expect($csv)->toContain('trial_state', 'sales_bot_status', 'interaction_count')
        ->not->toContain((string) $telegramId, '9920000', '9920001', '9920002');
    $markdown = $exporter->handle($root->id, 'customers', $filters, 'md')['content'];
    expect($markdown)->toContain('trial_state', 'sales_bot_status', 'interaction_count')
        ->not->toContain((string) $telegramId, '9920000', '9920001', '9920002');
    Http::assertNothingSent();
});

it('exports reseller and grouped contact reports without raw downstream contact identifiers', function (): void {
    $root = crm01bUser('super-admin');
    $reseller = crm01bUser('reseller');
    $first = crm01bOrder($reseller, 'reseller', 100_000);
    $second = crm01bOrder($reseller, 'reseller', 200_000);
    foreach ([$first, $second] as $order) {
        DB::table('sales_service_customer_labels')->insert([
            'sales_order_id' => $order, 'phone' => '+989121234567', 'label' => 'private contact name',
        ]);
    }
    $export = app(ExportCrmDirectory::class);
    $filters = crm01bFilters(['sort' => 'order_id', 'phone' => 'yes']);
    $file = $export->handle($root->id, 'contacts', $filters, 'json');
    expect($file['content'])->not->toContain('+989121234567', 'private contact name');
    $rows = json_decode($file['content'], true, flags: JSON_THROW_ON_ERROR)['rows'];
    expect($rows)->toHaveCount(2)->and($rows[0]['phone_present'])->toBeTrue();
    $file = $export->handle($root->id, 'contacts', [...$filters, 'groupContacts' => true], 'json');
    $rows = json_decode($file['content'], true, flags: JSON_THROW_ON_ERROR)['rows'];
    expect($rows)->toHaveCount(1)
        ->and($rows[0]['records_count'])->toBe(2)
        ->and($rows[0]['purchased_count'])->toBe(2);
    $file = $export->handle($root->id, 'resellers', crm01bFilters(), 'json');
    $rows = json_decode($file['content'], true, flags: JSON_THROW_ON_ERROR)['rows'];
    expect($rows)->toHaveCount(1)->and($rows[0]['revenue_rials'])->toBe(300_000);
    Http::assertNothingSent();
});

it('rejects oversized directory exports rather than silently truncating', function (): void {
    $root = crm01bUser('super-admin');
    $role = Role::findByName('member', 'web');
    $modelType = $root->getMorphClass();
    for ($i = 0; $i <= ReadCrmDirectory::EXPORT_LIMIT; $i++) {
        $id = DB::table('users')->insertGetId([
            'name' => 'Export fixture', 'email' => 'crm-export-'.$i.'@example.test',
            'password' => 'fixture', 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('model_has_roles')->insert(['role_id' => $role->id, 'model_type' => $modelType, 'model_id' => $id]);
    }
    $export = app(ExportCrmDirectory::class);
    expect(fn () => $export->handle($root->id, 'customers', crm01bFilters(), 'json'))->toThrow(ValidationException::class);
});

it('returns actual Livewire file download with current directory filters', function (): void {
    $root = crm01bUser('super-admin');
    $buyer = crm01bUser('member');
    crm01bOrder($buyer, 'direct', 100_000);
    crm01bUser('member');
    $html = $this->actingAs($root, 'web')->withSession(crm01bSecondFactor($root))->get('https://crm.denagate.ir/admin/crm/customers')->assertOk()
        ->assertSee('خروجی نتایج فیلترشده')->getContent() ?: '';
    expect(preg_match('/wire:snapshot="([^"]+)"/', $html, $matches))->toBe(1);
    $snapshot = htmlspecialchars_decode($matches[1], ENT_QUOTES);
    $url = 'https://crm.denagate.ir'.app(HandleRequests::class)->getUpdateUri();
    $response = $this->postJson($url, ['components' => [[
        'snapshot' => $snapshot, 'updates' => ['purchase' => 'yes'],
        'calls' => [['path' => '', 'method' => 'exportDirectory', 'params' => ['json']]],
    ]]], ['X-Livewire' => 'true'])->assertOk();
    $download = $response->json('components.0.effects.download');
    expect($download['name'])->toEndWith('.json');
    $payload = json_decode(base64_decode($download['content']), true, flags: JSON_THROW_ON_ERROR);
    expect(array_column($payload['rows'], 'id'))->toBe([$buyer->id]);
    $this->get('https://crm.denagate.ir/admin/crm')->assertOk()->assertDontSee('خروجی نتایج فیلترشده');
    Http::assertNothingSent();
});

it('distinguishes a missing wallet from recorded zero and reconciles profile with advanced filters', function (): void {
    $root = crm01bUser('super-admin');
    $missing = crm01bUser('member');
    $zero = crm01bUser('member');
    $positive = crm01bUser('member');
    $negative = crm01bUser('member');
    foreach ([$zero, $positive, $negative] as $user) {
        $wallet = DB::table('billing_wallets')->insertGetId([
            'user_id' => $user->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        if ($user->id === $zero->id) {
            continue;
        }
        $journal = DB::table('billing_journals')->insertGetId([
            'wallet_id' => $wallet, 'kind' => 'fixture', 'idempotency_key' => 'crm-review-wallet-'.$user->id, 'created_at' => now(),
        ]);
        DB::table('billing_postings')->insert([
            'journal_id' => $journal, 'wallet_id' => $wallet, 'account_code' => 'wallet_liability',
            'side' => $user->id === $positive->id ? 'credit' : 'debit', 'amount_rials' => 100_000,
        ]);
    }
    $profile = app(ReadCrmProfile::class);
    foreach ([[$missing, null], [$zero, 0], [$positive, 100_000], [$negative, -100_000]] as [$user, $expected]) {
        $data = $profile->handle($root->id, $user->id, false, crm01cFilters());
        expect($data['wallet'])->toBe($expected)
            ->and($data['walletState'])->toBe($expected === null ? 'missing' : 'available');
    }
    $directory = app(ReadCrmDirectory::class);
    $rows = $directory->handle($root->id, 'customers', crm01bFilters([
        'advancedConditions' => [['field' => 'wallet', 'operator' => 'eq', 'value' => '0']],
    ]))['rows'];
    expect(array_map(static fn ($row): int => (int) $row->id, $rows->items()))->toBe([$zero->id]);
    $rows = $directory->handle($root->id, 'customers', crm01bFilters([
        'advancedConditions' => [['field' => 'wallet_known', 'operator' => 'eq', 'value' => '0']],
    ]))['rows'];
    expect(array_map(static fn ($row): int => (int) $row->id, $rows->items()))->toBe([$missing->id]);
    expect(app(BrowseCustomerWallets::class)->balanceForUser($root->id, $missing->id))->toBe(0);
    $this->actingAs($root, 'web')->withSession(crm01bSecondFactor($root))->get('https://crm.denagate.ir/admin/crm/customers/'.$missing->id)
        ->assertOk()->assertSee('کیف پول ثبت نشده است');
    Http::assertNothingSent();
});

it('keeps global reseller sales rank across search status filters and exports with ties', function (): void {
    $root = crm01bUser('super-admin');
    $first = crm01bUser('reseller', ['name' => 'Rank Leader']);
    $second = crm01bUser('reseller', ['name' => 'Rank Second']);
    $tie = crm01bUser('reseller', ['name' => 'Rank Tie']);
    $third = crm01bUser('reseller', ['name' => 'Rank Third']);
    $tie->forceFill(['is_active' => false])->save();
    crm01bOrder($first, 'reseller', 900_000);
    crm01bOrder($second, 'reseller', 500_000);
    crm01bOrder($tie, 'reseller', 500_000);
    crm01bOrder($third, 'reseller', 100_000);
    crm01bOrder($third, null, 2_000_000);
    $directory = app(ReadCrmDirectory::class);
    $rows = $directory->handle($root->id, 'resellers', crm01bFilters())['rows'];
    expect(array_map(static fn ($row): int => (int) $row->sales_rank, $rows->items()))->toBe([1, 2, 2, 3]);
    foreach ([
        ['search' => 'Rank Second'],
        ['status' => 'inactive'],
    ] as $overrides) {
        $filters = crm01bFilters($overrides);
        $rows = $directory->handle($root->id, 'resellers', $filters)['rows'];
        expect($rows->total())->toBe(1)->and((int) $rows->items()[0]->sales_rank)->toBe(2);
        $file = app(ExportCrmDirectory::class)->handle($root->id, 'resellers', $filters, 'json');
        $export = json_decode($file['content'], true, flags: JSON_THROW_ON_ERROR)['rows'];
        expect($export[0]['sales_rank'])->toBe(2);
    }
    Http::assertNothingSent();
});

it('sorts reseller contacts by order ID and date in grouped and ungrouped profile tables', function (): void {
    $root = crm01bUser('super-admin');
    $reseller = crm01bUser('reseller');
    $lowerIdNewerDate = crm01bOrder($reseller, 'reseller', 100_000);
    $higherIdOlderDate = crm01bOrder($reseller, 'reseller', 200_000);
    DB::table('sales_orders')->where('id', $lowerIdNewerDate)->update(['created_at' => '2026-11-25 10:00:00']);
    DB::table('sales_orders')->where('id', $higherIdOlderDate)->update(['created_at' => '2026-11-20 10:00:00']);
    DB::table('sales_service_customer_labels')->insert([
        ['sales_order_id' => $lowerIdNewerDate, 'label' => 'Newer date', 'phone' => '+989121111111'],
        ['sales_order_id' => $higherIdOlderDate, 'label' => 'Older date', 'phone' => '+989122222222'],
    ]);

    $reader = app(ReadCrmProfile::class);
    $read = static fn (bool $grouped, string $sort, string $direction) => $reader->handle(
        $root->id,
        $reseller->id,
        true,
        crm01cFilters(['tab' => 'contacts', 'groupContacts' => $grouped, 'sort' => $sort, 'direction' => $direction]),
    )['rows']->items();
    expect(array_map(static fn ($row): string => (string) $row->label, $read(false, 'created_at', 'asc')))
        ->toBe(['Older date', 'Newer date'])
        ->and(array_map(static fn ($row): string => (string) $row->label, $read(false, 'created_at', 'desc')))
        ->toBe(['Newer date', 'Older date'])
        ->and(array_map(static fn ($row): int => (int) $row->order_id, $read(false, 'order_id', 'asc')))
        ->toBe([$lowerIdNewerDate, $higherIdOlderDate])
        ->and(array_map(static fn ($row): int => (int) $row->order_id, $read(false, 'order_id', 'desc')))
        ->toBe([$higherIdOlderDate, $lowerIdNewerDate])
        ->and(array_map(static fn ($row): string => (string) $row->label, $read(true, 'created_at', 'asc')))
        ->toBe(['Older date', 'Newer date'])
        ->and(array_map(static fn ($row): string => (string) $row->label, $read(true, 'created_at', 'desc')))
        ->toBe(['Newer date', 'Older date']);

    $html = $this->actingAs($root, 'web')->withSession(crm01bSecondFactor($root))->get('https://crm.denagate.ir/admin/crm/resellers/'.$reseller->id)
        ->assertOk()->getContent() ?: '';
    expect(preg_match('/wire:snapshot="([^"]+)"/', $html, $matches))->toBe(1);
    $snapshot = htmlspecialchars_decode($matches[1], ENT_QUOTES);
    $url = 'https://crm.denagate.ir'.app(HandleRequests::class)->getUpdateUri();
    $tabResponse = $this->postJson($url, ['components' => [[
        'snapshot' => $snapshot, 'updates' => ['tab' => 'contacts'], 'calls' => [],
    ]]], ['X-Livewire' => 'true'])->assertOk();
    $sortResponse = $this->postJson($url, ['components' => [[
        'snapshot' => $tabResponse->json('components.0.snapshot'),
        'updates' => ['sortBy' => ['column' => 'created_at', 'direction' => 'asc']],
        'calls' => [],
    ]]], ['X-Livewire' => 'true'])->assertOk();
    $rendered = $sortResponse->json('components.0.effects.html');
    expect(strpos($rendered, 'Older date'))->toBeLessThan(strpos($rendered, 'Newer date'));

    $groupedResponse = $this->postJson($url, ['components' => [[
        'snapshot' => $sortResponse->json('components.0.snapshot'),
        'updates' => [
            'groupContacts' => true,
            'sortBy' => ['column' => 'created_at', 'direction' => 'desc'],
        ],
        'calls' => [],
    ]]], ['X-Livewire' => 'true'])->assertOk();
    $rendered = $groupedResponse->json('components.0.effects.html');
    expect(strpos($rendered, 'Newer date'))->toBeLessThan(strpos($rendered, 'Older date'));
    Http::assertNothingSent();
});

it('loads the selected preset name without applying it and clears stale or foreign selections', function (): void {
    $root = crm01bUser('super-admin');
    $otherRoot = User::factory()->create();
    $otherRoot->syncRoles(['super-admin']);
    TelegramAccount::query()->create(['user_id' => $otherRoot->id, 'telegram_user_id' => 997102]);
    $buyer = crm01bUser('member');
    crm01bUser('member');
    crm01bUser('member');
    crm01bOrder($buyer, 'direct', 100_000);

    $manager = app(ManageCrmSavedFilters::class);
    $criteria = crm01bFilters(['segment' => 'off', 'advancedMode' => 'and', 'advancedConditions' => []]);
    $firstId = $manager->save($root->id, 'Preset A', [...$criteria, 'purchase' => 'yes']);
    $secondId = $manager->save($root->id, 'Preset B', [...$criteria, 'purchase' => 'no']);
    $foreignId = $manager->save($otherRoot->id, 'Private preset', $criteria);

    $html = $this->actingAs($root, 'web')->withSession(crm01bSecondFactor($root))->get('https://crm.denagate.ir/admin/crm/customers')
        ->assertOk()->getContent() ?: '';
    expect(preg_match('/wire:snapshot="([^"]+)"/', $html, $matches))->toBe(1);
    $snapshot = htmlspecialchars_decode($matches[1], ENT_QUOTES);
    $url = 'https://crm.denagate.ir'.app(HandleRequests::class)->getUpdateUri();
    $send = function (string $state, array $updates = [], array $calls = []) use ($url) {
        return $this->postJson($url, ['components' => [[
            'snapshot' => $state,
            'updates' => $updates,
            'calls' => $calls,
        ]]], ['X-Livewire' => 'true'])->assertOk();
    };

    $selectedFirst = $send($snapshot, ['savedFilterId' => (string) $firstId]);
    $firstState = json_decode($selectedFirst->json('components.0.snapshot'), true, flags: JSON_THROW_ON_ERROR);
    expect($firstState['data']['savedFilterName'])->toBe('Preset A');

    $appliedFirst = $send($selectedFirst->json('components.0.snapshot'), [], [
        ['path' => '', 'method' => 'applySavedFilter', 'params' => []],
    ]);
    $appliedHtml = $appliedFirst->json('components.0.effects.html');
    expect($appliedHtml)->toContain('فیلتر اعمال شد.', 'تعداد نتایج: ۱');

    $selectedSecond = $send($appliedFirst->json('components.0.snapshot'), ['savedFilterId' => (string) $secondId]);
    $secondState = json_decode($selectedSecond->json('components.0.snapshot'), true, flags: JSON_THROW_ON_ERROR);
    $selectedHtml = $selectedSecond->json('components.0.effects.html');
    expect($secondState['data']['savedFilterName'])->toBe('Preset B')
        ->and($selectedHtml)->not->toContain('فیلتر اعمال شد.')
        ->and($selectedHtml)->toContain('تعداد نتایج: ۱', 'فیلتر «Preset B»');

    $updatedSecond = $send($selectedSecond->json('components.0.snapshot'), ['savedFilterName' => 'Preset B renamed'], [
        ['path' => '', 'method' => 'updateSavedFilter', 'params' => []],
    ]);
    expect($updatedSecond->json('components.0.effects.html'))->toContain('فیلتر ذخیره شد.');
    $savedSecond = $manager->load($root->id, $secondId);
    expect($savedSecond['name'])->toBe('Preset B renamed')
        ->and($savedSecond['criteria']['purchase'])->toBe('yes');

    $foreignSelection = $send($updatedSecond->json('components.0.snapshot'), ['savedFilterId' => (string) $foreignId]);
    $foreignState = json_decode($foreignSelection->json('components.0.snapshot'), true, flags: JSON_THROW_ON_ERROR);
    $foreignHtml = $foreignSelection->json('components.0.effects.html');
    expect($foreignState['data']['savedFilterId'])->toBe('')
        ->and($foreignState['data']['savedFilterName'])->toBe('')
        ->and($foreignHtml)->toContain('فیلتر انتخاب‌شده یافت نشد.')
        ->and($foreignHtml)->not->toContain('Private preset');

    $selectedAgain = $send($foreignSelection->json('components.0.snapshot'), ['savedFilterId' => (string) $secondId]);
    $manager->delete($root->id, $secondId);
    $staleAction = $send($selectedAgain->json('components.0.snapshot'), [], [
        ['path' => '', 'method' => 'applySavedFilter', 'params' => []],
    ]);
    $staleState = json_decode($staleAction->json('components.0.snapshot'), true, flags: JSON_THROW_ON_ERROR);
    expect($staleState['data']['savedFilterId'])->toBe('')
        ->and($staleState['data']['savedFilterName'])->toBe('')
        ->and($staleAction->json('components.0.effects.html'))->toContain('فیلتر انتخاب‌شده یافت نشد.');
    Http::assertNothingSent();
});

/** @return array<string, mixed> */
function crmProviderFixture(int $id, int $order, string $status, string $expiry, int $limit = 104857600, int $used = 0): array
{
    $ref = 'sales-order:'.$order;
    $username = 'sk_'.substr(hash('sha256', $ref), 0, 24);
    $subscription = DB::table('provisioning_subscriptions')->insertGetId([
        'reference' => $ref,
        'remote_username' => $username,
        'remote_user_id' => $id,
        'state' => 'active',
        'last_operation_key' => $ref.':create',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::table('provisioning_order_links')->insert([
        'sales_order_id' => $order,
        'provisioning_subscription_id' => $subscription,
    ]);

    return [
        'id' => $id,
        'username' => $username,
        'description' => 'SkyNetwork ref:'.hash('sha256', $ref),
        'status' => $status,
        'expireAt' => $expiry,
        'shortUuid' => 'fixture-'.$id,
        'trafficLimitBytes' => $limit,
        'trafficLimitStrategy' => 'NO_RESET',
        'userTraffic' => ['usedTrafficBytes' => $used],
        'activeInternalSquads' => [],
        'subscriptionUrl' => 'https://secret.example.test/never-cache',
    ];
}

function crmProviderCache(): string
{
    config()->set('cache.stores.redis', ['driver' => 'array', 'serialize' => false]);
    config()->set('services.remnawave.url', 'https://rw-crm.example.test');
    config()->set('services.remnawave.token', 'fixture-token');
    Cache::forgetDriver('redis');
    Cache::store('redis')->flush();

    return 'crm:rw:inventory:v1:'.hash('sha256', 'https://rw-crm.example.test|fixture-token');
}

it('filters provider services through verified bindings, cached GET inventory and existing export', function (): void {
    $key = crmProviderCache();
    $root = crm01bUser('super-admin');
    $buyer = crm01bUser('member');
    $expired = crm01bUser('member');
    $unknown = crm01bUser('member');
    $unlimited = crm01bUser('member');
    $reseller = crm01bUser('reseller');
    $reseller->assignRole('member');
    $remote = [
        crmProviderFixture(101, crm01bOrder($buyer, 'direct', 100_000), 'ACTIVE', now()->addHours(25)->utc()->toIso8601String(), used: 100 * 1048576),
        crmProviderFixture(102, crm01bOrder($expired, 'direct', 100_000), 'EXPIRED', '2026-11-26T00:00:00Z'),
        crmProviderFixture(103, crm01bOrder($unknown, 'direct', 100_000), 'ACTIVE', '2026-11-28T00:00:00Z'),
        crmProviderFixture(104, crm01bOrder($unlimited, 'direct', 100_000), 'ACTIVE', '2026-11-28T00:00:00Z', limit: 0),
        crmProviderFixture(105, crm01bOrder($reseller, 'reseller', 100_000), 'ACTIVE', '2026-11-28T00:00:00Z'),
    ];
    $remote[2]['description'] = 'SkyNetwork ref:'.str_repeat('a', 64);
    Http::fake(['https://rw-crm.example.test/api/users*' => Http::response(['response' => ['users' => $remote, 'total' => count($remote)]])]);
    $reader = app(ReadCrmDirectory::class);
    $reader->handle($root->id, 'customers', crm01bFilters());
    Http::assertNothingSent();

    $filters = crm01bFilters(['period' => 'yesterday', 'advancedConditions' => [['field' => 'rw_days_left', 'operator' => 'eq', 'value' => '2']]]);
    $data = $reader->handle($root->id, 'customers', $filters);
    expect($data['rows']->total())->toBe(1)
        ->and((int) $data['rows']->items()[0]->id)->toBe($buyer->id)
        ->and($data['providerObservedAt'])->toBe(now()->timestamp);
    $filters['advancedConditions'] = [['field' => 'rw_days_left', 'operator' => 'between', 'value' => '2', 'valueTo' => '2']];
    expect((int) $reader->handle($root->id, 'customers', $filters)['rows']->items()[0]->id)->toBe($buyer->id);
    $filters['advancedConditions'] = [['field' => 'rw_days_left', 'operator' => 'gt', 'value' => '1']];
    expect($reader->handle($root->id, 'customers', $filters)['rows']->total())->toBe(1);
    $filters['advancedConditions'] = [['field' => 'rw_status', 'operator' => 'eq', 'value' => 'EXPIRED']];
    expect((int) $reader->handle($root->id, 'customers', $filters)['rows']->items()[0]->id)->toBe($expired->id);
    $filters['advancedConditions'] = [['field' => 'rw_status', 'operator' => 'eq', 'value' => 'ACTIVE']];
    expect($reader->handle($root->id, 'customers', $filters)['rows']->total())->toBe(2);
    $filters['advancedConditions'] = [['field' => 'rw_remaining_mb', 'operator' => 'eq', 'value' => '0']];
    $data = $reader->handle($root->id, 'customers', $filters);
    expect($data['rows']->total())->toBe(1)
        ->and((int) $data['rows']->items()[0]->id)->toBe($buyer->id);
    $export = json_decode(app(ExportCrmDirectory::class)->handle($root->id, 'customers', $filters, 'json')['content'], true, flags: JSON_THROW_ON_ERROR);
    expect($export['rows'])->toHaveCount(1)
        ->and($export['rows'][0]['id'])->toBe($buyer->id);
    expect(json_encode(Cache::store('redis')->get($key), JSON_THROW_ON_ERROR))->not->toContain('never-cache');
    expect(fn () => $reader->handle($buyer->id, 'customers', $filters))->toThrow(AuthorizationException::class);
    Http::assertSentCount(1);
    Http::assertSent(static fn ($request): bool => $request->method() === 'GET');

    $this->travel(121)->seconds();
    $reader->handle($root->id, 'customers', $filters);
    Http::assertSentCount(2);
});

it('rejects invalid provider criteria and refuses partial inventories instead of returning an unfiltered report', function (): void {
    $key = crmProviderCache();
    $root = crm01bUser('super-admin');
    $reader = app(ReadCrmDirectory::class);
    $filters = crm01bFilters(['advancedConditions' => [['field' => 'rw_status', 'operator' => 'gte', 'value' => 'ACTIVE']]]);
    expect(fn () => $reader->handle($root->id, 'customers', $filters))->toThrow(ValidationException::class);
    Http::assertNothingSent();

    $filters['advancedConditions'][0]['operator'] = 'eq';
    Http::fake(['https://rw-crm.example.test/api/users*' => Http::response(['response' => ['users' => [], 'total' => 1]])]);
    expect(fn () => $reader->handle($root->id, 'customers', $filters))->toThrow(ValidationException::class);
    expect(Cache::store('redis')->get($key))->toBeNull();
    expect(fn () => $reader->handle($root->id, 'customers', $filters))->toThrow(ValidationException::class);
    Http::assertSentCount(1);
});

it('renders Mary filter controls and preserves date criteria and pagination when opening panels', function (): void {
    $root = crm01bUser('super-admin');
    foreach (range(1, 51) as $index) {
        crm01bUser('member', ['name' => 'Filter UI '.$index]);
    }

    $page = $this->actingAs($root, 'web')->withSession(crm01bSecondFactor($root))
        ->get('https://crm.denagate.ir/admin/crm/customers')->assertOk()
        ->assertSee('crm-advanced-drawer')
        ->assertSee('مدیریت فیلترها')
        ->assertSee('flatpickr($refs.input', false)
        ->assertSee('فیلترهای ذخیره‌شده');
    expect(preg_match('/wire:snapshot="([^"]+)"/', $page->getContent() ?: '', $matches))->toBe(1);

    $url = 'https://crm.denagate.ir'.app(HandleRequests::class)->getUpdateUri();
    $snapshot = htmlspecialchars_decode($matches[1], ENT_QUOTES);
    $response = $this->postJson($url, ['components' => [[
        'snapshot' => $snapshot,
        'updates' => ['period' => 'custom', 'from' => '2026-11-27', 'until' => '2026-11-27', 'registeredFrom' => '2026-11-27'],
        'calls' => [['path' => '', 'method' => 'setPage', 'params' => [2]]],
    ]]], ['X-Livewire' => 'true'])->assertOk();
    expect($response->json('components.0.effects.html'))->toContain('۱۴۰۵/۰۹/۰۶', 'تعداد نتایج: ۵۱');
    $state = json_decode($response->json('components.0.snapshot'), true, flags: JSON_THROW_ON_ERROR)['data'];
    expect($state['paginators'][0]['page'])->toBe(2);

    $response = $this->postJson($url, ['components' => [[
        'snapshot' => $response->json('components.0.snapshot'),
        'updates' => ['advancedFiltersOpen' => true],
        'calls' => [],
    ]]], ['X-Livewire' => 'true'])->assertOk();
    $state = json_decode($response->json('components.0.snapshot'), true, flags: JSON_THROW_ON_ERROR)['data'];
    expect($state['advancedFiltersOpen'])->toBeTrue()
        ->and($state['paginators'][0]['page'])->toBe(2)
        ->and($state['period'])->toBe('custom')
        ->and($state['from'])->toBe('2026-11-27')
        ->and($state['until'])->toBe('2026-11-27')
        ->and($state['registeredFrom'])->toBe('2026-11-27');

    $response = $this->postJson($url, ['components' => [[
        'snapshot' => $response->json('components.0.snapshot'),
        'updates' => ['advancedFiltersOpen' => false, 'savedFiltersOpen' => true],
        'calls' => [],
    ]]], ['X-Livewire' => 'true'])->assertOk();
    $state = json_decode($response->json('components.0.snapshot'), true, flags: JSON_THROW_ON_ERROR)['data'];
    expect($state['savedFiltersOpen'])->toBeTrue()
        ->and($state['paginators'][0]['page'])->toBe(2);

    $response = $this->postJson($url, ['components' => [[
        'snapshot' => $response->json('components.0.snapshot'),
        'updates' => [],
        'calls' => [['path' => '', 'method' => 'resetFilters', 'params' => []]],
    ]]], ['X-Livewire' => 'true'])->assertOk();
    $state = json_decode($response->json('components.0.snapshot'), true, flags: JSON_THROW_ON_ERROR)['data'];
    expect($state['period'])->toBe('all')
        ->and($state['from'])->toBe('')
        ->and($state['until'])->toBe('')
        ->and($state['registeredFrom'])->toBe('')
        ->and($state['paginators'][0]['page'])->toBe(1);
    Http::assertNothingSent();
});

it('filters purchase dates, purchased volume, average and elapsed days using canonical evidence', function (): void {
    $root = crm01bUser('super-admin');
    $buyer = crm01bUser('member', ['created_at' => now()->subDays(10)]);
    $unknown = crm01bUser('member');
    $reseller = crm01bUser('reseller');
    $reseller->assignRole('member');
    $this->travelTo(Carbon::parse('2026-11-20 12:00:00', 'Asia/Tehran')->utc());
    crm01bOrder($buyer, 'direct', 100_000);
    $this->travelTo(Carbon::parse('2026-11-27 12:00:00', 'Asia/Tehran')->utc());
    crm01bOrder($buyer, 'direct', 300_000);
    crm01bOrder($buyer, 'direct', 900_000, 'pending_payment', false);
    crm01bOrder($reseller, 'reseller', 200_000);
    DB::table('telegram_bot_contacts')->insert([
        'user_id' => $buyer->id,
        'bot_key' => 'sales',
        'chat_id' => 997113,
        'delivery_status' => 'reachable',
        'last_seen_at' => now()->subDays(2)->subHours(1),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $reader = app(ReadCrmDirectory::class);
    $ids = static function (array $condition, string $period = 'all') use ($reader, $root): array {
        return collect($reader->handle($root->id, 'customers', crm01bFilters([
            'period' => $period, 'advancedConditions' => [$condition],
        ]))['rows']->items())->pluck('id')->map(static fn ($id): int => (int) $id)->all();
    };
    expect($ids(['field' => 'first_purchase', 'operator' => 'eq', 'value' => '2026-11-20'], 'today'))->toBe([$buyer->id])
        ->and($ids(['field' => 'last_purchase', 'operator' => 'between', 'value' => '2026-11-26', 'valueTo' => '2026-11-27']))->toBe([$buyer->id])
        ->and($ids(['field' => 'first_purchase_days', 'operator' => 'eq', 'value' => '3']))->toBe([$buyer->id])
        ->and($ids(['field' => 'last_seen_days', 'operator' => 'between', 'value' => '2', 'valueTo' => '2']))->toBe([$buyer->id])
        ->and($ids(['field' => 'purchased_gb', 'operator' => 'eq', 'value' => '40']))->toBe([$buyer->id])
        ->and($ids(['field' => 'purchased_gb', 'operator' => 'eq', 'value' => '20'], 'today'))->toBe([$buyer->id])
        ->and($ids(['field' => 'purchased_gb', 'operator' => 'eq', 'value' => '0']))->toBe([$unknown->id])
        ->and($ids(['field' => 'average_purchase', 'operator' => 'eq', 'value' => '20000']))->toBe([$buyer->id])
        ->and($ids(['field' => 'average_purchase', 'operator' => 'gt', 'value' => '19999']))->toBe([$buyer->id])
        ->and($ids(['field' => 'average_purchase', 'operator' => 'neq', 'value' => '0']))->toBe([$buyer->id])
        ->and($ids(['field' => 'average_purchase', 'operator' => 'lt', 'value' => '20000']))->toBe([])
        ->and($ids(['field' => 'last_purchase', 'operator' => 'neq', 'value' => '2026-11-27']))->toBe([])
        ->and($ids(['field' => 'last_seen_days', 'operator' => 'neq', 'value' => '2']))->toBe([]);
    Http::assertNothingSent();
});

it('validates inclusive ranges and keeps the optional upper value in saved filters and exports', function (): void {
    $root = crm01bUser('super-admin');
    $buyer = crm01bUser('member');
    crm01bOrder($buyer, 'direct', 100_000);
    crm01bUser('member');
    $reader = app(ReadCrmDirectory::class);
    $condition = ['field' => 'orders', 'operator' => 'between', 'value' => '1', 'valueTo' => '2'];
    $criteria = crm01bFilters(['advancedMode' => 'and', 'segment' => 'off', 'advancedConditions' => [$condition]]);
    $manager = app(ManageCrmSavedFilters::class);
    $id = $manager->save($root->id, 'بازه خرید', $criteria);
    expect($manager->load($root->id, $id)['criteria']['advancedConditions'])->toBe([$condition]);
    $export = json_decode(app(ExportCrmDirectory::class)->handle($root->id, 'customers', $criteria, 'json')['content'], true, flags: JSON_THROW_ON_ERROR);
    expect($export['rows'])->toHaveCount(1)
        ->and($export['rows'][0]['id'])->toBe($buyer->id);

    foreach ([
        ['field' => 'orders', 'operator' => 'between', 'value' => '1'],
        [...$condition, 'valueTo' => '0'],
        [...$condition, 'valueTo' => ['2']],
        [...$condition, 'operator' => 'eq'],
        ['field' => 'last_purchase', 'operator' => 'between', 'value' => '2026-11-27', 'valueTo' => '2026-11-26'],
        ['field' => 'last_purchase', 'operator' => 'between', 'value' => '2026-11-27', 'valueTo' => '2026-02-30'],
        ['field' => 'rw_days_left', 'operator' => 'between', 'value' => '2', 'valueTo' => '1'],
        ['field' => 'wallet_known', 'operator' => 'between', 'value' => '0', 'valueTo' => '1'],
    ] as $invalid) {
        expect(fn () => $reader->handle($root->id, 'customers', crm01bFilters(['advancedConditions' => [$invalid]])))->toThrow(ValidationException::class);
    }
    Http::assertNothingSent();
});

it('counts and opens sales opportunities with the same customer criteria and one provider inventory', function (): void {
    crmProviderCache();
    config()->set('billing.topups_enabled', true);
    $root = crm01bUser('super-admin');
    $renewal = crm01bUser('member');
    $expired = crm01bUser('member');
    $trial = crm01bUser('member', ['created_at' => now()->subDays(10)]);
    $activeTrial = crm01bUser('member', ['created_at' => now()->subDays(10)]);
    $unknown = crm01bUser('member', ['created_at' => Carbon::parse('2026-11-20 23:59:59', 'Asia/Tehran')->utc()]);
    $pending = crm01bUser('member', ['created_at' => now()->subDays(10)]);
    $new = crm01bUser('member', ['created_at' => Carbon::parse('2026-11-21 00:00:00', 'Asia/Tehran')->utc()]);
    $unverified = crm01bUser('member');
    crm01bOrder($pending, 'direct', 100_000, 'pending_payment', false);
    crm01bOrder($unverified, 'direct', 100_000);
    $unlimited = crm01bUser('member');
    $inactiveAccount = crm01bUser('member', ['is_active' => false]);
    $reseller = crm01bUser('reseller');
    $reseller->assignRole('member');
    $remote = [
        crmProviderFixture(101, crm01bOrder($renewal, 'direct', 100_000), 'ACTIVE', now()->addHours(60)->utc()->toIso8601String()),
        crmProviderFixture(102, crm01bOrder($renewal, 'direct', 100_000), 'ACTIVE', now()->addHours(48)->utc()->toIso8601String()),
        crmProviderFixture(103, crm01bOrder($expired, 'direct', 100_000), 'EXPIRED', now()->subDay()->utc()->toIso8601String()),
        crmProviderFixture(104, crm01bOrder($unlimited, 'direct', 100_000), 'ACTIVE', now()->addDays(10)->utc()->toIso8601String(), limit: 0),
        crmProviderFixture(105, crm01bOrder($inactiveAccount, 'direct', 100_000), 'ACTIVE', now()->addDay()->utc()->toIso8601String()),
        crmProviderFixture(106, crm01bOrder($reseller, 'reseller', 100_000), 'ACTIVE', now()->addDay()->utc()->toIso8601String()),
        crmProviderFixture(107, crm01bOrder($renewal, 'direct', 100_000), 'EXPIRED', now()->subDay()->utc()->toIso8601String()),
    ];
    Http::fake(['https://rw-crm.example.test/api/users*' => Http::response(['response' => ['users' => $remote, 'total' => count($remote)]])]);
    foreach ([$trial, $renewal, $activeTrial, $inactiveAccount, $reseller] as $user) {
        DB::table('trial_claims')->insert([
            'user_id' => $user->id,
            'telegram_user_id' => 997200 + $user->id,
            'phone_fingerprint' => hash('sha256', 'crm-opportunity-'.$user->id),
            'state' => $user->id === $activeTrial->id ? 'active' : 'ended',
            'activated_at' => now()->subHours(3),
            'ended_at' => $user->id === $activeTrial->id ? null : now()->subHour(),
            'end_reason' => $user->id === $activeTrial->id ? null : 'time',
            'created_at' => now()->subHours(3),
            'updated_at' => now(),
        ]);
    }
    foreach ([[$trial, 31], [$renewal, 29]] as [$user, $days]) {
        DB::table('telegram_bot_contacts')->insert([
            'user_id' => $user->id,
            'bot_key' => 'sales',
            'chat_id' => 998200 + $user->id,
            'delivery_status' => 'reachable',
            'last_seen_at' => now()->subDays($days),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
    app(CreditVerifiedAdminBankTopup::class)->handle($root->id, $trial->id, 100_000, 'CRMOPPORTUNITYWALLET', 'Fixture credit');
    app(CreditVerifiedAdminBankTopup::class)->handle($root->id, $renewal->id, 100_000, 'CRMOPPORTUNITYBOUGHT', 'Fixture credit');

    $reader = app(ReadCrmDirectory::class);
    expect($reader->handle($root->id, 'customers', crm01bFilters())['opportunities'])->toBeNull();
    Http::assertNothingSent();

    $data = $reader->handle($root->id, 'customers', crm01bFilters(['search' => 'no matching name']), showOpportunities: true);
    expect($data['rows']->total())->toBe(0)
        ->and($data['opportunities'])->toBe([
            'renewal' => 1,
            'low_volume' => 1,
            'trial_conversion' => 1,
            'expired' => 1,
            'pending_purchase' => 1,
            'new_customer' => 1,
            'inactive' => 1,
            'unused_wallet' => 1,
        ])
        ->and($data['providerObservedAt'])->toBe(now()->timestamp);

    foreach (['renewal' => $renewal, 'low_volume' => $renewal, 'trial_conversion' => $trial, 'expired' => $expired, 'pending_purchase' => $pending, 'new_customer' => $new, 'inactive' => $trial, 'unused_wallet' => $trial] as $key => $expected) {
        $criteria = $reader->opportunityCriteria($root->id, $key);
        $filters = crm01bFilters([...$criteria, 'status' => 'active', 'advancedMode' => 'and']);
        $selected = $reader->handle($root->id, 'customers', $filters, showOpportunities: true);
        expect($selected['rows']->total())->toBe($data['opportunities'][$key])
            ->and((int) $selected['rows']->items()[0]->id)->toBe($expected->id);
        $export = json_decode(app(ExportCrmDirectory::class)->handle($root->id, 'customers', $filters, 'json')['content'], true, flags: JSON_THROW_ON_ERROR);
        expect($export['rows'])->toHaveCount(1)
            ->and($export['rows'][0]['id'])->toBe($expected->id);
    }
    expect(fn () => $reader->opportunityCriteria($root->id, 'invalid'))->toThrow(ValidationException::class);
    expect(fn () => $reader->opportunityCriteria($unknown->id, 'renewal'))->toThrow(AuthorizationException::class);
    expect(fn () => $reader->handle($unknown->id, 'customers', crm01bFilters(), showOpportunities: true))->toThrow(AuthorizationException::class);
    Http::assertSentCount(1);
    Http::assertSent(static fn ($request): bool => $request->method() === 'GET');
});

it('keeps local opportunities and directory available when provider inventory is unavailable', function (): void {
    crmProviderCache();
    $root = crm01bUser('super-admin');
    crm01bUser('member');
    Http::fake(['https://rw-crm.example.test/api/users*' => Http::response(['response' => ['users' => [], 'total' => 1]])]);
    $reader = app(ReadCrmDirectory::class);
    $data = $reader->handle($root->id, 'customers', crm01bFilters(), showOpportunities: true);
    expect($data['rows']->total())->toBe(1)
        ->and($data['providerObservedAt'])->toBeNull()
        ->and($data['opportunities'])->toBe([
            'renewal' => null,
            'low_volume' => null,
            'trial_conversion' => 0,
            'expired' => null,
            'pending_purchase' => 0,
            'new_customer' => 1,
            'inactive' => 0,
            'unused_wallet' => 0,
        ]);
    $filters = crm01bFilters([...$reader->opportunityCriteria($root->id, 'renewal'), 'status' => 'active']);
    expect(fn () => $reader->handle($root->id, 'customers', $filters, showOpportunities: true))->toThrow(ValidationException::class);
});

it('opens sales opportunity cards and applies their filters through Livewire without storing a preset', function (): void {
    crmProviderCache();
    $root = crm01bUser('super-admin');
    $member = crm01bUser('member');
    DB::table('trial_claims')->insert([
        'user_id' => $member->id,
        'telegram_user_id' => 997122,
        'phone_fingerprint' => hash('sha256', 'crm-opportunity-livewire'),
        'state' => 'ended',
        'activated_at' => now()->subHours(3),
        'ended_at' => now()->subHour(),
        'end_reason' => 'time',
        'created_at' => now()->subHours(3),
        'updated_at' => now(),
    ]);
    Http::fake(['https://rw-crm.example.test/api/users*' => Http::response(['response' => ['users' => [], 'total' => 0]])]);
    $html = $this->actingAs($root, 'web')->withSession(crm01bSecondFactor($root))
        ->get('https://crm.denagate.ir/admin/crm/customers')->assertOk()->assertSee('نمایش فرصت‌ها')->getContent() ?: '';
    Http::assertNothingSent();
    expect(preg_match('/wire:snapshot="([^"]+)"/', $html, $matches))->toBe(1);
    $url = 'https://crm.denagate.ir'.app(HandleRequests::class)->getUpdateUri();
    $response = $this->postJson($url, ['components' => [[
        'snapshot' => htmlspecialchars_decode($matches[1], ENT_QUOTES),
        'updates' => ['search' => 'no matching name'],
        'calls' => [['path' => '', 'method' => 'setPage', 'params' => [2]]],
    ]]], ['X-Livewire' => 'true'])->assertOk();
    $response = $this->postJson($url, ['components' => [[
        'snapshot' => $response->json('components.0.snapshot'),
        'updates' => ['opportunitiesOpen' => true],
        'calls' => [],
    ]]], ['X-Livewire' => 'true'])->assertOk();
    expect($response->json('components.0.effects.html'))->toContain('فرصت تمدید', 'اعتبار استفاده‌نشده', 'خرید نیمه‌کاره', 'مشتریان جدید', 'تبدیل تست به خرید');
    $state = json_decode($response->json('components.0.snapshot'), true, flags: JSON_THROW_ON_ERROR)['data'];
    expect($state['paginators'][0]['page'])->toBe(2)
        ->and($state['search'])->toBe('no matching name');
    $response = $this->postJson($url, ['components' => [[
        'snapshot' => $response->json('components.0.snapshot'),
        'updates' => [],
        'calls' => [['path' => '', 'method' => 'applyOpportunity', 'params' => ['trial_conversion']]],
    ]]], ['X-Livewire' => 'true'])->assertOk();
    expect($response->json('components.0.effects.html'))->toContain('تعداد نتایج: ۱');
    $state = json_decode($response->json('components.0.snapshot'), true, flags: JSON_THROW_ON_ERROR)['data'];
    expect($state['status'])->toBe('active')
        ->and($state['purchase'])->toBe('no')
        ->and($state['period'])->toBe('all')
        ->and($state['search'])->toBe('')
        ->and($state['paginators'][0]['page'])->toBe(1)
        ->and($state['opportunitiesOpen'])->toBeTrue();
    $response = $this->postJson($url, ['components' => [[
        'snapshot' => $response->json('components.0.snapshot'),
        'updates' => [],
        'calls' => [['path' => '', 'method' => 'applyOpportunity', 'params' => ['new_customer']]],
    ]]], ['X-Livewire' => 'true'])->assertOk();
    expect($response->json('components.0.effects.html'))->toContain('تعداد نتایج: ۱');
    $state = json_decode($response->json('components.0.snapshot'), true, flags: JSON_THROW_ON_ERROR)['data'];
    expect($state['registeredFrom'])->toBe('2026-11-21')
        ->and($state['registeredUntil'])->toBe('2026-11-27')
        ->and($state['purchase'])->toBe('no')
        ->and($state['paginators'][0]['page'])->toBe(1);
    expect(DB::table('crm_saved_filters')->count())->toBe(0);
    Http::assertSentCount(1);
});

it('filters reseller financial, contact, service and date evidence without mixing account cohorts or historical categories', function (): void {
    crmProviderCache();
    config()->set('billing.topups_enabled', true);
    $root = crm01bUser('super-admin');
    $buyer = crm01bUser('reseller', ['created_at' => now()->subDays(20)]);
    $unknown = crm01bUser('reseller');
    $member = crm01bUser('member');
    $staff = crm01bUser('reseller');
    $staff->assignRole('admin');
    $buyer->assignRole('member');
    $this->travelTo(Carbon::parse('2026-11-20 12:00:00', 'Asia/Tehran')->utc());
    $first = crm01bOrder($buyer, 'reseller', 100_000);
    $this->travelTo(Carbon::parse('2026-11-27 12:00:00', 'Asia/Tehran')->utc());
    $second = crm01bOrder($buyer, 'reseller', 300_000);
    $legacy = crm01bOrder($unknown, null, 2_000_000);
    crm01bOrder($buyer, 'direct', 900_000);
    crm01bOrder($buyer, 'reseller', 500_000, 'pending_payment', false);
    crm01bOrder($member, 'direct', 900_000);
    crm01bOrder($staff, 'reseller', 900_000);
    DB::table('sales_service_customer_labels')->insert([
        ['sales_order_id' => $first, 'label' => 'First', 'phone' => '+989121111111'],
        ['sales_order_id' => $second, 'label' => 'Second', 'phone' => '+989121111111'],
    ]);
    app(CreditVerifiedAdminBankTopup::class)->handle($root->id, $buyer->id, 100_000, 'CRMRESELLERFILTERWALLET', 'Fixture credit');
    $remote = [
        crmProviderFixture(101, $second, 'ACTIVE', now()->addHours(48)->utc()->toIso8601String()),
        crmProviderFixture(102, $legacy, 'ACTIVE', now()->addHours(24)->utc()->toIso8601String()),
    ];
    Http::fake(['https://rw-crm.example.test/api/users*' => Http::response(['response' => ['users' => $remote, 'total' => count($remote)]])]);
    $reader = app(ReadCrmDirectory::class);
    foreach ([
        ['field' => 'orders', 'operator' => 'eq', 'value' => '2'],
        ['field' => 'transactions', 'operator' => 'eq', 'value' => '2'],
        ['field' => 'average_purchase', 'operator' => 'eq', 'value' => '20000'],
        ['field' => 'revenue', 'operator' => 'between', 'value' => '39000', 'valueTo' => '41000'],
        ['field' => 'purchased_gb', 'operator' => 'eq', 'value' => '40'],
        ['field' => 'wallet', 'operator' => 'gt', 'value' => '0'],
        ['field' => 'phones', 'operator' => 'eq', 'value' => '1'],
        ['field' => 'purchased_phones', 'operator' => 'eq', 'value' => '1'],
        ['field' => 'first_purchase', 'operator' => 'eq', 'value' => '2026-11-20'],
        ['field' => 'last_purchase_days', 'operator' => 'eq', 'value' => '0'],
        ['field' => 'registered_date', 'operator' => 'eq', 'value' => '2026-11-07'],
        ['field' => 'sales_rank', 'operator' => 'eq', 'value' => '1'],
        ['field' => 'service_count', 'operator' => 'eq', 'value' => '1'],
    ] as $condition) {
        $page = $reader->handle($root->id, 'resellers', crm01bFilters(['advancedConditions' => [$condition]]))['rows'];
        expect($page->total())->toBe(1)->and((int) $page->items()[0]->id)->toBe($buyer->id);
    }
    Http::assertNothingSent();
    $criteria = crm01bFilters(['advancedConditions' => [
        ['field' => 'rw_days_left', 'operator' => 'lte', 'value' => '3'],
        ['field' => 'wallet', 'operator' => 'gt', 'value' => '0'],
    ]]);
    $page = $reader->handle($root->id, 'resellers', $criteria)['rows'];
    expect($page->total())->toBe(1)->and((int) $page->items()[0]->id)->toBe($buyer->id);
    $criteria['advancedMode'] = 'or';
    $page = $reader->handle($root->id, 'resellers', $criteria)['rows'];
    expect($page->total())->toBe(1);
    $export = json_decode(app(ExportCrmDirectory::class)->handle($root->id, 'resellers', $criteria, 'json')['content'], true, flags: JSON_THROW_ON_ERROR);
    expect($export['rows'])->toHaveCount(1)->and($export['rows'][0]['id'])->toBe($buyer->id);
    expect(fn () => $reader->handle($buyer->id, 'resellers', $criteria))->toThrow(AuthorizationException::class);
    foreach ([
        ['resellers', ['field' => 'trial', 'operator' => 'eq', 'value' => '1']],
        ['customers', ['field' => 'performance_tier', 'operator' => 'eq', 'value' => 'gold']],
        ['resellers', ['field' => 'performance_tier', 'operator' => 'gt', 'value' => 'gold']],
        ['resellers', ['field' => 'growth_percent', 'operator' => 'gte', 'value' => '-101']],
    ] as [$section, $invalid]) {
        expect(fn () => $reader->handle($root->id, $section, crm01bFilters(['advancedConditions' => [$invalid]])))->toThrow(ValidationException::class);
    }
    Http::assertSentCount(1);
});

it('matches reseller follow-up cards to shared performance filters, exports and real Livewire navigation', function (): void {
    $this->travelTo(Carbon::parse('2026-09-01 10:00:00', 'Asia/Tehran')->utc());
    $root = crm01bUser('super-admin');
    $low = crm01bUser('reseller');
    $declining = crm01bUser('reseller');
    $growing = crm01bUser('reseller');
    $inactive = crm01bUser('reseller', ['is_active' => false]);
    $unknown = crm01bUser('reseller');
    $recent = crm01bUser('reseller');
    $staff = crm01bUser('reseller');
    $staff->assignRole('admin');
    crm01bUser('member');
    $audit = app(RecordIdentityAudit::class);
    foreach ([$low, $declining, $growing, $inactive, $staff] as $user) {
        $audit->handle($root, 'identity.roles.assigned', 'user', $user->id, ['before' => ['member'], 'after' => ['reseller']]);
    }

    $this->travelTo(Carbon::parse('2026-10-10 10:00:00', 'Asia/Tehran')->utc());
    crm01bOrder($declining, 'reseller', 200_000);
    crm01bOrder($growing, 'reseller', 100_000);
    $this->travelTo(Carbon::parse('2026-11-15 10:00:00', 'Asia/Tehran')->utc());
    $audit->handle($root, 'identity.roles.assigned', 'user', $recent->id, ['before' => ['member'], 'after' => ['reseller']]);
    crm01bOrder($declining, 'reseller', 100_000);
    crm01bOrder($growing, 'reseller', 100_000);
    crm01bOrder($growing, 'reseller', 30_000);
    crm01bOrder($low, 'reseller', 100_000, 'pending_payment', false);
    crm01bOrder($low, 'direct', 900_000);
    crm01bOrder($unknown, 'reseller', 100_000);
    $this->travelTo(Carbon::parse('2026-11-27 12:00:00', 'Asia/Tehran')->utc());
    crm01bOrder($low, 'reseller', 500_000);

    $directory = app(ReadCrmDirectory::class);
    $base = crm01bFilters(['period' => 'today', 'search' => 'no matching account', 'status' => 'inactive']);
    $data = $directory->handle($root->id, 'resellers', $base, true);
    expect($data['rows']->total())->toBe(0)
        ->and($data['resellerOpportunities'])->toBe(['low_activity' => 2, 'sales_decline' => 1, 'sales_growth' => 1, 'new_reseller' => 1])
        ->and($data['opportunities'])->toBeNull();
    $expected = ['low_activity' => [$low->id, $declining->id], 'sales_decline' => [$declining->id], 'sales_growth' => [$growing->id], 'new_reseller' => [$recent->id]];
    foreach ($expected as $key => $ids) {
        $criteria = $directory->opportunityCriteria($root->id, $key, 'resellers');
        $filters = crm01bFilters([...$criteria, 'status' => 'active', 'advancedMode' => 'and']);
        $page = $directory->handle($root->id, 'resellers', $filters)['rows'];
        expect($page->total())->toBe($data['resellerOpportunities'][$key])
            ->and(collect($page->items())->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all())->toBe($ids);
        $export = json_decode(app(ExportCrmDirectory::class)->handle($root->id, 'resellers', $filters, 'json')['content'], true, flags: JSON_THROW_ON_ERROR);
        expect(collect($export['rows'])->pluck('id')->sort()->values()->all())->toBe($ids);
    }

    $criteria = $directory->opportunityCriteria($root->id, 'low_activity', 'resellers');
    $manager = app(ManageCrmSavedFilters::class);
    $preset = $manager->save($root->id, 'Low activity', crm01bFilters([...$criteria, 'status' => 'active', 'advancedMode' => 'and', 'segment' => 'off']), section: 'resellers');
    expect($manager->load($root->id, $preset, 'resellers')['criteria']['advancedConditions'])->toBe($criteria['advancedConditions']);
    expect(fn () => $directory->opportunityCriteria($root->id, 'low_activity'))->toThrow(ValidationException::class);
    expect(fn () => $directory->opportunityCriteria($root->id, 'trial_conversion', 'resellers'))->toThrow(ValidationException::class);
    expect(fn () => $directory->opportunityCriteria($low->id, 'low_activity', 'resellers'))->toThrow(AuthorizationException::class);
    expect(fn () => $directory->handle($root->id, 'customers', crm01bFilters($criteria)))->toThrow(ValidationException::class);

    $html = $this->actingAs($root, 'web')->withSession(crm01bSecondFactor($root))
        ->get('https://crm.denagate.ir/admin/crm/resellers')->assertOk()->assertSee('فرصت‌های پیگیری نمایندگان')->getContent() ?: '';
    expect(preg_match('/wire:snapshot="([^"]+)"/', $html, $matches))->toBe(1);
    $url = 'https://crm.denagate.ir'.app(HandleRequests::class)->getUpdateUri();
    $response = $this->postJson($url, ['components' => [[
        'snapshot' => htmlspecialchars_decode($matches[1], ENT_QUOTES),
        'updates' => ['opportunitiesOpen' => true, 'search' => 'no matching account'],
        'calls' => [],
    ]]], ['X-Livewire' => 'true'])->assertOk();
    expect($response->json('components.0.effects.html'))->toContain('نمایندگان کم‌فعالیت', 'افت خرید نمایندگی', 'رشد خرید نمایندگی', 'نمایندگان در حال ارزیابی');
    $response = $this->postJson($url, ['components' => [[
        'snapshot' => $response->json('components.0.snapshot'),
        'updates' => [],
        'calls' => [['path' => '', 'method' => 'applyOpportunity', 'params' => ['low_activity']]],
    ]]], ['X-Livewire' => 'true'])->assertOk();
    expect($response->json('components.0.effects.html'))->toContain('تعداد نتایج: ۲');
    $state = json_decode($response->json('components.0.snapshot'), true, flags: JSON_THROW_ON_ERROR)['data'];
    expect($state['status'])->toBe('active')->and($state['search'])->toBe('')->and($state['opportunitiesOpen'])->toBeTrue();
    Http::assertNothingSent();
});

it('isolates reseller saved filters from legacy customer presets and preserves owner-wide limits', function (): void {
    $root = crm01bUser('super-admin');
    $manager = app(ManageCrmSavedFilters::class);
    $criteria = crm01bFilters(['segment' => 'off', 'advancedMode' => 'and', 'advancedConditions' => [['field' => 'orders', 'operator' => 'gte', 'value' => '1']]]);
    $customer = $manager->save($root->id, 'Customer preset', $criteria);
    $resellerCriteria = [...$criteria, 'sort' => 'performance_rank', 'advancedConditions' => [['field' => 'performance_tier', 'operator' => 'eq', 'value' => 'gold']]];
    $reseller = $manager->save($root->id, 'Reseller preset', $resellerCriteria, section: 'resellers');
    expect($manager->list($root->id))->toBe([['id' => (string) $customer, 'name' => 'Customer preset']])
        ->and($manager->list($root->id, 'resellers'))->toBe([['id' => (string) $reseller, 'name' => 'Reseller preset']])
        ->and($manager->load($root->id, $reseller, 'resellers')['criteria']['advancedConditions'])->toBe($resellerCriteria['advancedConditions']);
    expect(fn () => $manager->load($root->id, $reseller))->toThrow(ValidationException::class);
    expect(fn () => $manager->load($root->id, $customer, 'resellers'))->toThrow(ValidationException::class);
    expect(fn () => $manager->delete($root->id, $reseller))->toThrow(ValidationException::class);
    expect(fn () => $manager->save($root->id, 'Wrong section', $criteria, $reseller))->toThrow(ValidationException::class);
    expect(fn () => $manager->save($root->id, 'Customer preset', $resellerCriteria, section: 'resellers'))->toThrow(ValidationException::class);
    $manager->delete($root->id, $reseller, 'resellers');
    expect($manager->list($root->id, 'resellers'))->toBe([])
        ->and($manager->list($root->id))->toHaveCount(1);
});

it('opens and saves reseller advanced filters through the existing Mary UI Livewire component', function (): void {
    $root = crm01bUser('super-admin');
    $buyer = crm01bUser('reseller');
    crm01bUser('reseller');
    crm01bUser('member');
    crm01bOrder($buyer, 'reseller', 100_000);
    $html = $this->actingAs($root, 'web')->withSession(crm01bSecondFactor($root))
        ->get('https://crm.denagate.ir/admin/crm/resellers')->assertOk()->assertSee('crm-advanced-drawer')->assertSee('فیلترهای ذخیره‌شده')->getContent() ?: '';
    expect(preg_match('/wire:snapshot="([^"]+)"/', $html, $matches))->toBe(1);
    $url = 'https://crm.denagate.ir'.app(HandleRequests::class)->getUpdateUri();
    $response = $this->postJson($url, ['components' => [[
        'snapshot' => htmlspecialchars_decode($matches[1], ENT_QUOTES),
        'updates' => ['advancedFiltersOpen' => true],
        'calls' => [['path' => '', 'method' => 'addAdvancedCondition', 'params' => []]],
    ]]], ['X-Livewire' => 'true'])->assertOk();
    expect($response->json('components.0.effects.html'))->toContain('تعداد نتایج: ۱', 'رتبه عملکرد');
    $response = $this->postJson($url, ['components' => [[
        'snapshot' => $response->json('components.0.snapshot'),
        'updates' => ['savedFilterName' => 'Reseller purchases'],
        'calls' => [['path' => '', 'method' => 'createSavedFilter', 'params' => []]],
    ]]], ['X-Livewire' => 'true'])->assertOk();
    $presets = app(ManageCrmSavedFilters::class);
    expect($presets->list($root->id))->toBe([])
        ->and($presets->list($root->id, 'resellers'))->toHaveCount(1);
    Http::assertNothingSent();
});

it('filters recorded trial lifecycle, local completion reason and dates without conflating absence with failure', function (): void {
    $root = crm01bUser('super-admin');
    $ended = crm01bUser('member');
    $time = crm01bUser('member');
    $active = crm01bUser('member');
    $failed = crm01bUser('member');
    $none = crm01bUser('member');
    $reseller = crm01bUser('reseller');
    foreach ([
        [$ended, 'ended', 'traffic', '2026-11-25 00:00:00', '2026-11-25 00:30:00'],
        [$time, 'ended', 'time', '2026-11-26 20:00:00', '2026-11-26 21:00:00'],
        [$active, 'active', null, '2026-11-27 08:00:00', null],
        [$failed, 'failed', null, null, null],
        [$reseller, 'ended', 'traffic', '2026-11-25 00:00:00', '2026-11-25 00:30:00'],
    ] as $index => [$user, $state, $reason, $activated, $endedAt]) {
        DB::table('trial_claims')->insert([
            'user_id' => $user->id, 'telegram_user_id' => 9998000 + $index,
            'phone_fingerprint' => hash('sha256', 'crm-f06-trial-'.$index),
            'state' => $state, 'activated_at' => $activated, 'ended_at' => $endedAt, 'end_reason' => $reason,
            'created_at' => now()->subDays(3), 'updated_at' => now(),
        ]);
    }

    $reader = app(ReadCrmDirectory::class);
    $ids = static function (array $conditions, string $mode = 'and') use ($reader, $root): array {
        return collect($reader->handle($root->id, 'customers', crm01bFilters([
            'period' => 'today', 'advancedConditions' => $conditions, 'advancedMode' => $mode,
        ]))['rows']->items())->pluck('id')->map(static fn ($id): int => (int) $id)->sort()->values()->all();
    };
    expect($ids([['field' => 'trial_state', 'operator' => 'eq', 'value' => 'ended']]))->toBe([$ended->id, $time->id])
        ->and($ids([['field' => 'trial_state', 'operator' => 'eq', 'value' => 'none']]))->toBe([$none->id])
        ->and($ids([['field' => 'trial_state', 'operator' => 'eq', 'value' => 'failed']]))->toBe([$failed->id])
        ->and($ids([['field' => 'trial_end_reason', 'operator' => 'eq', 'value' => 'traffic']]))->toBe([$ended->id])
        ->and($ids([['field' => 'trial_end_reason', 'operator' => 'eq', 'value' => 'unknown']]))->toBe([])
        ->and($ids([['field' => 'trial_ended_date', 'operator' => 'eq', 'value' => '2026-11-27']]))->toBe([$time->id])
        ->and($ids([['field' => 'trial_activated_date', 'operator' => 'between', 'value' => '2026-11-25', 'valueTo' => '2026-11-26']]))->toBe([$ended->id, $time->id])
        ->and($ids([['field' => 'trial_ended_days', 'operator' => 'gte', 'value' => '2']]))->toBe([$ended->id])
        ->and($ids([
            ['field' => 'trial_state', 'operator' => 'eq', 'value' => 'active'],
            ['field' => 'trial_end_reason', 'operator' => 'eq', 'value' => 'traffic'],
        ], 'or'))->toBe([$ended->id, $active->id]);

    $criteria = crm01bFilters(['segment' => 'off', 'advancedMode' => 'and', 'advancedConditions' => [
        ['field' => 'trial_end_reason', 'operator' => 'eq', 'value' => 'traffic'],
        ['field' => 'trial_ended_days', 'operator' => 'gte', 'value' => '2'],
    ]]);
    $manager = app(ManageCrmSavedFilters::class);
    $preset = $manager->save($root->id, 'تست پایان‌یافته', $criteria);
    expect($manager->load($root->id, $preset)['criteria']['advancedConditions'])->toBe($criteria['advancedConditions']);
    $export = json_decode(app(ExportCrmDirectory::class)->handle($root->id, 'customers', $criteria, 'json')['content'], true, flags: JSON_THROW_ON_ERROR);
    expect(array_column($export['rows'], 'id'))->toBe([$ended->id]);

    $profile = app(ReadCrmProfile::class)->handle($root->id, $ended->id, false, crm01cFilters());
    expect($profile['trial']['state'])->toBe('ended')->and($profile['trial']['endReason'])->toBe('traffic');
    Http::assertNothingSent();
});

it('filters current linked Sales Bot contact separately from recorded interaction counts', function (): void {
    $root = crm01bUser('super-admin');
    $reachable = crm01bUser('member');
    $blocked = crm01bUser('member');
    $stale = crm01bUser('member');
    $unknown = crm01bUser('member');
    foreach ([[$reachable, 998801, 998801, 'reachable'], [$blocked, 998802, 998802, 'blocked'], [$stale, 998803, 998804, 'reachable']] as [$user, $linked, $chat, $status]) {
        TelegramAccount::query()->create(['user_id' => $user->id, 'telegram_user_id' => $linked]);
        DB::table('telegram_bot_contacts')->insert([
            'user_id' => $user->id, 'bot_key' => 'sales', 'chat_id' => $chat,
            'delivery_status' => $status, 'last_seen_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
    $reader = app(ReadCrmDirectory::class);
    $ids = static function (string $field, string $value, string $operator = 'eq') use ($reader, $root): array {
        return collect($reader->handle($root->id, 'customers', crm01bFilters([
            'period' => 'today', 'advancedConditions' => [['field' => $field, 'operator' => $operator, 'value' => $value]],
        ]))['rows']->items())->pluck('id')->map(static fn ($id): int => (int) $id)->sort()->values()->all();
    };
    expect($ids('sales_bot_status', 'reachable'))->toBe([$reachable->id])
        ->and($ids('sales_bot_status', 'blocked'))->toBe([$blocked->id])
        ->and($ids('sales_bot_status', 'unknown'))->toBe([$stale->id, $unknown->id])
        ->and($ids('interaction_count', '0'))->toBe([]);

    foreach ([[$reachable, 999801], [$reachable, 999802], [$stale, 999803]] as [$user, $update]) {
        DB::table('sales_bot_interactions')->insert([
            'user_id' => $user->id, 'update_id' => $update, 'kind' => 'callback', 'recorded_at' => now()->subDays(2),
        ]);
    }
    expect($ids('interaction_count', '2', 'gte'))->toBe([$reachable->id])
        ->and($ids('interaction_count', '0'))->toBe([$blocked->id, $unknown->id])
        ->and(app(ReadCrmInteractions::class)->handle($root->id, $stale->id)['currentDeliveryStatus'])->toBe('unknown')
        ->and(app(ReadCrmInteractions::class)->handle($root->id, $reachable->id)['recordedCount'])->toBe(2);

    foreach ([
        ['field' => 'trial_state', 'operator' => 'neq', 'value' => 'ended'],
        ['field' => 'trial_end_reason', 'operator' => 'eq', 'value' => 'invented'],
        ['field' => 'trial_ended_days', 'operator' => 'gte', 'value' => '-1'],
        ['field' => 'sales_bot_status', 'operator' => 'eq', 'value' => 'consented'],
    ] as $invalid) {
        expect(fn () => $reader->handle($root->id, 'customers', crm01bFilters(['advancedConditions' => [$invalid]])))->toThrow(ValidationException::class);
    }
    expect(fn () => $reader->handle($root->id, 'resellers', crm01bFilters(['advancedConditions' => [
        ['field' => 'sales_bot_status', 'operator' => 'eq', 'value' => 'reachable'],
    ]])))->toThrow(ValidationException::class);
    Http::assertNothingSent();
});

it('renders and applies the new lifecycle criteria through real Livewire requests', function (): void {
    $root = crm01bUser('super-admin');
    $member = crm01bUser('member');
    crm01bUser('member');
    DB::table('trial_claims')->insert([
        'user_id' => $member->id, 'telegram_user_id' => 999811,
        'phone_fingerprint' => hash('sha256', 'crm-f06-ui'), 'state' => 'ended',
        'activated_at' => now()->subDay(), 'ended_at' => now()->subHours(20),
        'end_reason' => 'time', 'created_at' => now()->subDay(), 'updated_at' => now(),
    ]);
    $html = $this->actingAs($root, 'web')->withSession(crm01bSecondFactor($root))
        ->get('https://crm.denagate.ir/admin/crm/customers')->assertOk()->getContent() ?: '';
    expect(preg_match('/wire:snapshot="([^"]+)"/', $html, $matches))->toBe(1);
    $url = 'https://crm.denagate.ir'.app(HandleRequests::class)->getUpdateUri();
    $response = $this->postJson($url, ['components' => [[
        'snapshot' => htmlspecialchars_decode($matches[1], ENT_QUOTES),
        'updates' => ['advancedFiltersOpen' => true],
        'calls' => [['path' => '', 'method' => 'addAdvancedCondition', 'params' => []]],
    ]]], ['X-Livewire' => 'true'])->assertOk();
    $response = $this->postJson($url, ['components' => [[
        'snapshot' => $response->json('components.0.snapshot'),
        'updates' => ['advancedConditions.0.field' => 'trial_state'],
        'calls' => [],
    ]]], ['X-Livewire' => 'true'])->assertOk();
    expect($response->json('components.0.effects.html'))->toContain('پایان‌یافته', 'تعداد نتایج: ۱');
    Http::assertNothingSent();
});

it('filters unpaid orders and days since canonical last purchase independently of the reporting period', function (): void {
    $root = crm01bUser('super-admin');
    $buyer = crm01bUser('member');
    $pending = crm01bUser('member');
    $cancelled = crm01bUser('member');
    $unknown = crm01bUser('member');
    $reseller = crm01bUser('reseller');
    $old = crm01bOrder($buyer, 'direct', 100_000);
    DB::table('sales_order_settlements')->where('sales_order_id', $old)->update(['settled_at' => now()->subDays(31)]);
    crm01bOrder($buyer, 'direct', 100_000, 'refunded');
    crm01bOrder($pending, 'direct', 100_000, 'pending_payment', false);
    crm01bOrder($cancelled, 'direct', 100_000, 'cancelled', false);
    crm01bOrder($reseller, 'reseller', 100_000, 'pending_payment', false);
    $reader = app(ReadCrmDirectory::class);
    $ids = static function (array $condition) use ($reader, $root): array {
        return collect($reader->handle($root->id, 'customers', crm01bFilters([
            'period' => 'today', 'advancedConditions' => [$condition],
        ]))['rows']->items())->pluck('id')->map(static fn ($id): int => (int) $id)->sort()->values()->all();
    };
    expect($ids(['field' => 'pending_order', 'operator' => 'eq', 'value' => '1']))->toBe([$pending->id])
        ->and($ids(['field' => 'pending_order', 'operator' => 'eq', 'value' => '0']))->toBe([$buyer->id, $cancelled->id, $unknown->id])
        ->and($ids(['field' => 'last_purchase_days', 'operator' => 'gte', 'value' => '30']))->toBe([$buyer->id])
        ->and($ids(['field' => 'last_purchase_days', 'operator' => 'eq', 'value' => '0']))->toBe([]);
    Http::assertNothingSent();
});

it('counts active and expired paid subscriptions at account level without treating unverified evidence as zero', function (): void {
    crmProviderCache();
    $root = crm01bUser('super-admin');
    $mixed = crm01bUser('member');
    $expired = crm01bUser('member');
    $exhausted = crm01bUser('member');
    $unknown = crm01bUser('member');
    $partial = crm01bUser('member');
    $never = crm01bUser('member');
    $unlinked = crm01bUser('member');
    $reseller = crm01bUser('reseller');
    $future = now()->addDays(3)->utc()->toIso8601String();
    $past = now()->subDay()->utc()->toIso8601String();
    $remote = [
        crmProviderFixture(301, crm01bOrder($mixed, 'direct', 100_000), 'ACTIVE', $future, limit: 0),
        crmProviderFixture(302, crm01bOrder($mixed, 'direct', 100_000), 'EXPIRED', $past),
        crmProviderFixture(303, crm01bOrder($expired, 'direct', 100_000), 'EXPIRED', $past),
        crmProviderFixture(304, crm01bOrder($exhausted, 'direct', 100_000), 'ACTIVE', $future, used: 104857600),
        crmProviderFixture(305, crm01bOrder($unknown, 'direct', 100_000), 'EXPIRED', $past),
        crmProviderFixture(306, crm01bOrder($partial, 'direct', 100_000), 'ACTIVE', $future),
        crmProviderFixture(307, crm01bOrder($partial, 'direct', 100_000), 'EXPIRED', $past),
        crmProviderFixture(308, crm01bOrder($reseller, 'reseller', 100_000), 'ACTIVE', $future),
    ];
    $remote[4]['description'] = 'SkyNetwork ref:'.str_repeat('a', 64);
    array_splice($remote, 6, 1);
    crm01bOrder($unlinked, 'direct', 100_000);
    $source = DB::table('provisioning_order_links as links')
        ->join('provisioning_subscriptions as subscriptions', 'subscriptions.id', '=', 'links.provisioning_subscription_id')
        ->where('subscriptions.remote_user_id', 301)->first(['links.sales_order_id', 'links.provisioning_subscription_id']);
    DB::table('sales_renewal_orders')->insert([
        'sales_order_id' => crm01bOrder($mixed, 'direct', 100_000),
        'source_order_id' => $source->sales_order_id,
        'provisioning_subscription_id' => $source->provisioning_subscription_id,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    Http::fake(['https://rw-crm.example.test/api/users*' => Http::response(['response' => ['users' => $remote, 'total' => count($remote)]])]);
    $reader = app(ReadCrmDirectory::class);
    $ids = static function (array $conditions) use ($reader, $root): array {
        return collect($reader->handle($root->id, 'customers', crm01bFilters([
            'period' => 'yesterday', 'advancedMode' => 'and', 'advancedConditions' => $conditions,
        ]))['rows']->items())->pluck('id')->map(static fn ($id): int => (int) $id)->sort()->values()->all();
    };

    $reader->handle($root->id, 'customers', crm01bFilters());
    Http::assertNothingSent();
    $withoutActive = ['field' => 'rw_has_active', 'operator' => 'eq', 'value' => '0'];
    $hasActive = [...$withoutActive, 'value' => '1'];
    expect($ids([$hasActive]))->toBe([$mixed->id, $partial->id])
        ->and($ids([$withoutActive]))->toBe([$expired->id, $exhausted->id])
        ->and($ids([['field' => 'rw_active_count', 'operator' => 'eq', 'value' => '0']]))->toBe([$expired->id, $exhausted->id])
        ->and($ids([['field' => 'rw_active_count', 'operator' => 'eq', 'value' => '1']]))->toBe([$mixed->id])
        ->and($ids([['field' => 'rw_expired_count', 'operator' => 'between', 'value' => '1', 'valueTo' => '2']]))->toBe([$mixed->id, $expired->id])
        ->and($ids([$hasActive, ['field' => 'rw_status', 'operator' => 'eq', 'value' => 'EXPIRED']]))->toBe([$mixed->id])
        ->and($ids([['field' => 'rw_status', 'operator' => 'eq', 'value' => 'EXPIRED']]))->toBe([$mixed->id, $expired->id]);

    $criteria = crm01bFilters(['segment' => 'off', 'advancedMode' => 'and', 'advancedConditions' => [$withoutActive]]);
    $manager = app(ManageCrmSavedFilters::class);
    $preset = $manager->save($root->id, 'بدون اشتراک فعال', $criteria);
    expect($manager->load($root->id, $preset)['criteria']['advancedConditions'])->toBe([$withoutActive]);
    $export = json_decode(app(ExportCrmDirectory::class)->handle($root->id, 'customers', $criteria, 'json')['content'], true, flags: JSON_THROW_ON_ERROR);
    expect(collect($export['rows'])->pluck('id')->sort()->values()->all())->toBe([$expired->id, $exhausted->id]);
    expect(fn () => $reader->handle($root->id, 'resellers', $criteria))->toThrow(ValidationException::class);
    expect(fn () => $reader->handle($root->id, 'customers', crm01bFilters(['advancedConditions' => [
        [...$withoutActive, 'operator' => 'neq'],
    ]])))->toThrow(ValidationException::class);
    Http::assertSentCount(1);
});

it('refuses account-level zero subscription results when provider inventory is unavailable', function (): void {
    crmProviderCache();
    $root = crm01bUser('super-admin');
    crm01bUser('member');
    Http::fake(['https://rw-crm.example.test/api/users*' => Http::response(['response' => ['users' => [], 'total' => 1]])]);
    expect(fn () => app(ReadCrmDirectory::class)->handle($root->id, 'customers', crm01bFilters([
        'advancedConditions' => [['field' => 'rw_has_active', 'operator' => 'eq', 'value' => '0']],
    ])))->toThrow(ValidationException::class);
    Http::assertSentCount(1);
});

it('renders and applies the pending purchase criterion with the existing Mary filter drawer', function (): void {
    $root = crm01bUser('super-admin');
    $buyer = crm01bUser('member');
    crm01bUser('member');
    crm01bOrder($buyer, 'direct', 100_000, 'pending_payment', false);
    $html = $this->actingAs($root, 'web')->withSession(crm01bSecondFactor($root))
        ->get('https://crm.denagate.ir/admin/crm/customers')->assertOk()->getContent() ?: '';
    expect(preg_match('/wire:snapshot="([^"]+)"/', $html, $matches))->toBe(1);
    $url = 'https://crm.denagate.ir'.app(HandleRequests::class)->getUpdateUri();
    $response = $this->postJson($url, ['components' => [[
        'snapshot' => htmlspecialchars_decode($matches[1], ENT_QUOTES),
        'updates' => ['advancedFiltersOpen' => true],
        'calls' => [['path' => '', 'method' => 'addAdvancedCondition', 'params' => []]],
    ]]], ['X-Livewire' => 'true'])->assertOk();
    $response = $this->postJson($url, ['components' => [[
        'snapshot' => $response->json('components.0.snapshot'),
        'updates' => ['advancedConditions.0.field' => 'pending_order'],
        'calls' => [],
    ]]], ['X-Livewire' => 'true'])->assertOk();
    expect($response->json('components.0.effects.html'))->toContain('دارای سفارش در انتظار پرداخت', 'تعداد نتایج: ۱');
    Http::assertNothingSent();
});

it('previews the complete filtered campaign audience and simulates without sending', function (): void {
    $root = crm01bUser('super-admin');
    $included = crm01bUser('member', ['name' => 'C01 example reachable']);
    $stale = crm01bUser('member', ['name' => 'C01 example stale']);
    $blocked = crm01bUser('member', ['name' => 'C01 example blocked']);
    $inactive = crm01bUser('member', ['name' => 'C01 example inactive', 'is_active' => false]);
    crm01bUser('member', ['name' => 'Other customer']);
    crm01bUser('reseller', ['name' => 'C01 example reseller']);

    foreach ([[$included, 994601, 994601, 'reachable'], [$stale, 994602, 994603, 'reachable'], [$blocked, 994604, 994604, 'blocked'], [$inactive, 994605, 994605, 'reachable']] as [$user, $linked, $chat, $status]) {
        TelegramAccount::query()->create(['user_id' => $user->id, 'telegram_user_id' => $linked]);
        DB::table('telegram_bot_contacts')->insert([
            'user_id' => $user->id,
            'bot_key' => 'sales',
            'chat_id' => $chat,
            'delivery_status' => $status,
            'last_seen_at' => now(),
        ]);
    }

    $reader = app(PreviewCrmCampaignAudience::class);
    $criteria = crm01bFilters(['search' => 'C01 example', 'page' => 999]);
    $counts = $reader->handle($root->id, $criteria);
    expect($counts['total'])->toBe(4)
        ->and($counts['eligible'])->toBe(1)
        ->and($counts['inactive'])->toBe(1)
        ->and($counts['unreachable'])->toBe(2);
    expect(fn () => $reader->handle($included->id, $criteria))->toThrow(AuthorizationException::class);

    $before = DB::table('telegram_notification_deliveries')->count();
    $ordersBefore = DB::table('sales_orders')->count();
    $html = $this->actingAs($root, 'web')->withSession(crm01bSecondFactor($root))
        ->get('https://crm.denagate.ir/admin/crm/customers')->assertOk()->assertSee('پیش‌نمایش کمپین')->getContent() ?: '';
    expect(preg_match('/wire:snapshot="([^"]+)"/', $html, $matches))->toBe(1);
    $url = 'https://crm.denagate.ir'.app(HandleRequests::class)->getUpdateUri();
    $post = fn (string $snapshot, string $method, array $updates = []) => $this->postJson($url, ['components' => [[
        'snapshot' => $snapshot,
        'updates' => (object) $updates,
        'calls' => [['path' => '', 'method' => $method, 'params' => []]],
    ]]], ['X-Livewire' => 'true'])->assertOk();

    $preview = $post(htmlspecialchars_decode($matches[1], ENT_QUOTES), 'previewCampaign', [
        'campaignPreviewOpen' => true,
        'campaignText' => '<b>متن آزمایشی</b>',
        'search' => 'C01 example',
    ]);
    expect($preview->json('components.0.effects.html'))->toContain('تماس معتبر بات فروش: ۱', '&lt;b&gt;متن آزمایشی&lt;/b&gt;')
        ->not->toContain('<b>متن آزمایشی</b>', '994601', 'دکمهٔ پیش‌نمایش:');

    foreach (['', str_repeat('م', 4097)] as $invalidText) {
        $invalid = $post($preview->json('components.0.snapshot'), 'previewCampaign', ['campaignText' => $invalidText]);
        expect($invalid->json('components.0.effects.html'))->not->toContain('تأیید ارسال به', 'آزمون داخلی بدون ارسال');
    }
    foreach (['campaignText' => 'متن جدید', 'search' => 'Other customer'] as $field => $value) {
        $stale = $post($preview->json('components.0.snapshot'), 'simulateCampaignPreview', [$field => $value]);
        expect($stale->json('components.0.effects.html'))->toContain('دوباره پیش‌نمایش بگیرید.');
    }

    $simulated = $post($preview->json('components.0.snapshot'), 'simulateCampaignPreview');
    expect($simulated->json('components.0.effects.html'))->toContain('آزمون پیش‌نمایش انجام شد؛ هیچ پیامی ارسال نشد.')
        ->not->toContain('نمونهٔ گزارش کمپین با دادهٔ ساختگی');
    $staleAction = $post($simulated->json('components.0.snapshot'), 'simulateCampaignPreview', ['campaignAction' => 'buy_service']);
    expect($staleAction->json('components.0.effects.html'))->toContain('متن، دکمه، زمان‌بندی یا مخاطبان تغییر کرده‌اند')
        ->not->toContain('آزمون پیش‌نمایش انجام شد');

    $invalidAction = $post($staleAction->json('components.0.snapshot'), 'previewCampaign', ['campaignAction' => 'sales:buy']);
    expect($invalidAction->json('components.0.effects.html'))->toContain('یک گزینه معتبر برای دکمه پیام انتخاب کنید.')
        ->not->toContain('دکمهٔ پیش‌نمایش:');

    $buyPreview = $post($invalidAction->json('components.0.snapshot'), 'previewCampaign', ['campaignAction' => 'buy_service']);
    expect($buyPreview->json('components.0.effects.html'))->toContain('aria-label="دکمهٔ پیش‌نمایش: خرید سرویس"', 'تماس معتبر بات فروش: ۱')
        ->not->toContain('sales:buy', 'نمونهٔ گزارش کمپین با دادهٔ ساختگی');
    $buySimulated = $post($buyPreview->json('components.0.snapshot'), 'simulateCampaignPreview');
    expect($buySimulated->json('components.0.effects.html'))->toContain(
        'آزمون پیش‌نمایش انجام شد؛ هیچ پیامی ارسال نشد.',
        'نمونهٔ گزارش کمپین با دادهٔ ساختگی',
        'ارسال تأییدشده: ۳',
        'افراد کلیک‌کننده: ۲',
        'خریداران منتسب: ۱',
        'بازهٔ انتساب: ۷ روز',
    );

    $staleSchedule = $post($buySimulated->json('components.0.snapshot'), 'simulateCampaignPreview', ['campaignSchedule' => 'in_24h']);
    expect($staleSchedule->json('components.0.effects.html'))->toContain('متن، دکمه، زمان‌بندی یا مخاطبان تغییر کرده‌اند')
        ->not->toContain('نتیجهٔ زمان‌بندی با دادهٔ ساختگی');

    $invalidSchedule = $post($staleSchedule->json('components.0.snapshot'), 'previewCampaign', ['campaignCooldownDays' => '90']);
    expect($invalidSchedule->json('components.0.effects.html'))->toContain('فاصلهٔ معتبر بین پیام‌ها را انتخاب کنید.');
    $schedulePreview = $post($invalidSchedule->json('components.0.snapshot'), 'previewCampaign', ['campaignCooldownDays' => '3']);
    expect($schedulePreview->json('components.0.effects.html'))->toContain('تماس معتبر بات فروش: ۱')
        ->not->toContain('نتیجهٔ زمان‌بندی با دادهٔ ساختگی');

    $scheduleSimulation = $post($schedulePreview->json('components.0.snapshot'), 'simulateCampaignPreview');
    expect($scheduleSimulation->json('components.0.effects.html'))->toContain(
        'نتیجهٔ زمان‌بندی با دادهٔ ساختگی',
        'موعد فرضی هنوز نرسیده است.',
        '۳ نفر خارج از محدودیت تکرار، ۱ نفر در محدودیت تکرار',
    );

    $stopPreview = $post($scheduleSimulation->json('components.0.snapshot'), 'previewCampaign', ['campaignSchedule' => 'stopped']);
    $stopSimulation = $post($stopPreview->json('components.0.snapshot'), 'simulateCampaignPreview');
    expect($stopSimulation->json('components.0.effects.html'))->toContain('سناریو متوقف است؛ هیچ مخاطبی انتخاب نمی‌شود.')
        ->not->toContain('نفر خارج از محدودیت تکرار');

    DB::table('telegram_bot_contacts')->where('user_id', $included->id)->update(['delivery_status' => 'blocked']);
    $changed = $post($stopSimulation->json('components.0.snapshot'), 'simulateCampaignPreview');
    expect($changed->json('components.0.effects.html'))->toContain('متن، دکمه، زمان‌بندی یا مخاطبان تغییر کرده‌اند؛ دوباره پیش‌نمایش بگیرید.')
        ->not->toContain('نمونهٔ گزارش کمپین با دادهٔ ساختگی');
    expect(DB::table('telegram_notification_deliveries')->count())->toBe($before)
        ->and(DB::table('sales_orders')->count())->toBe($ordersBefore);
    Http::assertNothingSent();
});

it('queues the real CRM pilot once for the verified owner only and refuses a relink', function (bool $relinked, string $action): void {
    config()->set('telegram_notifications.enabled', true);
    config()->set('telegram.sales.enabled', true);
    config()->set('telegram.sales.token', 'synthetic-sales-token');
    Queue::fake();
    Http::fake(['https://api.telegram.org/botsynthetic-sales-token/sendMessage' => Http::response(['ok' => true])]);
    $root = crm01bUser('super-admin', ['id' => 1]);
    $other = crm01bUser('member');
    $pilot = app(CrmPrivateCampaignPilot::class);
    expect(fn () => $pilot->enqueue($other->id, str_repeat('a', 32), 'test', 'none'))->toThrow(AuthorizationException::class);
    $this->actingAs($root, 'web')->withSession(crm01bSecondFactor($root));
    $get = fn () => $this->get('https://crm.denagate.ir/admin/crm/customers')->assertOk()->getContent() ?: '';
    $url = 'https://crm.denagate.ir'.app(HandleRequests::class)->getUpdateUri();
    expect(preg_match('/wire:snapshot="([^"]+)"/', $get(), $matches))->toBe(1);

    $snapshot = htmlspecialchars_decode($matches[1], ENT_QUOTES);
    $send = function (string $snapshot, string $method = 'sendPrivateCampaignPilot') use ($url, $action) {
        return $this->postJson($url, ['components' => [[
            'snapshot' => $snapshot,
            'updates' => (object) ['campaignPreviewOpen' => true, 'campaignText' => 'متن تست', 'campaignAction' => $action],
            'calls' => [['path' => '', 'method' => $method, 'params' => []]],
        ]]], ['X-Livewire' => 'true'])->assertOk();
    };

    expect($send($snapshot)->json('components.0.effects.html'))->toContain('اول بات فروش را در گفت‌وگوی خصوصی')
        ->and(DB::table('telegram_notification_deliveries')->count())->toBe(0);
    DB::table('telegram_bot_contacts')->insert(['user_id' => 1, 'bot_key' => 'sales', 'chat_id' => 997101, 'delivery_status' => 'reachable', 'last_seen_at' => now()]);
    $queued = $send($snapshot);
    expect($queued->json('components.0.effects.html'))->toContain('هنوز تحویل تأیید نشده است.')
        ->and($send($snapshot)->json('components.0.effects.html'))->toContain('هنوز تحویل تأیید نشده است.');
    Http::assertNothingSent();

    $rows = DB::table('telegram_notification_deliveries')->get();
    expect($rows)->toHaveCount(1)
        ->and((int) $rows[0]->recipient_user_id)->toBe(1)
        ->and($rows[0]->state)->toBe('pending');

    if ($relinked) {
        DB::table('telegram_accounts')->where('user_id', 1)->update(['telegram_user_id' => 997102]);
        DB::table('telegram_bot_contacts')->where('user_id', 1)->update(['chat_id' => 997102]);
    }
    $id = (int) $rows[0]->id;
    $job = new DispatchTelegramNotification($id);
    $job->handle(app(TelegramNotificationSender::class));
    $job->handle(app(TelegramNotificationSender::class));

    if ($relinked) {
        Http::assertNothingSent();
        expect(DB::table('telegram_notification_deliveries')->where('id', $id)->value('last_failure'))->toBe('invalid_recipient');
    } else {
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => (int) $request['chat_id'] === 997101 && $request['text'] === 'متن تست'
            && json_decode($request['reply_markup'], true)['inline_keyboard'][0][0] === CampaignMessage::button($action, 'auto'));
        expect(DB::table('telegram_notification_deliveries')->where('id', $id)->value('state'))->toBe('sent');
        $status = $send($queued->json('components.0.snapshot'), 'refreshPilotStatus');
        expect($status->json('components.0.effects.html'))->toContain('تلگرام ارسال پیام آزمایشی را تأیید کرد.');
        $send($status->json('components.0.snapshot'));
        expect(DB::table('telegram_notification_deliveries')->count())->toBe(2);
    }
})->with(['same contact' => [false, 'buy_service'], 'changed contact' => [true, 'buy_service'], 'Yalda invite' => [false, 'invite'], 'Yalda credit' => [false, 'credit'], 'reseller settings' => [false, 'reseller_settings']]);

it('allows a new private preview after a failure without replaying the old request', function (int $code, string $failure): void {
    config()->set('telegram_notifications.enabled', true);
    config()->set('telegram.sales.enabled', true);
    config()->set('telegram.sales.token', 'synthetic-sales-token');
    Queue::fake();
    Http::fake(['https://api.telegram.org/botsynthetic-sales-token/sendMessage' => Http::response(['ok' => false], $code)]);
    crm01bUser('super-admin', ['id' => 1]);
    DB::table('telegram_bot_contacts')->insert(['user_id' => 1, 'bot_key' => 'sales', 'chat_id' => 997101, 'delivery_status' => 'reachable', 'last_seen_at' => now()]);
    $pilot = app(CrmPrivateCampaignPilot::class);
    $request = str_repeat('a', 32);
    $id = $pilot->enqueue(1, $request, 'first', 'none');
    expect($pilot->enqueue(1, $request, 'changed', 'buy_service'))->toBe($id);
    $job = new DispatchTelegramNotification($id);
    $job->handle(app(TelegramNotificationSender::class));
    $job->handle(app(TelegramNotificationSender::class));
    Http::assertSentCount(1);
    Http::assertSent(fn ($request) => $request['text'] === 'first' && ! isset($request['reply_markup']));
    expect($pilot->status(1, $id)->last_failure)->toBe($failure)
        ->and($pilot->enqueue(1, $request, 'first', 'none'))->toBe($id);
    $next = $pilot->enqueue(1, str_repeat('b', 32), 'second', 'none');
    expect($next)->not->toBe($id);
    $this->travel(16)->minutes();
    (new DispatchTelegramNotification($next))->handle(app(TelegramNotificationSender::class));
    expect($pilot->status(1, $next)->last_failure)->toBe('preview_expired');
    Http::assertSentCount(1);
})->with([[429, 'telegram_429'], [500, 'delivery_uncertain']]);

function crmBroadcastFixture(int $size): array
{
    Queue::fake();
    config()->set([
        'telegram_notifications.enabled' => true,
        'telegram.sales.enabled' => true,
        'telegram.sales.token' => 'fake-broadcast',
        'queue.default' => 'redis',
    ]);
    $root = crm01bUser('super-admin');
    $contacts = [];
    for ($i = 1; $i <= $size; $i++) {
        $user = crm01bUser($i === $size ? 'reseller' : 'member', ['name' => 'Audience '.$i]);
        $chat = 882000 + $i;
        TelegramAccount::query()->create(['user_id' => $user->id, 'telegram_user_id' => $chat]);
        DB::table('telegram_bot_contacts')->insert([
            'user_id' => $user->id, 'bot_key' => 'sales', 'chat_id' => $chat,
            'delivery_status' => 'reachable', 'last_seen_at' => now(),
        ]);
        $contacts[$user->id] = $chat;
    }

    return [$root, $contacts];
}

it('binds confirmation to fresh preview, audience, text and scope and stops the durable outbox', function (): void {
    [$root, $contacts] = crmBroadcastFixture(3);
    $this->actingAs($root, 'web')->withSession(crm01bSecondFactor($root));
    $html = $this->get('https://crm.denagate.ir/admin/crm/customers')->assertOk()->getContent();
    preg_match('/wire:snapshot="([^"]+)"/', $html, $matches);
    $url = 'https://crm.denagate.ir'.app(HandleRequests::class)->getUpdateUri();
    $post = fn ($snapshot, $method, $updates = [], $params = []) => $this->postJson($url, ['components' => [[
        'snapshot' => $snapshot, 'updates' => (object) $updates,
        'calls' => [['path' => '', 'method' => $method, 'params' => $params]],
    ]]], ['X-Livewire' => 'true'])->assertOk();
    $preview = $post(htmlspecialchars_decode($matches[1], ENT_QUOTES), 'previewCampaign', [
        'campaignPreviewOpen' => true, 'search' => 'Audience 1', 'campaignText' => 'خبر جدید',
    ]);
    $snapshot = $preview->json('components.0.snapshot');
    expect($preview->json('components.0.effects.html'))->toContain('تأیید ارسال به ۱ نفر');
    expect($snapshot)->not->toContain('882001');
    foreach (['campaignText' => 'دیگر', 'campaignAudience' => 'all', 'campaignAction' => 'buy_service', 'search' => ''] as $field => $value) {
        expect($post($snapshot, 'confirmCampaign', [$field => $value])->json('components.0.effects.html'))->toContain('دوباره پیش‌نمایش بگیرید.');
    }
    foreach (CampaignMessage::TEMPLATES as $key => [$title, $action, $text]) {
        $applied = $post($snapshot, 'applyCampaignTemplate', ['campaignTemplate' => $key]);
        $data = json_decode($applied->json('components.0.snapshot'), true)['data'];
        expect($data['campaignText'])->toBe($text)
            ->and($data['campaignAction'])->toBe($action)
            ->and($data['campaignAudience'])->toBe('filtered')
            ->and($data['search'])->toBe('Audience 1')
            ->and($data['campaignPreview'])->toBeNull();
    }
    $edited = $post($snapshot, 'previewCampaign', ['campaignText' => 'متن ویرایش شده', 'campaignAction' => 'support', 'campaignColor' => 'danger']);
    expect($edited->json('components.0.effects.html'))->toContain('متن ویرایش شده', 'bg-red-700', 'دکمهٔ پیش‌نمایش: پشتیبانی');
    $changed = $post($edited->json('components.0.snapshot'), 'confirmCampaign', ['campaignColor' => 'primary']);
    expect($changed->json('components.0.effects.html'))->toContain('دوباره پیش‌نمایش بگیرید.');
    $invalid = $post($snapshot, 'previewCampaign', ['campaignColor' => 'invalid']);
    expect($invalid->json('components.0.effects.html'))->toContain('رنگ دکمه معتبر نیست.');
    $all = $post($snapshot, 'previewCampaign', ['campaignAudience' => 'all']);
    expect($all->json('components.0.effects.html'))->toContain('تأیید ارسال به ۳ نفر');
    $allSnapshot = $all->json('components.0.snapshot');
    DB::table('telegram_bot_contacts')->where('chat_id', 882003)->update(['delivery_status' => 'blocked']);
    $post($allSnapshot, 'confirmCampaign');
    $this->travel(11)->minutes();
    $post($snapshot, 'confirmCampaign');
    expect(DB::table('crm_campaigns')->count())->toBe(0);
    $fresh = $post($snapshot, 'previewCampaign')->json('components.0.snapshot');
    $sent = $post($fresh, 'confirmCampaign');
    $post($fresh, 'confirmCampaign');
    $campaign = DB::table('crm_campaigns')->sole();
    expect($campaign->message)->not->toContain('خبر جدید');
    expect((int) DB::table('telegram_notification_deliveries')->sole()->recipient_user_id)->toBe(array_key_first($contacts));
    expect($sent->json('components.0.effects.html'))->toContain('توقف ارسال');
    $post($sent->json('components.0.snapshot'), 'stopCampaign', [], [$campaign->id]);
    expect(DB::table('telegram_notification_deliveries')->sole()->state)->toBe('cancelled');
    Http::assertNothingSent();
});

it('keeps Yalda templates and campaign cohorts separate through confirmation and delivery', function (string $template, string $audience, string $action, int $recipientIndex, string $newRole, string $previewAudience, array $button): void {
    [$root, $contacts] = crmBroadcastFixture(3);
    $this->actingAs($root, 'web')->withSession(crm01bSecondFactor($root));
    $html = $this->get('https://crm.denagate.ir/admin/crm/customers')->assertOk()->getContent();
    expect(preg_match('/wire:snapshot="([^"]+)"/', $html, $matches))->toBe(1);
    $url = 'https://crm.denagate.ir'.app(HandleRequests::class)->getUpdateUri();
    $post = fn ($snapshot, $method, $updates = []) => $this->postJson($url, ['components' => [[
        'snapshot' => $snapshot,
        'updates' => (object) $updates,
        'calls' => [['path' => '', 'method' => $method, 'params' => []]],
    ]]], ['X-Livewire' => 'true'])->assertOk();

    $recipient = array_keys($contacts)[$recipientIndex];
    [, $templateAction, $text] = CampaignMessage::TEMPLATES[$template];
    expect($templateAction)->toBe($action)
        ->and(CampaignMessage::button($action, 'auto'))->toBe($button);
    $applied = $post(htmlspecialchars_decode($matches[1], ENT_QUOTES), 'applyCampaignTemplate', [
        'campaignPreviewOpen' => true, 'campaignAudience' => $audience, 'campaignTemplate' => $template, 'search' => 'Audience 1',
    ]);
    $data = json_decode($applied->json('components.0.snapshot'), true)['data'];
    expect($data['campaignText'])->toBe($text)
        ->and($data['campaignAction'])->toBe($action)
        ->and($data['campaignAudience'])->toBe($audience);
    $preview = $post($applied->json('components.0.snapshot'), 'previewCampaign');
    expect($preview->json('components.0.effects.html'))->toContain($previewAudience, 'تأیید ارسال به ۱ نفر', 'دکمهٔ پیش‌نمایش: '.$button['text']);
    expect(DB::table('crm_campaigns')->count())->toBe(0);
    $snapshot = $preview->json('components.0.snapshot');
    $post($snapshot, 'confirmCampaign', ['campaignAudience' => 'all']);
    expect(DB::table('crm_campaigns')->count())->toBe(0);
    $post($snapshot, 'confirmCampaign');
    expect(DB::table('crm_campaigns')->sole()->audience)->toBe($audience);
    $row = DB::table('telegram_notification_deliveries')->sole();
    expect((int) $row->recipient_user_id)->toBe($recipient)
        ->and(app(CrmCampaign::class)->message($row, $contacts[$recipient]))->toBe([$text, $button]);

    User::query()->findOrFail($recipient)->syncRoles([$newRole]);
    (new DispatchTelegramNotification((int) $row->id))->handle(app(TelegramNotificationSender::class));
    expect(DB::table('telegram_notification_deliveries')->where('id', $row->id)->value('last_failure'))->toBe('invalid_recipient');
    Http::assertNothingSent();
})->with([
    'members' => ['yalda_members', 'filtered', 'invite', 0, 'reseller', 'مشتریان فیلترشده', ['text' => '🎁 دریافت لینک دعوت', 'callback_data' => 'sales:invite', 'style' => 'success']],
    'resellers' => ['yalda_resellers', 'resellers', 'credit', 2, 'member', 'فقط نمایندگان · بدون اعمال فیلتر', ['text' => 'افزایش اعتبار', 'callback_data' => 'sales:wallet:topup', 'style' => 'success']],
]);

it('previews and delivers a direct reseller settings button to the selected reseller audience', function (): void {
    [$root, $contacts] = crmBroadcastFixture(3);
    $this->actingAs($root, 'web')->withSession(crm01bSecondFactor($root));
    $html = $this->get('https://crm.denagate.ir/admin/crm/customers')->assertOk()->getContent();
    expect(preg_match('/wire:snapshot="([^"]+)"/', $html, $matches))->toBe(1);
    $url = 'https://crm.denagate.ir'.app(HandleRequests::class)->getUpdateUri();
    $post = fn ($snapshot, $method, $updates = []) => $this->postJson($url, ['components' => [[
        'snapshot' => $snapshot,
        'updates' => (object) $updates,
        'calls' => [['path' => '', 'method' => $method, 'params' => []]],
    ]]], ['X-Livewire' => 'true'])->assertOk();

    $preview = $post(htmlspecialchars_decode($matches[1], ENT_QUOTES), 'previewCampaign', [
        'campaignPreviewOpen' => true, 'campaignAudience' => 'resellers',
        'campaignText' => 'تنظیمات برند اختصاصی', 'campaignAction' => 'reseller_settings',
    ]);
    expect($preview->json('components.0.effects.html'))->toContain('فقط نمایندگان', 'تأیید ارسال به ۱ نفر', 'دکمهٔ پیش‌نمایش: تنظیمات نمایندگی');
    expect(DB::table('crm_campaigns')->count())->toBe(0);
    Http::assertNothingSent();

    $post($preview->json('components.0.snapshot'), 'confirmCampaign');
    $row = DB::table('telegram_notification_deliveries')->sole();
    $recipient = array_key_last($contacts);
    $button = ['text' => 'تنظیمات نمایندگی', 'callback_data' => 'sales:wl:show', 'style' => 'primary'];
    expect((int) $row->recipient_user_id)->toBe($recipient)
        ->and(app(CrmCampaign::class)->message($row, $contacts[$recipient]))->toBe(['تنظیمات برند اختصاصی', $button]);
    Http::fake(['https://api.telegram.org/botfake-broadcast/sendMessage' => Http::response(['ok' => true])]);
    (new DispatchTelegramNotification((int) $row->id))->handle(app(TelegramNotificationSender::class));
    Http::assertSentCount(1);
    Http::assertSent(fn ($request) => (int) $request['chat_id'] === $contacts[$recipient]
        && json_decode($request['reply_markup'], true)['inline_keyboard'][0][0] === $button);
    expect(DB::table('telegram_notification_deliveries')->sole()->state)->toBe('sent');
});

it('uses only active reachable reseller accounts for the reseller campaign audience', function (): void {
    [$root, $contacts] = crmBroadcastFixture(3);
    crm01bUser('reseller', ['is_active' => false]);
    crm01bUser('reseller');
    $reader = app(PreviewCrmCampaignAudience::class);
    $counts = $reader->handle($root->id, crm01bFilters(['search' => 'no match']), resellersOnly: true);
    expect($counts['total'])->toBe(3)
        ->and($counts['inactive'])->toBe(1)
        ->and($counts['unreachable'])->toBe(1)
        ->and($counts['contacts'])->toBe(array_slice($contacts, -1, 1, true));
    expect(fn () => $reader->handle(array_key_first($contacts), crm01bFilters(), resellersOnly: true))->toThrow(AuthorizationException::class);
    Http::assertNothingSent();
});

it('paces recovered campaign sends, rechecks links and refuses uncertain retries', function (): void {
    [$root, $contacts] = crmBroadcastFixture(8);
    $campaign = app(CrmCampaign::class);
    $key = hash('sha256', 'crm-example');
    expect(fn () => $campaign->start(array_key_first($contacts), $key, 'all', 'خبر', 'buy_service', $contacts))->toThrow(AuthorizationException::class);
    $id = $campaign->start($root->id, $key, 'all', 'خبر', 'buy_service', $contacts);
    $rows = DB::table('telegram_notification_deliveries')->orderBy('id')->get();
    expect($rows)->toHaveCount(8);
    expect($rows[5]->available_at)->not->toBe($rows[0]->available_at);
    Http::fake(['https://api.telegram.org/botfake-broadcast/sendMessage' => Http::sequence()
        ->push(['ok' => true])->push(['ok' => false], 403)->push(['ok' => false], 500)
        ->push(['ok' => false], 400)->push(['ok' => true])
        ->push(['ok' => false, 'parameters' => ['retry_after' => 12]], 429)
        ->push(['ok' => true])]);
    $this->travel(3)->seconds();
    $send = fn ($row) => (new DispatchTelegramNotification((int) $row->id))->handle(app(TelegramNotificationSender::class));
    DB::table('telegram_accounts')->where('telegram_user_id', 882008)->update(['telegram_user_id' => 888888]);
    DB::table('telegram_bot_contacts')->where('chat_id', 882008)->update(['chat_id' => 888888]);
    foreach ($rows as $row) {
        $send($row);
    }
    $send($rows[2]);
    $this->artisan('telegram:notifications:dispatch', ['--retry-id' => (string) $rows[2]->id])->assertFailed();
    Http::assertSentCount(5);
    Http::assertSent(fn ($request) => $request['text'] === 'خبر' && str_contains($request['reply_markup'], 'sales:buy'));
    $progress = $campaign->latest($root->id);
    expect($progress['sent'])->toBe(2)->and($progress['unknown'])->toBe(1)
        ->and($progress['blocked'])->toBe(1)->and($progress['failed'])->toBe(2)->and($progress['pending'])->toBe(2);
    $this->travel(2)->seconds();
    $send($rows[5]);
    $send($rows[6]);
    Http::assertSentCount(6);
    $this->travel(14)->seconds();
    $send($rows[5]);
    $campaign->stop($root->id, $id);
    $send($rows[6]);
    Http::assertSentCount(7);
    expect($campaign->latest($root->id)['cancelled'])->toBe(1);
});

it('bounds each campaign batch and recovers pending work without replaying expired sends', function (): void {
    [$root, $contacts] = crmBroadcastFixture(7);
    $campaign = app(CrmCampaign::class);
    $id = $campaign->start($root->id, hash('sha256', 'batch'), 'all', 'اطلاعیه', 'none', $contacts);
    Queue::assertPushed(QueueCrmCampaignBatch::class, 1);
    Queue::assertNotPushed(DispatchTelegramNotification::class);
    $this->travel(3)->minutes();
    (new QueueCrmCampaignBatch($id))->handle();
    Queue::assertPushed(DispatchTelegramNotification::class, 5);
    $ids = DB::table('telegram_notification_deliveries')->orderBy('id')->pluck('id');
    Queue::assertPushed(QueueCrmCampaignBatch::class, fn ($job) => $job->afterId === (int) $ids[4]);
    (new QueueCrmCampaignBatch($id, (int) $ids[4]))->handle();
    Queue::assertPushed(DispatchTelegramNotification::class, 7);
    DB::table('telegram_notification_deliveries')->where('id', $ids[0])->update([
        'state' => 'sending', 'leased_until' => now()->subMinute(),
    ]);
    Queue::fake();
    $this->artisan('telegram:notifications:dispatch')->assertSuccessful();
    Queue::assertPushed(DispatchTelegramNotification::class, 6);
    expect($campaign->latest($root->id)['unknown'])->toBe(1);
    $campaign->stop($root->id, $id);
    (new QueueCrmCampaignBatch($id))->handle();
    Queue::assertPushed(DispatchTelegramNotification::class, 6);
    Http::assertNothingSent();
});

it('keeps the approved campaign keyboard identical in private and queued messages', function (): void {
    [$root, $contacts] = crmBroadcastFixture(2);
    $campaign = app(CrmCampaign::class);
    $campaign->start($root->id, hash('sha256', 'keyboard'), 'all', 'تست', 'guide', $contacts, 'danger');
    $row = DB::table('telegram_notification_deliveries')->orderBy('id')->first();
    expect($campaign->message($row, 882001))->toBe(['تست', [
        'text' => 'آموزش اتصال', 'callback_data' => 'sales:help:apps', 'style' => 'danger',
    ]]);
    DB::table('crm_campaigns')->update(['message' => encrypt('قدیمی', false), 'buy' => true]);
    expect($campaign->message($row, 882001))->toBe(['قدیمی', CampaignMessage::button('buy_service', 'auto')]);
    expect(CampaignMessage::TEMPLATES)->toHaveCount(9);
    foreach (CampaignMessage::BUTTONS as $key => [$label, $callback, $style]) {
        expect(CampaignMessage::button($key, 'auto'))->toBe(['text' => $label, 'callback_data' => $callback, 'style' => $style]);
    }
    expect(CampaignMessage::button('none', 'auto'))->toBeNull();
    Http::assertNothingSent();
});
