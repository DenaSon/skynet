<?php

declare(strict_types=1);

namespace App\Modules\Sales\Application;

use App\Interfaces\Telegram\Notifications\PaymentNotificationOutbox;
use App\Modules\Billing\Application\HasTopupPhotoFingerprint;
use App\Modules\Billing\Application\RecordDirectBankPayment;
use App\Modules\Identity\Application\AssertBillingAccess;
use App\Modules\Identity\Application\AuthorizeSubscriptionViewer;
use App\Modules\Identity\Application\ResolveSalesBuyer;
use App\Modules\Identity\Application\SubscriptionViewer;
use App\Modules\Provisioning\Application\CheckPlanSquadReadiness;
use App\Support\CriticalOperationLog;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * F11-A2: manual, operator-confirmed bank transfer. A screenshot is never
 * bank evidence on its own. No direct provider or Telegram side effects here.
 */
final readonly class ManualBankPayments
{
    public function __construct(
        private AuthorizeSubscriptionViewer $authorize,
        private AssertBillingAccess $access,
        private RecordDirectBankPayment $bankPayments,
        private HasTopupPhotoFingerprint $topupPhotos,
        private PaymentNotificationOutbox $notifications,
        private CheckPlanSquadReadiness $squads,
        private ManageResellerServiceLabels $customerLabels,
        private ResolveSalesBuyer $buyers,
    ) {}

    public function submit(SubscriptionViewer $viewer, int $orderId, string $fileId, string $fileUniqueId, int $telegramMessageId, string $sourceBotKey = 'admin'): int
    {
        $this->enabled();

        if (! in_array($sourceBotKey, ['admin', 'sales'], true)) {
            throw new AuthorizationException;
        }

        if ($orderId < 1 || $telegramMessageId < 1 || strlen($fileId) < 5 || strlen($fileId) > 1024
            || strlen($fileUniqueId) < 5 || strlen($fileUniqueId) > 255) {
            throw ValidationException::withMessages(['receipt' => 'Invalid receipt image.']);
        }

        $buyerId = $this->authorize->userId($viewer);

        if ($viewer->channel !== 'telegram' || $viewer->telegramUserId === null) {
            throw new AuthorizationException;
        }

        // Keep historical Admin message keys unchanged, but prevent Sales updates
        // with equal Telegram message IDs from colliding with the original bot.
        $messageKey = ($sourceBotKey === 'sales' ? 'tg:sales:' : 'tg:')
            .$viewer->telegramUserId.':'.$telegramMessageId;
        $fingerprint = hash('sha256', $fileUniqueId);

        return DB::transaction(function () use ($buyerId, $orderId, $fileId, $messageKey, $fingerprint, $sourceBotKey): int {
            $order = DB::table('sales_orders')->where('id', $orderId)->where('buyer_user_id', $buyerId)->lockForUpdate()->first();

            if ($order === null || $order->status !== 'pending_payment') {
                throw ValidationException::withMessages(['order' => 'Order not payable or not owned.']);
            }

            if (DB::table('sales_renewal_orders')->where('sales_order_id', $orderId)->exists()
                && config('sales.renewal_enabled', false) !== true) {
                throw ValidationException::withMessages(['renewal' => 'Renewal payment is not enabled.']);
            }
            $existing = DB::table('sales_bank_payment_claims')->where('telegram_message_key', $messageKey)->first();

            if ($existing !== null && (int) $existing->buyer_user_id === $buyerId
                && (int) $existing->sales_order_id === $orderId && $existing->status === 'submitted') {
                return (int) $existing->id;
            }

            // Existing submitted claims remain reviewable; new reseller Sales
            // order receipts cannot bypass wallet-only checkout via old buttons.
            if ($sourceBotKey === 'sales' && $this->buyers->isReseller($buyerId)) {
                throw ValidationException::withMessages(['receipt' => 'Reseller purchase requires wallet settlement.']);
            }

            // Check inside the receipt transaction; stale payment forms cannot
            // bypass the reseller name/mobile requirement.
            if ($sourceBotKey === 'sales') {
                $this->customerLabels->assertPendingDetails($buyerId, $orderId);
            }

            if (DB::table('sales_bank_payment_claims')->where('sales_order_id', $orderId)->where('status', 'submitted')->exists()) {
                throw ValidationException::withMessages(['receipt' => 'This order already has a receipt pending review.']);
            }

            if (DB::table('sales_bank_payment_claims')->where('photo_fingerprint', $fingerprint)->exists()
                || $this->topupPhotos->handle($fingerprint)) {
                throw ValidationException::withMessages(['receipt' => 'This receipt was already submitted.']);
            }

            $fields = [
                'sales_order_id' => $orderId,
                'buyer_user_id' => $buyerId,
                'photo_encrypted' => Crypt::encryptString($fileId),
                'photo_fingerprint' => $fingerprint,
                'telegram_message_key' => $messageKey,
                'status' => 'submitted',
                'created_at' => now(),
                'updated_at' => now(),
            ];

            // During rolling deploys the old Admin receipt path remains usable
            // until the additive migration has been applied.
            if (Schema::hasColumn('sales_bank_payment_claims', 'source_bot_key')) {
                $fields['source_bot_key'] = $sourceBotKey;
            }

            $claimId = (int) DB::table('sales_bank_payment_claims')->insertGetId($fields);

            if (Schema::hasTable('telegram_notification_deliveries')) {
                $this->notifications->submitted($claimId, $orderId);
            }

            return $claimId;
        }, 3);
    }

    /**
     * Owner-scoped status for Sales order history. Readable even when the
     * payment gate is OFF so that old receipt evidence remains visible.
     * Never return encrypted files or bank references to the buyer.
     */
    public function latestReceiptStatus(SubscriptionViewer $viewer, int $orderId): ?string
    {
        $buyerId = $this->authorize->userId($viewer);
        if ($orderId < 1 || DB::table('sales_orders')->where('id', $orderId)
            ->where('buyer_user_id', $buyerId)->doesntExist()) {
            throw ValidationException::withMessages(['order' => 'Order not found.']);
        }

        $status = DB::table('sales_bank_payment_claims')
            ->where('sales_order_id', $orderId)
            ->where('buyer_user_id', $buyerId)
            ->orderByDesc('id')
            ->value('status');

        return is_string($status) ? $status : null;
    }

    /** @return list<object> */
    public function pending(int $rootId, int $limit = 12, int $offset = 0): array
    {
        $this->enabled();
        $this->access->purchaseViewer($rootId);
        if ($offset < 0 || $offset > 79992) {
            throw ValidationException::withMessages(['page' => 'Invalid receipt page.']);
        }

        return DB::table('sales_bank_payment_claims as claims')
            ->join('sales_orders as orders', 'orders.id', '=', 'claims.sales_order_id')
            ->where('claims.status', 'submitted')
            ->select('claims.id', 'claims.sales_order_id', 'orders.buyer_user_id', 'orders.total_price_rials', 'orders.product_name')
            ->orderByDesc('claims.id')->offset($offset)->limit(min(20, max(1, $limit)))->get()->all();
    }

    public function detail(int $rootId, int $claimId): object
    {
        $this->enabled();
        $this->access->purchaseViewer($rootId);

        $row = DB::table('sales_bank_payment_claims as claims')
            ->join('sales_orders as orders', 'orders.id', '=', 'claims.sales_order_id')
            ->join('users as buyer', 'buyer.id', '=', 'claims.buyer_user_id')
            ->leftJoin('telegram_accounts as telegram', 'telegram.user_id', '=', 'claims.buyer_user_id')
            ->leftJoin('sales_service_customer_labels as labels', 'labels.sales_order_id', '=', 'orders.id')
            ->where('claims.id', $claimId)
            ->select('claims.*', 'orders.total_price_rials', 'orders.product_name',
                'orders.status as order_status', 'buyer.name as buyer_name',
                'orders.traffic_gb', 'orders.duration_days', 'labels.label as customer_name',
                'telegram.telegram_user_id as buyer_telegram_id')->first();

        if ($row === null || $row->status !== 'submitted' || $row->order_status !== 'pending_payment') {
            throw ValidationException::withMessages(['claim' => 'Claim unavailable.']);
        }

        return (object) [
            'id' => (int) $row->id,
            'orderId' => (int) $row->sales_order_id,
            'buyerUserId' => (int) $row->buyer_user_id,
            'buyerName' => (string) $row->buyer_name,
            'buyerTelegramId' => $row->buyer_telegram_id === null ? null : (int) $row->buyer_telegram_id,
            'amountRials' => (int) $row->total_price_rials,
            'productName' => (string) $row->product_name,
            'trafficGb' => $row->traffic_gb === null ? null : (int) $row->traffic_gb,
            'durationDays' => (int) $row->duration_days,
            'customerName' => (string) ($row->customer_name ?? ''),
            'photoFileId' => Crypt::decryptString($row->photo_encrypted),
            'sourceBotKey' => (string) ($row->source_bot_key ?? 'admin'),
        ];
    }

    /**
     * Only an actively authorized purchase reviewer may make the final decision.
     * On approve they independently verify the real bank transfer amount and
     * supply a unique review reference; the reference itself is not proof of payment.
     */
    public function review(int $rootId, int $claimId, bool $approve, ?string $verifiedBankReference = null, ?int $verifiedAmountRials = null): object
    {
        $this->enabled();

        $reference = strtoupper(trim($verifiedBankReference ?? ''));

        // Every new bank sale must carry the independently verified bank
        // reference. Historical MANUAL-CLAIM rows stay untouched.
        if ($approve && (preg_match('/\A[A-Z0-9_-]{6,64}\z/D', $reference) !== 1
            || str_starts_with($reference, 'MANUAL-CLAIM-'))) {
            throw ValidationException::withMessages(['reference' => 'Verified bank reference required.']);
        }

        return CriticalOperationLog::financial(
            'bank_purchase', 'settlement', ['claim_id' => $claimId],
            fn (): object => DB::transaction(function () use ($rootId, $claimId, $approve, $reference, $verifiedAmountRials): object {
                $this->access->purchaseReviewer($rootId);
                // Lock order before claim: the same sequence as photo submission
                // and wallet settlement, avoiding opposite-order row deadlocks.
                $snapshot = DB::table('sales_bank_payment_claims')->where('id', $claimId)->first(['sales_order_id']);

                if ($snapshot === null) {
                    throw ValidationException::withMessages(['claim' => 'Claim unavailable.']);
                }

                $order = DB::table('sales_orders')->where('id', $snapshot->sales_order_id)->lockForUpdate()->first();
                $claim = DB::table('sales_bank_payment_claims')->where('id', $claimId)->lockForUpdate()->first();

                if ($claim === null || $claim->status !== 'submitted'
                    || (int) $claim->sales_order_id !== (int) $snapshot->sales_order_id) {
                    throw ValidationException::withMessages(['claim' => 'Claim already reviewed or unavailable.']);
                }

                if ($order === null || (int) $order->buyer_user_id !== (int) $claim->buyer_user_id
                    || $order->status !== 'pending_payment') {
                    throw ValidationException::withMessages(['order' => 'Order no longer eligible.']);
                }

                if ($approve) {
                    // The human-entered BANK transaction amount is a mandatory, independent
                    // attestation. Never infer it from the order total or receipt photo.
                    // Block mismatches BEFORE any Billing, Sales or Provider outbox write.
                    if ($verifiedAmountRials === null || $verifiedAmountRials < 1
                        || $verifiedAmountRials !== (int) $order->total_price_rials) {
                        throw ValidationException::withMessages(['amount' => 'Verified bank amount must exactly match the order.']);
                    }

                    $renewal = DB::table('sales_renewal_orders')->where('sales_order_id', $order->id)->first();
                    if ($renewal !== null && (config('sales.renewal_enabled', false) !== true
                        || config('sales.auto_fulfillment_enabled') !== true
                        || config('services.remnawave.writes_enabled') !== true
                        || config('services.remnawave.squad_bindings_live_verified') !== true)) {
                        throw ValidationException::withMessages(['renewal' => 'Renewal not ready.']);
                    }
                    if ($order->plan_id !== null) {
                        $this->squads->assertOrderReady(
                            (int) $order->plan_id, (int) $order->plan_revision, (string) $order->internal_squad_uuid,
                        );
                    }
                    // The financial journal and unique reference are Billing-owned.
                    // This call is inside the same transaction as the Sales state.
                    $journalId = $this->bankPayments->handle(
                        $rootId, (int) $order->id, (int) $order->total_price_rials, $reference,
                    );

                    $settlementId = (int) DB::table('sales_bank_settlements')->insertGetId([
                        'sales_order_id' => $order->id,
                        'payment_claim_id' => $claim->id,
                        'billing_journal_id' => $journalId,
                        'verified_by' => $rootId,
                        'payment_reference' => $reference,
                        'amount_rials' => $order->total_price_rials,
                        'settled_at' => now(),
                    ]);

                    $changed = DB::table('sales_orders')->where('id', $order->id)->where('status', 'pending_payment')
                        ->update(['status' => 'paid', 'updated_at' => now()]);

                    if ($changed !== 1) {
                        throw ValidationException::withMessages(['order' => 'Order status changed.']);
                    }

                    DB::table('sales_fulfillment_outbox')->insert([
                        'sales_order_id' => $order->id,
                        'event_key' => 'sales-order:'.$order->id.($renewal === null ? ':create' : ':renew'),
                        'state' => 'pending',
                        'attempts' => 0,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }

                DB::table('sales_bank_payment_claims')->where('id', $claimId)->update([
                    'status' => $approve ? 'approved' : 'rejected',
                    'reviewed_by' => $rootId,
                    'reviewed_at' => now(),
                    'updated_at' => now(),
                ]);

                DB::table('sales_payment_review_audits')->insert([
                    'payment_claim_id' => $claimId,
                    'reviewer_user_id' => $rootId,
                    'decision' => $approve ? 'approved' : 'rejected',
                    'created_at' => now(),
                ]);

                if (Schema::hasTable('telegram_notification_deliveries')) {
                    $this->notifications->reviewed($claimId, (int) $order->id, (int) $claim->buyer_user_id);
                }

                return (object) [
                    'orderId' => (int) $order->id,
                    'buyerUserId' => (int) $claim->buyer_user_id,
                    'approved' => $approve,
                ];
            }, 3),
        );
    }

    private function enabled(): void
    {
        if (config('sales.manual_bank_review_enabled') !== true) {
            throw new AuthorizationException;
        }
    }
}
