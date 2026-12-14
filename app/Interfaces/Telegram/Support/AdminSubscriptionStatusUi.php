<?php

declare(strict_types=1);

namespace App\Interfaces\Telegram\Support;

use App\Interfaces\Telegram\Notifications\DispatchTelegramNotification;
use App\Modules\Identity\Application\ResolveTelegramActor;
use App\Modules\Provisioning\Application\ManageFulfilledSubscriptionStatus;
use App\Modules\Provisioning\Jobs\ChangeFulfilledSubscriptionStatusJob;
use App\Modules\Sales\Application\AdminSubscriptionLinkResend;
use App\Support\PersianCalendar;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;
use SergiX44\Nutgram\Telegram\Properties\ButtonStyle;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use SergiX44\Nutgram\Telegram\Types\RichMessage\InputRichMessage;
use Throwable;

/** MVP-04: tiny private Super Admin status action on existing fulfilled orders. */
final readonly class AdminSubscriptionStatusUi
{
    public function __construct(
        private PrivateTelegramUser $private,
        private ResolveTelegramActor $actors,
        private ManageFulfilledSubscriptionStatus $statuses,
        private AdminSubscriptionLinkResend $resends,
        private MenuRenderer $menus,
    ) {}

    public function view(Nutgram $bot, string $id): void
    {
        $root = $this->root($bot);
        if ($root === null) {
            return;
        }
        $order = $this->id($id);
        if ($order === null) {
            $this->render($bot, 'سفارش معتبر نیست.', $this->back(0));

            return;
        }
        try {
            $state = $this->statuses->status($root, $order);
        } catch (Throwable) {
            $this->render($bot, 'این اشتراک در دسترس نیست.', $this->back($order));

            return;
        }

        $labels = [
            'active' => '🟢 فعال',
            'disabled' => '⏸️ غیرفعال',
            'review' => '🟡 نیازمند بررسی',
            'unavailable' => '⚪ قابل بررسی نیست',
        ];
        $message = '🔌 مدیریت اشتراک #'.$order."\n\nوضعیت: ".$labels[$state];
        $buttons = InlineKeyboardMarkup::make();

        if ($state === 'review') {
            $message .= "\n\nنتیجه درخواست قبلی نامشخص است؛ فقط وضعیت آن بررسی می‌شود.";
            $buttons->addRow(InlineKeyboardButton::make(
                '🔎 بررسی نتیجه', callback_data: 'full:service:check:'.$order,
            ));
        } elseif (config('services.remnawave.writes_enabled') === true) {
            if ($state === 'active') {
                $buttons->addRow(InlineKeyboardButton::make(
                    '⏸️ غیرفعال‌سازی', callback_data: 'full:service:prepare:'.$order.':disable',
                ));
            } elseif ($state === 'disabled') {
                $buttons->addRow(InlineKeyboardButton::make(
                    '✅ فعال‌سازی مجدد', callback_data: 'full:service:prepare:'.$order.':enable',
                ));
            }
        } else {
            $message .= "\n\nتغییر وضعیت سرویس فعلاً غیرفعال است.";
        }

        if ($state === 'unavailable') {
            $message .= "\n\nبرای مشاهده وضعیت دوباره تلاش کنید.";
        }
        if ($state === 'active') {
            $buttons->addRow(InlineKeyboardButton::make(
                '📨 ارسال مجدد لینک اتصال', callback_data: 'full:service:resend:'.$order,
            ));
        }

        $buttons->addRow(InlineKeyboardButton::make(
            '🕘 تاریخچه عملیات', callback_data: 'full:service:history:'.$order.':1',
        ));
        $buttons->addRow(InlineKeyboardButton::make(
            '🔄 تازه‌سازی', callback_data: 'full:service:view:'.$order,
        ))->addRow(InlineKeyboardButton::make(
            '◀️ سفارش', callback_data: 'full:view:'.$order,
        ));
        // Keep the existing fulfillment return path and also provide a simple
        // way back to the customer's support profile.
        $buyer = DB::table('sales_orders')->where('id', $order)->value('buyer_user_id');
        if (is_numeric($buyer) && (int) $buyer > 0) {
            $buttons->addRow(InlineKeyboardButton::make(
                '👤 پرونده مشتری', callback_data: 'users:profile:'.(int) $buyer.':1:a',
            ));
        }
        $this->render($bot, $message, $buttons);
    }

    public function prepare(Nutgram $bot, string $id, string $mode): void
    {
        $root = $this->root($bot);
        if ($root === null) {
            return;
        }
        $order = $this->id($id);
        if ($order === null || ! in_array($mode, ['enable', 'disable'], true)) {
            $this->render($bot, 'درخواست معتبر نیست.', $this->back(0));

            return;
        }
        try {
            $this->statuses->authorizeChange($root, $order, $mode);
        } catch (Throwable) {
            $this->render($bot, 'وضعیت اشتراک تغییر کرده یا این عملیات ممکن نیست.', $this->back($order));

            return;
        }

        $token = bin2hex(random_bytes(16));
        Cache::put($this->key($root, $token), [
            'order' => $order,
            'mode' => $mode,
        ], now()->addMinutes(3));

        $label = $mode === 'disable' ? 'غیرفعال‌سازی' : 'فعال‌سازی مجدد';
        $this->render($bot,
            '📝 دلیل '.$label.' سرویس سفارش #'.$order.' را انتخاب کنید:',
            InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('درخواست مشتری', callback_data: 'full:service:reason:'.$token.':customer'))
                ->addRow(InlineKeyboardButton::make('بررسی پشتیبانی', callback_data: 'full:service:reason:'.$token.':support'))
                ->addRow(InlineKeyboardButton::make('سایر', callback_data: 'full:service:reason:'.$token.':other'))
                ->addRow(InlineKeyboardButton::make('◀️ بازگشت', callback_data: 'full:service:view:'.$order)),
        );
    }

    public function reason(Nutgram $bot, string $token, string $reason): void
    {
        $root = $this->root($bot);
        if ($root === null) {
            return;
        }
        if (preg_match('/\A[a-f0-9]{32}\z/D', $token) !== 1
            || ! in_array($reason, ['customer', 'support', 'other'], true)) {
            $this->render($bot, 'درخواست معتبر نیست.', $this->back(0));

            return;
        }

        $key = $this->key($root, $token);
        $state = Cache::lock($key.':lock', 10)->block(2, static function () use ($key, $reason): mixed {
            $value = Cache::get($key);
            if (! is_array($value) || (isset($value['reason']) && $value['reason'] !== $reason)) {
                return null;
            }
            $value['reason'] = $reason;
            Cache::put($key, $value, now()->addMinutes(3));

            return $value;
        });

        if (! is_array($state) || ! is_int($state['order'] ?? null)
            || ! in_array($state['mode'] ?? null, ['enable', 'disable'], true)) {
            $this->render($bot, 'این درخواست منقضی شده یا قبلاً ثبت شده است.', $this->back(0));

            return;
        }

        $order = $state['order'];
        try {
            $this->statuses->authorizeChange($root, $order, $state['mode']);
        } catch (Throwable) {
            $this->render($bot, 'وضعیت اشتراک تغییر کرده یا این عملیات ممکن نیست.', $this->back($order));

            return;
        }

        $label = $state['mode'] === 'disable' ? 'غیرفعال‌سازی' : 'فعال‌سازی مجدد';
        $this->render($bot,
            '⚠️ تأیید نهایی'."\n\n".$label.' اشتراک سفارش #'.$order."\n".'دلیل: '.self::reasonLabel($reason)."\n\nآیا مطمئن هستید؟",
            InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('✅ تأیید', callback_data: 'full:service:apply:'.$token))
                ->addRow(InlineKeyboardButton::make('◀️ بازگشت', callback_data: 'full:service:view:'.$order)),
        );
    }

    public function apply(Nutgram $bot, string $token): void
    {
        $root = $this->root($bot);
        if ($root === null) {
            return;
        }
        if (preg_match('/\A[a-f0-9]{32}\z/D', $token) !== 1) {
            $this->render($bot, 'درخواست معتبر نیست.', $this->back(0));

            return;
        }

        $key = $this->key($root, $token);
        $state = Cache::lock($key.':lock', 10)->block(2, static function () use ($key): mixed {
            $value = Cache::get($key);
            if (is_array($value)) {
                Cache::forget($key);
            }

            return $value;
        });

        if (! is_array($state) || ! is_int($state['order'] ?? null)
            || ! in_array($state['mode'] ?? null, ['enable', 'disable'], true)
            || ! in_array($state['reason'] ?? null, ['customer', 'support', 'other'], true)) {
            $this->render($bot, 'این تأیید قبلاً استفاده شده یا منقضی است.', $this->back(0));

            return;
        }

        $order = $state['order'];
        try {
            $this->statuses->authorizeChange($root, $order, $state['mode']);
            ChangeFulfilledSubscriptionStatusJob::dispatch(
                $order,
                $root,
                $state['mode'],
                'mvp04:'.$order.':'.$token,
                $state['reason'],
            );
            $this->render($bot,
                '✅ درخواست ثبت شد. نتیجه را کمی بعد بررسی کنید.',
                $this->back($order),
            );
        } catch (Throwable) {
            $this->render($bot, 'ثبت درخواست ممکن نشد. وضعیت را دوباره بررسی کنید.', $this->back($order));
        }
    }

    public function history(Nutgram $bot, string $id, string $page): void
    {
        $root = $this->root($bot);
        if ($root === null) {
            return;
        }
        $order = $this->id($id);
        if ($order === null || ! ctype_digit($page) || (int) $page < 1 || (int) $page > 1000) {
            $this->render($bot, 'درخواست معتبر نیست.', $this->back(0));

            return;
        }

        try {
            $history = $this->statuses->history($root, $order, (int) $page);
        } catch (Throwable) {
            $this->render($bot, 'دریافت تاریخچه این سرویس ممکن نیست.', $this->back($order));

            return;
        }

        $lines = ['🕘 تاریخچه عملیات سرویس #'.$order, '',
            'فقط تغییرات وضعیت ثبت‌شده از بات مدیریت نمایش داده می‌شوند.', ''];
        $richRows = '';
        if ($history['items'] === []) {
            $lines[] = 'عملیات مدیریتی ثبت‌شده‌ای در این صفحه وجود ندارد.';
        }
        foreach ($history['items'] as $item) {
            $action = $item->kind === 'disable' ? '⏸️ غیرفعال‌سازی' : '✅ فعال‌سازی مجدد';
            $result = match ($item->state) {
                'completed' => 'تأییدشده',
                'needs_review' => 'نیازمند بررسی',
                default => 'نتیجه هنوز قطعی نیست',
            };
            $before = match ($item->preflight_status) {
                'ACTIVE' => 'فعال',
                'DISABLED' => 'غیرفعال',
                default => 'ثبت نشده',
            };
            $when = PersianCalendar::utcDateTime((string) $item->created_at);
            $manager = $item->actor_user_id === null ? 'در سوابق قبلی ثبت نشده' : '#'.(int) $item->actor_user_id;
            $reason = self::reasonLabel($item->reason_code);
            $lines[] = $action.' · '.$result;
            $lines[] = 'زمان: '.$when;
            $lines[] = 'مدیر: '.$manager;
            $lines[] = 'دلیل: '.$reason;
            $lines[] = 'وضعیت هنگام بررسی: '.$before;
            $lines[] = '';
            $richRows .= '<tr><td>'.$action.'</td><td><b>'.$result.'</b>'
                .'<p>زمان: '.$when.'</p>'
                .'<p>مدیر: '.$manager.'</p>'
                .'<p>دلیل: '.$reason.'</p>'
                .'<p>وضعیت هنگام بررسی: '.$before.'</p></td></tr>';
        }

        $keyboard = InlineKeyboardMarkup::make();
        $navigation = [];
        if ($history['page'] > 1) {
            $navigation[] = InlineKeyboardButton::make('◀️ قبلی', callback_data: 'full:service:history:'.$order.':'.($history['page'] - 1));
        }
        if ($history['hasNext']) {
            $navigation[] = InlineKeyboardButton::make('بعدی ▶️', callback_data: 'full:service:history:'.$order.':'.($history['page'] + 1));
        }
        if ($navigation !== []) {
            $keyboard->addRow(...$navigation);
        }
        $keyboard->addRow(InlineKeyboardButton::make('◀️ وضعیت اشتراک', callback_data: 'full:service:view:'.$order));

        $rich = '<h2>🕘 تاریخچه عملیات سرویس #'.$order.'</h2>'
            .'<p>فقط تغییرات وضعیت ثبت‌شده از بات مدیریت نمایش داده می‌شوند.</p>'
            .($history['items'] === []
                ? '<p>عملیات مدیریتی ثبت‌شده‌ای در این صفحه وجود ندارد.</p>'
                : '<table bordered striped compact>'.$richRows.'</table>')
            .'<footer>اطلاعات ثبت‌نشده در سوابق قدیمی قابل بازیابی نیست.</footer>';

        if ($bot->isCallbackQuery()) {
            TelegramUi::answerCallback($bot);
        }
        try {
            TelegramUi::editRichText($bot, new InputRichMessage(html: $rich, is_rtl: true), $keyboard);

            return;
        } catch (TelegramException $exception) {
            report($exception);
            // Native fallback preserves the exact authorized history and buttons.
            if ($bot->isCallbackQuery()) {
                TelegramUi::editText($bot, implode("\n", $lines), $keyboard);

                return;
            }
            $bot->sendMessage(text: implode("\n", $lines), reply_markup: $keyboard);
        }
    }

    private static function reasonLabel(?string $reason): string
    {
        return match ($reason) {
            'customer' => 'درخواست مشتری',
            'support' => 'بررسی پشتیبانی',
            'bank_receipt' => 'اصلاح رسید بانکی',
            'other' => 'سایر',
            default => 'ثبت نشده',
        };
    }

    public function check(Nutgram $bot, string $id): void
    {
        $root = $this->root($bot);
        if ($root === null) {
            return;
        }
        $order = $this->id($id);
        if ($order === null) {
            $this->render($bot, 'درخواست معتبر نیست.', $this->back(0));

            return;
        }
        try {
            $this->statuses->authorizeReconcile($root, $order);
            ChangeFulfilledSubscriptionStatusJob::dispatch($order, $root, 'reconcile');
            $this->render($bot,
                '✅ بررسی وضعیت درخواست شد. نتیجه را کمی بعد تازه‌سازی کنید.',
                $this->back($order),
            );
        } catch (Throwable) {
            $this->render($bot, 'بررسی وضعیت این اشتراک فعلاً ممکن نیست.', $this->back($order));
        }
    }

    public function prepareResend(Nutgram $bot, string $id): void
    {
        $root = $this->root($bot);
        if ($root === null) {
            return;
        }
        $order = $this->id($id);
        if ($order === null) {
            $this->render($bot, 'سفارش معتبر نیست.', $this->back(0));

            return;
        }
        try {
            if (! $this->resends->canRequest($root, $order)) {
                throw new \RuntimeException('Subscription link resend is unavailable.');
            }
        } catch (Throwable) {
            $this->render($bot,
                'ارسال مجدد در حال حاضر ممکن نیست؛ وضعیت سرویس و ارتباط مشتری با بات فروش را بررسی کنید.',
                $this->back($order),
            );

            return;
        }

        $token = bin2hex(random_bytes(16));
        Cache::put($this->resendKey($root, $token), $order, now()->addMinutes(3));
        $this->render($bot,
            '⚠️ تأیید ارسال مجدد لینک اتصال'."\n\n"
                .'لینک اشتراک سفارش #'.$order.' از طریق بات فروش برای مشتری ارسال می‌شود.'
                ."\n\nآیا تأیید می‌کنید؟",
            InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make(
                    '✅ تأیید و ارسال',
                    callback_data: 'full:service:resend-confirm:'.$token,
                    style: ButtonStyle::SUCCESS,
                ))
                ->addRow(InlineKeyboardButton::make(
                    '◀️ انصراف', callback_data: 'full:service:view:'.$order,
                )),
        );
    }

    public function applyResend(Nutgram $bot, string $token): void
    {
        $root = $this->root($bot);
        if ($root === null) {
            return;
        }
        if (preg_match('/\\A[a-f0-9]{32}\\z/D', $token) !== 1) {
            $this->render($bot, 'تأیید معتبر نیست.', $this->back(0));

            return;
        }

        $key = $this->resendKey($root, $token);
        $cachedOrder = Cache::lock($key.':lock', 10)->block(2, static function () use ($key): mixed {
            return Cache::pull($key);
        });
        $order = match (true) {
            is_int($cachedOrder) => $cachedOrder,
            is_string($cachedOrder) && preg_match('/\\A[1-9][0-9]{0,14}\\z/D', $cachedOrder) === 1 => (int) $cachedOrder,
            default => null,
        };
        if ($order === null || $order < 1) {
            $this->render($bot, 'این تأیید قبلاً استفاده شده یا منقضی شده است.', $this->back(0));

            return;
        }

        try {
            if ($this->statuses->status($root, $order) !== 'active') {
                throw new \RuntimeException('Subscription is no longer active.');
            }
            $deliveryId = $this->resends->enqueue($root, $order, $token);
        } catch (Throwable) {
            $this->render($bot,
                'ارسال مجدد انجام نشد؛ وضعیت اشتراک و ارتباط مشتری با بات فروش را دوباره بررسی کنید.',
                $this->back($order),
            );

            return;
        }

        try {
            DispatchTelegramNotification::dispatch($deliveryId);
        } catch (Throwable) {
            // The durable outbox remains pending and the existing dispatcher recovers it.
        }

        $this->render($bot, '✅ درخواست ارسال مجدد لینک اتصال برای مشتری ثبت شد.', $this->back($order));
    }

    private function root(Nutgram $bot): ?int
    {
        $telegramId = $this->private->id($bot);
        if ($telegramId === null) {
            return null;
        }
        $actor = $this->actors->handle($telegramId);
        if ($actor?->canManageRoles() !== true) {
            $this->menus->denyAccess($bot);

            return null;
        }

        return $actor->userId;
    }

    private function id(string $value): ?int
    {
        return preg_match('/\A[1-9][0-9]{0,14}\z/D', $value) === 1 ? (int) $value : null;
    }

    private function resendKey(int $root, string $token): string
    {
        return 'mvp04:subscription-link-resend:'.$root.':'.$token;
    }

    private function key(int $root, string $token): string
    {
        return 'mvp04:subscription:'.$root.':'.$token;
    }

    private function back(int $order): InlineKeyboardMarkup
    {
        return InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make(
            '◀️ بازگشت', callback_data: $order > 0 ? 'full:service:view:'.$order : 'full:completed',
        ));
    }

    private function render(Nutgram $bot, string $message, InlineKeyboardMarkup $keyboard): void
    {
        if ($bot->isCallbackQuery()) {
            TelegramUi::answerCallback($bot);
            TelegramUi::editText($bot, $message, $keyboard);

            return;
        }
        $bot->sendMessage(text: $message, reply_markup: $keyboard);
    }
}
