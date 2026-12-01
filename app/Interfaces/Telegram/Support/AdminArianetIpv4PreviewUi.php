<?php

declare(strict_types=1);

namespace App\Interfaces\Telegram\Support;

use App\Modules\Identity\Application\ResolveTelegramActor;
use App\Modules\Provisioning\Application\ChangeAdminArianetIpv4;
use App\Modules\Provisioning\Application\InspectAdminArianetIpv4Dependencies;
use App\Modules\Provisioning\Application\ManageCloudflareDns;
use App\Modules\Provisioning\Application\PreviewAdminArianetIpv4Change;
use App\Support\PersianCalendar;
use Illuminate\Support\Facades\Log;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use SergiX44\Nutgram\Telegram\Types\RichMessage\InputRichMessage;
use Throwable;

/** ARI-03A: private root-only preview; intentionally has no confirm/write button. */
final readonly class AdminArianetIpv4PreviewUi
{
    public function __construct(
        private PrivateTelegramUser $private,
        private ResolveTelegramActor $actors,
        private PreviewAdminArianetIpv4Change $preview,
        private ChangeAdminArianetIpv4 $changes,
        private InspectAdminArianetIpv4Dependencies $dependencies,
        private ManageCloudflareDns $dns,
        private MenuRenderer $menus,
    ) {}

    public function show(Nutgram $bot, string $requestedId, string $requestedPage): void
    {
        $root = $this->root($bot);
        if ($root === null) {
            return;
        }

        // Acknowledge before any potentially slow provider request.
        try {
            TelegramUi::answerCallback($bot, 'در حال دریافت پیش‌نمایش…');
        } catch (Throwable $exception) {
            Log::warning('Cloud IPv4 preview acknowledgement failed.', ['exception_type' => $exception::class]);
        }

        $id = self::number($requestedId, PHP_INT_MAX);
        $page = self::number($requestedPage, 100);
        if ($id === null || $page === null) {
            $this->render($bot, 'انتخاب سرور معتبر نیست.', self::backToList());

            return;
        }

        $buttons = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('🔄 تازه‌سازی', callback_data: 'ari4:preview:'.$id.':'.$page))
            ->addRow(InlineKeyboardButton::make('◀️ جزئیات سرور', callback_data: 'ari2:view:'.$id.':'.$page));
        $operation = null;
        $journalAvailable = true;
        try {
            $operation = $this->changes->status($root, $id);
        } catch (Throwable $exception) {
            $journalAvailable = false;
            Log::warning('Cloud IPv4 preview status unavailable.', ['exception_type' => $exception::class]);
        }
        $matchIp = ($operation['status'] ?? null) === 'awaiting_coordination'
            && is_string($operation['oldIpv4'] ?? null) ? $operation['oldIpv4'] : null;
        try {
            $result = $this->preview->handle($root, $id, $matchIp);
        } catch (Throwable $exception) {
            Log::warning('Cloud IPv4 preview read failed.', ['exception_type' => $exception::class]);
            $this->render($bot, 'دریافت پیش‌نمایش تعویض IP ممکن نیست؛ دوباره تلاش کنید.', $buttons);

            return;
        }

        if (is_string($result['ipv4'])) {
            $buttons = InlineKeyboardMarkup::make()
                ->addRow(TelegramUi::copy($result['ipv4'], '📋 کپی IPv4 فعلی'))
                ->addRow(InlineKeyboardButton::make('🔄 تازه‌سازی', callback_data: 'ari4:preview:'.$id.':'.$page))
                ->addRow(InlineKeyboardButton::make('◀️ جزئیات سرور', callback_data: 'ari2:view:'.$id.':'.$page));
        }

        $buttons->addRow(InlineKeyboardButton::make('🔎 بررسی دامنه‌ها و اتصال‌ها',
            callback_data: 'ari6:impact:'.$id.':'.$page));

        // A confirmed target list is required before offering a real write.
        $impact = null;
        $standalone = false;
        try {
            $impact = $this->dependencies->inspectPreview($root, $id, $result, $matchIp, minimalNodeIdentity: true);
            $standalone = $result['nodeUuid'] === null && $impact['standalone'] === true
                && $impact['oldIp'] === $result['ipv4'];
            if ($journalAvailable
                && ! in_array($operation['status'] ?? null, ['reserved', 'accepted', 'uncertain', 'needs_review', 'awaiting_coordination'], true)
                && $this->changes->enabled($standalone)
                && $impact['ready'] === true
                && ($standalone || ($this->dns->wizardEnabled() && $impact['dns'] !== []))
                && $result['status'] === 'running' && $result['changeAllowed'] === true
                && $result['pending'] === false && is_int($result['freeLeft'])
                && ($result['freeLeft'] > 0 || ($result['freeLeft'] === 0 && is_int($result['feeRials']) && $result['feeRials'] > 0))) {
                $buttons->addRow(InlineKeyboardButton::make('🔴 تعویض واقعی IP',
                    callback_data: 'ari5:begin:'.$id.':'.$page));
            }
        } catch (Throwable $exception) {
            Log::warning('Cloud IPv4 preview dependency read failed.', ['exception_type' => $exception::class]);
        }

        if ($operation !== null) {
            $buttons->addRow(InlineKeyboardButton::make('📋 وضعیت درخواست تعویض',
                callback_data: 'ari5:status:'.$id.':'.$page));
        }

        $node = $result['node'];
        $dns = $result['dns'];
        $fields = [
            ['سرور', $result['name']],
            ['وضعیت', $result['status'] === 'running' ? '🟢 روشن' : '⚠️ '.self::safe($result['status'])],
            ['IPv4 فعلی', $result['ipv4'] ?? 'نامشخص'],
            ['امکان تعویض', self::yesNo($result['changeAllowed'])],
            ['عملیات معلق', self::yesNo($result['pending'])],
            ['تعویض رایگان باقی‌مانده', self::count($result['freeLeft'])],
            ['تعداد تعویض انجام‌شده', self::count($result['changeUsed'])],
            ['هزینه تعویض بعدی', self::fee($result)],
            ['نود مرتبط', $node === null
                ? ($result['nodeUuid'] === null
                    ? (($result['nodeResolution']['state'] ?? null) === 'ambiguous' ? 'چند نود تطبیق دارند' : 'شناسایی نشد')
                    : 'اطلاعات نود در دسترس نیست')
                : $node['name']],
            ['روش شناسایی نود', self::nodeResolution($result['nodeResolution']['state'] ?? 'unmatched')],
            ['آدرس مدیریت نود', $node['address'] ?? 'نامشخص'],
            ['تطبیق آدرس نود', self::nodeStatus($result['nodeState'])],
            ['DNS مدیریت نود', self::dnsStatus($dns['state'])],
            ['دامنه‌های قابل تغییر', $impact !== null && $impact['ready'] && $impact['dns'] !== []
                ? implode('، ', array_column($impact['dns'], 'hostname')) : 'نیازمند بررسی'],
        ];

        if ($standalone) {
            $fields = array_slice($fields, 0, 8);
            $fields[] = ['نوع سرور', 'مستقل'];
            $fields[] = ['وابستگی نود و دامنه‌های مدیریت‌شده', 'شناسایی نشد'];
        }

        if ($dns['name'] !== null) {
            $fields[] = ['نام رکورد A', $dns['name']];
            $fields[] = ['IPv4 رکورد A', $dns['ipv4']];
            $fields[] = ['حالت Cloudflare', $dns['proxied'] === true ? 'Proxied' : 'DNS Only'];
        }

        $warnings = [];
        if ($impact === null) {
            $warnings[] = 'بررسی دامنه‌ها و اتصال‌ها در دسترس نیست؛ دوباره تلاش کنید.';
        } elseif (! $impact['ready']) {
            $warnings[] = 'دامنه‌ها یا انتساب اتصال‌ها نیازمند بررسی‌اند؛ تغییر IP فعلاً مجاز نیست.';
        }
        if (! $journalAvailable) {
            $warnings[] = 'وضعیت درخواست قبلی در دسترس نیست؛ پیش‌نمایش را تازه‌سازی کنید.';
        }
        if (! $standalone && ! $this->dns->wizardEnabled()) {
            $warnings[] = 'مجوز تغییر DNS غیرفعال است؛ ابتدا آن را در تنظیمات سرویس فعال کنید.';
        }
        if ($result['ipv4'] === null || $result['changeAllowed'] !== true || $result['pending'] !== false) {
            $warnings[] = 'امکان اجرای تعویض IP در این لحظه تأیید نشده است.';
        }
        if ($result['freeLeft'] === null || ($result['freeLeft'] === 0 && $result['feeRials'] === null)) {
            $warnings[] = 'سهمیه یا هزینه نیازمند بررسی مجدد است.';
        }
        if (($result['nodeResolution']['state'] ?? null) === 'ambiguous') {
            $warnings[] = 'چند نود با IP یا دامنه فعلی تطبیق دارند؛ تا رفع ابهام تعویض IP مجاز نیست.';
        }
        if (($result['nodeResolution']['state'] ?? null) === 'unavailable'
            || ($result['nodeResolution']['nodeInventoryAvailable'] ?? true) !== true) {
            $warnings[] = 'موجودی نودها برای شناسایی خودکار در دسترس نیست.';
        }
        if (($result['nodeResolution']['mappingConflict'] ?? false) === true) {
            $warnings[] = 'نود بر اساس IP و DNS زنده شناسایی شد، اما انتساب ثبت‌شده قبلی با آن متفاوت است.';
        }
        if (! $standalone && $result['nodeState'] !== 'ip_match'
            && ! ($result['nodeState'] === 'hostname' && $dns['state'] === 'match')) {
            $warnings[] = 'ارتباط نود با IPv4 فعلی به‌طور کامل تأیید نشده است.';
        }
        if ($result['nodeState'] === 'ip_match') {
            $warnings[] = 'نود از IP مستقیم استفاده می‌کند؛ آدرس مدیریتی آن پس از تعویض هماهنگ خواهد شد.';
        }
        if ($result['nodeState'] === 'hostname' && $dns['state'] === 'match') {
            $warnings[] = 'دامنه فعلی حفظ می‌شود و آدرس مدیریتی نود به IP جدید تغییر می‌کند.';
        }

        $rows = '';
        $plain = '<b>🔎 پیش‌نمایش تعویض IPv4</b>'."\n\n";
        foreach ($fields as [$label, $value]) {
            $rows .= '<tr><td>'.TelegramUi::escape($label).'</td><td><b>'
                .TelegramUi::escape($value).'</b></td></tr>';
            $plain .= TelegramUi::escape($label).': '.TelegramUi::escape($value)."\n";
        }

        $warningRich = '';
        foreach ($warnings as $warning) {
            $warningRich .= '<p>⚠️ '.TelegramUi::escape($warning).'</p>';
            $plain .= "\n⚠️ ".TelegramUi::escape($warning);
        }

        $notice = $standalone
            ? 'فقط IP سرور در آریاسرویس تغییر می‌کند. وابستگی‌های خارج از دامنه مدیریت بر عهده شماست. این صفحه فقط پیش‌نمایش است.'
            : 'پس از تأیید، IP واقعی سرور تغییر می‌کند و دامنه‌های شناسایی‌شده در Cloudflare '
            .'و آدرس مدیریتی نود هماهنگ می‌شوند؛ اتصال کاربران ممکن است موقتاً قطع شود. '
            .'این صفحه فقط پیش‌نمایش است.';
        $rich = '<h2>🔎 پیش‌نمایش تعویض IPv4</h2>'
            .'<p>آریاسرویس · اطلاعات زمان درخواست</p>'
            .'<table bordered striped compact>'.$rows.'</table>'
            .$warningRich.'<footer>🔒 '.TelegramUi::escape($notice).'</footer>';

        $this->render($bot, $plain."\n\n🔒 ".TelegramUi::escape($notice), $buttons, $rich);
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
        if ($rich !== null) {
            try {
                TelegramUi::editRichText($bot, new InputRichMessage(html: $rich, is_rtl: true), $buttons);

                return;
            } catch (TelegramException) {
                // Preserve the same bounded view and buttons for HTML-only clients.
            }
        }
        if ($bot->isCallbackQuery()) {
            try {
                TelegramUi::editText($bot, $fallback, $buttons, 'HTML');

                return;
            } catch (TelegramException $exception) {
                // A definite rejection of the edit target permits a fresh message.
                // Do not resend on an ambiguous transport or server failure.
                $description = strtolower($exception->getMessage());
                if ($exception->getCode() !== 400
                    || (! str_contains($description, 'message to edit not found')
                        && ! str_contains($description, "message can't be edited")
                        && ! str_contains($description, 'message identifier is not specified'))) {
                    throw $exception;
                }
            }
        }
        $bot->sendMessage(text: $fallback, reply_markup: $buttons, parse_mode: 'HTML');
    }

    private static function backToList(): InlineKeyboardMarkup
    {
        return InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('◀️ سرورهای ابری', callback_data: 'ari2:list:1'));
    }

    private static function number(string $requested, int $max): ?int
    {
        if (preg_match('/\A[1-9][0-9]*\z/D', $requested) !== 1
            || strlen($requested) > strlen((string) $max)) {
            return null;
        }
        $value = filter_var($requested, FILTER_VALIDATE_INT);

        return is_int($value) && $value <= $max ? $value : null;
    }

    private static function safe(string $value): string
    {
        return mb_substr(trim((string) preg_replace('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]+/u', ' ', $value)), 0, 48);
    }

    private static function count(?int $count): string
    {
        return $count === null ? 'نامشخص' : PersianCalendar::number(number_format($count));
    }

    private static function yesNo(?bool $state): string
    {
        return $state === null ? 'نامشخص' : ($state ? 'بله' : 'خیر');
    }

    /** @param array<string,mixed> $preview */
    private static function fee(array $preview): string
    {
        if (is_int($preview['freeLeft']) && $preview['freeLeft'] > 0) {
            return 'رایگان';
        }

        return is_int($preview['feeRials'])
            ? TelegramUi::tomanPersian($preview['feeRials']).' تومان'
            : 'نامشخص';
    }

    private static function nodeStatus(string $state): string
    {
        return match ($state) {
            'ip_match' => '✅ IP یکسان',
            'ip_mismatch' => '⚠️ IP متفاوت',
            'hostname' => '🌐 آدرس دامنه‌ای',
            'ambiguous' => '⚠️ چند نود تطبیق دارند',
            'unlinked' => 'اتصال ثبت نشده',
            default => 'نیازمند بررسی',
        };
    }

    private static function nodeResolution(string $state): string
    {
        return match ($state) {
            'direct_ip' => 'تطبیق خودکار با IP',
            'cloudflare_dns' => 'تطبیق خودکار با Cloudflare',
            'saved_mapping' => 'انتساب ثبت‌شده قبلی',
            'ambiguous' => 'چند تطبیق؛ نیازمند بررسی',
            'unavailable' => 'موجودی در دسترس نیست',
            default => 'تطبیق پیدا نشد',
        };
    }

    private static function dnsStatus(string $state): string
    {
        return match ($state) {
            'match' => '✅ رکورد A مطابق IP فعلی',
            'mismatch' => '⚠️ رکورد A با IP فعلی متفاوت است',
            'not_applicable' => 'آدرس مدیریت نود IP مستقیم است',
            default => '⚠️ رکورد قابل تأیید نیست',
        };
    }
}
