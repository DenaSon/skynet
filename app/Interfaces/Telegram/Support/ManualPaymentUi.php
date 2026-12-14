<?php

declare(strict_types=1);

namespace App\Interfaces\Telegram\Support;

use App\Interfaces\Telegram\Notifications\TelegramNotificationSender;
use App\Interfaces\Telegram\Processing\TelegramBotContext;
use App\Modules\Billing\Application\GeneratePaymentReference;
use App\Modules\Billing\Application\ReverseDirectBankReceipt;
use App\Modules\Identity\Application\ResolveTelegramActor;
use App\Modules\Identity\Application\SubscriptionViewer;
use App\Modules\Identity\Application\SuperAdminTrust;
use App\Modules\Identity\Application\TelegramActor;
use App\Modules\Provisioning\Application\SyncBankReceiptSubscription;
use App\Modules\Provisioning\Jobs\SyncBankReceiptSubscriptionJob;
use App\Modules\Sales\Application\ManageResellerServiceLabels;
use App\Modules\Sales\Application\ManualBankPayments;
use App\Modules\Sales\Application\OrderReader;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;
use SergiX44\Nutgram\Telegram\Properties\ButtonStyle;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use SergiX44\Nutgram\Telegram\Types\RichMessage\InputRichMessage;
use Throwable;

final readonly class ManualPaymentUi
{
    /** @var list<string> */
    private const BANK_AMOUNT_PRESETS_TOMAN = ['125000', '275000', '65000', '175000', '525000'];

    public function __construct(
        private PrivateTelegramUser $private,
        private ResolveTelegramActor $actors,
        private SuperAdminTrust $trust,
        private TelegramNotificationSender $sender,
        private ManualBankPayments $payments,
        private OrderReader $orders,
        private MenuRenderer $menus,
        private ManageResellerServiceLabels $customerLabels,
        private PaymentDecisionTokens $decisionTokens,
        private GeneratePaymentReference $references,
    ) {}

    public function start(Nutgram $bot, string $orderId): void
    {
        $this->payment($bot, $orderId, false);
    }

    /** A Sales-only explicit request; displaying bank instructions never arms photo intake. */
    public function requestReceipt(Nutgram $bot, string $orderId): void
    {
        if (TelegramBotContext::current()->key !== TelegramBotContext::SALES) {
            return;
        }

        $this->payment($bot, $orderId, true);
    }

    private function payment(Nutgram $bot, string $orderId, bool $receiptRequested): void
    {
        $actor = $this->actor($bot);

        if ($actor === null) {
            return;
        }

        if (config('sales.manual_bank_review_enabled', false) !== true) {
            $this->notice($bot, 'ارسال رسید در حال حاضر غیرفعال است.');

            return;
        }

        if (preg_match('/\A[1-9][0-9]{0,14}\z/D', $orderId) !== 1) {
            $this->notice($bot, 'شماره سفارش معتبر نیست.');

            return;
        }

        try {
            // Sales accepts only the managed-plan orders created in SB-03.
            // Legacy F09 orders remain reachable on the original bot only.
            $order = TelegramBotContext::current()->key === TelegramBotContext::SALES
                ? $this->orders->findPlan($actor->userId, (int) $orderId)
                : $this->orders->find($actor->userId, (int) $orderId);

            if ($order->status !== 'pending_payment') {
                throw ValidationException::withMessages(['order' => 'Not payable']);
            }
            if (DB::table('sales_renewal_orders')->where('sales_order_id', $order->id)->exists()
                && (config('sales.renewal_enabled', false) !== true
                    || config('sales.auto_fulfillment_enabled') !== true
                    || config('services.remnawave.writes_enabled') !== true
                    || config('services.remnawave.squad_bindings_live_verified') !== true)) {
                throw ValidationException::withMessages(['renewal' => 'Renewal is not ready.']);
            }
        } catch (AuthorizationException|ValidationException) {
            $this->notice($bot, 'سفارش قابل پرداخت نیست.');

            return;
        }

        $sales = TelegramBotContext::current()->key === TelegramBotContext::SALES;
        if ($sales) {
            $receipt = $this->payments->latestReceiptStatus(SubscriptionViewer::telegram((int) $this->private->id($bot)), $order->id);
            if ($receipt === 'submitted') {
                $this->notice($bot, 'رسید این سفارش قبلاً دریافت شده و در انتظار بررسی مدیر است.');

                return;
            }
            if ($receipt === 'approved') {
                $this->notice($bot, 'رسید این سفارش تأیید شده است. پرداخت مجدد انجام ندهید؛ وضعیت سفارش را از پشتیبانی پیگیری کنید.');

                return;
            }
            if (in_array('reseller', $actor->roles, true)) {
                Cache::forget(TelegramBotContext::current()->cacheKey('telegram:payphoto:'.$actor->userId));
                $this->notice($bot, 'پرداخت خرید سرویس از اعتبار شما انجام می‌شود. ارسال رسید فقط در بخش «افزایش اعتبار» در دسترس است.');

                return;
            }
            $card = $this->cardNumber();
            if ($card === null) {
                $this->notice($bot, 'اطلاعات پرداخت هنوز تنظیم نشده است. با پشتیبانی تماس بگیرید.');

                return;
            }
            try {
                $this->customerLabels->assertPendingDetails($actor->userId, $order->id);
            } catch (ValidationException $error) {
                if (isset($error->errors()['customer'])) {
                    app(SalesCheckoutUi::class)->viewOrder($bot, (string) $order->id);

                    return;
                }
                throw $error;
            }

            app(SalesCheckoutUi::class)->clearWalletDraft($actor->userId);
            // Retire only this buyer's temporary top-up/photo intake after all
            // payment checks pass. Persisted orders, top-ups and evidence remain.
            Cache::forget(TelegramBotContext::current()->cacheKey('telegram:wallet:topup:'.$actor->userId));
            Cache::forget(TelegramBotContext::current()->cacheKey('telegram:payphoto:'.$actor->userId));
            Cache::forget(TelegramBotContext::current()->cacheKey('telegram:payphoto:recent:'.$actor->userId));

            if ($receiptRequested) {
                Cache::put(TelegramBotContext::current()->cacheKey('telegram:payphoto:'.$actor->userId), $order->id, now()->addMinutes(10));
                Cache::put(TelegramBotContext::current()->cacheKey('telegram:payphoto:recent:'.$actor->userId), $order->id, now()->addHour());

                $this->renderPayment($bot,
                    "<b>📷 ارسال رسید پرداخت #{$order->id}</b>\n\nلطفاً عکس رسید واریز را در همین گفت‌وگو بفرستید.\n<blockquote>۱۰ دقیقه فرصت دارید. ثبت رسید به‌معنای تأیید واریز نیست.</blockquote>",
                    InlineKeyboardMarkup::make()
                        ->addRow(InlineKeyboardButton::make('◀️ بازگشت به پرداخت', callback_data: 'sales:payment:start:'.$order->id))
                        ->addRow(InlineKeyboardButton::make('🏠 خانه', callback_data: 'menu:home')),
                );

                return;
            }
        } else {
            // Preserve the original Admin/legacy receipt intake unchanged.
            Cache::put(TelegramBotContext::current()->cacheKey('telegram:payphoto:'.$actor->userId), $order->id, now()->addMinutes(10));
        }
        $instructions = trim((string) config('billing.payment_instructions', ''));
        $instructions = mb_substr($instructions, 0, 350);

        $sourceRenewal = DB::table('sales_renewal_orders')
            ->where('sales_order_id', $order->id)->value('source_order_id');
        $back = $sales ? ($sourceRenewal === null ? 'menu:plan-catalog' : 'sales:subs:view:'.$sourceRenewal.':0')
            : 'shop:order:view:'.$order->id;
        $keyboard = InlineKeyboardMarkup::make();
        if ($sales) {
            $amount = (string) intdiv($order->totalPriceRials + 9, 10);
            $keyboard->addRow(TelegramUi::copy($card, '📋 کپی شماره کارت'), TelegramUi::copy($amount, '📋 کپی مبلغ'));
            $keyboard->addRow(InlineKeyboardButton::make('📷 ارسال رسید پرداخت',
                callback_data: 'sales:payment:receipt:'.$order->id, style: ButtonStyle::SUCCESS));
            $keyboard->addRow(
                InlineKeyboardButton::make($sourceRenewal === null ? '◀️ پلن‌ها' : '◀️ سرویس اصلی', callback_data: $back),
                InlineKeyboardButton::make('🏠 خانه', callback_data: 'menu:home'),
            );
        } else {
            $keyboard->addRow(InlineKeyboardButton::make($sourceRenewal === null ? '◀️ پلن‌ها' : '◀️ سرویس اصلی', callback_data: $back))
                ->addRow(InlineKeyboardButton::make('🏠 خانه', callback_data: 'menu:home'));
        }

        if ($sales) {
            $details = '<b>💳 پرداخت سفارش #'.$order->id.'</b>'
                ."\n\n📦 پلن: <b>".TelegramUi::escape($order->productName).'</b>'
                ."\nحجم: ".($order->trafficGb === null ? 'نامحدود' : $order->trafficGb.' گیگابایت')
                ." · مدت: {$order->durationDays} روز"
                ."\n\nمبلغ دقیق: <b>".TelegramUi::tomanPersian($order->totalPriceRials).' تومان</b>'
                ."\nشماره کارت: ".TelegramUi::code($card)
                .($instructions === '' ? '' : "\n".TelegramUi::escape($instructions))
                ."\n\n<blockquote>پس از واریز، «ارسال رسید پرداخت» را انتخاب کنید. نتیجه بررسی را در همین بات دریافت می‌کنید.</blockquote>";
            $this->renderPayment($bot, $details, $keyboard);

            return;
        }

        $this->render($bot, "🧾 ثبت رسید سفارش #{$order->id}\n\nمبلغ دقیق: ".TelegramUi::toman($order->totalPriceRials)." تومان\n\n{$instructions}\n\nبعد از واریز، تصویر رسید را همین‌جا بفرستید تا پرداخت بررسی شود.\nبرای ارسال رسید ۱۰ دقیقه فرصت دارید.", $keyboard);
    }

    /** The configured card is real operator data, never a default/demo identity. */
    public function cardNumber(): ?string
    {
        $card = trim((string) config('billing.payment_card_number', ''));
        if ($card !== '') {
            $card = preg_replace('/[\\s-]+/u', '', $card);

            return is_string($card) && preg_match('/\\A[0-9]{16}\\z/D', $card) === 1 ? $card : null;
        }

        // Backward-compatible: extract only one unambiguous card from the
        // existing payment instructions. Never infer an account from arbitrary digits.
        $instructions = (string) config('billing.payment_instructions', '');
        preg_match_all('/(?<![0-9])(?:[0-9][ -]?){15}[0-9](?![0-9])/u', $instructions, $matches);
        if (count($matches[0]) !== 1) {
            return null;
        }
        $extracted = preg_replace('/[ -]/', '', $matches[0][0]);

        return is_string($extracted) && preg_match('/\\A[0-9]{16}\\z/D', $extracted) === 1 ? $extracted : null;
    }

    /** Do not treat unrelated text/documents as a receipt while awaiting a photo. */
    public function invalidInput(Nutgram $bot): bool
    {
        $actor = $this->actor($bot);
        if ($actor === null || TelegramBotContext::current()->key !== TelegramBotContext::SALES
            || config('sales.manual_bank_review_enabled', false) !== true) {
            return false;
        }
        $orderId = $this->cachedOrderId(Cache::get(TelegramBotContext::current()->cacheKey('telegram:payphoto:'.$actor->userId)));
        if ($orderId === null) {
            return false;
        }
        $this->notice($bot, 'لطفاً عکس رسید را بفرستید، یا از «خانه» خارج شوید. برای ادامه بعدی، «سوابق خرید» را باز کنید.');

        return true;
    }

    private function renderPayment(Nutgram $bot, string $text, InlineKeyboardMarkup $keyboard): void
    {
        if ($bot->isCallbackQuery()) {
            TelegramUi::answerCallback($bot);
            TelegramUi::editText($bot, $text, $keyboard, 'HTML');

            return;
        }
        $bot->sendMessage(text: $text, reply_markup: $keyboard, parse_mode: 'HTML');
    }

    public function photo(Nutgram $bot): void
    {
        $actor = $this->actor($bot);

        if ($actor === null || config('sales.manual_bank_review_enabled', false) !== true) {
            return;
        }

        $orderId = $this->cachedOrderId(Cache::get(TelegramBotContext::current()->cacheKey('telegram:payphoto:'.$actor->userId)));

        if ($orderId === null) {
            $recent = TelegramBotContext::current()->key === TelegramBotContext::SALES
                ? $this->cachedOrderId(Cache::get(TelegramBotContext::current()->cacheKey('telegram:payphoto:recent:'.$actor->userId)))
                : null;
            if ($recent !== null) {
                $receipt = $this->payments->latestReceiptStatus(
                    SubscriptionViewer::telegram((int) $this->private->id($bot)), $recent,
                );
                $this->notice($bot, $receipt === 'submitted'
                    ? 'رسید این سفارش قبلاً دریافت شده؛ منتظر بررسی مدیر باشید.'
                    : 'زمان دریافت رسید تمام شده است. از «سوابق خرید» ادامه پرداخت را باز کنید.');
            }

            return;
        }

        $photos = $bot->message()->photo ?? [];
        $photo = $photos === [] ? null : $photos[array_key_last($photos)];
        $messageId = $bot->message()?->message_id;

        if ($photo === null || is_int($messageId) === false) {
            $this->notice($bot, 'تصویر معتبر دریافت نشد. یک عکس معمولی بفرستید.');

            return;
        }

        try {
            $claimId = $this->payments->submit(
                SubscriptionViewer::telegram($this->private->id($bot)),
                $orderId,
                $photo->file_id,
                $photo->file_unique_id,
                $messageId,
                TelegramBotContext::current()->key,
            );
        } catch (ValidationException $e) {
            $errors = $e->errors();
            $reason = ($errors['customer'][0] ?? null) ?: ($errors['receipt'][0] ?? null);
            $message = match ($reason) {
                'This order already has a receipt pending review.' => 'رسید این سفارش قبلاً دریافت شده و در انتظار بررسی است.',
                'This receipt was already submitted.' => 'این تصویر قبلاً برای یک رسید ثبت شده است؛ تصویر جدید ارسال کنید.',
                'Complete customer name and mobile before payment.' => 'ابتدا نام و شماره موبایل مشتری را در صفحه سفارش تکمیل کنید؛ رسید ثبت نشد.',
                default => 'سفارش دیگر قابل پرداخت نیست یا تصویر معتبر نیست. وضعیت سفارش را در «سوابق خرید» بررسی کنید.',
            };
            $this->notice($bot, $message);

            return;
        } catch (AuthorizationException|UniqueConstraintViolationException) {
            $this->notice($bot, 'این سفارش قابل پرداخت نیست یا قبلاً رسید دریافت شده است. «سوابق خرید» را بررسی کنید.');

            return;
        }

        Cache::forget(TelegramBotContext::current()->cacheKey('telegram:payphoto:'.$actor->userId));
        $this->notice($bot, TelegramBotContext::current()->key === TelegramBotContext::SALES
            ? "✅ رسیدتان دریافت شد و برای بررسی ارسال شد.\nنتیجه را در همین بات دریافت می‌کنید.\nسفارش #{$orderId}"
            : "🕘 رسید سفارش #{$orderId} ثبت شد.\nشماره بررسی: #{$claimId}\n\nتنها پس از تطبیق واقعی گردش بانک و تأیید مدیر، سفارش تسویه می‌شود.");
        // Keep the already deployed best-effort alerts until the durable
        // notification worker is explicitly enabled in Production.
        if (config('telegram_notifications.enabled', false) !== true) {
            if (TelegramBotContext::current()->key === TelegramBotContext::ADMIN) {
                $this->alertRoots($bot, $claimId);
            } elseif (config('sales.one_click_bank_review_enabled', false) === true) {
                // Sales file IDs are token-specific: use the existing secure
                // bounded downloader and Admin-token reupload.
                foreach ($this->trust->allowedTelegramIds() as $id) {
                    $root = $this->actors->handle((int) $id);
                    if ($root === null || ! $root->canManageRoles()) {
                        continue;
                    }
                    try {
                        $this->sender->showReceiptToRoot(
                            $claimId, $root->userId, (int) $id,
                            $this->caption($this->payments->detail($root->userId, $claimId)),
                        );
                    } catch (Throwable) {
                        // The review queue remains authoritative.
                    }
                }
            }
        }
    }

    public function list(Nutgram $bot, string $page = '1'): void
    {
        $actor = $this->viewer($bot);
        if ($actor === null) {
            return;
        }

        $number = $this->parseId($page);
        if ($number === null || $number > 10000) {
            $this->notice($bot, 'صفحه معتبر نیست.');

            return;
        }
        Cache::forget($this->referenceKey($actor->userId));

        // Acknowledge before querying financial rows: Telegram expires callback
        // IDs after a short deadline even if the requested list still works.
        $acknowledged = $bot->isCallbackQuery();
        if ($acknowledged) {
            TelegramUi::answerCallback($bot);
        }

        try {
            $rows = $this->payments->pending($actor->userId, 9, ($number - 1) * 8);
        } catch (AuthorizationException) {
            if (! $acknowledged) {
                $this->menus->denyAccess($bot);
            }

            return;
        }

        $text = "🧾 رسیدهای در انتظار بررسی · صفحه {$number}\n";
        $keyboard = InlineKeyboardMarkup::make();

        foreach (array_slice($rows, 0, 8) as $row) {
            $text .= "\n#{$row->id} · سفارش #{$row->sales_order_id} · ".number_format(intdiv((int) $row->total_price_rials + 9, 10)).' تومان';
            $keyboard->addRow(InlineKeyboardButton::make(
                '🖼️ مشاهده رسید #'.$row->id,
                callback_data: 'bank:show:'.$row->id,
            ));
        }

        if ($rows === []) {
            $text .= "\n\nدرخواستی در انتظار نیست.";
        }

        $text .= "\n\n⚠️ عکس رسید، اثبات واریز نیست؛ گردش بانک را بررسی کنید.";
        $arrows = [];
        if ($number > 1) {
            $arrows[] = InlineKeyboardButton::make('◀️ قبلی', callback_data: 'bank:list:'.($number - 1));
        }
        if (count($rows) > 8) {
            $arrows[] = InlineKeyboardButton::make('بعدی ▶️', callback_data: 'bank:list:'.($number + 1));
        }
        if ($arrows !== []) {
            $keyboard->addRow(...$arrows);
        }
        if ($actor->canManageRoles()) {
            $keyboard->addRow(InlineKeyboardButton::make('رسیدهای خرید تحویل‌شده', callback_data: 'bank:history:1'));
            $keyboard->addRow(InlineKeyboardButton::make(
                '🕓 سفارش‌های بدون رسید', callback_data: 'receipt:followup:list:1',
            ));
        }
        $keyboard->addRow(InlineKeyboardButton::make('🔄 تازه‌سازی', callback_data: 'bank:list:'.$number))
            ->addRow(InlineKeyboardButton::make('◀️ مدیریت', callback_data: 'menu:admin'));
        $this->render($bot, $text, $keyboard, $acknowledged);
    }

    public function bankHistory(Nutgram $bot, string $page): void
    {
        $actor = $this->viewer($bot);
        $number = $this->parseId($page);
        if ($actor?->canManageRoles() !== true || $number === null || $number > 10000) {
            return;
        }
        Cache::forget('bank-reversal:'.$actor->userId);
        $rows = app(ReverseDirectBankReceipt::class)->receipts($actor->userId)
            ->orderByDesc('c.id')->offset(($number - 1) * 8)->limit(9)->get();
        $keyboard = InlineKeyboardMarkup::make();
        foreach ($rows->take(8) as $row) {
            $label = ($row->status === 'voided' ? '↩️ ' : '').'رسید #'.$row->receipt.' · سفارش #'.$row->order_id.' · '.TelegramUi::toman((int) $row->amount).' تومان';
            $keyboard->addRow(InlineKeyboardButton::make($label, callback_data: 'bank:inspect:'.$row->receipt));
        }
        if ($number > 1) {
            $keyboard->addRow(InlineKeyboardButton::make('قبلی', callback_data: 'bank:history:'.($number - 1)));
        }
        if ($rows->count() > 8) {
            $keyboard->addRow(InlineKeyboardButton::make('بعدی', callback_data: 'bank:history:'.($number + 1)));
        }
        $keyboard->addRow(InlineKeyboardButton::make('بازگشت', callback_data: 'bank:list'));
        $title = 'رسیدهای خرید تحویل‌شده';
        $body = $rows->isEmpty() ? 'رسیدی پیدا نشد.' : 'برای مشاهدهٔ جزئیات، رسید را انتخاب کنید.';
        $this->render($bot, $title."\n".$body, $keyboard, richHtml: '<h2>'.$title.'</h2><p>'.$body.'</p>');
    }

    public function inspectBankReceipt(Nutgram $bot, string $claim): void
    {
        $actor = $this->viewer($bot);
        if ($actor?->canManageRoles() !== true || $this->parseId($claim) === null) {
            return;
        }
        $row = app(ReverseDirectBankReceipt::class)->receipts($actor->userId)->where('c.id', (int) $claim)->first();
        if ($row === null) {
            $this->notice($bot, 'رسید در دسترس نیست.');

            return;
        }
        $title = 'رسید #'.$row->receipt.' · سفارش #'.$row->order_id;
        $body = 'کاربر #'.$row->buyer.' · سند #'.$row->journal.' · '.TelegramUi::toman((int) $row->amount).' تومان';
        $keyboard = InlineKeyboardMarkup::make();
        $restore = $row->status === 'voided';
        $token = bin2hex(random_bytes(16));
        $revision = app(ReverseDirectBankReceipt::class)->revision($actor->userId, (int) $row->order_id, (int) $row->journal);
        Cache::put('bank-reversal:'.$actor->userId, [
            'token' => $token, 'claim' => (int) $row->receipt, 'order' => (int) $row->order_id,
            'journal' => (int) $row->journal, 'amount' => (int) $row->amount,
            'revision' => $revision,
            'restore' => $restore,
        ], now()->addMinutes(3));
        if ($restore) {
            $notice = 'این رسید برگشت خورده است. فقط پس از احراز واریز واقعی همین مبلغ، بازگردانی را تأیید کنید. مبلغ به گزارش فروش و دریافت برمی‌گردد؛ سرویس فقط اگر با همین ابطال غیرفعال شده و هنوز واجد شرایط باشد، فعال می‌شود.';
            $keyboard->addRow(InlineKeyboardButton::make('واریز شده؛ تأیید بازگردانی رسید', callback_data: 'bank:restore:'.$token, style: ButtonStyle::SUCCESS));
        } else {
            $notice = 'فقط اگر گردش حساب بانکی را بررسی کرده‌اید و واریزی انجام نشده، برگشت را تأیید کنید. کل مبلغ از گزارش دریافت و فروش کسر می‌شود و سرویس خرید جدید، در صورت احراز شرایط، غیرفعال خواهد شد. تمدیدها نیازمند بررسی جداگانه هستند.';
            $keyboard->addRow(InlineKeyboardButton::make('واریز نشده؛ تأیید برگشت رسید', callback_data: 'bank:reverse:'.$token, style: ButtonStyle::DANGER));
        }
        if ($revision !== (int) $row->journal) {
            $summary = app(SyncBankReceiptSubscription::class)->summary($actor->userId, (int) $row->receipt, $revision);
            $notice .= "\n".self::bankServiceLabel($summary['state']);
            if ($summary['canSync']) {
                $keyboard->addRow(InlineKeyboardButton::make('هماهنگی وضعیت سرویس', callback_data: 'bank:sync:'.$token));
            }
            if ($summary['order'] > 0) {
                $keyboard->addRow(InlineKeyboardButton::make('بررسی وضعیت سرویس', callback_data: 'full:service:view:'.$summary['order']));
            }
        }
        $keyboard->addRow(InlineKeyboardButton::make('بازگشت به رسیدها', callback_data: 'bank:history:1'));
        $this->render($bot, $title."\n".$body."\n".$notice, $keyboard,
            richHtml: '<h2>'.$title.'</h2><p>'.$body.'</p><p>'.$notice.'</p>');
    }

    public function reverseBankReceipt(Nutgram $bot, string $token, bool $restore = false): void
    {
        $actor = $this->viewer($bot);
        if ($actor?->canManageRoles() !== true) {
            return;
        }
        $key = 'bank-reversal:'.$actor->userId;
        $draft = Cache::get($key);
        if (! is_array($draft) || ($draft['token'] ?? null) !== $token
            || ($draft['restore'] ?? null) !== $restore || ! is_int($draft['revision'] ?? null)) {
            $this->notice($bot, 'تأیید منقضی شده است. رسید را دوباره باز کنید.');

            return;
        }
        try {
            $action = app(ReverseDirectBankReceipt::class);
            $id = $restore
                ? $action->restore($actor->userId, $draft['claim'], $draft['order'], $draft['journal'], $draft['amount'], $draft['revision'])
                : $action->handle($actor->userId, $draft['claim'], $draft['order'], $draft['journal'], $draft['amount'], $draft['revision']);
        } catch (Throwable) {
            $this->notice($bot, 'ثبت اصلاحیه تأیید نشد. سوابق رسید و وضعیت تغییر قبلی سرویس را بررسی کنید.');

            return;
        }
        Cache::forget($key);
        $message = ($restore ? 'بازگردانی' : 'برگشت').' رسید #'.$draft['claim'].' ثبت شد. شماره سند اصلاحی: #'.$id;
        $this->bankServiceResult($bot, $actor->userId, $draft['claim'], $id, $message);
    }

    public function syncBankService(Nutgram $bot, string $token): void
    {
        $actor = $this->viewer($bot);
        if ($actor?->canManageRoles() !== true) {
            return;
        }
        $key = 'bank-reversal:'.$actor->userId;
        $draft = Cache::get($key);
        if (! is_array($draft) || ($draft['token'] ?? null) !== $token || ! is_int($draft['revision'] ?? null)) {
            $this->notice($bot, 'تأیید منقضی شده است. رسید را دوباره باز کنید.');

            return;
        }
        Cache::forget($key);
        $this->bankServiceResult($bot, $actor->userId, $draft['claim'], $draft['revision'], 'وضعیت مالی تغییر نکرد.');
    }

    private function bankServiceResult(Nutgram $bot, int $actor, int $receipt, int $revision, string $message): void
    {
        try {
            $summary = app(SyncBankReceiptSubscription::class)->summary($actor, $receipt, $revision);
            if ($summary['canSync']) {
                SyncBankReceiptSubscriptionJob::dispatch($actor, $receipt, $revision, $summary['order']);
                $message .= "\nدرخواست هماهنگی سرویس به صف ارسال شد؛ نتیجه را از جزئیات رسید بررسی کنید.";
            } else {
                $message .= "\n".self::bankServiceLabel($summary['state']);
            }
        } catch (Throwable) {
            $message .= "\nهماهنگی سرویس تأیید نشد؛ جزئیات رسید را بررسی کنید.";
        }
        $this->render($bot, $message, InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('جزئیات رسید', callback_data: 'bank:inspect:'.$receipt))
            ->addRow(InlineKeyboardButton::make('بازگشت به رسیدها', callback_data: 'bank:history:1')));
    }

    private static function bankServiceLabel(string $state): string
    {
        return match ($state) {
            'completed' => 'تغییر وضعیت سرویس با موفقیت ثبت شده است.',
            'changed' => 'پس از این اصلاحیه، وضعیت سرویس دوباره تغییر کرده است.',
            'review' => 'وضعیت سرویس نیازمند بررسی است؛ تغییر نامشخص تکرار نمی‌شود.',
            'not_recorded' => 'تغییر وضعیت سرویس هنوز ثبت نشده؛ در صورت نیاز هماهنگی را درخواست کنید.',
            'writes_off' => 'تغییر وضعیت سرویس در حال حاضر غیرفعال است.',
            default => 'تغییر خودکار سرویس مجاز نیست؛ در صورت نیاز جداگانه بررسی کنید.',
        };
    }

    public function show(Nutgram $bot, string $claim): void
    {
        $actor = $this->viewer($bot);
        if ($actor === null) {
            return;
        }

        $id = $this->parseId($claim);

        if ($id === null) {
            $this->notice($bot, 'شناسه رسید نامعتبر است.');

            return;
        }

        try {
            $row = $this->payments->detail($actor->userId, $id);
        } catch (AuthorizationException|ValidationException) {
            $this->notice($bot, 'رسید در صف بررسی موجود نیست.');

            return;
        }

        TelegramUi::answerCallback($bot);

        if ($row->sourceBotKey === TelegramBotContext::ADMIN) {
            $bot->sendPhoto(
                photo: $row->photoFileId,
                caption: $this->caption($row),
                reply_markup: $actor->allows('purchases.review') ? $this->reviewKeyboard($id)
                    : InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('◀️ رسیدها', callback_data: 'bank:list')),
                protect_content: true,
            );

            return;
        }

        try {
            $this->sender->showReceiptToRoot($id, $actor->userId, (int) $this->private->id($bot), $this->caption($row));
        } catch (Throwable) {
            $this->notice($bot, 'تصویر رسید فعلاً قابل نمایش نیست؛ درخواست در صف بررسی محفوظ است. بدون تطبیق گردش بانک آن را تأیید نکنید.');
        }
    }

    /** The approval button starts review; money changes only after a final reference-bound confirmation. */
    public function decide(Nutgram $bot, string $claim, string $choice): void
    {
        $actor = $this->reviewer($bot);
        if ($actor === null) {
            return;
        }
        $id = $this->parseId($claim);
        if ($id === null || ! in_array($choice, ['a', 'r'], true)) {
            $this->notice($bot, 'درخواست معتبر نیست. رسیدها را دوباره بررسی کنید.');

            return;
        }
        if (config('telegram_notifications.enabled', false) !== true
            || config('telegram.sales.enabled', false) !== true) {
            $this->notice($bot, 'ارسال نتیجه بررسی به مشتری هنوز آماده نیست. رسید در انتظار بررسی باقی مانده است.');

            return;
        }

        // Never commit a bank settlement into a paid-but-stuck order: the
        // one-decision path is enabled only when queued activation can start.
        if ($choice === 'a' && ! $this->automaticActivationReady()) {
            $this->notice($bot, 'تأیید پرداخت انجام نشد؛ فعال‌سازی خودکار هنوز آماده نیست. رسید در انتظار بررسی باقی مانده است.');

            return;
        }

        Cache::forget(TelegramBotContext::current()->cacheKey('admin:ops:draft:'.$actor->userId));
        Cache::forget($this->referenceKey($actor->userId));
        if ($choice === 'a') {
            try {
                $row = $this->payments->detail($actor->userId, $id);
            } catch (AuthorizationException|ValidationException) {
                $this->notice($bot, 'رسید دیگر در انتظار بررسی نیست.');

                return;
            }
            Cache::put($this->referenceKey($actor->userId), ['claim' => $row->id, 'stage' => 'amount'], now()->addMinutes(10));
            $hint = 'مبلغ واقعی واریزی را از گردش بانک به تومان از دکمه‌ها انتخاب کنید یا مبلغ دلخواه را دستی وارد کنید؛ نه مبلغ روی سفارش یا تصویر رسید.';
            $this->render($bot, $this->caption($row)."\n\n".$hint,
                $this->amountKeyboard(), false, $this->rich($row).'<p>'.TelegramUi::escape($hint).'</p>');

            return;
        }

        try {
            $result = $this->payments->review($actor->userId, $id, false);
        } catch (AuthorizationException|ValidationException|UniqueConstraintViolationException $error) {
            $this->notice($bot, $error instanceof ValidationException && isset($error->errors()['plan'])
                ? 'تأیید انجام نشد؛ مشخصات پلن تغییر کرده یا خرید آن متوقف شده است. رسید در انتظار بررسی محفوظ است؛ واریز مشتری را بررسی کنید.'
                : 'این رسید قبلاً بررسی شده یا دیگر معتبر نیست.');

            return;
        }
        $message = $result->approved
            ? "✅ پرداخت سفارش #{$result->orderId} تأیید شد.\nاشتراک در حال آماده‌سازی است."
            : "❌ رسید سفارش #{$result->orderId} رد شد.\nمشتری می‌تواند رسید جدیدی ارسال کند.";
        try {
            if (($bot->message()->photo ?? []) !== []) {
                TelegramUi::editCaption($bot, $message, InlineKeyboardMarkup::make());
            } else {
                TelegramUi::editText($bot, $message, InlineKeyboardMarkup::make());
            }
        } catch (Throwable) {
            // The committed settlement/rejection must not be undone by Telegram.
        }
    }

    /** Select one of the fixed bank-amount shortcuts for the active purchase review. */
    public function selectAmount(Nutgram $bot, string $amount): void
    {
        if (! in_array($amount, self::BANK_AMOUNT_PRESETS_TOMAN, true)) {
            TelegramUi::answerCallback($bot, 'مبلغ انتخابی معتبر نیست.');

            return;
        }

        $chat = $this->private->id($bot);
        if ($chat === null || TelegramBotContext::current()->key !== TelegramBotContext::ADMIN) {
            TelegramUi::answerCallback($bot);

            return;
        }

        $actor = $this->actors->handle($chat);
        $draft = $actor === null ? null : Cache::get($this->referenceKey($actor->userId));
        if (! is_array($draft) || ! is_int($draft['claim'] ?? null)
            || ($draft['stage'] ?? 'amount') !== 'amount') {
            TelegramUi::answerCallback($bot, 'مرحله ورود مبلغ منقضی شده است؛ رسید را دوباره از صف باز کنید.');

            return;
        }

        $this->text($bot, $amount);
    }

    /** Consume Admin-only reference input; this never settles an order. */
    public function text(Nutgram $bot, string $value): bool
    {
        $chat = $this->private->id($bot);
        if ($chat === null || TelegramBotContext::current()->key !== TelegramBotContext::ADMIN) {
            return false;
        }
        $actor = $this->actors->handle($chat);
        if ($actor === null) {
            return false;
        }
        $key = $this->referenceKey($actor->userId);
        $draft = Cache::get($key);
        if (! is_array($draft) || ! is_int($draft['claim'] ?? null)) {
            return false;
        }
        if ($this->reviewer($bot) === null) {
            return true;
        }
        if (! $this->automaticActivationReady()) {
            Cache::forget($key);
            $this->notice($bot, 'بررسی پرداخت فعلاً آماده نیست. رسید در صف محفوظ است.');

            return true;
        }
        try {
            $row = $this->payments->detail($actor->userId, $draft['claim']);
        } catch (AuthorizationException|ValidationException) {
            Cache::forget($key);
            $this->notice($bot, 'رسید دیگر در انتظار بررسی نیست.');

            return true;
        }

        if (($draft['stage'] ?? 'amount') === 'amount') {
            // Human-confirmed BANK amount, never read from the customer's photo.
            $digits = strtr(trim($value), [
                '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
                '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
                '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
                '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            ]);
            $digits = str_replace([',', '٬', ' '], '', $digits);
            if (preg_match('/\A[1-9][0-9]{0,11}\z/D', $digits) !== 1) {
                $hint = 'مبلغ مشاهده‌شده در بانک را به تومان و به‌صورت عدد مثبت وارد کنید یا از دکمه‌ها انتخاب کنید.';
                $this->render($bot, $hint, $this->amountKeyboard());

                return true;
            }
            $bankAmountRials = ((int) $digits) * 10;
            if ($bankAmountRials !== $row->amountRials) {
                $this->render($bot,
                    "⚠️ اختلاف مبلغ\nسفارش #{$row->orderId}: ".TelegramUi::toman($row->amountRials)
                    ." تومان\nواریزی اعلام‌شده: ".TelegramUi::toman($bankAmountRials)
                    ." تومان\n\nتأیید مسدود است. مبلغ بانک را دوباره بررسی کنید یا رسید را رد کنید.",
                    $this->amountKeyboard(), false,
                    $this->rich($row, $bankAmountRials).'<p>⛔ مبلغ‌ها مطابقت ندارند. پرداخت تأیید نشد.</p>');

                return true;
            }

            Cache::put($key, [
                'claim' => $row->id, 'stage' => 'reference',
                'verified_amount_rials' => $bankAmountRials,
            ], now()->addMinutes(10));
            $hint = 'شماره رسید را وارد کنید یا برای تولید خودکار شماره پیگیری، دکمه زیر را بزنید.';
            $this->render($bot, $this->caption($row)."\n\n".$hint,
                $this->referenceKeyboard(), false,
                $this->rich($row, $bankAmountRials).'<p>'.TelegramUi::escape($hint).'</p>');

            return true;
        }

        $bankAmountRials = $draft['verified_amount_rials'] ?? null;
        if (($draft['stage'] ?? null) !== 'reference' || ! is_int($bankAmountRials)
            || $bankAmountRials !== $row->amountRials) {
            Cache::forget($key);
            $this->notice($bot, 'برای بررسی دوباره، رسید را از صف باز کنید.');

            return true;
        }

        $reference = strtoupper(trim($value));
        if (preg_match('/\A[A-Z0-9_-]{6,64}\z/D', $reference) !== 1
            || str_starts_with($reference, 'MANUAL-CLAIM-')) {
            $this->notice($bot, 'شناسه بانکی معتبر (۶ تا ۶۴ نویسه انگلیسی یا عدد) وارد کنید.');

            return true;
        }

        $this->completeReference($bot, $actor, $reference);

        return true;
    }

    /** Generate a unique numeric reference for the active purchase review. */
    public function generateReference(Nutgram $bot): void
    {
        $actor = $this->reviewer($bot);
        if ($actor === null) {
            return;
        }
        if (! $this->automaticActivationReady()) {
            Cache::forget($this->referenceKey($actor->userId));
            $this->notice($bot, 'بررسی پرداخت فعلاً آماده نیست. رسید در صف محفوظ است.');

            return;
        }
        $this->completeReference($bot, $actor, null);
    }

    /** @param string|null $reference A manually entered value; null requests a generated numeric value. */
    private function completeReference(Nutgram $bot, TelegramActor $actor, ?string $reference): void
    {
        $key = $this->referenceKey($actor->userId);
        try {
            $prepared = Cache::lock($key.':reference-lock', 10)->block(2, function () use ($key, $actor, $reference): ?array {
                $draft = Cache::get($key);
                if (! is_array($draft) || ! is_int($draft['claim'] ?? null)
                    || ($draft['stage'] ?? null) !== 'reference' || ! is_int($draft['verified_amount_rials'] ?? null)) {
                    return null;
                }
                if (! $this->automaticActivationReady()) {
                    Cache::forget($key);

                    return null;
                }
                $row = $this->payments->detail($actor->userId, $draft['claim']);
                $amount = $draft['verified_amount_rials'];
                if ($amount !== $row->amountRials) {
                    Cache::forget($key);

                    return null;
                }
                $value = $reference ?? $this->references->handle();
                if (preg_match('/\A[A-Z0-9_-]{6,64}\z/D', $value) !== 1
                    || str_starts_with($value, 'MANUAL-CLAIM-')) {
                    return null;
                }
                $token = $this->decisionTokens->issue(
                    $actor->userId, $row->id, true, $value, null, $amount,
                );
                Cache::forget($key);

                return ['row' => $row, 'amount' => $amount, 'reference' => $value, 'token' => $token];
            });
        } catch (AuthorizationException|ValidationException) {
            Cache::forget($key);
            $this->notice($bot, 'رسید دیگر در صف بررسی نیست.');

            return;
        } catch (Throwable $exception) {
            report($exception);
            $this->notice($bot, 'شماره رسید تولید نشد؛ دوباره تلاش کنید.');

            return;
        }
        if (! is_array($prepared)) {
            $this->notice($bot, 'مرحله ورود شماره رسید منقضی شده یا شرایط بررسی پرداخت تغییر کرده است.');

            return;
        }
        $row = $prepared['row'];
        $amount = $prepared['amount'];
        $value = $prepared['reference'];
        $hint = 'آیا دریافت وجه و مبلغ را در گردش واقعی بانک بررسی کرده‌اید؟ شماره رسید برای ثبت و پیگیری این بررسی استفاده می‌شود.';
        $this->render($bot,
            "✅ تأیید نهایی پرداخت\n\n".$this->caption($row)
            ."\nمبلغ بررسی‌شده بانک: ".TelegramUi::toman($amount)
            ." تومان\nشماره رسید / شناسه پیگیری: {$value}\n\n".$hint,
            InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('✅ تأیید نهایی پرداخت', callback_data: 'bank:apply:'.$prepared['token']))
                ->addRow(InlineKeyboardButton::make('◀️ انصراف', callback_data: 'bank:list:1')),
            false, $this->rich($row, $amount, $value).'<p>'.TelegramUi::escape($hint).'</p>');
    }

    /** Single-use, root-bound final bank settlement. */
    public function apply(Nutgram $bot, string $token): void
    {
        $actor = $this->reviewer($bot);
        if ($actor === null) {
            return;
        }
        $data = $this->decisionTokens->consume($actor->userId, $token);
        if ($data === null || $data['approve'] !== true || ! is_string($data['reference'])
            || ! is_int($data['verified_amount_rials'] ?? null)) {
            $this->notice($bot, 'این تأیید منقضی، نامعتبر یا قبلاً استفاده شده است.');

            return;
        }
        if (! $this->automaticActivationReady()) {
            $this->notice($bot, 'فعال‌سازی خودکار آماده نیست؛ پرداخت تأیید نشد.');

            return;
        }
        try {
            $result = $this->payments->review(
                $actor->userId, $data['claim'], true, $data['reference'], $data['verified_amount_rials'],
            );
        } catch (AuthorizationException|ValidationException|UniqueConstraintViolationException|QueryException $error) {
            $this->notice($bot, $error instanceof ValidationException && isset($error->errors()['plan'])
                ? 'مشخصات پلن تغییر کرده است؛ رسید برای بررسی در صف باقی می‌ماند.'
                : 'تأیید انجام نشد؛ رسید تغییر کرده یا شناسه بانکی قبلاً ثبت شده است.');

            return;
        }

        $this->render($bot,
            "✅ پرداخت سفارش #{$result->orderId} تأیید شد.\nاشتراک در حال آماده‌سازی است.",
            $this->backKeyboard());
    }

    private function referenceKey(int $operatorId): string
    {
        return TelegramBotContext::current()->cacheKey('telegram:bankreview:reference:'.$operatorId);
    }

    private function alertRoots(Nutgram $bot, int $claimId): void
    {
        foreach ($this->trust->allowedTelegramIds() as $id) {
            $root = $this->actors->handle((int) $id);

            if ($root === null || $root->canManageRoles() === false) {
                continue;
            }

            try {
                $row = $this->payments->detail($root->userId, $claimId);
                $bot->sendPhoto(
                    photo: $row->photoFileId,
                    chat_id: (int) $id,
                    caption: $this->caption($row),
                    reply_markup: $this->reviewKeyboard($claimId),
                    protect_content: true,
                );
            } catch (Throwable) {
                // The claim is durable; roots can recover it from /payments.
            }
        }
    }

    private function caption(object $row): string
    {
        return TelegramUi::purchaseReceiptCaption($row, username: $this->username($row));
    }

    private function username(object $row): ?string
    {
        return app(TelegramUserContactLink::class)->username($row->buyerUserId, $row->buyerTelegramId);
    }

    private function rich(object $row, ?int $checkedAmountRials = null, ?string $reference = null): string
    {
        return TelegramUi::purchaseReceiptRich($row, $this->username($row), $checkedAmountRials, $reference);
    }

    private function reviewKeyboard(int $id): InlineKeyboardMarkup
    {
        return InlineKeyboardMarkup::make()->addRow(
            InlineKeyboardButton::make('🔎 بررسی واریز', callback_data: 'bank:decide:'.$id.':a'),
            InlineKeyboardButton::make('❌ رد رسید', callback_data: 'bank:decide:'.$id.':r'),
        );
    }

    /** A single-click approval cannot leave paid orders awaiting a manual CREATE. */
    private function automaticActivationReady(): bool
    {
        return config('sales.one_click_bank_review_enabled', false) === true
            && config('sales.auto_fulfillment_enabled', false) === true
            && config('services.remnawave.writes_enabled') === true
            && config('services.remnawave.squad_bindings_live_verified') === true
            && config('telegram_notifications.enabled', false) === true
            && config('telegram.sales.enabled', false) === true;
    }

    private function amountKeyboard(): InlineKeyboardMarkup
    {
        return InlineKeyboardMarkup::make()
            ->addRow(
                InlineKeyboardButton::make(TelegramUi::tomanPersian(1_250_000).' تومان', callback_data: 'bank:amount:125000'),
                InlineKeyboardButton::make(TelegramUi::tomanPersian(2_750_000).' تومان', callback_data: 'bank:amount:275000'),
            )
            ->addRow(
                InlineKeyboardButton::make(TelegramUi::tomanPersian(650_000).' تومان', callback_data: 'bank:amount:65000'),
                InlineKeyboardButton::make(TelegramUi::tomanPersian(1_750_000).' تومان', callback_data: 'bank:amount:175000'),
            )
            ->addRow(InlineKeyboardButton::make(
                TelegramUi::tomanPersian(5_250_000).' تومان', callback_data: 'bank:amount:525000',
            ))
            ->addRow(InlineKeyboardButton::make('◀️ رسیدهای در انتظار', callback_data: 'bank:list'));
    }

    private function referenceKeyboard(): InlineKeyboardMarkup
    {
        return InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('🎲 تولید شماره رسید', callback_data: 'bank:reference:generate'))
            ->addRow(InlineKeyboardButton::make('◀️ رسیدهای در انتظار', callback_data: 'bank:list'));
    }

    private function backKeyboard(): InlineKeyboardMarkup
    {
        return InlineKeyboardMarkup::make()->addRow(
            InlineKeyboardButton::make('◀️ رسیدهای در انتظار', callback_data: 'bank:list'),
        );
    }

    private function viewer(Nutgram $bot): ?TelegramActor
    {
        if (TelegramBotContext::current()->key !== TelegramBotContext::ADMIN) {
            return null;
        }
        $actor = $this->actor($bot);
        if ($actor !== null && ! $actor->allows('purchases.view')) {
            $this->menus->denyAccess($bot);

            return null;
        }

        return $actor;
    }

    private function reviewer(Nutgram $bot): ?TelegramActor
    {
        $actor = $this->viewer($bot);
        if ($actor !== null && ! $actor->allows('purchases.review')) {
            $this->menus->denyAccess($bot);

            return null;
        }

        return $actor;
    }

    private function actor(Nutgram $bot): ?TelegramActor
    {
        $id = $this->private->id($bot);

        if ($id === null) {
            return null;
        }

        $actor = $this->actors->handle($id);

        if ($actor === null) {
            $this->menus->denyAccess($bot);
        }

        return $actor;
    }

    /** Keep receipt drafts compatible with cache stores returning numeric strings. */
    private function cachedOrderId(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        if (! is_string($value) || preg_match('/\A[1-9][0-9]{0,14}\z/D', $value) !== 1) {
            return null;
        }

        return (int) $value;
    }

    private function parseId(string $id): ?int
    {
        return preg_match('/\A[1-9][0-9]{0,14}\z/D', $id) === 1 ? (int) $id : null;
    }

    private function notice(Nutgram $bot, string $text): void
    {
        $keyboard = TelegramBotContext::current()->key === TelegramBotContext::SALES
            ? InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('🧾 سوابق خرید', callback_data: 'sales:checkout:orders'))
                ->addRow(InlineKeyboardButton::make('🏠 خانه', callback_data: 'menu:home'))
            : $this->backKeyboard();
        $this->render($bot, $text, $keyboard);
    }

    private function render(Nutgram $bot, string $text, InlineKeyboardMarkup $keyboard, bool $callbackAcknowledged = false, ?string $richHtml = null): void
    {
        if ($richHtml !== null) {
            if ($bot->isCallbackQuery() && ! $callbackAcknowledged) {
                TelegramUi::answerCallback($bot);
            }
            try {
                TelegramUi::editRichText(
                    $bot, new InputRichMessage(html: $richHtml, is_rtl: true), $keyboard,
                );

                return;
            } catch (TelegramException) {
                // Preserve the authorized native receipt details and same buttons.
                $callbackAcknowledged = true;
            }
        }

        if ($bot->isCallbackQuery()) {
            if (! $callbackAcknowledged) {
                TelegramUi::answerCallback($bot);
            }

            if (($bot->message()->photo ?? []) !== []) {
                TelegramUi::editCaption($bot, $text, $keyboard);

                return;
            }

            TelegramUi::editText($bot, $text, $keyboard);

            return;
        }

        $bot->sendMessage(text: $text, reply_markup: $keyboard);
    }
}
