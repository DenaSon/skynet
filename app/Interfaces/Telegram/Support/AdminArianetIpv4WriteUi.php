<?php

declare(strict_types=1);

namespace App\Interfaces\Telegram\Support;

use App\Modules\Identity\Application\ResolveTelegramActor;
use App\Modules\Provisioning\Application\ChangeAdminArianetIpv4;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use SergiX44\Nutgram\Telegram\Types\RichMessage\InputRichMessage;
use Throwable;

/**
 * ARI-03D: confirmed single real IPv4 change, followed by DNS and management IP coordination.
 */
final readonly class AdminArianetIpv4WriteUi
{
    public function __construct(
        private PrivateTelegramUser $private,
        private ResolveTelegramActor $actors,
        private ChangeAdminArianetIpv4 $changes,
        private MenuRenderer $menus,
    ) {}

    public function prepare(Nutgram $bot, string $rawId, string $rawPage): void
    {
        $actor = $this->root($bot);
        if ($actor === null) {
            return;
        }
        $id = self::number($rawId, PHP_INT_MAX);
        $page = self::number($rawPage, 100);
        if ($id === null || $page === null) {
            $this->render($bot, 'شناسه سرور معتبر نیست.', self::home());

            return;
        }

        $back = self::back($id, $page);
        try {
            $prepared = $this->changes->prepare($actor, $id);
        } catch (Throwable) {
            $this->render($bot, 'آماده‌سازی درخواست ممکن نیست؛ وضعیت سرور، محدودیت‌ها و عملیات قبلی را بررسی کنید.', $back);

            return;
        }

        $p = $prepared['preview'];
        $fee = $p['freeLeft'] > 0 ? 'رایگان' : TelegramUi::tomanPersian($p['feeRials']).' تومان';
        $fields = [
            ['سرور', $p['name']],
            ['IPv4 فعلی', $p['ipv4']],
            ['هزینه تأییدشده', $fee],
            ['سهمیه رایگان', (string) $p['freeLeft']],
            ['نود مرتبط', $p['node']['name'] ?? 'ندارد'],
            ['آدرس مدیریت نود', $p['node']['address'] ?? 'ندارد'],
            ['دامنه‌های قابل تغییر', $p['standalone'] ? 'ندارد' : implode('، ', array_column($p['dnsTargets'], 'hostname'))],
        ];
        $rows = '';
        $plain = '<b>⚠️ تأیید تعویض IPv4</b>';
        foreach ($fields as [$label, $value]) {
            $rows .= '<tr><td>'.TelegramUi::escape($label).'</td><td><b>'.TelegramUi::escape($value).'</b></td></tr>';
            $plain .= "\n".TelegramUi::escape($label).': '.TelegramUi::escape($value);
        }

        $warning = ($p['standalone']
            ? 'فقط IP واقعی سرور تغییر می‌کند. وابستگی‌های خارج از دامنه مدیریت بر عهده شماست. '
            : 'این تغییر واقعی است و ممکن است هزینه و قطع موقت اتصال داشته باشد. '
                .'با همین تأیید، ابتدا IP سرور، سپس IP نود و در پایان دامنه‌های مرتبط تغییر می‌کنند. ')
            .'درخواست نامشخص هرگز خودکار تکرار نمی‌شود.';
        $buttons = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('🔴 تأیید تعویض IP و هزینه',
                callback_data: 'ari5:apply:'.$id.':'.$page.':'.$prepared['token']))
            ->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: 'ari5:cancel:'.$id.':'.$page.':'.$prepared['token']))
            ->addRow(InlineKeyboardButton::make('◀️ پیش‌نمایش', callback_data: 'ari4:preview:'.$id.':'.$page));
        $rich = '<h2>⚠️ تأیید تعویض IPv4</h2><table bordered striped compact>'.$rows.'</table>'
            .'<footer>'.TelegramUi::escape($warning).'</footer>';
        $this->render($bot, $plain."\n\n".TelegramUi::escape($warning), $buttons, $rich);
    }

    public function apply(Nutgram $bot, string $rawId, string $rawPage, string $token): void
    {
        $actor = $this->root($bot);
        if ($actor === null) {
            return;
        }
        $id = self::number($rawId, PHP_INT_MAX);
        $page = self::number($rawPage, 100);
        if ($id === null || $page === null) {
            $this->render($bot, 'درخواست معتبر نیست.', self::home());

            return;
        }

        try {
            $status = $this->changes->apply($actor, $id, $token);
        } catch (Throwable) {
            $this->render($bot, 'تأیید اجرا نشد؛ وضعیت عملیات را بررسی کنید. درخواست را تکرار نکنید.',
                self::statusBack($id, $page));

            return;
        }

        $message = match ($status['status']) {
            'accepted' => '🟡 درخواست پذیرفته شد. پس از تأیید IP جدید، هماهنگی نود و دامنه‌ها در صورت نیاز خودکار ادامه می‌یابد.',
            'failed' => 'درخواست توسط آریاسرویس رد شد. پس از بررسی علت، می‌توانید درخواست جدید ثبت کنید.',
            default => '⚠️ نتیجه درخواست قطعی نیست. از بخش وضعیت، نتیجه را بررسی کنید؛ درخواست را تکرار نکنید.',
        };
        $this->render($bot, $message, self::statusBack($id, $page));
    }

    public function cancel(Nutgram $bot, string $rawId, string $rawPage, string $token): void
    {
        $actor = $this->root($bot);
        if ($actor === null) {
            return;
        }
        $id = self::number($rawId, PHP_INT_MAX);
        $page = self::number($rawPage, 100);
        if ($id === null || $page === null) {
            $this->render($bot, 'درخواست معتبر نیست.', self::home());

            return;
        }

        try {
            $this->changes->cancel($actor, $id, $token);
            $this->render($bot, '✅ درخواست پیش از اجرا لغو شد.', self::back($id, $page));
        } catch (Throwable) {
            $this->render($bot, 'لغو درخواست ممکن نیست؛ وضعیت آن را بررسی کنید.',
                self::statusBack($id, $page));
        }
    }

    public function status(Nutgram $bot, string $rawId, string $rawPage, bool $reconcile = false): void
    {
        $actor = $this->root($bot);
        if ($actor === null) {
            return;
        }
        $id = self::number($rawId, PHP_INT_MAX);
        $page = self::number($rawPage, 100);
        if ($id === null || $page === null) {
            $this->render($bot, 'درخواست معتبر نیست.', self::home());

            return;
        }

        try {
            $row = $reconcile ? $this->changes->reconcile($actor, $id) : $this->changes->status($actor, $id);
        } catch (Throwable) {
            $this->render($bot, 'بررسی وضعیت ممکن نیست؛ از وضعیت ثبت‌شده استفاده کنید و عملیات را تکرار نکنید.',
                self::statusBack($id, $page));

            return;
        }

        $buttons = self::statusBack($id, $page);
        if ($row === null) {
            $this->render($bot, 'درخواستی برای این سرور ثبت نشده است.', $buttons);

            return;
        }

        if ($row['status'] === 'accepted') {
            $buttons = InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('🔎 بررسی نتیجه در آریاسرویس',
                    callback_data: 'ari5:reconcile:'.$id.':'.$page))
                ->addRow(InlineKeyboardButton::make('◀️ پیش‌نمایش',
                    callback_data: 'ari4:preview:'.$id.':'.$page));
        }
        if ($row['status'] === 'accepted' && $row['automatic'] && $row['owner']) {
            $buttons->addRow(InlineKeyboardButton::make('🔄 ادامه تعویض IP',
                callback_data: 'ari7:continue:'.$id.':'.$page.':'.$row['id']));
        }
        if (in_array($row['status'], ['reserved', 'uncertain', 'needs_review', 'accepted'], true)) {
            $buttons->addRow(InlineKeyboardButton::make('بررسی دستی نتیجه',
                callback_data: 'ari5:review:'.$id.':'.$page));
        }
        if ($row['status'] === 'awaiting_coordination') {
            $buttons = InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make($row['automatic'] ? '📋 پیشرفت تعویض IP' : '🌐 هماهنگی دامنه‌ها و نود', callback_data: 'ari7:status:'.$id.':'.$page))
                ->addRow(InlineKeyboardButton::make('◀️ پیش‌نمایش', callback_data: 'ari4:preview:'.$id.':'.$page));
        }
        $state = match ($row['status']) {
            'prepared' => 'در انتظار تأیید',
            'reserved', 'uncertain' => '⚠️ نتیجه نامشخص؛ نیازمند بررسی دستی',
            'accepted' => '🟡 پذیرفته‌شده؛ در انتظار نتیجه',
            'awaiting_coordination' => 'IP سرور تغییر کرده؛ وضعیت هماهنگی را مشاهده کنید',
            'completed' => '✅ تعویض IP تکمیل شد',
            'failed' => 'درخواست رد شد؛ امکان ثبت درخواست جدید وجود دارد',
            'reviewed' => 'بررسی دستی بسته شد؛ نتیجه اولیه قطعی نیست',
            'superseded' => 'عملیات قدیمی بسته شد؛ سرور یا برنامه قبلی دیگر معتبر نیست',
            'needs_review' => '⚠️ نیازمند بررسی دستی',
            'expired', 'cancelled' => 'منقضی یا لغوشده',
            default => 'وضعیت نیازمند بررسی',
        };
        $rows = self::row('وضعیت', $state)
            .self::row('IPv4 قبلی', $row['oldIpv4'])
            .self::row('IPv4 جدید', $row['newIpv4'] ?? 'هنوز تأیید نشده')
            .self::row('هزینه مبنا', TelegramUi::tomanPersian($row['feeRials']).' تومان')
            .self::row('شناسه عملیات', $row['actionId'] === null ? 'نامشخص' : (string) $row['actionId']);
        $simple = "<b>📋 وضعیت تعویض IPv4</b>\n\n"
            .'وضعیت: '.TelegramUi::escape($state)
            ."\nIPv4 قبلی: ".TelegramUi::escape($row['oldIpv4'])
            ."\nIPv4 جدید: ".TelegramUi::escape($row['newIpv4'] ?? 'هنوز تأیید نشده')
            ."\nهزینه مبنا: ".TelegramUi::tomanPersian($row['feeRials']).' تومان';
        $footer = $row['standalone']
            ? 'تنها IP سرور تغییر می‌کند؛ دسترسی واقعی به سرور جداگانه بررسی می‌شود.'
            : 'IP نود و رکوردهای DNS در همین عملیات هماهنگ و پس از تأیید خودکار تکمیل می‌شوند.';
        $rich = '<h2>📋 وضعیت تعویض IPv4</h2><table bordered striped compact>'.$rows.'</table>'
            .'<footer>'.TelegramUi::escape($footer).'</footer>';
        $this->render($bot, $simple."\n\n".TelegramUi::escape($footer), $buttons, $rich);
    }

    public function review(Nutgram $bot, string $rawId, string $rawPage): void
    {
        $actor = $this->root($bot);
        if ($actor === null) {
            return;
        }
        $id = self::number($rawId, PHP_INT_MAX);
        $page = self::number($rawPage, 100);
        if ($id === null || $page === null) {
            $this->render($bot, 'درخواست معتبر نیست.', self::home());

            return;
        }
        try {
            $review = $this->changes->reviewUnknown($actor, $id);
        } catch (Throwable) {
            $this->render($bot, 'بررسی دستی هنوز ممکن نیست. حداقل ۱۰ دقیقه از آخرین تغییر وضعیت بگذرد و هیچ عملیات معلقی در آریاسرویس نباشد.', self::statusBack($id, $page));

            return;
        }
        $warning = 'ابتدا IP فعلی و پایان عملیات را در پنل آریاسرویس بررسی کنید. این تأیید درخواست قبلی را تکرار نمی‌کند و موفقیت آن را تضمین نمی‌کند. اگر IP نود متصل تغییر کرده باشد، هماهنگی همچنان ضروری است.';
        $buttons = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('تأیید بررسی دستی', callback_data: 'ari5:close:'.$id.':'.$page.':'.$review['token']))
            ->addRow(InlineKeyboardButton::make('◀️ بازگشت', callback_data: 'ari5:status:'.$id.':'.$page));
        $rows = self::row('IP قبلی', $review['oldIp']).self::row('IP فعلی', $review['currentIp']);
        $plain = '<b>بررسی دستی تعویض IP</b>'."\nIP قبلی: ".TelegramUi::escape($review['oldIp'])
            ."\nIP فعلی: ".TelegramUi::escape($review['currentIp'])."\n\n".TelegramUi::escape($warning);
        $rich = '<h2>بررسی دستی تعویض IP</h2><table bordered striped compact>'.$rows.'</table>'
            .'<footer>'.TelegramUi::escape($warning).'</footer>';
        $this->render($bot, $plain, $buttons, $rich);
    }

    public function closeReview(Nutgram $bot, string $rawId, string $rawPage, string $token): void
    {
        $actor = $this->root($bot);
        if ($actor === null) {
            return;
        }
        $id = self::number($rawId, PHP_INT_MAX);
        $page = self::number($rawPage, 100);
        if ($id === null || $page === null) {
            $this->render($bot, 'درخواست معتبر نیست.', self::home());

            return;
        }
        try {
            $this->changes->closeUnknown($actor, $id, $token);
        } catch (Throwable) {
            $this->render($bot, 'تأیید بررسی ممکن نیست؛ وضعیت را دوباره بررسی کنید.', self::statusBack($id, $page));

            return;
        }
        $this->status($bot, $rawId, $rawPage);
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

    private function render(Nutgram $bot, string $fallback, InlineKeyboardMarkup $buttons, ?string $rich = null): void
    {
        if ($bot->isCallbackQuery()) {
            TelegramUi::answerCallback($bot);
        }
        if ($rich !== null) {
            try {
                TelegramUi::editRichText($bot, new InputRichMessage(html: $rich, is_rtl: true), $buttons);

                return;
            } catch (TelegramException) {
                // The existing authorized HTML fallback has identical controls.
            }
        }
        if ($bot->isCallbackQuery()) {
            TelegramUi::editText($bot, $fallback, $buttons, 'HTML');

            return;
        }
        $bot->sendMessage(text: $fallback, reply_markup: $buttons, parse_mode: 'HTML');
    }

    private static function row(string $label, string $value): string
    {
        return '<tr><td>'.TelegramUi::escape($label).'</td><td><b>'.TelegramUi::escape($value).'</b></td></tr>';
    }

    private static function number(string $raw, int $max): ?int
    {
        if (preg_match('/\A[1-9][0-9]*\z/D', $raw) !== 1 || strlen($raw) > strlen((string) $max)) {
            return null;
        }
        $number = filter_var($raw, FILTER_VALIDATE_INT);

        return is_int($number) && $number <= $max ? $number : null;
    }

    private static function home(): InlineKeyboardMarkup
    {
        return InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('◀️ سرورهای ابری', callback_data: 'ari2:list:1'));
    }

    private static function back(int $id, int $page): InlineKeyboardMarkup
    {
        return InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('◀️ پیش‌نمایش', callback_data: 'ari4:preview:'.$id.':'.$page));
    }

    private static function statusBack(int $id, int $page): InlineKeyboardMarkup
    {
        return InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('📋 وضعیت درخواست', callback_data: 'ari5:status:'.$id.':'.$page))
            ->addRow(InlineKeyboardButton::make('◀️ پیش‌نمایش', callback_data: 'ari4:preview:'.$id.':'.$page));
    }
}
