<?php

declare(strict_types=1);

namespace App\Interfaces\Telegram\Notifications;

use App\Interfaces\Telegram\Support\AdminNotificationTopicUi;
use App\Interfaces\Telegram\Support\ReplyMenuLabels;
use App\Interfaces\Telegram\Support\ReplyMenuRenderer;
use App\Interfaces\Telegram\Support\SubscriptionPageLink;
use App\Interfaces\Telegram\Support\SubscriptionQrPng;
use App\Interfaces\Telegram\Support\TelegramUi;
use App\Interfaces\Telegram\Support\TelegramUserContactLink;
use App\Modules\Billing\Application\BrowsePhotoTopups;
use App\Modules\Billing\Application\VerifyWalletOrderDebit;
use App\Modules\Billing\Application\ViewWallet;
use App\Modules\Filtering\Application\FilteringGroupDestination;
use App\Modules\Filtering\Application\FilteringIncidentNotice;
use App\Modules\Identity\Application\AdminCapabilityAccess;
use App\Modules\Identity\Application\ResolveTelegramActor;
use App\Modules\Identity\Application\SubscriptionViewer;
use App\Modules\Identity\Application\TelegramRecipient;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Provisioning\Application\GetSubscriptionLink;
use App\Modules\Sales\Application\AdminPendingReceiptFollowup;
use App\Modules\Sales\Application\AdminSubscriptionLinkResend;
use App\Modules\Sales\Application\ManualBankPayments;
use App\Modules\Sales\Application\ReviewSalesPanelRequest;
use App\Modules\Sales\Application\SalesPanelRequests;
use App\Modules\Trial\Application\EndFreeTrial;
use App\Modules\Trial\Application\ReadFreeTrial;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use SergiX44\Nutgram\Telegram\Properties\ButtonStyle;
use SergiX44\Nutgram\Telegram\Types\Keyboard\KeyboardButton;
use Throwable;

final readonly class TelegramNotificationSender
{
    public function __construct(
        private TelegramRecipient $recipients,
        private ResolveTelegramActor $actors,
        private ManualBankPayments $payments,
    ) {}

    public function send(object $delivery): ?string
    {
        $userId = (int) $delivery->recipient_user_id;
        $bot = (string) $delivery->bot_key;

        if (in_array($delivery->event_type, FilteringGroupDestination::EVENTS, true)) {
            if ($bot !== 'admin' || ! (
                (config('filtering.node_monitor_enabled', false) === true && config('filtering.node_alerts_enabled', false) === true)
                || (config('filtering.regional_monitor_enabled', false) === true && config('filtering.regional_alerts_enabled', false) === true)
            )) {
                throw new NotificationUnavailable('not_authorized');
            }

            // Recheck a current trusted sponsor, but send exclusively to the
            // configured private group, never to the sponsor's own chat.
            $sponsorChat = $this->recipients->forActiveUser($userId);
            $actor = $sponsorChat === null ? null : $this->actors->handle($sponsorChat);
            if ($actor === null || $actor->userId !== $userId || ! $actor->canManageRoles()) {
                throw new NotificationUnavailable('not_authorized');
            }
            $groupChat = FilteringGroupDestination::chatId();
            if ($groupChat === null) {
                throw new NotificationUnavailable('filtering_group_not_configured');
            }
            $message = app(FilteringIncidentNotice::class)->messageFor($delivery);
            if ($message === null) {
                throw new NotificationUnavailable('obsolete_filtering_notice');
            }
            $this->text('admin', $groupChat, $message, null, 'HTML', false, filtering: true);

            return null;
        }

        $chat = $this->recipients->forActiveUser($userId);

        if ($chat === null || $chat < 1) {
            throw new NotificationUnavailable('inactive');
        }

        if ($bot === 'admin') {
            if (DB::table('telegram_bot_contacts')->where('user_id', $userId)
                ->where('bot_key', 'admin')->where('delivery_status', 'blocked')->exists()) {
                throw new NotificationUnavailable('blocked');
            }
        } elseif ($bot === 'sales') {
            $contact = DB::table('telegram_bot_contacts')->where('user_id', $userId)
                ->where('bot_key', 'sales')->where('delivery_status', 'reachable')->first();

            if ($contact === null || (int) $contact->chat_id !== $chat) {
                throw new NotificationUnavailable('not_started');
            }
        } else {
            throw new NotificationUnavailable('invalid_bot');
        }

        $token = $this->token($bot);

        $campaign = $delivery->event_type === CrmCampaign::EVENT;
        if ($campaign || $delivery->event_type === CrmPrivateCampaignPilot::EVENT) {
            [$text, $button] = $campaign
                ? app(CrmCampaign::class)->message($delivery, $chat)
                : app(CrmPrivateCampaignPilot::class)->message($userId, $bot, $chat, (string) $delivery->event_key);
            $keyboard = $button === null ? null : json_encode(['inline_keyboard' => [[$button]]], JSON_THROW_ON_ERROR);
            $this->text('sales', $chat, $text, $keyboard, notification: false, pilot: true, campaign: $campaign);

            return null;
        }

        if ($delivery->event_type === 'ResellerAnnouncement') {
            if ($bot !== 'sales'
                || preg_match('/\\Areseller:ann:([1-9][0-9]*):user:([1-9][0-9]*)\\z/D',
                    (string) $delivery->event_key, $matches) !== 1
                || (int) $matches[2] !== $userId) {
                throw new NotificationUnavailable('invalid_recipient');
            }

            $actor = $this->actors->handle($chat);
            if ($actor === null || $actor->userId !== $userId
                || ! in_array('reseller', $actor->roles, true)) {
                throw new NotificationUnavailable('not_reseller');
            }

            $notice = DB::table('announcements')->where('id', (int) $matches[1])
                ->where('status', 'reseller_sent')->first(['title', 'body']);
            if ($notice === null) {
                throw new NotificationUnavailable('announcement_unavailable');
            }

            $this->text('sales', $chat, '<b>📢 اطلاعیه ویژه نمایندگان دناگیت</b>'
                ."\n\n<b>".TelegramUi::escape((string) $notice->title).'</b>'
                ."\n\n".TelegramUi::escape((string) $notice->body), null, 'HTML', false);

            return null;
        }

        if ($delivery->event_type === 'ReferralRewardCredited') {
            $orderId = (int) $delivery->order_id;
            if ($bot !== 'sales' || $orderId < 1) {
                throw new NotificationUnavailable('invalid_recipient');
            }
            $reward = DB::table('referral_rewards')
                ->where('sales_order_id', $orderId)
                ->where('referrer_user_id', $userId)
                ->first(['id', 'amount_rials']);
            if ($reward === null
                || $delivery->event_key !== 'referral:reward:'.$reward->id.':credited'
                || ! DB::table('sales_fulfillment_outbox')
                    ->where('sales_order_id', $orderId)->where('referral_state', 'credited')->exists()) {
                throw new NotificationUnavailable('invalid_referral_reward');
            }
            $keyboard = json_encode(['inline_keyboard' => [[
                ['text' => '🎁 دعوت دوستان', 'callback_data' => 'sales:invite'],
            ]]], JSON_THROW_ON_ERROR);
            $this->text($bot, $chat,
                '<b>🎁 پاداش معرفی به اعتبار شما اضافه شد</b>'
                    ."\n\nمبلغ پاداش: <b>".TelegramUi::toman((int) $reward->amount_rials).' تومان</b>'
                    ."\n\nاین پاداش پس از اولین خرید و فعال‌سازی موفق دوست معرفی‌شده ثبت شده است.",
                $keyboard, 'HTML');

            return null;
        }

        if ($delivery->event_type === 'TrialEnded') {
            $trialId = (int) $delivery->trial_claim_id;
            if ($bot !== 'sales' || $trialId < 1 || $delivery->event_key !== 'free-trial:'.$trialId.':ended') {
                throw new NotificationUnavailable('invalid_recipient');
            }
            $trials = app(EndFreeTrial::class);
            if (! $trials->claimNotice($trialId, $userId, $chat)) {
                throw new NotificationUnavailable('trial_already_attempted');
            }
            try {
                $this->text($bot, $chat, "<b>🎁 تست رایگان شما به پایان رسید</b>\n\nامیدواریم تجربه خوبی از DenaGate داشته باشید.\n\nبرای ادامه استفاده می‌توانید یکی از پلن‌های اصلی را انتخاب کنید.",
                    $this->trialMenu($userId, $chat, ended: true), 'HTML');
                $trials->noticeSent($trialId);
            } catch (NotificationUnavailable $error) {
                $trials->releaseRejectedNotice($trialId);
                throw $error;
            } catch (Throwable $error) {
                if ($error->getCode() === 429) {
                    $trials->releaseRejectedNotice($trialId);
                    throw $error;
                }
                // A timeout/unknown send may already have reached Telegram. Keep
                // the fence even after lease expiry or manual outbox retry.
                throw new NotificationUnavailable('trial_delivery_uncertain');
            }

            return null;
        }

        if (in_array($delivery->event_type, [TrialWarningNotifications::LOW_TRAFFIC, TrialWarningNotifications::EXPIRING], true)) {
            if ($bot !== 'sales') {
                throw new NotificationUnavailable('invalid_recipient');
            }
            $message = app(TrialWarningNotifications::class)->messageFor($delivery, $chat);
            if ($message === null) {
                throw new NotificationUnavailable('trial_warning_obsolete');
            }
            $this->text($bot, $chat, $message, json_encode(['inline_keyboard' => [
                [['text' => '🛒 خرید اشتراک', 'callback_data' => 'sales:buy']],
                [['text' => '📋 مشاهده پلن‌ها', 'callback_data' => 'menu:plan-catalog']],
            ]], JSON_THROW_ON_ERROR), 'HTML');

            return null;
        }

        if ($delivery->event_type === 'TrialActivated') {
            $trialId = (int) $delivery->trial_claim_id;
            if ($bot !== 'sales' || $trialId < 1
                || $delivery->event_key !== 'free-trial:'.$trialId.':activated') {
                throw new NotificationUnavailable('invalid_recipient');
            }
            $trials = app(ReadFreeTrial::class);
            $trial = $trials->find($userId, $chat);
            if ($trial === null || $trial['id'] !== $trialId || $trial['state'] !== 'active') {
                throw new NotificationUnavailable('trial_not_active');
            }
            // One fresh owner/tuple-verified GET; a read outage uses the existing
            // delivery backoff. Never announce success with an unverified URL.
            $url = $trials->connection($userId, $chat);
            if ($this->recipients->forActiveUser($userId) !== $chat
                || ! DB::table('telegram_bot_contacts')->where('user_id', $userId)->where('bot_key', 'sales')
                    ->where('chat_id', $chat)->where('delivery_status', 'reachable')->exists()) {
                throw new NotificationUnavailable('invalid_recipient');
            }
            $message = "<b>✅ تست رایگان شما فعال شد</b>\n\nحجم اولیه: <b>۲۵۰ مگابایت</b> · اعتبار اولیه: <b>۲ ساعت</b>"
                ."\n\n🔗 <b>لینک اتصال اختصاصی</b>\n".TelegramUi::code($url)
                ."\n\nبرای نصب برنامه، از راهنمای اتصال استفاده کنید.";
            $rows = [];
            if (mb_strlen($url) <= 256) {
                $rows[] = [[
                    'text' => '📋 کپی لینک اتصال',
                    'copy_text' => ['text' => $url],
                    'style' => ButtonStyle::SUCCESS->value,
                ]];
            }
            $rows[] = [['text' => '📚 راهنمای اتصال', 'callback_data' => 'sales:help:apps']];
            $rows[] = [['text' => '🔐 لینک و کد اتصال', 'callback_data' => 'sales:trial:link']];
            $rows[] = [['text' => '🔄 وضعیت تست', 'callback_data' => 'sales:trial']];
            $keyboard = json_encode(['inline_keyboard' => $rows], JSON_THROW_ON_ERROR);

            // The Contact flow already restores the persistent Sales keyboard.
            // Deliver one shareable connection card; local QR failure or a
            // definitively rejected photo can fall back to the full text.
            if (mb_strlen($message) <= 800
                && $this->activationQrPhoto($chat, $url, $message, $keyboard, allowRejectedFallback: true)) {
                return null;
            }
            $this->text($bot, $chat, $message, $keyboard, 'HTML', protectContent: false, disableLinkPreview: true);

            return null;
        }

        if ($delivery->event_type === 'SalesPanelSubmitted') {
            $requestId = (int) $delivery->panel_request_id;
            if ($bot !== 'admin' || $requestId < 1) {
                throw new NotificationUnavailable('invalid_recipient');
            }
            $actor = $this->actors->handle($chat);
            if ($actor === null || $actor->userId !== $userId || ! $actor->allows('resellers.review')) {
                throw new NotificationUnavailable('not_authorized');
            }
            try {
                $row = app(ReviewSalesPanelRequest::class)->find($userId, $requestId);
            } catch (Throwable) {
                throw new NotificationUnavailable('not_authorized');
            }
            if ($row['status'] !== 'pending') {
                throw new NotificationUnavailable('already_reviewed');
            }
            $keyboard = json_encode(['inline_keyboard' => [[
                ['text' => '🧩 بررسی درخواست', 'callback_data' => 'sp:detail:'.$requestId],
            ]]], JSON_THROW_ON_ERROR);
            $this->text($bot, $chat,
                '<b>🧩 درخواست جدید پنل فروش</b>'
                ."\n\nدرخواست #{$requestId}"
                ."\nنام: ".TelegramUi::escape($row['first_name'].' '.$row['last_name'])
                ."\nموبایل: ".TelegramUi::code($row['mobile'])
                ."\n\n🕒 منتظر بررسی شماست.",
                $keyboard, 'HTML',
            );

            return null;
        }

        if (in_array($delivery->event_type, ['SalesPanelApproved', 'SalesPanelRejected'], true)) {
            $requestId = (int) $delivery->panel_request_id;
            if ($bot !== 'sales' || $requestId < 1) {
                throw new NotificationUnavailable('invalid_recipient');
            }
            $expected = $delivery->event_type === 'SalesPanelApproved' ? 'approved' : 'rejected';
            $row = DB::table('sales_panel_requests')
                ->where('id', $requestId)->where('user_id', $userId)->where('status', $expected)
                ->first(['id', 'status']);
            if ($row === null) {
                throw new NotificationUnavailable('invalid_panel');
            }
            if ($expected === 'approved') {
                $actor = $this->actors->handle($chat);
                if ($actor === null || $actor->userId !== $userId
                    || ! in_array('reseller', $actor->roles, true)) {
                    throw new NotificationUnavailable('role_revoked');
                }
                $keyboard = json_encode(app(ReplyMenuRenderer::class)->salesKeyboard($actor), JSON_THROW_ON_ERROR);
            } else {
                $keyboard = json_encode(['inline_keyboard' => [[
                    ['text' => '👤 حساب کاربری', 'callback_data' => 'sales:account'],
                ]]], JSON_THROW_ON_ERROR);
            }

            $message = $expected === 'approved'
                ? "<b>✅ پنل فروش شما فعال شد</b>\n\nدرخواست #{$requestId} تأیید شد."
                    ."\nاکنون می‌توانید پلن‌ها را با قیمت ویژه پنل فروش تهیه کنید."
                    ."\nاز منوی پایین برای مدیریت سرویس‌ها و مشتریان استفاده کنید."
                : '<b>❌ درخواست پنل فروش تأیید نشد</b>'
                    ."\n\nدرخواست #{$requestId}"
                    ."\nحساب فعلی شما بدون تغییر باقی مانده است."
                    ."\nبرای راهنمایی بیشتر با پشتیبانی گفتگو کنید.";
            $this->text($bot, $chat, $message, $keyboard, 'HTML');

            return null;
        }

        if ($delivery->event_type === 'WalletTopupSubmitted') {
            $topupId = (int) $delivery->topup_id;
            if ($bot !== 'admin' || $topupId < 1) {
                throw new NotificationUnavailable('invalid_recipient');
            }

            $actor = $this->actors->handle($chat);
            if ($actor === null || $actor->userId !== $userId || ! $actor->allows('topups.review')) {
                throw new NotificationUnavailable('not_authorized');
            }

            // Fresh reviewer authorization and submitted status are checked again
            // by the existing protected finance-photo read Action.
            try {
                $row = app(BrowsePhotoTopups::class)->photo($userId, $topupId);
            } catch (Throwable) {
                throw new NotificationUnavailable('already_reviewed');
            }

            // First deliver an explicit, independently acknowledged text alert.
            // Cross-bot photo transfer must not determine whether a manager
            // receives the submission notice at all. The finance queue remains
            // the authoritative place for reviewing the receipt.
            $keyboard = json_encode(['inline_keyboard' => [
                [['text' => '🧾 مشاهده رسید #'.$topupId, 'callback_data' => 'finance:topup:photo:'.$topupId]],
                [['text' => '📋 صف رسیدهای شارژ', 'callback_data' => 'finance:topups:1']],
            ]], JSON_THROW_ON_ERROR);
            $this->text(
                $bot, $chat,
                "🔔 <b>رسید جدید شارژ کیف پول #{$topupId}</b>"
                    ."\nکاربر #{$row['user_id']}"
                    ."\nمبلغ: <b>".TelegramUi::toman($row['amount_rials']).' تومان</b>'
                    ."\n\n🕒 در انتظار بررسی واریز توسط مدیر.",
                $keyboard, 'HTML',
            );

            // Photo is a convenience copy; successful notification delivery
            // does not depend on getFile/download/reupload across bot tokens.
            $caption = "🧾 درخواست شارژ کیف پول #{$topupId}"
                ."\nکاربر #{$row['user_id']}"
                ."\nمبلغ: ".TelegramUi::toman($row['amount_rials']).' تومان'
                ."\n\n⚠️ فقط پس از مشاهده واریز واقعی در بانک تأیید کنید.";
            try {
                $this->showWalletTopupPhotoToRoot($topupId, $userId, $chat, $caption, true);
            } catch (Throwable) {
                // No duplicate alert or failed financial state: the text
                // reached Telegram and the photo is available in Admin finance.
            }

            return null;
        }

        if (in_array($delivery->event_type, ['WalletTopupApproved', 'WalletTopupRejected'], true)) {
            $topupId = (int) $delivery->topup_id;
            if ($bot !== 'sales' || $topupId < 1) {
                throw new NotificationUnavailable('invalid_recipient');
            }

            $topup = DB::table('billing_topups as t')
                ->join('billing_wallets as w', 'w.id', '=', 't.wallet_id')
                ->where('t.id', $topupId)->where('w.user_id', $userId)
                ->first(['t.id', 't.status', 't.amount_rials']);
            $expected = $delivery->event_type === 'WalletTopupApproved' ? 'approved' : 'rejected';
            if ($topup === null || $topup->status !== $expected) {
                throw new NotificationUnavailable('invalid_topup');
            }

            $amount = TelegramUi::toman((int) $topup->amount_rials);
            $message = $expected === 'approved'
                ? "<b>✅ اعتبار شما افزایش یافت</b>\n\nدرخواست #{$topupId}"
                    ."\nمبلغ افزوده‌شده: <b>{$amount} تومان</b>"
                : "<b>❌ درخواست شارژ تأیید نشد</b>\n\nدرخواست #{$topupId}"
                    ."\nمبلغ درخواست: <b>{$amount} تومان</b>"
                    ."\n\nبرای پیگیری با پشتیبانی تماس بگیرید.";
            try {
                $balance = app(ViewWallet::class)->handle($userId)->balanceRials;
            } catch (Throwable) {
                throw new NotificationUnavailable('inactive_wallet');
            }
            $message .= "\nاعتبار فعلی: <b>".TelegramUi::toman($balance).' تومان</b>';

            $buttons = [];
            // Noncritical guidance: a broken/missing configuration must never
            // prevent the financial result notification from being delivered.
            if ($expected === 'approved') {
                try {
                    if (app(SalesPanelRequests::class)->canRequestWithCurrentBalance($userId)) {
                        $message .= "\n\n🧩 شرایط ثبت درخواست پنل فروش را دارید.";
                        $buttons[] = [[
                            'text' => '🧩 ثبت درخواست پنل فروش',
                            'callback_data' => 'sales:panel:request',
                            'style' => ButtonStyle::SUCCESS->value,
                        ]];
                    }
                } catch (Throwable) {
                    // Preserve existing wallet notice; the request route rechecks all gates.
                }
            }
            $buttons[] = [['text' => '💰 اعتبار من', 'callback_data' => 'sales:wallet']];
            $keyboard = json_encode(['inline_keyboard' => $buttons], JSON_THROW_ON_ERROR);
            $this->text($bot, $chat, $message, $keyboard, 'HTML');

            return null;
        }

        if ($delivery->event_type === 'WalletPurchaseSettled') {
            $orderId = (int) $delivery->order_id;
            if ($bot !== 'sales' || $orderId < 1) {
                throw new NotificationUnavailable('invalid_recipient');
            }

            $order = DB::table('sales_orders as o')
                ->join('sales_order_settlements as s', 's.sales_order_id', '=', 'o.id')
                ->where('o.id', $orderId)->where('o.buyer_user_id', $userId)
                ->whereIn('o.status', ['paid', 'fulfilled'])
                ->where('s.method', 'customer_wallet')
                ->first(['o.total_price_rials', 's.amount_rials', 's.billing_journal_id']);
            if ($order === null || (int) $order->total_price_rials !== (int) $order->amount_rials
                || ! app(VerifyWalletOrderDebit::class)->handle(
                    $userId, $orderId, (int) $order->billing_journal_id, (int) $order->total_price_rials,
                )) {
                throw new NotificationUnavailable('invalid_settlement');
            }

            try {
                $balance = app(ViewWallet::class)->handle($userId)->balanceRials;
            } catch (Throwable) {
                throw new NotificationUnavailable('inactive_wallet');
            }

            $amount = TelegramUi::toman((int) $order->amount_rials);
            $message = '<b>✅ پرداخت از اعتبار موفق بود</b>'
                ."\n\nسفارش #{$orderId}"
                ."\nمبلغ کسرشده: <b>{$amount} تومان</b>"
                ."\nاعتبار فعلی: <b>".TelegramUi::toman($balance).' تومان</b>'
                ."\n\nوضعیت فعال‌سازی سرویس را در سفارش‌های خود ببینید.";
            $keyboard = json_encode(['inline_keyboard' => [[
                ['text' => '📋 مشاهده سفارش', 'callback_data' => 'sales:checkout:view:'.$orderId],
            ]]], JSON_THROW_ON_ERROR);
            $this->text($bot, $chat, $message, $keyboard, 'HTML');

            return null;
        }

        if ($delivery->event_type === 'FulfillmentPlanBlocked') {
            $actor = $this->actors->handle($chat);
            if ($bot !== 'admin' || $actor === null || $actor->userId !== $userId || ! $actor->canManageRoles()) {
                throw new NotificationUnavailable('not_authorized');
            }
            $orderId = (int) $delivery->order_id;
            $blocked = DB::table('sales_orders as orders')
                ->join('sales_fulfillment_outbox as intent', 'intent.sales_order_id', '=', 'orders.id')
                ->where('orders.id', $orderId)->where('orders.status', 'paid')
                ->where('intent.state', 'needs_review')->exists();
            if (! $blocked) {
                throw new NotificationUnavailable('already_resolved');
            }
            $keyboard = json_encode(['inline_keyboard' => [[
                ['text' => '📋 بررسی سفارش', 'callback_data' => 'full:view:'.$orderId, 'style' => 'primary'],
            ]]], JSON_THROW_ON_ERROR);
            $this->text($bot, $chat,
                '<b>⚠️ سفارش پرداخت‌شده نیازمند بررسی است</b>'
                ."\n\nسفارش #{$orderId}"
                ."\nمشخصات پلن یا سرویس مرتبط تغییر کرده است."
                ."\nفعال‌سازی پیش از ساخت اشتراک متوقف شد؛ پرداخت محفوظ است.",
                $keyboard, 'HTML',
            );

            return null;
        }

        if ($delivery->event_type === AdminPendingReceiptFollowup::EVENT) {
            $orderId = (int) $delivery->order_id;
            if ($bot !== 'sales' || ! app(AdminPendingReceiptFollowup::class)->canDeliver($delivery)) {
                throw new NotificationUnavailable('obsolete_receipt_followup');
            }

            $keyboard = json_encode(['inline_keyboard' => [
                [['text' => '📷 ارسال رسید پرداخت', 'callback_data' => 'sales:payment:receipt:'.$orderId, 'style' => ButtonStyle::SUCCESS->value]],
                [['text' => '📋 مشاهده سفارش', 'callback_data' => 'sales:checkout:view:'.$orderId]],
            ]], JSON_THROW_ON_ERROR);
            try {
                $this->text($bot, $chat,
                    "<b>🧾 یادآوری پرداخت سفارش #{$orderId}</b>"
                    ."\n\nسلام! 👋"
                    ."\n\nسفارش شما در دناگیت هنوز در انتظار ثبت رسید پرداخت است."
                    ."\n\nاگر مبلغ سفارش را واریز کرده‌اید، لطفاً از دکمه زیر تصویر رسید خود را ارسال کنید"
                    .' تا پرداختتان بررسی و مراحل فعال‌سازی سرویس انجام شود.'
                    ."\n\nاگر هنوز پرداخت نکرده‌اید، نیازی به اقدامی نیست. 💚",
                    $keyboard, 'HTML', false,
                );
            } catch (NotificationUnavailable $exception) {
                throw $exception;
            } catch (Throwable) {
                // One-shot customer outreach: after an ambiguous HTTP outcome,
                // never retry and risk delivering duplicate messages.
                throw new NotificationUnavailable('delivery_uncertain');
            }

            return null;
        }

        if ($delivery->event_type === 'ReceiptReviewReminder') {
            if ($bot !== 'admin') {
                throw new NotificationUnavailable('invalid_recipient');
            }
            $actor = $this->actors->handle($chat);
            $user = User::query()->with('telegramAccount')->find($userId);
            if ($actor === null || $actor->userId !== $userId || $user === null) {
                throw new NotificationUnavailable('not_authorized');
            }

            $capabilities = app(AdminCapabilityAccess::class);
            $purchaseAllowed = $capabilities->allowed($user, 'purchases.review');
            $topupAllowed = $capabilities->allowed($user, 'topups.review');
            if (! $purchaseAllowed && ! $topupAllowed) {
                throw new NotificationUnavailable('not_authorized');
            }

            // Recipient-specific counts and routes: do not leak another
            // payment category, including after an in-flight role revocation.
            $pending = app(PendingReceiptSummary::class)->overdue($purchaseAllowed, $topupAllowed);
            if ($pending === null) {
                throw new NotificationUnavailable('already_reviewed');
            }
            $rows = [];
            $lines = ['<b>🔔 یادآوری بررسی رسیدها</b>', ''];
            if ($purchaseAllowed) {
                $lines[] = '🧾 رسید خرید: <b>'.$pending['purchases'].'</b>';
                $rows[] = [['text' => '🧾 رسیدهای خرید', 'callback_data' => 'bank:list']];
            }
            if ($topupAllowed) {
                $lines[] = '💰 رسید شارژ کیف پول: <b>'.$pending['topups'].'</b>';
                $rows[] = [['text' => '💰 رسیدهای شارژ', 'callback_data' => 'finance:topups:1']];
            }
            $lines[] = '';
            $lines[] = 'حداقل یک رسید بیش از ۱۵ دقیقه منتظر بررسی است.';
            $keyboard = json_encode(['inline_keyboard' => $rows], JSON_THROW_ON_ERROR);
            $this->text($bot, $chat, implode("\n", $lines), $keyboard, 'HTML');

            return null;
        }

        if ($delivery->event_type === 'ReceiptSubmitted') {
            $actor = $this->actors->handle($chat);

            if ($actor === null || $actor->userId !== $userId || ! $actor->allows('purchases.review')) {
                throw new NotificationUnavailable('not_authorized');
            }

            $claimId = (int) $delivery->claim_id;
            $orderId = (int) $delivery->order_id;
            if (DB::table('sales_bank_payment_claims')->where('id', $claimId)
                ->where('status', 'submitted')->doesntExist()) {
                throw new NotificationUnavailable('already_reviewed');
            }

            $row = $this->payments->detail($userId, $claimId);

            $caption = TelegramUi::purchaseReceiptCaption($row, new: true,
                username: app(TelegramUserContactLink::class)->username($row->buyerUserId, $row->buyerTelegramId));
            $buttons = json_encode([
                'inline_keyboard' => [[
                    ['text' => '🔎 بررسی واریز', 'callback_data' => 'bank:decide:'.$claimId.':a'],
                    ['text' => '❌ رد رسید', 'callback_data' => 'bank:decide:'.$claimId.':r'],
                ]],
            ], JSON_THROW_ON_ERROR);

            try {
                $this->photo($bot, $chat, $row->photoFileId, (string) $row->sourceBotKey, $caption, $buttons);

                return null;
            } catch (NotificationUnavailable $e) {
                if ($e->category === 'blocked' || $e->category === 'invalid_bot') {
                    throw $e;
                }
                // Photo missing/unavailable: keep the durable review queue as source of truth.
            } catch (Throwable $e) {
                // Telegram 429 applies to the entire destination bot. Sending a
                // fallback text immediately would double traffic while throttled.
                if ($e instanceof RuntimeException && $e->getCode() === 429) {
                    throw $e;
                }

                // Never log file IDs, tokens, binary data or external exception messages.
            }

            $this->text($bot, $chat, $caption."\n\nتصویر فعلاً قابل ارسال نیست؛ برای بررسی از /payments استفاده کنید.");

            return null;
        }

        if ($delivery->event_type === 'PaymentReviewed') {
            $claim = DB::table('sales_bank_payment_claims')
                ->where('id', (int) $delivery->claim_id)
                ->where('buyer_user_id', $userId)->first();

            if ($claim === null || ! in_array($claim->status, ['approved', 'rejected'], true)) {
                throw new NotificationUnavailable('invalid_claim');
            }

            $order = (int) $delivery->order_id;
            // Suppress only after the completed activation message really
            // reached Telegram. If final delivery failed, retain payment notice.
            $alreadyActive = $claim->status === 'approved' && DB::table('sales_orders')
                ->where('id', $order)->where('buyer_user_id', $userId)
                ->where('status', 'fulfilled')->exists();
            if ($alreadyActive && DB::table('telegram_notification_deliveries')
                ->where('event_type', 'SubscriptionActivated')
                ->where('recipient_user_id', $userId)->where('order_id', $order)
                ->where('bot_key', 'sales')->where('state', 'sent')->exists()) {
                throw new NotificationUnavailable('superseded_by_activation');
            }
            $autoReady = config('sales.auto_fulfillment_enabled', false) === true
                && config('services.remnawave.writes_enabled') === true
                && config('services.remnawave.squad_bindings_live_verified') === true;
            $text = $claim->status === 'approved'
                ? ($alreadyActive
                    ? "✅ پرداخت سفارش #{$order} تأیید شد؛ سرویس شما فعال است. اطلاعات اتصال را از «سرویس‌های من» دریافت کنید."
                    : ($autoReady
                        ? "✅ پرداخت سفارش #{$order} تأیید شد؛ اشتراک در حال آماده‌سازی است."
                        : "✅ پرداخت سفارش #{$order} تأیید شد. درخواست فعال‌سازی ثبت شد؛ سرویس هنوز ساخته نشده است."))
                : "❌ رسید سفارش #{$order} رد شد. در صورت نیاز می‌توانید رسید جدید بفرستید.";

            // A buyer's payment result is not an Admin reviewer notification.
            $this->text($bot, $chat, $text, notification: false);

            return null;
        }

        if (in_array($delivery->event_type, ['SubscriptionExpiry24h', 'SubscriptionExpiry1h', 'SubscriptionLowTraffic'], true)) {
            if ($bot !== 'sales' || (int) $delivery->order_id < 1) {
                throw new NotificationUnavailable('invalid_recipient');
            }

            $message = app(SubscriptionAlertMonitor::class)->messageFor($delivery);
            if ($message === null) {
                throw new NotificationUnavailable('stale_subscription');
            }

            // Always open the existing authenticated Sales service detail.
            // No credential or remote identifier is placed in callback data.
            $orderId = (int) $delivery->order_id;
            $keyboard = json_encode(['inline_keyboard' => [[
                ['text' => '🔎 بررسی سرویس', 'callback_data' => 'sales:subs:view:'.$orderId.':0', 'style' => 'primary'],
            ]]], JSON_THROW_ON_ERROR);
            $this->text($bot, $chat, $message, $keyboard, 'HTML');

            return null;
        }

        if ($delivery->event_type === 'SubscriptionRenewed') {
            $orderId = (int) $delivery->order_id;
            if ($bot !== 'sales' || $orderId < 1) {
                throw new NotificationUnavailable('invalid_recipient');
            }
            $source = DB::table('sales_renewal_orders as renewal')
                ->join('sales_orders as orders', 'orders.id', '=', 'renewal.sales_order_id')
                ->join('sales_fulfillment_outbox as outbox', 'outbox.sales_order_id', '=', 'orders.id')
                ->join('provisioning_order_links as link', 'link.sales_order_id', '=', 'renewal.source_order_id')
                ->join('provisioning_subscriptions as sub', 'sub.id', '=', 'link.provisioning_subscription_id')
                ->where('orders.id', $orderId)->where('orders.buyer_user_id', $userId)
                ->where('orders.status', 'fulfilled')->where('outbox.state', 'completed')
                ->whereColumn('sub.id', 'renewal.provisioning_subscription_id')
                ->where('sub.state', 'active')->value('renewal.source_order_id');
            if ($source === null) {
                throw new NotificationUnavailable('renewal_not_complete');
            }
            $keyboard = json_encode(['inline_keyboard' => [[
                ['text' => '🔎 بررسی سرویس', 'callback_data' => 'sales:subs:view:'.$source.':0',
                    'style' => 'primary'],
            ]]], JSON_THROW_ON_ERROR);
            $this->text($bot, $chat,
                "<b>✅ اشتراک شما تمدید شد</b>\n\nسفارش تمدید #{$orderId}\nاعتبار و حجم سرویس قبلی شما به‌روزرسانی شد.",
                $keyboard, 'HTML');

            return null;
        }

        if (in_array($delivery->event_type, ['SubscriptionActivated', AdminSubscriptionLinkResend::EVENT], true)) {
            $isResend = $delivery->event_type === AdminSubscriptionLinkResend::EVENT;
            $orderId = (int) $delivery->order_id;
            if ($bot !== 'sales' || $orderId < 1) {
                throw new NotificationUnavailable('invalid_recipient');
            }

            if ($isResend) {
                if (! app(AdminSubscriptionLinkResend::class)->canDeliver($delivery)) {
                    throw new NotificationUnavailable('obsolete_subscription_link_resend');
                }
            } else {
                $complete = DB::table('sales_orders as orders')
                    ->join('sales_fulfillment_outbox as outbox', 'outbox.sales_order_id', '=', 'orders.id')
                    ->join('provisioning_order_links as links', 'links.sales_order_id', '=', 'orders.id')
                    ->join('provisioning_subscriptions as service', 'service.id', '=', 'links.provisioning_subscription_id')
                    ->where('orders.id', $orderId)->where('orders.buyer_user_id', $userId)
                    ->where('orders.status', 'fulfilled')->where('outbox.state', 'completed')
                    ->where('service.state', 'active')->exists();

                if (! $complete) {
                    throw new NotificationUnavailable('not_active');
                }
            }

            // Reuse the existing authenticated owner+provider GET Action.
            // Credential data is sent only to the started private Sales chat:
            // never store it in the outbox, logs or callback data.
            $url = null;
            try {
                $candidate = app(GetSubscriptionLink::class)
                    ->handle(SubscriptionViewer::telegram($chat), $orderId)->subscriptionUrl;
                if (strlen($candidate) <= 2048 && filter_var($candidate, FILTER_VALIDATE_URL)
                    && parse_url($candidate, PHP_URL_SCHEME) === 'https'
                    && preg_match('/[\x00-\x20\x7F]/', $candidate) !== 1) {
                    $url = $candidate;
                }
            } catch (Throwable) {
                // The existing customer QR callback remains available as a safe fallback.
            }

            $canCopy = $url !== null && mb_strlen($url) <= 256;
            $rows = [];
            if ($canCopy) {
                $rows[] = [[
                    'text' => '📋 کپی لینک اتصال',
                    'copy_text' => ['text' => $url],
                    'style' => ButtonStyle::SUCCESS->value,
                ]];
            }
            if (app(SubscriptionPageLink::class)->configured()) {
                $rows[] = [[
                    'text' => '🌐 صفحه اشتراک',
                    'callback_data' => 'sales:subs:page:'.$orderId.':0',
                ]];
            }
            $rows[] = [[
                'text' => '📚 راهنمای اتصال',
                'callback_data' => 'sales:help:apps',
            ]];

            if ($isResend) {
                $message = $url === null
                    ? "<b>⚠️ لینک اتصال فعلاً در دسترس نیست</b>\n\nبرای اشتراک سفارش #{$orderId} لینک مستقیم دریافت نشد. برای تلاش مجدد، دکمه «نمایش QR کد» را انتخاب کنید."
                    : "<b>🔗 لینک اتصال اشتراک شما</b>\n\nاطلاعات اتصال سفارش #{$orderId} مجدداً ارسال شده است.";
            } else {
                $message = "<b>✅ سرویس شما فعال شد! 🎉</b>\n\nپرداخت سفارش #{$orderId} تأیید شد و سرویس شما آماده استفاده است.";
            }
            if ($url !== null) {
                $message .= "\n\n🔗 <b>لینک اتصال اختصاصی</b>\n".TelegramUi::code($url)
                    .($canCopy ? '' : "\nلینک برای دکمه کپی تلگرام بیش از حد طولانی است.");
            } elseif (! $isResend) {
                $message .= "\n\nبرای دریافت لینک اتصال یا مشاهده راهنمای نصب از دکمه‌های زیر استفاده کنید.";
            }

            // Telegram's media-caption limit is 1,024 UTF-16 units. Keep a
            // conservative ceiling; one shareable photo holds both QR and URL.
            // On local QR failures or oversized captions, preserve the
            // previous text/QR retrieval route without losing the full URL.
            if ($url !== null && mb_strlen($message) <= 800) {
                $keyboard = json_encode(['inline_keyboard' => $rows], JSON_THROW_ON_ERROR);
                if ($this->activationQrPhoto($chat, $url, $message, $keyboard)) {
                    return $isResend ? 'link_included' : null;
                }
            }

            // Fallback only before any Telegram photo attempt. Never issue a
            // second message after an uncertain photo-send result.
            $rows[] = [[
                'text' => '▦ نمایش QR کد',
                'callback_data' => 'sales:subs:link:'.$orderId.':0',
            ]];
            $keyboard = json_encode(['inline_keyboard' => $rows], JSON_THROW_ON_ERROR);
            $this->text($bot, $chat, $message, $keyboard, 'HTML', protectContent: $url === null);

            return $isResend ? ($url === null ? 'fallback' : 'link_included') : null;
        }

        throw new NotificationUnavailable('unsupported_event');
    }

    /** Returns true only when the photo was handed to Telegram for this bot. */
    public function showReceiptToRoot(int $claimId, int $rootId, int $chatId, string $caption): void
    {
        $actor = $this->actors->handle($chatId);

        if ($actor === null || $actor->userId !== $rootId || ! $actor->allows('purchases.view')) {
            throw new NotificationUnavailable('not_authorized');
        }

        $row = $this->payments->detail($rootId, $claimId);
        $keyboard = json_encode(['inline_keyboard' => $actor->allows('purchases.review')
            ? [[['text' => '🔎 بررسی واریز', 'callback_data' => 'bank:decide:'.$claimId.':a'],
                ['text' => '❌ رد رسید', 'callback_data' => 'bank:decide:'.$claimId.':r']]]
            : [[['text' => '🧾 صف رسیدها', 'callback_data' => 'bank:list']]]], JSON_THROW_ON_ERROR);

        // Operator-requested receipt views stay in the current chat, not the notification topic.
        $this->photo('admin', $chatId, $row->photoFileId, (string) $row->sourceBotKey, $caption, $keyboard, false);
    }

    /** Protected Admin-only photo; reuses the existing Sales→Admin Telegram bridge. */
    public function showWalletTopupPhotoToRoot(int $topupId, int $rootId, int $chatId, string $caption, bool $notification = false): void
    {
        $actor = $this->actors->handle($chatId);
        if ($actor === null || $actor->userId !== $rootId || ! $actor->allows('topups.view')) {
            throw new NotificationUnavailable('not_authorized');
        }

        $row = app(BrowsePhotoTopups::class)->photo($rootId, $topupId);
        $buttons = [];
        if ($actor->allows('topups.review')) {
            $buttons[] = [
                ['text' => '🔎 بررسی واریز', 'callback_data' => 'finance:topup:decision:'.$topupId.':a'],
                ['text' => '❌ رد رسید', 'callback_data' => 'finance:topup:decision:'.$topupId.':r'],
            ];
        }
        $buttons[] = [['text' => '◀️ صف شارژ', 'callback_data' => 'finance:topups:1']];
        $keyboard = json_encode(['inline_keyboard' => $buttons], JSON_THROW_ON_ERROR);

        $this->photo('admin', $chatId, $row['file_id'], 'sales', $caption, $keyboard, $notification);
    }

    /** End delivery also replaces the persistent keyboard, removing Trial immediately. */
    private function trialMenu(int $userId, int $chat, bool $ended = false): string
    {
        $actor = $this->actors->handle($chat);
        if ($actor === null || $actor->userId !== $userId) {
            throw new NotificationUnavailable('invalid_recipient');
        }
        $keyboard = app(ReplyMenuRenderer::class)->salesKeyboard($actor, ! $ended);
        if ($ended) {
            $keyboard->addRow(KeyboardButton::make(ReplyMenuLabels::CATALOG));
        }

        return json_encode($keyboard, JSON_THROW_ON_ERROR);
    }

    /** Send only to the current Radar group; never retry an ambiguous Rich response. */
    public function operationalAlert(int $chat, string $rich, string $plain, ?string $keyboard = null): void
    {
        if ($chat !== FilteringGroupDestination::chatId() || $chat >= 0) {
            throw new NotificationUnavailable('filtering_group_not_configured');
        }

        $fields = [
            'chat_id' => $chat,
            'rich_message' => ['html' => $rich, 'is_rtl' => true],
        ];
        if ($keyboard !== null) {
            $fields['reply_markup'] = json_decode($keyboard, true, flags: JSON_THROW_ON_ERROR);
        }

        $response = Http::timeout(10)->asJson()->post($this->api($this->token('admin'), 'sendRichMessage'), $fields);
        if (in_array($response->status(), [400, 404], true) && $response->json('ok') === false) {
            $this->text('admin', $chat, $plain, $keyboard, 'HTML', false, false);

            return;
        }

        $this->check($response, 'admin');
    }

    private function text(string $bot, int $chat, string $text, ?string $keyboard = null, ?string $parseMode = null, bool $notification = true, bool $protectContent = true, bool $filtering = false, bool $pilot = false, bool $campaign = false, bool $disableLinkPreview = false): void
    {
        $fields = ['chat_id' => $chat, 'text' => $text];
        if ($protectContent) {
            $fields['protect_content'] = 'true';
        }
        if ($disableLinkPreview) {
            $fields['link_preview_options'] = json_encode(['is_disabled' => true], JSON_THROW_ON_ERROR);
        }
        if ($notification && ($threadId = $this->adminNotificationThreadId($bot, $chat)) !== null) {
            $fields['message_thread_id'] = $threadId;
        }
        if ($parseMode !== null) {
            $fields['parse_mode'] = $parseMode;
        }
        if ($keyboard !== null) {
            $fields['reply_markup'] = $keyboard;
        }
        if ($campaign) {
            CampaignDelay::reserve();
        }
        $result = Http::timeout(10)->asForm()->post($this->api($this->token($bot), 'sendMessage'), $fields);

        if ($filtering) {
            // A well-formed 429 is an explicit rejection. A lost response or
            // server error is ambiguous and must not automatically replay.
            if ($result->status() === 429 && $result->json('ok') === false) {
                $delay = $result->json('parameters.retry_after');
                throw new FilteringNotificationRateLimited(is_int($delay) && $delay > 0 ? $delay : 60);
            }
            if ($result->status() === 403 && $result->json('ok') === false) {
                throw new NotificationUnavailable('source_unavailable');
            }
            if (in_array($result->status(), [400, 401, 404], true) && $result->json('ok') === false) {
                throw new NotificationUnavailable('filtering_group_rejected');
            }
            if (! $result->successful() || $result->json('ok') !== true) {
                throw new NotificationUnavailable('filtering_delivery_uncertain');
            }

            return;
        }

        if ($campaign && $result->status() === 429 && $result->json('ok') === false) {
            CampaignDelay::pause((int) $result->json('parameters.retry_after', 10));
        }
        if ($pilot && $result->status() !== 403 && (! $result->successful() || $result->json('ok') !== true)) {
            if ($result->clientError() && $result->json('ok') === false) {
                throw new NotificationUnavailable('telegram_'.$result->status());
            }

            throw new RuntimeException('Unexpected Telegram response.', $result->status());
        }

        // A group 403 must not mark an unrelated private Admin contact blocked.
        $this->check($result, $bot, $chat > 0 ? $chat : null);
    }

    /**
     * A single shareable Telegram photo carries the QR, escaped full URL and
     * copy button. Rendering happens locally; credentials are never persisted.
     * Local rendering failure (or explicitly opted-in definitive rejection) may
     * use the text fallback. A network error
     * after sendPhoto starts must propagate to the existing delivery state.
     */
    private function activationQrPhoto(int $chat, string $url, string $caption, string $keyboard, bool $allowRejectedFallback = false): bool
    {
        try {
            $png = app(SubscriptionQrPng::class)->render($url);
        } catch (Throwable) {
            return false;
        }

        $result = Http::timeout(12)
            ->attach('photo', $png, 'denagate-activation-qr.png', ['Content-Type' => 'image/png'])
            ->post($this->api($this->token('sales'), 'sendPhoto'), [
                'chat_id' => $chat,
                'caption' => $caption,
                'parse_mode' => 'HTML',
                'reply_markup' => $keyboard,
            ]);
        if ($allowRejectedFallback && in_array($result->status(), [400, 413], true) && $result->json('ok') === false) {
            return false;
        }
        $this->check($result, 'sales', $chat);

        return true;
    }

    private function photo(string $bot, int $chat, string $fileId, string $sourceBot, string $caption, string $keyboard, bool $notification = true): void
    {
        $token = $this->token($bot);
        $fields = [
            'chat_id' => $chat, 'caption' => $caption,
            'reply_markup' => $keyboard, 'protect_content' => 'true',
        ];
        if ($notification && ($threadId = $this->adminNotificationThreadId($bot, $chat)) !== null) {
            $fields['message_thread_id'] = $threadId;
        }

        if ($bot === $sourceBot) {
            $response = Http::timeout(12)->asForm()
                ->post($this->api($token, 'sendPhoto'), $fields + ['photo' => $fileId]);
            $this->check($response, $bot, $chat);

            return;
        }

        // Cross-bot file_id cannot be reused. Download only from Telegram's
        // fixed official host, with strictly constrained path and size.
        $sourceToken = $this->token($sourceBot);
        $file = Http::timeout(8)->asForm()
            ->post($this->api($sourceToken, 'getFile'), ['file_id' => $fileId]);
        $this->check($file, $sourceBot);
        $path = $file->json('result.file_path');
        $bytesCount = $file->json('result.file_size');

        if (! is_string($path) || preg_match('/\A[a-zA-Z0-9_\/.\\-]{1,255}\z/D', $path) !== 1
            || str_contains($path, '..') || str_starts_with($path, '/')
            || ! is_int($bytesCount) || $bytesCount < 1
            || $bytesCount > (int) config('telegram_notifications.max_photo_bytes')) {
            throw new NotificationUnavailable('invalid_media');
        }

        $image = Http::timeout(10)->withOptions(['allow_redirects' => false])
            ->get('https://api.telegram.org/file/bot'.$sourceToken.'/'.$path);

        if (! $image->successful()) {
            throw new RuntimeException('Telegram photo source unavailable.');
        }

        $data = $image->body();

        // Some otherwise valid JPEGs carry non-fatal libjpeg metadata warnings.
        // Do not let GD warnings leak data or bypass the MIME/size checks.
        $dimensions = @getimagesizefromstring($data);

        $mime = is_array($dimensions) ? $dimensions['mime'] : null;

        if (strlen($data) > (int) config('telegram_notifications.max_photo_bytes')
            || strlen($data) < 1 || ! in_array($mime, ['image/jpeg', 'image/png'], true)) {
            throw new NotificationUnavailable('invalid_media');
        }

        $filename = $mime === 'image/png' ? 'receipt.png' : 'receipt.jpg';
        $upload = Http::timeout(12)->attach('photo', $data, $filename, ['Content-Type' => $mime])
            ->post($this->api($token, 'sendPhoto'), $fields);
        $this->check($upload, $bot, $chat);
    }

    /** The existing per-event recipient RBAC remains authoritative. */
    private function adminNotificationThreadId(string $bot, int $chat): ?int
    {
        if ($bot !== 'admin' || config('telegram_notifications.admin_topic.enabled') !== true
            || ! Schema::hasColumn('telegram_bot_contacts', 'admin_notification_thread_id')) {
            return null;
        }

        $actor = $this->actors->handle($chat);
        if ($actor === null || ! AdminNotificationTopicUi::eligible($actor)) {
            return null;
        }

        $thread = DB::table('telegram_bot_contacts')
            ->where('bot_key', 'admin')->where('user_id', $actor->userId)
            ->where('chat_id', $chat)->where('delivery_status', 'reachable')
            ->value('admin_notification_thread_id');

        return is_numeric($thread) && (int) $thread > 1 ? (int) $thread : null;
    }

    private function check(Response $response, string $bot, ?int $chatId = null): void
    {
        if ($response->status() === 403) {
            if ($chatId !== null) {
                DB::table('telegram_bot_contacts')->where('bot_key', $bot)
                    ->where('chat_id', $chatId)
                    ->update(['delivery_status' => 'blocked', 'updated_at' => now()]);
            }

            throw new NotificationUnavailable($chatId === null ? 'source_unavailable' : 'blocked');
        }

        if ($response->status() === 429) {
            throw new RuntimeException('Telegram rate limited.', 429);
        }

        if (! $response->successful() || $response->json('ok') !== true) {
            throw new RuntimeException('Telegram transport unavailable.');
        }
    }

    private function token(string $bot): string
    {
        if ($bot === 'sales' && config('telegram.sales.enabled', false) !== true) {
            throw new NotificationUnavailable('sales_disabled');
        }

        $token = match ($bot) {
            'admin' => config('nutgram.token'),
            'sales' => config('telegram.sales.token'),
            default => null,
        };

        if (! is_string($token) || $token === ''
            || ($bot === 'sales' && $token === config('nutgram.token'))) {
            throw new NotificationUnavailable('missing_credentials');
        }

        return $token;
    }

    private function api(string $token, string $method): string
    {
        return 'https://api.telegram.org/bot'.$token.'/'.$method;
    }
}
