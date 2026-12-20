<?php

declare(strict_types=1);

namespace App\Interfaces\Telegram\Handlers;

use App\Interfaces\Telegram\Processing\TelegramBotContext;
use App\Interfaces\Telegram\Support\MenuRenderer;
use App\Interfaces\Telegram\Support\PrivateTelegramUser;
use App\Interfaces\Telegram\Support\TelegramUi;
use App\Modules\Identity\Application\ResolveTelegramActor;
use App\Modules\Sales\Application\OfficialChannelPosts;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;
use SergiX44\Nutgram\Telegram\Properties\ButtonStyle;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use SergiX44\Nutgram\Telegram\Types\RichMessage\InputRichMessage;
use Throwable;

final readonly class OfficialChannelHandler
{
    private const ROUTE = 'admin:channel:';

    public function __construct(
        private PrivateTelegramUser $private,
        private ResolveTelegramActor $actors,
        private MenuRenderer $menus,
        private OfficialChannelPosts $posts,
    ) {}

    public function show(Nutgram $bot): void
    {
        $root = $this->root($bot);
        if ($root === null) {
            return;
        }

        $this->clearDraft($bot);
        try {
            if (! $this->posts->ready()) {
                $this->render($bot, 'تنظیمات کانال فعلاً در دسترس نیست.', $this->settingsBack());

                return;
            }

            $channel = $this->posts->current();
            $count = count($this->posts->latest());
        } catch (Throwable) {
            $this->render($bot, 'تنظیمات کانال فعلاً در دسترس نیست.', $this->settingsBack());

            return;
        }

        $label = $channel === null ? 'متصل نشده' : '@'.$channel['username'];
        $buttons = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make($channel === null ? '🔗 اتصال کانال' : '✏️ تغییر کانال', callback_data: self::ROUTE.'connect'));
        if ($channel !== null) {
            $buttons->addRow(InlineKeyboardButton::make('📥 ورود مطالب قبلی', callback_data: self::ROUTE.'import'))
                ->addRow(InlineKeyboardButton::make('قطع اتصال', callback_data: self::ROUTE.'disconnect'));
        }
        $buttons->addRow(InlineKeyboardButton::make('◀️ تنظیمات', callback_data: 'admin:welcome:show'));

        $this->render($bot, "<b>📢 کانال رسمی</b>\n\nکانال: {$label}\nمطالب آماده نمایش: {$count} از ۱۰", $buttons,
            "<h3>📢 کانال رسمی</h3><table compact><tr><td>کانال</td><td>{$label}</td></tr><tr><td>مطالب آماده نمایش</td><td>{$count} از ۱۰</td></tr></table>");
    }

    public function begin(Nutgram $bot, string $mode): void
    {
        $root = $this->root($bot);
        $id = $this->private->id($bot);
        if ($root === null || $id === null || ! in_array($mode, ['connect', 'import', 'disconnect'], true)) {
            return;
        }

        try {
            if (! $this->posts->ready()) {
                $this->render($bot, 'تنظیمات کانال فعلاً در دسترس نیست.', $this->back());

                return;
            }
            $current = $this->posts->current();
            if ($mode !== 'connect' && $current === null) {
                $this->show($bot);

                return;
            }

            if ($mode === 'disconnect') {
                $draft = ['mode' => 'confirm', 'actor' => $root, 'old' => $current, 'next' => null, 'token' => bin2hex(random_bytes(16))];
                Cache::put(self::draftKey($id), $draft, now()->addMinutes(3));
                $this->render($bot, 'کانال قطع شود؟ مطالب ذخیره‌شده حذف نمی‌شوند.', $this->confirmKeyboard($draft['token']));

                return;
            }

            Cache::put(self::draftKey($id), ['mode' => $mode, 'actor' => $root, 'old' => $current], now()->addMinutes(10));
            $instruction = $mode === 'connect'
                ? 'بات فروش را به‌عنوان مدیر کانال عمومی اضافه کنید. سپس یکی از پست‌های اصلی کانال را به همین بات مدیریتی فوروارد کنید.'
                : 'حداکثر ۱۰ مطلب متنی یا دارای توضیح را از کانال رسمی به همین گفتگو فوروارد کنید. پس از پایان، دکمه بازگشت را بزنید.';
            $this->render($bot, $instruction, $this->back());
        } catch (Throwable) {
            $this->render($bot, 'عملیات فعلاً در دسترس نیست.', $this->back());
        }
    }

    /**
     * Called only after the Admin webhook secret and update receipt have been verified.
     * Accept original channel forwards (including captions) exclusively in an explicit,
     * short-lived, private root setup/import mode. Other messages keep their old routes.
     */
    public function forwarded(Request $request): bool
    {
        if (TelegramBotContext::current()->key !== TelegramBotContext::ADMIN
            || $request->input('message.forward_origin.type') !== 'channel') {
            return false;
        }

        $id = $request->input('message.from.id');
        if (! is_int($id) || $id <= 0 || $request->input('message.chat.type') !== 'private'
            || $request->input('message.chat.id') !== $id) {
            return false;
        }

        $draft = Cache::get(self::draftKey($id));
        if (! is_array($draft) || ! in_array($draft['mode'] ?? null, ['connect', 'import'], true)) {
            return false;
        }

        $actor = $this->actors->handle($id);
        if ($actor === null || ! $actor->canManageRoles() || $actor->userId !== ($draft['actor'] ?? null)) {
            Cache::forget(self::draftKey($id));

            return false;
        }

        $message = $request->input('message');
        if (! is_array($message)) {
            return false;
        }

        // No calls to Telegram from a normal or unauthorized forward.
        $bot = app(Nutgram::class);
        $channel = OfficialChannelPosts::publicChannel($request->input('message.forward_origin.chat'));
        if ($channel === null) {
            $bot->sendMessage(text: 'فقط پست اصلی یک کانال عمومی قابل استفاده است.', chat_id: $id, reply_markup: $this->back());

            return true;
        }

        if ($draft['mode'] === 'connect') {
            $token = bin2hex(random_bytes(16));
            Cache::put(self::draftKey($id), [
                'mode' => 'confirm',
                'actor' => $actor->userId,
                'old' => $draft['old'],
                'next' => $channel,
                'token' => $token,
            ], now()->addMinutes(3));
            $bot->sendMessage(text: 'اتصال کانال @'.$channel['username'].' را تأیید کنید.', chat_id: $id, reply_markup: $this->confirmKeyboard($token));

            return true;
        }

        if ($channel !== $draft['old'] || ! $this->posts->import($actor->userId, $message)) {
            $bot->sendMessage(text: 'این مطلب از کانال رسمی نیست یا عنوان قابل نمایش ندارد.', chat_id: $id, reply_markup: $this->back());

            return true;
        }

        $bot->sendMessage(text: '✅ مطلب ثبت شده است.', chat_id: $id, reply_markup: $this->back());

        return true;
    }

    public function apply(Nutgram $bot, string $token): void
    {
        $root = $this->root($bot);
        $id = $this->private->id($bot);
        if ($root === null || $id === null || preg_match('/\A[a-f0-9]{32}\z/D', $token) !== 1) {
            return;
        }

        $key = self::draftKey($id);
        try {
            $draft = Cache::lock($key.':confirm', 10)->block(2, static function () use ($key, $root, $token): ?array {
                $draft = Cache::get($key);
                if (! is_array($draft) || ($draft['mode'] ?? null) !== 'confirm'
                    || ($draft['actor'] ?? null) !== $root || ($draft['token'] ?? null) !== $token) {
                    return null;
                }
                Cache::forget($key);

                return $draft;
            });

            if ($draft === null) {
                $this->render($bot, 'این تأیید منقضی شده یا قبلاً استفاده شده است.', $this->back());

                return;
            }

            $this->posts->configure($root, $draft['old'], $draft['next']);
            $this->show($bot);
        } catch (Throwable) {
            $this->render($bot, 'تنظیمات ذخیره نشد. دوباره بررسی کنید.', $this->back());
        }
    }

    private function root(Nutgram $bot): ?int
    {
        $id = $this->private->id($bot);
        if ($id === null || TelegramBotContext::current()->key !== TelegramBotContext::ADMIN) {
            return null;
        }

        $actor = $this->actors->handle($id);
        if ($actor === null || ! $actor->canManageRoles()) {
            $this->menus->denyAccess($bot);

            return null;
        }

        return $actor->userId;
    }

    public static function draftKey(int $telegramId): string
    {
        return 'admin:channel:draft:'.$telegramId;
    }

    private function clearDraft(Nutgram $bot): void
    {
        $id = $this->private->id($bot);
        if ($id !== null) {
            Cache::forget(self::draftKey($id));
        }
    }

    private function confirmKeyboard(string $token): InlineKeyboardMarkup
    {
        return InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('✅ تأیید', callback_data: self::ROUTE.'apply:'.$token, style: ButtonStyle::SUCCESS))
            ->addRow(InlineKeyboardButton::make('◀️ انصراف', callback_data: self::ROUTE.'show'));
    }

    private function back(): InlineKeyboardMarkup
    {
        return InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('◀️ بازگشت', callback_data: self::ROUTE.'show'));
    }

    private function settingsBack(): InlineKeyboardMarkup
    {
        return InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('◀️ تنظیمات', callback_data: 'admin:welcome:show'));
    }

    private function render(Nutgram $bot, string $plain, InlineKeyboardMarkup $keyboard, ?string $rich = null): void
    {
        if ($bot->isCallbackQuery()) {
            TelegramUi::answerCallback($bot);
            if ($rich !== null) {
                try {
                    TelegramUi::editRichText($bot, new InputRichMessage(html: $rich, is_rtl: true), $keyboard);

                    return;
                } catch (TelegramException) {
                    // Keep the same snapshot and controls in the native fallback.
                }
            }

            TelegramUi::editText($bot, $plain, $keyboard, 'HTML');

            return;
        }

        $bot->sendMessage(text: $plain, reply_markup: $keyboard, parse_mode: 'HTML');
    }
}
