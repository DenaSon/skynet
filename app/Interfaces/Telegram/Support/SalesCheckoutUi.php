<?php

declare(strict_types=1);

namespace App\Interfaces\Telegram\Support;

use App\Interfaces\Telegram\Processing\TelegramBotContext;
use App\Modules\Billing\Application\ViewWallet;
use App\Modules\Identity\Application\ResolveSalesBuyer;
use App\Modules\Identity\Application\ResolveTelegramActor;
use App\Modules\Identity\Application\SubscriptionViewer;
use App\Modules\Provisioning\Application\CheckPlanSquadReadiness;
use App\Modules\Sales\Application\CalculatePlanQuote;
use App\Modules\Sales\Application\CreatePendingPlanOrder;
use App\Modules\Sales\Application\ListQuotedPresets;
use App\Modules\Sales\Application\ListResellerBuilders;
use App\Modules\Sales\Application\ManageResellerServiceLabels;
use App\Modules\Sales\Application\ManualBankPayments;
use App\Modules\Sales\Application\OrderDetails;
use App\Modules\Sales\Application\OrderReader;
use App\Modules\Sales\Application\SettleWalletOrder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;
use SergiX44\Nutgram\Telegram\Properties\ButtonStyle;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use SergiX44\Nutgram\Telegram\Types\RichMessage\InputRichMessage;

/** SB-03 Sales-only checkout. Never receives or verifies payment or calls Remnawave. */
final readonly class SalesCheckoutUi
{
    public function __construct(
        private PrivateTelegramUser $private,
        private ResolveTelegramActor $resolve,
        private CalculatePlanQuote $quotes,
        private ListQuotedPresets $presets,
        private ListResellerBuilders $builders,
        private CheckPlanSquadReadiness $squads,
        private PlanCheckoutTokens $tokens,
        private CreatePendingPlanOrder $create,
        private OrderReader $orders,
        private ManualBankPayments $payments,
        private ViewWallet $wallets,
        private SettleWalletOrder $walletPayments,
        private ManageResellerServiceLabels $customerLabels,
    ) {}

    /** The old preview callback is still accepted, but no extra confirmation is shown. */
    public function preview(Nutgram $bot, string $id, string $days, string $gb): void
    {
        $this->purchase($bot, $id, $days, $gb);
    }

    /** Home and catalog selections both go straight to the same payment view. */
    public function choosePreset(Nutgram $bot, string $id): void
    {
        $buyer = $this->buyer($bot);
        if ($buyer === null || ! $this->positive($id)) {
            $this->notice($bot, 'این پلن در دسترس نیست.');

            return;
        }

        try {
            $entry = $this->presets->find($buyer, (int) $id);
        } catch (AuthorizationException|ValidationException) {
            $this->notice($bot, 'این پلن تغییر کرده است؛ لطفاً دوباره انتخاب کنید.');

            return;
        }

        $quote = $entry->quote;
        $this->purchase($bot, (string) $quote->planId, (string) $quote->durationDays, (string) ($quote->trafficGb ?? 0));
    }

    /** One deliberate new-purchase intent per owned source order, replay-safe. */
    public function newPurchase(Nutgram $bot, string $sourceId): void
    {
        $buyer = $this->buyer($bot);
        if ($buyer === null || ! $this->positive($sourceId)) {
            $this->notice($bot, 'سفارش در دسترس نیست.');

            return;
        }
        try {
            $source = $this->orders->findPlan($buyer, (int) $sourceId);
        } catch (AuthorizationException|ValidationException) {
            $this->notice($bot, 'سفارش در دسترس نیست.');

            return;
        }
        if (DB::table('sales_renewal_orders')->where('sales_order_id', $source->id)->exists()) {
            $this->notice($bot, 'برای تمدید دوباره، از بخش سرویس‌های من اقدام کنید.');

            return;
        }
        $this->purchase($bot, (string) $source->planId, (string) $source->durationDays,
            (string) ($source->trafficGb ?? 0), sourceOrderId: $source->id);
    }

    private function purchase(Nutgram $bot, string $id, string $days, string $gb, ?int $sourceOrderId = null): void
    {
        $buyer = $this->buyer($bot);
        if ($buyer === null) {
            return;
        }
        if (! $this->positive($id) || ! $this->positive($days)
            || preg_match('/\\A(?:0|[1-9][0-9]{0,3})\\z/D', $gb) !== 1) {
            $this->notice($bot, 'مشخصات انتخاب معتبر نیست.');

            return;
        }

        // Reseller purchases use wallet settlement exclusively; receipts are
        // reserved for wallet top-ups, not new subscription purchases.
        if (app(ResolveSalesBuyer::class)->isReseller($buyer)
            && config('sales.wallet_settlement_enabled', false) !== true) {
            $this->notice($bot, 'پرداخت سرویس برای پنل فروش فعلاً در دسترس نیست.');

            return;
        }

        // Never create an unpaid order when no genuine payment destination exists.
        $bankAvailable = config('sales.manual_bank_review_enabled', false) === true
            && app(ManualPaymentUi::class)->cardNumber() !== null;
        if (! $bankAvailable && config('sales.wallet_settlement_enabled', false) !== true) {
            $this->notice($bot, 'پرداخت فعلاً در دسترس نیست.');

            return;
        }

        try {
            $quote = $this->quotes->handle($buyer, (int) $id, (int) $days, $gb === '0' ? null : (int) $gb);
            if ($quote->mode === 'preset') {
                $this->presets->find($buyer, $quote->planId);
            } else {
                $this->builders->find($buyer, $quote->planId);
            }
            if ($this->squads->verifiedSquadForCheckout($quote->planId) === null) {
                $this->notice($bot, 'این پلن هنوز آماده خرید نیست. پلن دیگری انتخاب کنید.');

                return;
            }
            if (! $bankAvailable && ! app(ResolveSalesBuyer::class)->isReseller($buyer)) {
                $balance = $this->walletBalance($buyer);
                if (($balance ?? 0) < $quote->totalPriceRials) {
                    $this->notice($bot, 'اعتبار شما برای این پلن کافی نیست و پرداخت بانکی فعلاً در دسترس نیست.'
                        .($balance === null ? '' : "\nمبلغ سفارش: ".TelegramUi::tomanPersian($quote->totalPriceRials).' تومان'
                            .$this->shortfallText($balance, $quote->totalPriceRials)));

                    return;
                }
            }

            // Lock the buyer's selection; durable order snapshots remain the
            // source of truth even when the database cache has been cleared.
            $key = TelegramBotContext::current()->cacheKey(
                'telegram:sales:purchase:'.$buyer.':'.$quote->planId.':'.$quote->durationDays.':'.($quote->trafficGb ?? 0),
            );
            // A plan tap is a NEW purchase, never an implicit resume of an
            // older pending order. Telegram retries of the same callback keep
            // one stable idempotency key; a separate tap gets a new key.
            $callbackId = $bot->isCallbackQuery() ? $bot->callbackQuery()?->id : null;
            $intentKey = is_string($callbackId) && $callbackId !== ''
                ? substr(hash('sha256', 'sales-new-intent:'.$buyer.':'.$callbackId), 0, 32)
                : bin2hex(random_bytes(16));
            $order = Cache::lock($key, 10)->block(3, function () use ($buyer, $quote, $intentKey): OrderDetails {
                return $this->create->handle($buyer, $quote, $intentKey);
            });
        } catch (AuthorizationException|ValidationException|LockTimeoutException) {
            $this->notice($bot, 'قیمت یا دسترسی تغییر کرده است. لطفاً پلن را دوباره انتخاب کنید.');

            return;
        }

        $this->showOrder($bot, $order);
    }

    public function commit(Nutgram $bot, string $token): void
    {
        $buyer = $this->buyer($bot);
        if ($buyer === null) {
            return;
        }

        $expected = $this->tokens->peek($buyer, $token);
        if ($expected === null) {
            $this->notice($bot, 'این پیش‌فاکتور منقضی یا قبلاً استفاده شده است. پلن را دوباره انتخاب و مبلغ را بررسی کنید.');

            return;
        }

        try {
            $order = $this->create->handle($buyer, $expected, $token);
        } catch (AuthorizationException|ValidationException) {
            $this->notice($bot, 'قیمت، دسترسی یا وضعیت سرویس تغییر کرده است. لطفاً دوباره استعلام بگیرید.');

            return;
        }

        $this->showOrder($bot, $order);
    }

    public function listOrders(Nutgram $bot, bool $rich = true, string $filter = 'all', string $cursor = '0'): void
    {
        $buyer = $this->buyer($bot);
        if ($buyer === null) {
            return;
        }

        // Opening order history retires current photo capture, not financial records.
        $this->retirePhotoDrafts($buyer);
        $this->clearWalletDraft($buyer);

        $filters = [
            'all' => 'همه سفارش‌ها',
            'unpaid' => 'در انتظار پرداخت',
            'review' => 'بررسی رسید',
            'paid' => 'در انتظار فعال‌سازی',
            'done' => 'تکمیل‌شده',
            'other' => 'سایر وضعیت‌ها',
        ];
        if (! isset($filters[$filter]) || ($cursor !== '0' && ! $this->positive($cursor))) {
            $this->render($bot, 'صفحه انتخاب‌شده معتبر نیست.', InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('🧾 سوابق خرید', callback_data: 'sales:checkout:orders')));

            return;
        }

        try {
            $page = $this->orders->pagePlanHistory($buyer, 10, $cursor === '0' ? null : (int) $cursor, $filter);
            $orders = $page->orders;
        } catch (AuthorizationException) {
            $this->notice($bot, 'دسترسی مجاز نیست.');

            return;
        }

        $keyboard = InlineKeyboardMarkup::make();
        $lines = ['🧾 سوابق خرید', 'نمایش: '.$filters[$filter], ''];
        $richHtml = '<h4>🧾 سوابق خرید</h4><p>نمایش: <b>'.$filters[$filter].'</b></p>';
        foreach (array_chunk(array_keys($filters), 2) as $pair) {
            $row = [];
            foreach ($pair as $key) {
                $row[] = InlineKeyboardButton::make(
                    ($key === $filter ? '✓ ' : '').$filters[$key],
                    callback_data: 'sales:checkout:history:'.$key.':0',
                );
            }
            $keyboard->addRow(...$row);
        }
        foreach ($orders as $order) {
            [$status, $action] = match (true) {
                $order->status === 'fulfilled' => ['✅ سرویس فعال یا تمدید شده', 'مشاهده جزئیات سرویس'],
                $order->status === 'paid' => ['🕘 پرداخت تأیید شده؛ در انتظار فعال‌سازی', 'پیگیری فعال‌سازی'],
                $order->status === 'rejected' => ['❌ سفارش تأیید نشده', 'مشاهده جزئیات'],
                $order->status === 'refunded' => ['↩️ سفارش بازپرداخت‌شده', 'مشاهده جزئیات'],
                $order->status === 'pending_payment' && $order->latestReceiptStatus === 'submitted' => ['🕘 رسید ثبت شد؛ در انتظار بررسی مدیر', 'پیگیری رسید'],
                $order->status === 'pending_payment' && $order->latestReceiptStatus === 'rejected' => ['❌ رسید تأیید نشده', 'بررسی پرداخت'],
                $order->status === 'pending_payment' && $order->latestReceiptStatus === 'approved' => ['🔎 رسید تأیید شده؛ وضعیت سفارش نیازمند بررسی', 'مشاهده جزئیات'],
                $order->status === 'pending_payment' => ['🟠 در انتظار پرداخت', 'ادامه پرداخت'],
                default => ['🔎 نیازمند بررسی', 'مشاهده جزئیات'],
            };
            $richHtml .= '<p>📦 <b>#'.$order->id.' · '.TelegramUi::escape($this->safe($order->productName))
                .'</b><br>مبلغ ثبت‌شده: <b>'.TelegramUi::tomanPersian($order->totalPriceRials)
                .' تومان</b><br>وضعیت سفارش: '.$status.'</p>';
            $lines[] = '#'.$order->id.' — '.$this->safe($order->productName).' — '.TelegramUi::tomanPersian($order->totalPriceRials)." تومان\n".$status."\n";
            $keyboard->addRow(InlineKeyboardButton::make(
                '📄 سفارش #'.$order->id.' · '.$action,
                callback_data: 'sales:checkout:view:'.$order->id,
            ));
        }

        if ($orders === []) {
            $empty = $cursor !== '0' ? 'سفارش دیگری در این صفحه پیدا نشد.'
                : ($filter === 'all' ? 'هنوز سفارشی ثبت نکرده‌اید.' : 'سفارشی با این وضعیت پیدا نشد.');
            $lines[] = $empty;
            $richHtml .= '<p>'.$empty.'</p>';
        }

        $navigation = [];
        if ($page->previousBeforeOrderId !== null) {
            $navigation[] = InlineKeyboardButton::make('◀️ قبلی', callback_data: 'sales:checkout:history:'.$filter.':'.$page->previousBeforeOrderId);
        }
        if ($page->nextBeforeOrderId !== null) {
            $navigation[] = InlineKeyboardButton::make('بعدی ▶️', callback_data: 'sales:checkout:history:'.$filter.':'.$page->nextBeforeOrderId);
        }
        if ($navigation !== []) {
            $keyboard->addRow(...$navigation);
        }

        $keyboard->addRow(InlineKeyboardButton::make('📋 پلن‌ها', callback_data: 'menu:plan-catalog'))
            ->addRow(InlineKeyboardButton::make('🏠 خانه', callback_data: 'menu:home'));

        if ($rich && $orders !== []) {
            $plainKeyboard = clone $keyboard;
            $this->renderRich($bot, $richHtml, implode("\n", $lines), $keyboard, $plainKeyboard);

            return;
        }

        $this->render($bot, implode("\n", $lines), $keyboard);
    }

    public function viewOrder(Nutgram $bot, string $id): void
    {
        $buyer = $this->buyer($bot);
        if ($buyer === null) {
            return;
        }

        if ($this->positive($id) === false) {
            $this->notice($bot, 'سفارش در دسترس نیست.');

            return;
        }

        try {
            $order = $this->orders->findPlan($buyer, (int) $id);
        } catch (AuthorizationException|ValidationException) {
            $this->notice($bot, 'سفارش در دسترس نیست.');

            return;
        }

        $this->showOrder($bot, $order);
    }

    /** Recalculate an owned order's shortfall before offering a normal top-up. */
    public function topupShortfall(Nutgram $bot, string $id): void
    {
        $buyer = $this->buyer($bot);
        if ($buyer === null) {
            return;
        }
        if (! $this->positive($id)) {
            $this->notice($bot, 'سفارش در دسترس نیست.');

            return;
        }

        try {
            $order = $this->orders->findPlan($buyer, (int) $id);
            $receipt = $this->payments->latestReceiptStatus(
                SubscriptionViewer::telegram((int) $this->private->id($bot)), $order->id,
            );
        } catch (AuthorizationException|ValidationException) {
            $this->notice($bot, 'سفارش در دسترس نیست.');

            return;
        }

        $balance = $this->walletBalance($buyer);
        if (! $this->canOfferPayment($order, $receipt)
            || $balance === null || $balance >= $order->totalPriceRials) {
            $this->showOrder($bot, $order);

            return;
        }

        try {
            $this->customerLabels->assertPendingDetails($buyer, $order->id);
        } catch (AuthorizationException|ValidationException) {
            $this->viewOrder($bot, $id);

            return;
        }

        app(WalletTopupUi::class)->start($bot, intdiv($order->totalPriceRials - $balance + 9, 10), $order->id);
    }

    /** First confirmation step: read-only, expires after five minutes. */
    public function walletPreview(Nutgram $bot, string $id): void
    {
        $buyer = $this->buyer($bot);
        if ($buyer === null || ! $this->positive($id)
            || config('sales.wallet_settlement_enabled', false) !== true) {
            $this->notice($bot, 'پرداخت از اعتبار فعلاً در دسترس نیست.');

            return;
        }

        try {
            $order = $this->orders->findPlan($buyer, (int) $id);
            $this->customerLabels->assertPendingDetails($buyer, $order->id);
            $balance = $this->walletBalance($buyer);
            $receipt = $this->payments->latestReceiptStatus(
                SubscriptionViewer::telegram((int) $this->private->id($bot)), $order->id,
            );
            if (! $this->canOfferPayment($order, $receipt)
                || $balance === null || $balance < $order->totalPriceRials) {
                throw ValidationException::withMessages(['wallet' => 'Wallet is insufficient or unavailable.']);
            }
        } catch (AuthorizationException|ValidationException $error) {
            if ($error instanceof ValidationException && isset($error->errors()['customer'])) {
                $this->viewOrder($bot, $id);

                return;
            }
            $this->notice($bot, 'اعتبار کافی نیست یا این سفارش قابل پرداخت نیست. از صفحه سفارش وضعیت را بررسی کنید.');

            return;
        }

        // Retire any other open wallet confirmation for this Sales buyer.
        $this->clearWalletDraft($buyer);
        $this->retirePhotoDrafts($buyer);
        $token = bin2hex(random_bytes(16));
        Cache::put($this->walletActiveKey($buyer), $order->id, now()->addMinutes(5));
        Cache::put($this->walletTokenKey($buyer, $order->id), [
            'token' => $token, 'amount' => $order->totalPriceRials, 'balance' => $balance,
        ], now()->addMinutes(5));

        $this->render($bot,
            '<b>💳 تأیید پرداخت از اعتبار</b>'
            ."\n\nسفارش #{$order->id}"
            ."\nپلن: ".TelegramUi::escape($this->safe($order->productName))
            ."\nمبلغ قابل برداشت: <b>".TelegramUi::tomanPersian($order->totalPriceRials).' تومان</b>'
            ."\nاعتبار فعلی: <b>".TelegramUi::tomanPersian($balance).' تومان</b>'
            ."\nاعتبار پس از خرید: <b>".TelegramUi::tomanPersian($balance - $order->totalPriceRials).' تومان</b>'
            ."\n\n<blockquote>با تأیید، کل مبلغ یک‌بار از اعتبار شما کسر می‌شود.</blockquote>",
            InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('✅ تأیید و پرداخت', callback_data: 'sales:walletpay:confirm:'.$order->id.':'.$token, style: ButtonStyle::SUCCESS))
                ->addRow(InlineKeyboardButton::make('◀️ لغو و بازگشت', callback_data: 'sales:walletpay:cancel:'.$order->id))
                ->addRow(InlineKeyboardButton::make('🏠 خانه', callback_data: 'menu:home')),
            html: true,
        );
    }

    /** Explicit cancellation invalidates even previously displayed buttons. */
    public function walletCancel(Nutgram $bot, string $id): void
    {
        $buyer = $this->buyer($bot);
        if ($buyer === null || ! $this->positive($id)) {
            $this->notice($bot, 'سفارش در دسترس نیست.');

            return;
        }

        $this->forgetWalletOrder($buyer, (int) $id);
        $this->viewOrder($bot, $id);
    }

    /** A consumed confirmation is never allowed to debit another order. */
    public function walletConfirm(Nutgram $bot, string $id, string $token): void
    {
        $buyer = $this->buyer($bot);
        if ($buyer === null || ! $this->positive($id)
            || preg_match('/\\A[a-f0-9]{32}\\z/D', $token) !== 1) {
            $this->notice($bot, 'تأیید پرداخت معتبر نیست.');

            return;
        }

        $key = $this->walletTokenKey($buyer, (int) $id);
        $expected = Cache::get($key);
        if (! is_array($expected) || ! hash_equals((string) ($expected['token'] ?? ''), $token)) {
            $this->notice($bot, 'این دکمه منقضی یا قبلاً استفاده شده است. از سوابق خرید دوباره وارد پرداخت شوید.');

            return;
        }
        $this->forgetWalletOrder($buyer, (int) $id);

        try {
            $order = $this->orders->findPlan($buyer, (int) $id);
            $this->customerLabels->assertPendingDetails($buyer, $order->id);
            if ($order->status !== 'pending_payment'
                || $order->totalPriceRials !== $expected['amount']
                || $this->walletBalance($buyer) !== $expected['balance']) {
                throw ValidationException::withMessages(['wallet' => 'Balance or order changed.']);
            }
            $paid = $this->walletPayments->handle(
                SubscriptionViewer::telegram((int) $this->private->id($bot)), (int) $id,
            );
        } catch (AuthorizationException|ValidationException $error) {
            $message = match (true) {
                $error instanceof ValidationException && isset($error->errors()['customer']) => 'ابتدا نام مشتری را تکمیل کنید؛ مبلغی برداشت نشد.',
                $error instanceof ValidationException && isset($error->errors()['activation']) => 'پرداخت فعلاً آماده نیست؛ مبلغی از اعتبار شما برداشت نشد. کمی بعد دوباره اقدام کنید.',
                $error instanceof ValidationException && isset($error->errors()['plan']) => 'مشخصات این پلن تغییر کرده یا خرید آن متوقف شده است؛ مبلغی برداشت نشد. از بخش خرید، پلن را دوباره انتخاب کنید.',
                default => 'مبلغ، اعتبار یا وضعیت سفارش تغییر کرده است؛ برداشت انجام نشد. از صفحه سفارش دوباره اقدام کنید.',
            };
            $this->notice($bot, $message);

            return;
        }

        $this->showOrder($bot, $paid);
    }

    /** Used by Home, /cancel and navigation; a visible confirmation must not survive leaving the flow. */
    public function clearWalletDraft(int $buyer): void
    {
        $value = Cache::get($this->walletActiveKey($buyer));
        if ((is_int($value) || is_string($value))
            && preg_match('/\\A[1-9][0-9]{0,14}\\z/D', (string) $value) === 1) {
            Cache::forget($this->walletTokenKey($buyer, (int) $value));
        }
        Cache::forget($this->walletActiveKey($buyer));
    }

    private function forgetWalletOrder(int $buyer, int $orderId): void
    {
        Cache::forget($this->walletTokenKey($buyer, $orderId));
        if ((string) Cache::get($this->walletActiveKey($buyer)) === (string) $orderId) {
            Cache::forget($this->walletActiveKey($buyer));
        }
    }

    private function walletActiveKey(int $buyer): string
    {
        return TelegramBotContext::current()->cacheKey('telegram:sales:walletpay:active:'.$buyer);
    }

    private function retirePhotoDrafts(int $buyer): void
    {
        Cache::forget(TelegramBotContext::current()->cacheKey('telegram:payphoto:'.$buyer));
        Cache::forget(TelegramBotContext::current()->cacheKey('telegram:wallet:topup:'.$buyer));
    }

    private function walletTokenKey(int $buyer, int $orderId): string
    {
        return TelegramBotContext::current()->cacheKey('telegram:sales:walletpay:'.$buyer.':'.$orderId);
    }

    private function walletBalance(int $buyer): ?int
    {
        if (config('sales.wallet_settlement_enabled', false) !== true) {
            return null;
        }
        try {
            return $this->wallets->balanceRials($buyer);
        } catch (AuthorizationException) {
            return null;
        }
    }

    /** Existing pending order gets a private display name before payment options appear. */
    private function beginCustomerName(Nutgram $bot, int $orderId): void
    {
        $buyer = $this->buyer($bot);
        if ($buyer === null) {
            return;
        }

        app(SalesSubscriptionsUi::class)->clearCustomerLabelDraft($buyer);
        app(SalesSubscriptionsUi::class)->clearCustomerSearch($buyer);
        Cache::put($this->customerNameKey($buyer), ['order_id' => $orderId], now()->addMinutes(10));
        $this->render($bot,
            '<b>👤 نام مشتری</b>'
            ."\n\nبرای شناسایی سرویس، نام دلخواه مشتری را وارد کنید."
            ."\n\n<blockquote>این نام فقط برای مدیریت سرویس شماست؛ نام کاربری تلگرام لازم نیست.</blockquote>",
            InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: 'sales:checkout:name:cancel'))
                ->addRow(InlineKeyboardButton::make('🧾 سوابق خرید', callback_data: 'sales:checkout:orders')),
            true,
        );
    }

    /** Consume a name only while its owner has a live checkout draft. */
    public function customerNameText(Nutgram $bot, string $text): bool
    {
        $telegramId = $this->private->id($bot);
        if ($telegramId === null || str_starts_with(trim($text), '/')) {
            return false;
        }
        $actor = $this->resolve->handle($telegramId);
        if ($actor === null) {
            return false;
        }
        // Redis can return numeric cache scalars as strings. New drafts use a
        // structured payload; accept old numeric drafts until their TTL expires.
        $pending = Cache::get($this->customerNameKey($actor->userId));
        $orderId = is_array($pending) ? ($pending['order_id'] ?? null) : $pending;
        if ((! is_int($orderId) && ! is_string($orderId))
            || preg_match('/\A[1-9][0-9]{0,14}\z/D', (string) $orderId) !== 1) {
            return false;
        }
        $orderId = (int) $orderId;

        try {
            $this->customerLabels->savePending($actor->userId, $orderId, $text);
            $order = $this->orders->findPlan($actor->userId, $orderId);
        } catch (ValidationException $error) {
            if (isset($error->errors()['label'])) {
                $this->render($bot,
                    '<b>👤 نام مشتری</b>'."\n\nنام مشتری باید بین ۱ تا ۶۰ کاراکتر و در یک خط باشد. دوباره نام را ارسال کنید.",
                    InlineKeyboardMarkup::make()
                        ->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: 'sales:checkout:name:cancel'))
                        ->addRow(InlineKeyboardButton::make('🧾 سوابق خرید', callback_data: 'sales:checkout:orders')),
                    true,
                );

                return true;
            }
            $this->clearCustomerName($actor->userId);
            $this->notice($bot, 'این سفارش برای ثبت نام مشتری در دسترس نیست.');

            return true;
        } catch (AuthorizationException) {
            $this->clearCustomerName($actor->userId);
            $this->notice($bot, 'دسترسی ثبت نام مشتری فعال نیست.');

            return true;
        }

        $this->clearCustomerName($actor->userId);
        $this->showOrder($bot, $order);

        return true;
    }

    public function cancelCustomerName(Nutgram $bot): void
    {
        $buyer = $this->buyer($bot);
        if ($buyer === null) {
            return;
        }
        $this->clearCustomerName($buyer);
        $this->notice($bot, 'ثبت نام مشتری لغو شد؛ پرداختی انجام نشده است.');
    }

    public function clearCustomerName(int $buyerId): void
    {
        Cache::forget($this->customerNameKey($buyerId));
    }

    private function customerNameKey(int $buyerId): string
    {
        return TelegramBotContext::current()->cacheKey('telegram:sales:customer_name:'.$buyerId);
    }

    // Old checkout phone-cancel buttons remain harmless after the prompt is retired.
    public function cancelCustomerPhone(Nutgram $bot): void
    {
        $buyer = $this->buyer($bot);
        if ($buyer === null) {
            return;
        }
        $this->clearCustomerPhone($buyer);
        $this->notice($bot, 'ثبت شماره مشتری لغو شد؛ پرداختی انجام نشده است.');
    }

    public function clearCustomerPhone(int $buyerId): void
    {
        Cache::forget($this->customerPhoneKey($buyerId));
    }

    private function customerPhoneKey(int $buyerId): string
    {
        return TelegramBotContext::current()->cacheKey('telegram:sales:checkout_phone:'.$buyerId);
    }

    private function showOrder(Nutgram $bot, OrderDetails $order): void
    {
        $actor = $this->resolve->handle((int) $bot->user()->id);
        // Every order view is a read-only entry point, never implicit receipt intake.
        $this->retirePhotoDrafts($order->buyerUserId);
        $isReseller = $actor !== null && in_array('reseller', $actor->roles, true);
        $latestReceipt = $this->payments->latestReceiptStatus(
            SubscriptionViewer::telegram((int) $bot->user()->id),
            $order->id,
        );
        $payable = $this->canOfferPayment($order, $latestReceipt);
        // Existing submitted or approved receipts must not reopen checkout.
        if ($isReseller && $payable
            && ! DB::table('sales_renewal_orders')->where('sales_order_id', $order->id)->exists()
            && $this->customerLabels->pendingName($order->buyerUserId, $order->id) === null) {
            $this->beginCustomerName($bot, $order->id);

            return;
        }
        $sourceRenewal = DB::table('sales_renewal_orders')
            ->where('sales_order_id', $order->id)->value('source_order_id');

        $status = match (true) {
            $order->status === 'fulfilled' => $sourceRenewal === null ? '✅ اشتراک فعال شد' : '✅ اشتراک تمدید شد',
            $order->status === 'paid' => '✅ پرداخت تأیید شده؛ در انتظار فعال‌سازی',
            $order->status === 'rejected' => '❌ سفارش تأیید نشده',
            $order->status === 'refunded' => '↩️ سفارش بازپرداخت‌شده',
            $order->status === 'pending_payment' && $latestReceipt === 'submitted' => '🕘 رسید ثبت شد؛ در انتظار بررسی مدیر',
            $order->status === 'pending_payment' && $latestReceipt === 'approved' => '🔎 رسید تأیید شده؛ وضعیت سفارش نیازمند بررسی',
            $order->status === 'pending_payment' && $latestReceipt === 'rejected' => '❌ رسید تأیید نشده؛ امکان ارسال رسید جدید',
            $order->status === 'pending_payment' => '🟠 در انتظار پرداخت',
            default => '🔎 نیازمند بررسی',
        };

        $balance = $this->walletBalance($order->buyerUserId);
        $walletEligible = $payable
            && $balance !== null && $balance >= $order->totalPriceRials;
        $card = ! $isReseller && $payable
            && config('sales.manual_bank_review_enabled', false) === true
            ? app(ManualPaymentUi::class)->cardNumber() : null;
        if ($card !== null && ! $walletEligible && TelegramBotContext::current()->key === TelegramBotContext::SALES) {
            app(ManualPaymentUi::class)->start($bot, (string) $order->id);

            return;
        }

        // A verified insufficient balance on a reseller renewal is an actionable
        // payment notice, not the general-purpose order details screen.
        if ($sourceRenewal !== null && $isReseller && $payable
            && $balance !== null && $balance < $order->totalPriceRials) {
            $topupAvailable = config('billing.topups_enabled', false) === true
                && app(ManualPaymentUi::class)->cardNumber() !== null;
            $buttons = InlineKeyboardMarkup::make();
            if ($topupAvailable) {
                $buttons->addRow(InlineKeyboardButton::make(
                    '➕ افزایش اعتبار', callback_data: 'sales:wallet:topup:shortfall:'.$order->id, style: ButtonStyle::SUCCESS,
                ));
            }
            $buttons->addRow(InlineKeyboardButton::make('💰 اعتبار من', callback_data: 'sales:wallet'))
                ->addRow(InlineKeyboardButton::make('◀️ بازگشت به سرویس', callback_data: 'sales:subs:view:'.$sourceRenewal.':0'))
                ->addRow(InlineKeyboardButton::make('🧾 سوابق خرید', callback_data: 'sales:checkout:orders'));

            $guidance = $topupAvailable
                ? 'برای تمدید این سرویس، ابتدا اعتبار پنل خود را افزایش دهید.'
                : 'افزایش اعتبار فعلاً در دسترس نیست. موجودی خود را در «اعتبار من» بررسی کنید.';

            $this->render($bot,
                '<b>❌ اعتبار شما کافی نیست</b>'
                ."\n\n".$guidance
                ."\n\n<blockquote>🔄 سفارش تمدید #{$order->id}"
                ."\nپلن: ".TelegramUi::escape($this->safe($order->productName))
                ."\nحجم: ".($order->trafficGb === null ? 'نامحدود' : $order->trafficGb.' گیگابایت')
                ."\nمدت: {$order->durationDays} روز"
                ."\nمبلغ تمدید: ".TelegramUi::tomanPersian($order->totalPriceRials).' تومان'
                .$this->shortfallText($balance, $order->totalPriceRials).'</blockquote>',
                $buttons,
                html: true,
            );

            return;
        }

        $keyboard = InlineKeyboardMarkup::make();
        if ($walletEligible) {
            $keyboard->addRow(InlineKeyboardButton::make(
                '💳 پرداخت از اعتبار', callback_data: 'sales:checkout:wallet:'.$order->id, style: ButtonStyle::SUCCESS,
            ));
        }
        if ($card !== null && $walletEligible) {
            // The member may choose wallet or bank on the same owned order screen.
            $keyboard->addRow(TelegramUi::copy($card, '📋 کپی شماره کارت'),
                TelegramUi::copy((string) intdiv($order->totalPriceRials + 9, 10), '📋 کپی مبلغ'));
            $keyboard->addRow(InlineKeyboardButton::make(
                '📷 ارسال رسید پرداخت', callback_data: 'sales:payment:receipt:'.$order->id,
                style: ButtonStyle::SUCCESS,
            ));
        }
        if ($isReseller && $payable && ! $walletEligible) {
            if (config('billing.topups_enabled', false) === true) {
                $keyboard->addRow(InlineKeyboardButton::make(
                    '➕ افزایش اعتبار', callback_data: $balance === null ? 'sales:wallet:topup' : 'sales:wallet:topup:shortfall:'.$order->id,
                ));
            }
            $keyboard->addRow(InlineKeyboardButton::make('💰 اعتبار من', callback_data: 'sales:wallet'));
        }
        if ($order->status === 'fulfilled' && $order->planId !== null && $sourceRenewal === null) {
            $keyboard->addRow(InlineKeyboardButton::make(
                '🛒 خرید جدید همین پلن',
                callback_data: 'sales:checkout:new:'.$order->id,
            ));
        }
        if ($order->status === 'fulfilled') {
            $keyboard->addRow(InlineKeyboardButton::make('📦 مشاهده اشتراک',
                callback_data: 'sales:subs:view:'.($sourceRenewal ?? $order->id).':0'));
        } elseif ($sourceRenewal !== null) {
            $keyboard->addRow(InlineKeyboardButton::make('📦 سرویس اصلی',
                callback_data: 'sales:subs:view:'.$sourceRenewal.':0'));
        }
        $keyboard->addRow(InlineKeyboardButton::make('🧾 سوابق خرید', callback_data: 'sales:checkout:orders'))
            ->addRow(InlineKeyboardButton::make('🏠 خانه', callback_data: 'menu:home'));

        $this->render($bot, ($sourceRenewal === null ? "✅ سفارش #{$order->id}" : "🔄 سفارش تمدید #{$order->id}")
            ."\n\nپلن: ".$this->safe($order->productName)
            ."\nحجم: ".($order->trafficGb === null ? 'نامحدود' : $order->trafficGb.' گیگابایت')
            ."\nمدت: {$order->durationDays} روز"
            ."\n".($isReseller ? 'قیمت مخصوص پنل فروش' : 'مبلغ ثبت‌شده').': '
            .TelegramUi::tomanPersian($order->totalPriceRials).' تومان'
            ."\nوضعیت: {$status}"
            .($payable && $balance !== null && $balance < $order->totalPriceRials
                ? $this->shortfallText($balance, $order->totalPriceRials) : '')
            .($card !== null && $walletEligible
                ? "\nشماره کارت: {$card}\nپس از واریز، «ارسال رسید پرداخت» را انتخاب کنید یا عکس رسید را همین‌جا بفرستید." : '')
            ."\n\n".($isReseller && $payable
                ? ($walletEligible
                    ? 'اعتبار کافی است. برای خرید، «پرداخت از اعتبار» را انتخاب کنید.'
                    : ($balance === null
                        ? 'پرداخت از اعتبار فعلاً در دسترس نیست. وضعیت را در «اعتبار من» بررسی کنید.'
                        : 'اعتبار کافی نیست. وضعیت موجودی را در «اعتبار من» بررسی کنید.'))
                : $this->orderHint($order, $latestReceipt)),
            $keyboard,
        );
    }

    private function canOfferPayment(OrderDetails $order, ?string $receipt): bool
    {
        return $order->status === 'pending_payment' && ! in_array($receipt, ['submitted', 'approved'], true);
    }

    private function shortfallText(int $balance, int $price): string
    {
        return "\nاعتبار فعلی: ".TelegramUi::tomanPersian($balance).' تومان'
            ."\nکسری اعتبار: ".TelegramUi::tomanPersian($price - $balance).' تومان';
    }

    private function orderHint(OrderDetails $order, ?string $receipt): string
    {
        if ($order->status === 'fulfilled') {
            return 'اشتراک این سفارش فعال شده است.';
        }
        if ($order->status === 'paid') {
            return 'پرداخت تأیید شده است. سرویس هنوز فعال نشده است.';
        }
        if ($order->status !== 'pending_payment') {
            return 'برای پیگیری وضعیت این سفارش با پشتیبانی تماس بگیرید. پرداخت مجدد لازم نیست.';
        }
        if ($receipt === 'submitted') {
            return 'رسید دریافت شده است. تا بررسی واریز توسط مدیر، موجودی و وضعیت پرداخت تغییر نمی‌کند.';
        }
        if ($receipt === 'approved') {
            return 'پرداخت مجدد انجام ندهید. برای پیگیری وضعیت سفارش با پشتیبانی تماس بگیرید.';
        }
        if (config('sales.manual_bank_review_enabled', false) !== true) {
            return 'ارسال رسید پرداخت فعلاً در دسترس نیست.';
        }

        return 'پس از پرداخت، رسید را ارسال کنید. تأیید پرداخت فقط با بررسی واقعی بانک انجام می‌شود.';
    }

    private function buyer(Nutgram $bot): ?int
    {
        $telegramId = $this->private->id($bot);
        if ($telegramId === null) {
            return null;
        }

        $actor = $this->resolve->handle($telegramId);
        if ($actor === null) {
            $this->notice($bot, 'دسترسی مجاز نیست.');

            return null;
        }

        return $actor->userId;
    }

    private function positive(string $value): bool
    {
        return preg_match('/\A[1-9][0-9]{0,14}\z/D', $value) === 1;
    }

    private function safe(string $value): string
    {
        return trim((string) preg_replace('/[\r\n\x00-\x1F\x7F]+/u', ' ', $value));
    }

    private function notice(Nutgram $bot, string $message): void
    {
        $this->render($bot, "🧾 سفارش\n\n{$message}", InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('◀️ پلن‌ها', callback_data: 'menu:plan-catalog')));
    }

    /** Read-only Rich order list; no change to checkout or payment confirmation. */
    private function renderRich(
        Nutgram $bot,
        string $html,
        string $plain,
        InlineKeyboardMarkup $keyboard,
        InlineKeyboardMarkup $plainKeyboard,
    ): void {
        TelegramUi::answerCallback($bot);
        try {
            TelegramUi::editRichText($bot, new InputRichMessage(html: $html, is_rtl: true), $keyboard);
        } catch (TelegramException $exception) {
            report($exception);
            if ($bot->isCallbackQuery()) {
                TelegramUi::editText($bot, $plain, $plainKeyboard);
            } else {
                $bot->sendMessage(text: $plain, reply_markup: $plainKeyboard);
            }
        }
    }

    private function render(Nutgram $bot, string $message, InlineKeyboardMarkup $keyboard, bool $html = false): void
    {
        if ($bot->isCallbackQuery()) {
            TelegramUi::answerCallback($bot);
            TelegramUi::editText($bot, $message, $keyboard, $html ? 'HTML' : null);

            return;
        }

        $bot->sendMessage(text: $message, reply_markup: $keyboard, parse_mode: $html ? 'HTML' : null);
    }
}
