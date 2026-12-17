<?php

declare(strict_types=1);

namespace App\Interfaces\Telegram\Support;

use App\Modules\Identity\Application\ResolveTelegramActor;
use App\Modules\Identity\Application\SubscriptionViewer;
use App\Modules\Provisioning\Application\ReadResellerServiceHealth;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use SergiX44\Nutgram\Telegram\Types\RichMessage\InputRichMessage;
use Throwable;

/** On-demand small pages: no mass RW scans, no persisted provider response. */
final readonly class ResellerServiceHealthUi
{
    public function __construct(
        private PrivateTelegramUser $private,
        private ResolveTelegramActor $actors,
        private ReadResellerServiceHealth $health,
    ) {}

    public function show(Nutgram $bot, string $cursor = '0', bool $rich = true): void
    {
        $id = $this->private->id($bot);
        if ($id === null) {
            return;
        }
        if ($bot->isCallbackQuery()) {
            TelegramUi::answerCallback($bot);
        }
        $actor = $this->actors->handle($id);
        if ($actor === null || ! in_array('reseller', $actor->roles, true)) {
            $this->render($bot, 'این گزارش فقط برای نمایندگان فعال در دسترس است.', $this->back());

            return;
        }
        if (preg_match('/\A(?:0|[1-9][0-9]{0,14})\z/D', $cursor) !== 1) {
            $this->render($bot, 'صفحه انتخاب‌شده معتبر نیست.', $this->back());

            return;
        }

        try {
            $page = $this->health->handle(
                SubscriptionViewer::telegram($id),
                $cursor === '0' ? null : (int) $cursor,
                includePrevious: true,
            );
        } catch (Throwable) {
            $this->render($bot, 'گزارش وضعیت سرویس‌ها فعلاً در دسترس نیست. دوباره تلاش کنید.',
                $this->back($cursor)->addRow(InlineKeyboardButton::make('🔄 تلاش مجدد', callback_data: 'sales:health:'.$cursor)));

            return;
        }

        $lines = [
            '<b>📡 وضعیت سرویس‌های من</b>',
            '',
            '📦 کل سرویس‌های ثبت‌شده: '.$page['total'],
            '🗂 فعال در سوابق داخلی: '.$page['localActive'],
            '',
            '<b>🔎 بررسی لحظه‌ای این صفحه ('.$page['checked'].' سرویس)</b>',
            '🟢 فعال: '.$page['active'].' · 🔴 منقضی: '.$page['expired'],
            '🟠 نیازمند پیگیری: '.$page['attention'].' · ⚪ نامشخص: '.$page['unknown'],
            '⏳ انقضا تا ۳ روز (فقط این صفحه): '.$page['expiringSoon'],
            '',
        ];

        $html = '<h4>📡 وضعیت سرویس‌های من</h4>'
            .'<p>📦 ثبت‌شده در سوابق: <b>'.$page['total'].'</b>'
            .'<br>🗂 فعال در سوابق داخلی: '.$page['localActive'].'</p>'
            .'<p>🔎 نتیجه استعلام لحظه‌ای فقط برای <b>'.$page['checked'].' سرویس این صفحه</b>:'
            .'<br>🟢 فعال: '.$page['active'].' · 🔴 منقضی: '.$page['expired']
            .'<br>🟠 نیازمند پیگیری: <b>'.$page['attention'].'</b> · ⚪ نامشخص: <b>'.$page['unknown'].'</b>'
            .'<br>⏳ انقضا تا ۳ روز (فقط این صفحه): <b>'.$page['expiringSoon'].'</b></p>';
        $buttons = InlineKeyboardMarkup::make();
        if ($page['rows'] !== []) {
            $html .= '<h4>📋 وضعیت سرویس‌های این صفحه</h4><table bordered striped compact>';
        }
        if ($page['rows'] === []) {
            $html .= '<p>سرویسی در این صفحه پیدا نشد.</p>';
            $lines[] = 'سرویسی در این صفحه پیدا نشد.';
        }
        // Prioritize only the already verified rows of this page. Keep the
        // directory's cursor/order IDs and the underlying health counters intact.
        $rows = $page['rows'];
        usort($rows, static fn (array $left, array $right): int => [
            $left['remainingSeconds'] ?? PHP_INT_MAX,
            $left['action'] === '' ? 1 : 0,
        ] <=> [
            $right['remainingSeconds'] ?? PHP_INT_MAX,
            $right['action'] === '' ? 1 : 0,
        ]);
        if ($rows !== []) {
            $lines[] = 'موارد نزدیک انقضا و نیازمند پیگیری همین صفحه در اولویت نمایش‌اند.';
        }
        foreach ($rows as $index => $item) {
            $position = $index + 1;
            $remaining = $item['remainingSeconds'] === null
                ? '' : '⏳ '.self::remainingLabel($item['remainingSeconds']).' تا انقضا';
            $lines[] = '🔹 <b>'.$position.'. '.TelegramUi::escape($item['name']).'</b> · '.$item['status'];
            if ($item['action'] !== '') {
                $lines[] = '↳ '.TelegramUi::escape($item['action']);
            }
            if ($remaining !== '') {
                $lines[] = '<b>'.$remaining.'</b>';
            }
            $lines[] = '';
            $html .= '<tr><td><b>'.$position.'. '.TelegramUi::escape($item['name']).'</b></td>'
                .'<td>'.TelegramUi::escape($item['status'])
                .($item['action'] === '' ? '' : '<br>↳ '.TelegramUi::escape($item['action']))
                .($remaining === '' ? '' : '<br><b>'.$remaining.'</b>')
                .'</td></tr>';
            $buttons->addRow(InlineKeyboardButton::make('📋 جزئیات '.$position,
                callback_data: 'sales:subs:view:'.$item['orderId'].':'.$cursor));
        }

        if ($page['rows'] !== []) {
            $html .= '</table><p>موارد نزدیک انقضا و نیازمند پیگیری همین صفحه در اولویت نمایش‌اند. برای مشاهده وضعیت کامل یا بررسی تمدید، «جزئیات» هر سرویس را انتخاب کنید.</p>';
        }

        $navigation = [];
        if ($page['previousBeforeOrderId'] !== null) {
            $navigation[] = InlineKeyboardButton::make('◀️ قبلی', callback_data: 'sales:health:'.$page['previousBeforeOrderId']);
        }
        if ($page['nextBeforeOrderId'] !== null) {
            $navigation[] = InlineKeyboardButton::make('بعدی ▶️', callback_data: 'sales:health:'.$page['nextBeforeOrderId']);
        }
        if ($navigation !== []) {
            $buttons->addRow(...$navigation);
        }
        if ($rows !== []) {
            $buttons->addRow(InlineKeyboardButton::make('🔄 بررسی مجدد همین صفحه', callback_data: 'sales:health:'.$cursor));
        }
        $buttons->addRow(InlineKeyboardButton::make('◀️ بازگشت به سرویس‌ها', callback_data: 'sales:subs:list:'.$cursor));
        $lines[] = '<blockquote>آمار و انقضای نزدیک فقط برای همین صفحه است (حداکثر ۶ سرویس). '
            .'اگر استعلامی ممکن نباشد، «نامشخص» نمایش داده می‌شود؛ وضعیت داخلی به‌معنای تأیید لحظه‌ای نیست. '
            .'«نیازمند پیگیری» می‌تواند شامل سرویس فعال با حجم یا اعتبار رو به پایان باشد.</blockquote>';
        $buttons->addRow(InlineKeyboardButton::make('📊 گزارش فروش', callback_data: 'sales:report:30'),
            InlineKeyboardButton::make('🏠 خانه', callback_data: 'sales:home'));

        $text = trim(implode("\n", $lines));
        if ($rich) {
            $html .= '<details><summary>ℹ️ درباره وضعیت‌ها</summary><p>'
                .'استعلام زنده و شمارنده انقضای نزدیک فقط همین صفحه را پوشش می‌دهد (حداکثر ۶ سرویس). '
                .'اگر دریافت وضعیت ممکن نباشد، «نامشخص» نشان داده می‌شود. '
                .'فعال‌بودن در سوابق داخلی، تأیید وضعیت لحظه‌ای نیست. '
                .'نیازمند پیگیری ممکن است شامل سرویس فعالی باشد که به پایان حجم یا زمان نزدیک است.'
                .'</p></details>';
            $plainButtons = clone $buttons;
            try {
                TelegramUi::editRichText($bot, new InputRichMessage(html: $html, is_rtl: true), $buttons);
            } catch (TelegramException $exception) {
                report($exception);
                $this->render($bot, $text, $plainButtons);
            }

            return;
        }

        $this->render($bot, $text, $buttons);
    }

    /** Short approximation for the existing on-demand 72-hour window only. */
    private static function remainingLabel(int $seconds): string
    {
        if ($seconds < 60) {
            return 'کمتر از ۱ دقیقه';
        }

        // Round up the last partial minute; never display a shorter time
        // just because the network request consumed a few seconds.
        $roundedMinutes = intdiv($seconds + 59, 60);
        $days = intdiv($roundedMinutes, 1440);
        $hours = intdiv($roundedMinutes % 1440, 60);
        $minutes = $roundedMinutes % 60;
        if ($days > 0) {
            return $days.' روز'.($hours > 0 ? ' و '.$hours.' ساعت' : '');
        }
        if ($hours > 0) {
            return $hours.' ساعت'.($minutes > 0 ? ' و '.$minutes.' دقیقه' : '');
        }

        return $minutes.' دقیقه';
    }

    private function back(string $cursor = '0'): InlineKeyboardMarkup
    {
        return InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('◀️ بازگشت به سرویس‌ها', callback_data: 'sales:subs:list:'.$cursor))
            ->addRow(InlineKeyboardButton::make('📊 گزارش‌های من', callback_data: 'sales:report:30'))
            ->addRow(InlineKeyboardButton::make('🏠 خانه', callback_data: 'sales:home'));
    }

    private function render(Nutgram $bot, string $text, InlineKeyboardMarkup $keyboard): void
    {
        if ($bot->isCallbackQuery()) {
            TelegramUi::editText($bot, $text, $keyboard, 'HTML');

            return;
        }
        $bot->sendMessage(text: $text, reply_markup: $keyboard, parse_mode: 'HTML');
    }
}
