<?php

declare(strict_types=1);

namespace App\Interfaces\Telegram\Support;

use App\Interfaces\Telegram\Processing\TelegramBotContext;
use App\Modules\Sales\Application\OfficialChannelPosts;
use Illuminate\Support\Facades\Log;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use SergiX44\Nutgram\Telegram\Types\RichMessage\InputRichMessage;
use Throwable;

final readonly class SalesAnnouncementsUi
{
    public function __construct(
        private SalesHomeUi $home,
        private OfficialChannelPosts $posts,
    ) {}

    public function browse(Nutgram $bot): void
    {
        if (TelegramBotContext::current()->key !== TelegramBotContext::SALES
            || $this->home->navigationActor($bot) === null) {
            return;
        }

        $keyboard = InlineKeyboardMarkup::make();
        $heading = ReplyMenuLabels::SALES_ANNOUNCEMENTS;
        $notice = 'برای مشاهده مطلب، عنوان آن را انتخاب کنید.';

        try {
            $snapshot = $this->posts->snapshot();
            if ($snapshot['channel_url'] === null) {
                $notice = 'در حال حاضر کانال رسمی در دسترس نیست.';
            } else {
                if ($snapshot['items'] === []) {
                    $notice = 'هنوز مطلبی برای نمایش وجود ندارد.';
                }
                foreach ($snapshot['items'] as $item) {
                    $keyboard->addRow(InlineKeyboardButton::make(self::buttonTitle($item['title']), url: $item['url']));
                }
                $keyboard->addRow(InlineKeyboardButton::make('📣 مشاهده کانال رسمی', url: $snapshot['channel_url']));
            }
        } catch (Throwable $exception) {
            // A failed optional content read never breaks ordinary Sales actions.
            Log::warning('Official channel snapshot unavailable.', ['exception_type' => $exception::class]);
            $keyboard = InlineKeyboardMarkup::make();
            $notice = 'مطالب فعلاً در دسترس نیستند. کمی بعد دوباره تلاش کنید.';
        }

        $keyboard->addRow(InlineKeyboardButton::make('◀️ بازگشت', callback_data: 'sales:home'));

        $this->render($bot, '<h3>'.$heading.'</h3><p>'.$notice.'</p>', '<b>'.$heading."</b>\n\n".$notice, $keyboard);
    }

    private static function buttonTitle(string $title): string
    {
        $title = trim((string) preg_replace('/[\x00-\x1F\x7F\x{202A}-\x{202E}\x{2066}-\x{2069}]+/u', '', $title));

        if ($title === '') {
            return 'مشاهده مطلب';
        }

        return mb_strlen($title) > 64 ? mb_substr($title, 0, 63).'…' : $title;
    }

    private function render(Nutgram $bot, string $rich, string $plain, InlineKeyboardMarkup $keyboard): void
    {
        if ($bot->isCallbackQuery()) {
            TelegramUi::answerCallback($bot);
        }

        try {
            TelegramUi::editRichText($bot, new InputRichMessage(html: $rich, is_rtl: true), $keyboard);
        } catch (TelegramException $exception) {
            Log::warning('Official channel Rich presentation unavailable.', ['exception_type' => $exception::class]);

            // Use the same snapshot and direct URLs on Rich-incompatible clients.
            if ($bot->isCallbackQuery()) {
                TelegramUi::editText($bot, $plain, $keyboard, 'HTML');
            } else {
                $bot->sendMessage(text: $plain, reply_markup: $keyboard, parse_mode: 'HTML');
            }
        }
    }
}
