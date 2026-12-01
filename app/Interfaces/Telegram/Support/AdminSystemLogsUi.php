<?php

declare(strict_types=1);

namespace App\Interfaces\Telegram\Support;

use App\Modules\Identity\Application\ResolveTelegramActor;
use App\Modules\Provisioning\Application\SystemLogReader;
use Illuminate\Auth\Access\AuthorizationException;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;
use SergiX44\Nutgram\Telegram\Types\Internal\InputFile;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use SergiX44\Nutgram\Telegram\Types\RichMessage\InputRichMessage;
use Throwable;

final readonly class AdminSystemLogsUi
{
    public function __construct(
        private PrivateTelegramUser $private,
        private ResolveTelegramActor $actors,
        private SystemLogReader $logs,
        private MenuRenderer $menus,
    ) {}

    public function show(Nutgram $bot, string $filter, string $page, ?string $id = null): void
    {
        $data = $this->snapshot($bot);
        if ($data === null) {
            return;
        }

        $filter = in_array($filter, ['all', 'error', 'warning'], true) ? $filter : 'all';
        $items = array_values(array_filter($data['entries'], static fn (array $entry): bool => match ($filter) {
            'error' => in_array($entry['level'], ['ERROR', 'CRITICAL', 'ALERT', 'EMERGENCY'], true),
            'warning' => $entry['level'] === 'WARNING',
            default => true,
        }));
        $pages = max(1, (int) ceil(count($items) / 5));
        $current = preg_match('/\A[1-9][0-9]?\z/D', $page) === 1 ? min((int) $page, $pages) : 1;
        $back = 'syslog:list:'.$filter.':'.$current;
        $keyboard = InlineKeyboardMarkup::make();

        if ($id !== null) {
            $lines = ['گزارش دیگر در دسترس نیست.'];
            foreach ($items as $entry) {
                if ($entry['id'] === $id) {
                    $lines = [self::level($entry['level']).' · '.$entry['time'], $entry['message']];
                    if ($entry['detail'] !== '') {
                        $lines[] = $entry['detail'];
                    }
                    break;
                }
            }
            $keyboard->addRow(InlineKeyboardButton::make('◀️ بازگشت به گزارش‌ها', callback_data: $back));
            $this->render($bot, 'جزئیات گزارش', $lines, $keyboard);

            return;
        }

        $lines = [];
        foreach (array_slice($items, ($current - 1) * 5, 5) as $index => $entry) {
            $number = $index + 1;
            $lines[] = $number.'. '.self::level($entry['level']).' · '.$entry['time']."\n".mb_substr($entry['message'], 0, 170);
            $keyboard->addRow(InlineKeyboardButton::make('جزئیات '.$number, callback_data: 'syslog:view:'.$filter.':'.$current.':'.$entry['id']));
        }

        if ($lines === []) {
            $lines[] = $data['state'] === 'ok' ? 'گزارشی برای نمایش وجود ندارد.' : 'فایل گزارش فعلاً در دسترس نیست.';
        }
        $lines[] = 'صفحه '.$current.' از '.$pages.($data['truncated'] ? ' · گزارش‌های اخیر' : '');

        $keyboard->addRow(
            InlineKeyboardButton::make(($filter === 'error' ? '✓ ' : '').'خطاها', callback_data: 'syslog:list:error:1'),
            InlineKeyboardButton::make(($filter === 'warning' ? '✓ ' : '').'هشدارها', callback_data: 'syslog:list:warning:1'),
            InlineKeyboardButton::make(($filter === 'all' ? '✓ ' : '').'همه', callback_data: 'syslog:list:all:1'),
        );
        $navigation = [];
        if ($current > 1) {
            $navigation[] = InlineKeyboardButton::make('قبلی', callback_data: 'syslog:list:'.$filter.':'.($current - 1));
        }
        $navigation[] = InlineKeyboardButton::make('🔄 به‌روزرسانی', callback_data: 'syslog:list:'.$filter.':1');
        if ($current < $pages) {
            $navigation[] = InlineKeyboardButton::make('بعدی', callback_data: 'syslog:list:'.$filter.':'.($current + 1));
        }
        $keyboard->addRow(...$navigation)
            ->addRow(InlineKeyboardButton::make('⬇️ دریافت فایل گزارش‌های اخیر', callback_data: 'syslog:download'))
            ->addRow(InlineKeyboardButton::make('◀️ کنترل پنل', callback_data: 'menu:admin:control'));

        $this->render($bot, 'گزارش‌های سیستم', $lines, $keyboard);
    }

    public function download(Nutgram $bot): void
    {
        $data = $this->snapshot($bot);
        if ($data === null) {
            return;
        }
        if ($data['state'] !== 'ok' || $data['entries'] === []) {
            $bot->sendMessage(text: 'گزارشی برای دریافت وجود ندارد.');

            return;
        }

        $stream = fopen('php://temp', 'w+b');
        if ($stream === false) {
            $bot->sendMessage(text: 'دریافت فایل ناموفق بود.');

            return;
        }

        try {
            foreach (array_reverse($data['entries']) as $entry) {
                fwrite($stream, '['.$entry['time'].'] '.$entry['level'].': '.$entry['message']."\n".$entry['detail']."\n\n");
            }
            rewind($stream);
            $bot->sendDocument(
                document: InputFile::make($stream, 'laravel-recent.log'),
                caption: 'نسخه محدود و پاک‌سازی‌شده گزارش‌های اخیر',
                protect_content: true,
            );
        } catch (Throwable) {
            $bot->sendMessage(text: 'دریافت فایل ناموفق بود.');
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    /** @return array{state:string,truncated:bool,entries:list<array{id:string,time:string,level:string,message:string,detail:string}>}|null */
    private function snapshot(Nutgram $bot): ?array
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

        try {
            $data = $this->logs->handle($actor->userId);
        } catch (AuthorizationException) {
            $this->menus->denyAccess($bot);

            return null;
        } catch (Throwable) {
            $data = ['state' => 'unavailable', 'truncated' => false, 'entries' => []];
        }
        TelegramUi::answerCallback($bot);

        return $data;
    }

    /** @param list<string> $lines */
    private function render(Nutgram $bot, string $title, array $lines, InlineKeyboardMarkup $keyboard): void
    {
        $escaped = array_map(TelegramUi::escape(...), $lines);
        try {
            $html = '<h2>'.TelegramUi::escape($title).'</h2>';
            foreach ($escaped as $line) {
                $html .= '<p>'.nl2br($line, false).'</p>';
            }
            TelegramUi::editRichText($bot, new InputRichMessage(html: $html, is_rtl: true), $keyboard);

            return;
        } catch (TelegramException) {
            // Do not report transport exceptions that may contain log text.
        }

        TelegramUi::editText($bot, '<b>'.TelegramUi::escape($title)."</b>\n\n".implode("\n\n", $escaped), $keyboard, 'HTML');
    }

    private static function level(string $level): string
    {
        return match ($level) {
            'CRITICAL', 'ALERT', 'EMERGENCY' => '🔴 بحرانی',
            'ERROR' => '🔴 خطا',
            'WARNING' => '🟠 هشدار',
            default => '⚪ اطلاع',
        };
    }
}
