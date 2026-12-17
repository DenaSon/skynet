<?php

declare(strict_types=1);

namespace App\Interfaces\Telegram\Support;

use App\Interfaces\Telegram\Processing\TelegramBotContext;
use App\Modules\Identity\Application\ResolveTelegramActor;
use App\Modules\Identity\Application\TelegramActor;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ButtonStyle;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

/**
 * Sales-only, short-lived selection of a destination for an unarmed photo.
 * Evidence is submitted only through the existing explicit receipt handlers.
 *
 * @phpstan-type Target array{kind: string, id: int, amount: int, name: string, gb: ?int, days: ?int}
 * @phpstan-type Draft array{token: string, buyer_id: int, expires_at: int, file_id: string, file_unique_id: string, message_id: int, selected: ?Target}
 */
final readonly class SalesReceiptRecoveryUi
{
    private const PER_KIND = 6;

    public function __construct(
        private PrivateTelegramUser $private,
        private ResolveTelegramActor $actors,
    ) {}

    public function retireOnNavigation(Nutgram $bot): void
    {
        $callback = $bot->callbackQuery()->data ?? '';
        $text = $bot->message()->text ?? '';
        if (($bot->isCallbackQuery() && ! str_starts_with($callback, 'sales:receipt:recover:'))
            || (! $bot->isCallbackQuery() && str_starts_with($text, '/'))) {
            $id = $this->private->id($bot);
            if ($id !== null) {
                $this->clear($id);
            }
        }
    }

    public function clear(int $telegramId): void
    {
        Cache::forget($this->key($telegramId));
    }

    public function offer(Nutgram $bot): void
    {
        $telegramId = $this->private->id($bot);
        if ($telegramId === null || TelegramBotContext::current()->key !== TelegramBotContext::SALES) {
            return;
        }

        $actor = $this->actor($telegramId);
        if ($actor === null) {
            $this->notice($bot, 'تصویر ثبت نشد. ابتدا حساب خود را از منوی اصلی باز کنید.');

            return;
        }
        $photos = $bot->message()->photo ?? [];
        $photo = $photos === [] ? null : $photos[array_key_last($photos)];
        $messageId = $bot->message()?->message_id;
        if ($photo === null || ! is_int($messageId) || $messageId < 1
            || strlen($photo->file_id) < 5 || strlen($photo->file_id) > 1024
            || strlen($photo->file_unique_id) < 5 || strlen($photo->file_unique_id) > 255) {
            $this->notice($bot, 'تصویر معتبر نیست؛ رسید ثبت نشد. لطفاً عکس معمولی رسید را دوباره بفرستید.');

            return;
        }

        $lock = Cache::lock($this->key($telegramId).':lock', 30);
        if (! $lock->get()) {
            $this->notice($bot, 'در حال بررسی تصویر قبلی هستیم. کمی بعد دوباره تلاش کنید.');

            return;
        }

        try {
            $this->clear($telegramId);
            $duplicate = $this->duplicateNotice($actor->userId, $photo->file_unique_id);
            if ($duplicate !== null) {
                $this->notice($bot, $duplicate);

                return;
            }

            $draft = [
                'token' => bin2hex(random_bytes(8)),
                'buyer_id' => $actor->userId,
                'expires_at' => now()->addMinutes(15)->timestamp,
                'file_id' => $photo->file_id,
                'file_unique_id' => $photo->file_unique_id,
                'message_id' => $messageId,
                'selected' => null,
            ];
            $this->showPage($bot, $actor, $telegramId, $draft, 0);
        } finally {
            $lock->release();
        }
    }

    public function callback(Nutgram $bot, string $action, string $token, string $value): void
    {
        $telegramId = $this->private->id($bot);
        if ($telegramId === null || TelegramBotContext::current()->key !== TelegramBotContext::SALES) {
            return;
        }
        $actor = $this->actor($telegramId);
        if ($actor === null) {
            $this->notice($bot, 'رسید ثبت نشد. حساب فعال خود را بررسی کنید.');

            return;
        }

        $lock = Cache::lock($this->key($telegramId).':lock', 30);
        if (! $lock->get()) {
            $this->notice($bot, 'در حال بررسی تصویر هستیم. کمی بعد وضعیت پرداخت را بررسی کنید.');

            return;
        }
        try {
            $draft = $this->draft($telegramId);
            if ($draft === null || $draft['buyer_id'] !== $actor->userId || ! hash_equals($draft['token'], $token)) {
                $this->notice($bot, 'این درخواست منقضی یا جایگزین شده است. اگر رسید ثبت نشده، تصویر را دوباره بفرستید.');

                return;
            }
            if ($action === 'cancel') {
                $this->clear($telegramId);
                $this->notice($bot, 'ثبت این تصویر لغو شد؛ رسید ثبت نشد.');

                return;
            }
            if ($action === 'page' && (int) $value <= 1000) {
                $draft['token'] = bin2hex(random_bytes(8));
                $draft['selected'] = null;
                $this->showPage($bot, $actor, $telegramId, $draft, (int) $value);

                return;
            }
            if (in_array($action, ['order', 'topup'], true)) {
                $target = $this->target($actor, $action, (int) $value);
                if ($target !== null) {
                    $draft['token'] = bin2hex(random_bytes(8));
                    $this->showConfirmation($bot, $telegramId, $draft, $target);

                    return;
                }
            }
            if ($action === 'confirm' && $value === '0' && $draft['selected'] !== null) {
                $selected = $draft['selected'];
                $target = $this->target($actor, $selected['kind'], $selected['id']);
                if ($target === $selected && $this->duplicateNotice($actor->userId, $draft['file_unique_id']) === null) {
                    // Consume before submitting; the original message ID and fingerprint
                    // retain the existing receipt idempotency and cross-flow guards.
                    $this->clear($telegramId);
                    $context = TelegramBotContext::current();
                    $topupKey = $context->cacheKey('telegram:wallet:topup:'.$actor->userId);
                    $topupDraft = Cache::get($topupKey);
                    $sourceOrderId = $target['kind'] === 'topup' && is_array($topupDraft)
                        && (int) ($topupDraft['topup_id'] ?? 0) === $target['id']
                        && is_int($topupDraft['source_order_id'] ?? null)
                        ? $topupDraft['source_order_id'] : null;
                    Cache::forget($topupKey);
                    Cache::forget($context->cacheKey('telegram:payphoto:'.$actor->userId));
                    Cache::forget($context->cacheKey('telegram:payphoto:recent:'.$actor->userId));
                    app(SalesCheckoutUi::class)->clearWalletDraft($actor->userId);

                    if ($target['kind'] === 'order') {
                        app(ManualPaymentUi::class)->submitPhoto($bot, $actor, $target['id'], $draft['file_id'], $draft['file_unique_id'], $draft['message_id']);
                    } else {
                        app(WalletTopupUi::class)->submitPhoto($bot, $actor->userId, $target['id'], $draft['file_id'], $draft['file_unique_id'], $draft['message_id'], $sourceOrderId);
                    }

                    return;
                }
                $this->clear($telegramId);
                $this->notice($bot, 'این پرداخت دیگر قابل ثبت نیست یا تصویر قبلاً ثبت شده است. وضعیت پرداخت را بررسی کنید.');

                return;
            }

            $this->notice($bot, 'پرداخت انتخاب‌شده قابل ثبت نیست. رسید ثبت نشد؛ وضعیت پرداخت را بررسی کنید.');
        } finally {
            $lock->release();
        }
    }

    /** @param Draft $draft */
    private function showPage(Nutgram $bot, TelegramActor $actor, int $telegramId, array $draft, int $page): void
    {
        $targets = [];
        $more = false;
        foreach (['order', 'topup'] as $kind) {
            $query = $this->query($actor, $kind);
            if ($query === null) {
                continue;
            }
            $rows = $query->orderByDesc('id')->offset($page * self::PER_KIND)->limit(self::PER_KIND + 1)->get();
            $more = $more || $rows->count() > self::PER_KIND;
            foreach ($rows->take(self::PER_KIND) as $row) {
                $targets[] = $this->map($kind, $row);
            }
        }

        if ($targets === [] && $page === 0) {
            $this->clear($telegramId);
            $this->notice($bot, '⚠️ رسید شما ثبت نشد. هیچ سفارش یا درخواست شارژ قابل پرداختی برای شما پیدا نشد.');

            return;
        }
        if (count($targets) === 1 && $page === 0 && ! $more) {
            $this->showConfirmation($bot, $telegramId, $draft, $targets[0], false);

            return;
        }

        $this->save($telegramId, $draft);
        $keyboard = InlineKeyboardMarkup::make();
        foreach ($targets as $target) {
            $label = ($target['kind'] === 'order' ? 'سفارش #' : 'شارژ #').$target['id']
                .' · '.TelegramUi::tomanPersian($target['amount']).' تومان';
            $keyboard->addRow(InlineKeyboardButton::make($label,
                callback_data: $this->data($target['kind'], $draft['token'], $target['id'])));
        }
        if ($page > 0) {
            $keyboard->addRow(InlineKeyboardButton::make('◀️ قبلی', callback_data: $this->data('page', $draft['token'], $page - 1)));
        }
        if ($more && $page < 1000) {
            $keyboard->addRow(InlineKeyboardButton::make('بعدی ▶️', callback_data: $this->data('page', $draft['token'], $page + 1)));
        }
        $keyboard->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: $this->data('cancel', $draft['token'])));
        $this->render($bot, "<b>📷 تصویر شما دریافت شد</b>\nاین تصویر هنوز ثبت نشده است. رسید مربوط به کدام پرداخت است؟\n۱۵ دقیقه از زمان ارسال تصویر فرصت دارید.", $keyboard);
    }

    /**
     * @param  Draft  $draft
     * @param  Target  $target
     */
    private function showConfirmation(Nutgram $bot, int $telegramId, array $draft, array $target, bool $canChooseAnother = true): void
    {
        $draft['selected'] = $target;
        $this->save($telegramId, $draft);
        $label = $target['kind'] === 'order' ? 'سفارش' : 'درخواست شارژ';
        $text = "<b>📷 تصویر شما دریافت شد</b>\nآیا این تصویر، رسید پرداخت زیر است؟\n\n"
            .'<b>'.$label.' #'.$target['id'].'</b>'
            .($target['kind'] === 'order'
                ? "\nپلن: ".TelegramUi::escape($target['name'])
                    ."\nحجم: ".($target['gb'] === null ? 'نامحدود' : $target['gb'].' گیگابایت')
                    ."\nمدت: ".$target['days'].' روز' : '')
            ."\nمبلغ: <b>".TelegramUi::tomanPersian($target['amount'])." تومان</b>\n\n"
            .'تصویر هنوز ثبت نشده است؛ فقط پس از تأیید شما برای بررسی ارسال می‌شود. ۱۵ دقیقه از زمان ارسال تصویر فرصت دارید.';
        $keyboard = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('✅ تأیید و ثبت رسید', callback_data: $this->data('confirm', $draft['token']), style: ButtonStyle::SUCCESS));
        if ($canChooseAnother) {
            $keyboard->addRow(InlineKeyboardButton::make('◀️ انتخاب پرداخت دیگر', callback_data: $this->data('page', $draft['token'])));
        }
        $keyboard->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: $this->data('cancel', $draft['token'])));
        $this->render($bot, $text, $keyboard);
    }

    private function query(TelegramActor $actor, string $kind): ?Builder
    {
        if (app(ManualPaymentUi::class)->cardNumber() === null) {
            return null;
        }
        if ($kind === 'topup') {
            if (config('billing.topups_enabled', false) !== true || ! Schema::hasTable('billing_topup_photos')) {
                return null;
            }

            return DB::table('billing_topups')->where('status', 'pending')
                ->whereIn('wallet_id', DB::table('billing_wallets')->where('user_id', $actor->userId)->select('id'))
                ->whereNotExists(static function (Builder $photos): void {
                    $photos->selectRaw('1')->from('billing_topup_photos')->whereColumn('topup_id', 'billing_topups.id');
                })->select('id', 'amount_rials');
        }
        if ($kind !== 'order' || in_array('reseller', $actor->roles, true)
            || config('sales.manual_bank_review_enabled', false) !== true) {
            return null;
        }

        $query = DB::table('sales_orders')->where('buyer_user_id', $actor->userId)
            ->whereNotNull('plan_id')->where('status', 'pending_payment')
            ->whereNotExists(static function (Builder $claims): void {
                $claims->selectRaw('1')->from('sales_bank_payment_claims')
                    ->whereColumn('sales_order_id', 'sales_orders.id')->whereIn('status', ['submitted', 'approved']);
            });
        if (config('sales.renewal_enabled', false) !== true
            || config('sales.auto_fulfillment_enabled') !== true
            || config('services.remnawave.writes_enabled') !== true
            || config('services.remnawave.squad_bindings_live_verified') !== true) {
            $query->whereNotExists(static function (Builder $renewals): void {
                $renewals->selectRaw('1')->from('sales_renewal_orders')->whereColumn('sales_order_id', 'sales_orders.id');
            });
        }

        return $query->select('id', 'total_price_rials', 'product_name', 'traffic_gb', 'duration_days');
    }

    /** @return Target|null */
    private function target(TelegramActor $actor, string $kind, int $id): ?array
    {
        $row = $this->query($actor, $kind)?->where('id', $id)->first();

        return $row === null ? null : $this->map($kind, $row);
    }

    /** @return Target */
    private function map(string $kind, object $row): array
    {
        return [
            'kind' => $kind,
            'id' => (int) $row->id,
            'amount' => (int) ($kind === 'order' ? $row->total_price_rials : $row->amount_rials),
            'name' => $kind === 'order' ? (string) $row->product_name : '',
            'gb' => $kind === 'order' && $row->traffic_gb !== null ? (int) $row->traffic_gb : null,
            'days' => $kind === 'order' ? (int) $row->duration_days : null,
        ];
    }

    private function duplicateNotice(int $buyerId, string $uniqueId): ?string
    {
        $fingerprint = hash('sha256', $uniqueId);
        $claim = DB::table('sales_bank_payment_claims')->where('photo_fingerprint', $fingerprint)
            ->first(['buyer_user_id', 'status']);
        if ($claim !== null) {
            return (int) $claim->buyer_user_id === $buyerId
                ? $this->receiptStatus((string) $claim->status)
                : 'این تصویر قابل ثبت نیست. لطفاً تصویر رسید معتبر دیگری بفرستید.';
        }
        if (! Schema::hasTable('billing_topup_photos')) {
            return null;
        }
        $topup = DB::table('billing_topup_photos as photos')
            ->join('billing_topups as topups', 'topups.id', '=', 'photos.topup_id')
            ->join('billing_wallets as wallets', 'wallets.id', '=', 'topups.wallet_id')
            ->where('photos.photo_fingerprint', $fingerprint)->first(['wallets.user_id', 'topups.status']);

        if ($topup === null) {
            return null;
        }

        return (int) $topup->user_id === $buyerId
            ? $this->receiptStatus((string) $topup->status)
            : 'این تصویر قابل ثبت نیست. لطفاً تصویر رسید معتبر دیگری بفرستید.';
    }

    private function receiptStatus(string $status): string
    {
        return match ($status) {
            'submitted' => 'این رسید قبلاً ثبت شده و در انتظار بررسی مدیر است. نیازی به ارسال مجدد نیست.',
            'approved' => 'این رسید قبلاً تأیید شده است. پرداخت مجدد انجام ندهید؛ وضعیت سفارش یا اعتبار را بررسی کنید.',
            'rejected' => 'این رسید قبلاً ثبت و رد شده است. وضعیت پرداخت را بررسی کنید و در صورت نیاز تصویر دیگری بفرستید.',
            default => 'این تصویر قبلاً ثبت شده است. وضعیت پرداخت را از سوابق خرید یا اعتبار من بررسی کنید.',
        };
    }

    private function actor(int $telegramId): ?TelegramActor
    {
        $actor = $this->actors->handle($telegramId);

        return $actor !== null && (in_array('member', $actor->roles, true) || in_array('reseller', $actor->roles, true))
            ? $actor : null;
    }

    /** @return Draft|null */
    private function draft(int $telegramId): ?array
    {
        /** @var Draft|null $draft */
        $draft = Cache::get($this->key($telegramId));

        return is_array($draft) && $draft['expires_at'] > now()->timestamp ? $draft : null;
    }

    /** @param Draft $draft */
    private function save(int $telegramId, array $draft): void
    {
        Cache::put($this->key($telegramId), $draft, now()->setTimestamp($draft['expires_at']));
    }

    private function key(int $telegramId): string
    {
        return TelegramBotContext::current()->cacheKey('telegram:receipt:recovery:'.$telegramId);
    }

    private function data(string $action, string $token, int $value = 0): string
    {
        return 'sales:receipt:recover:'.$action.':'.$token.':'.$value;
    }

    private function notice(Nutgram $bot, string $text): void
    {
        $keyboard = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('🛒 خرید سرویس', callback_data: 'sales:buy', style: ButtonStyle::SUCCESS))
            ->addRow(
                InlineKeyboardButton::make('🧾 سوابق خرید', callback_data: 'sales:checkout:orders'),
                InlineKeyboardButton::make('💰 اعتبار من', callback_data: 'sales:wallet'),
            )
            ->addRow(InlineKeyboardButton::make('💬 پشتیبانی', callback_data: 'sales:support'))
            ->addRow(InlineKeyboardButton::make('🏠 خانه', callback_data: 'sales:home'));
        $this->render($bot, $text, $keyboard);
    }

    private function render(Nutgram $bot, string $text, InlineKeyboardMarkup $keyboard): void
    {
        if ($bot->isCallbackQuery()) {
            TelegramUi::answerCallback($bot);
            TelegramUi::editText($bot, $text, $keyboard, 'HTML');

            return;
        }

        $bot->sendMessage(text: $text, reply_markup: $keyboard, parse_mode: 'HTML');
    }
}
