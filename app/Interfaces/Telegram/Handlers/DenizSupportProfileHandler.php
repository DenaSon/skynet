<?php

declare(strict_types=1);

namespace App\Interfaces\Telegram\Handlers;

use App\Interfaces\Telegram\Jobs\TestDenizSupportProfile;
use App\Interfaces\Telegram\Processing\TelegramBotContext;
use App\Interfaces\Telegram\Support\MenuRenderer;
use App\Interfaces\Telegram\Support\PrivateTelegramUser;
use App\Interfaces\Telegram\Support\TelegramUi;
use App\Modules\AI\Application\DenizKnowledge;
use App\Modules\AI\Application\DenizSupportProfile;
use App\Modules\AI\Application\ModelCatalog;
use App\Modules\Identity\Application\ResolveTelegramActor;
use Illuminate\Support\Facades\Cache;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;
use SergiX44\Nutgram\Telegram\Properties\ButtonStyle;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use SergiX44\Nutgram\Telegram\Types\RichMessage\InputRichMessage;
use Throwable;

/** Private, root-only management of Business support preferences. */
final readonly class DenizSupportProfileHandler
{
    private const PREFIX = 'دستورالعمل دنیز:';

    private const ROUTE = 'admin:deniz-profile:';

    public function __construct(
        private PrivateTelegramUser $private,
        private ResolveTelegramActor $actors,
        private MenuRenderer $menus,
        private DenizSupportProfile $profiles,
        private ModelCatalog $models,
    ) {}

    public function show(Nutgram $bot): void
    {
        $root = $this->root($bot);
        if ($root === null) {
            return;
        }

        Cache::forget(DenizSupportProfile::draftKey($root));
        try {
            $profile = $this->profiles->current();
            $model = $profile['model'] === '' ? $this->models->resolve() : $profile['model'];
            $guidance = $profile['guidance'] === '' ? 'پیش‌فرض' : 'سفارشی';
        } catch (Throwable) {
            $this->notice($bot, 'تنظیمات فعلاً در دسترس نیست.');

            return;
        }

        $buttons = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('🤖 انتخاب مدل', callback_data: self::ROUTE.'models'))
            ->addRow(InlineKeyboardButton::make('✏️ ویرایش پرامپت', callback_data: self::ROUTE.'edit'))
            ->addRow(InlineKeyboardButton::make('↩️ بازگردانی دستورالعمل پیش‌فرض', callback_data: self::ROUTE.'reset'))
            ->addRow(InlineKeyboardButton::make('◀️ پشتیبانی هوشمند', callback_data: 'admin:deniz-support:show'));

        $label = TelegramUi::escape(self::modelLabel($model));
        $this->render($bot, '<b>⚙️ تنظیمات پاسخ‌گویی دنیز</b>'
            ."\n\nمدل: <b>{$label}</b>\nدستورالعمل: <b>{$guidance}</b>",
            $buttons, '<h3>⚙️ تنظیمات پاسخ‌گویی دنیز</h3><table bordered striped compact>'
            .'<tr><td>مدل</td><td>'.$label.'</td></tr><tr><td>دستورالعمل</td><td>'.$guidance.'</td></tr></table>'
            .'<footer>فقط پشتیبانی مشتریان؛ گفت‌وگوی مدیریتی بدون تغییر باقی می‌ماند.</footer>');
    }

    public function models(Nutgram $bot): void
    {
        $root = $this->root($bot);
        if ($root === null) {
            return;
        }
        Cache::forget(DenizSupportProfile::draftKey($root));

        $buttons = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('مدل پیش‌فرض', callback_data: self::ROUTE.'model:0'));
        foreach (ModelCatalog::selectable() as $index => $model) {
            $buttons->addRow(InlineKeyboardButton::make(self::modelLabel($model), callback_data: self::ROUTE.'model:'.($index + 1)));
        }
        $buttons->addRow(InlineKeyboardButton::make('◀️ بازگشت', callback_data: self::ROUTE.'show'));
        $this->render($bot, '<b>🤖 مدل پشتیبانی</b>'."\n\n".'مدل موردنظر را انتخاب کنید.', $buttons);
    }

    public function model(Nutgram $bot, string $choice): void
    {
        $root = $this->root($bot);
        if ($root === null || preg_match('/\A[0-9]\z/D', $choice) !== 1) {
            return;
        }
        $model = $choice === '0' ? '' : $this->models->selectedByNumber((int) $choice);
        if ($model === null) {
            $this->notice($bot, 'مدل انتخاب‌شده در دسترس نیست.');

            return;
        }
        $this->prepare($bot, $root, 'model', $model);
    }

    public function edit(Nutgram $bot): void
    {
        $root = $this->root($bot);
        if ($root === null) {
            return;
        }
        try {
            $old = $this->profiles->current();
            $current = $old['guidance'] === '' ? DenizKnowledge::defaultSupportGuidance() : $old['guidance'];
            Cache::put(DenizSupportProfile::draftKey($root), ['step' => 'input', 'old' => $old], now()->addMinutes(10));
            $buttons = $this->back();
            $buttons->addRow(TelegramUi::copy(self::PREFIX.' ', '📋 کپی عنوان پیام'));
            $this->render($bot, '<b>✏️ دستورالعمل پشتیبانی</b>'
                ."\n\n".TelegramUi::code($current)
                ."\n\n".'برای تغییر، متن جدید را با عبارت «'.self::PREFIX.'» شروع و ارسال کنید (حداکثر ۲۵۰۰ نویسه).'
                ."\n".'قوانین امنیتی، اطلاعات اصلی محصول و محدودیت یک سؤال ضروری برای هر مشکل ثابت هستند.', $buttons);
        } catch (Throwable) {
            $this->notice($bot, 'تنظیمات فعلاً در دسترس نیست.');
        }
    }

    public function text(Nutgram $bot, string $text): bool
    {
        // Explicit prefix avoids capturing unrelated Admin forms or normal messages.
        $text = trim($text);
        if (! str_starts_with($text, self::PREFIX)) {
            return false;
        }
        $root = $this->root($bot);
        if ($root === null) {
            return false;
        }

        $draft = Cache::get(DenizSupportProfile::draftKey($root));
        if (! is_array($draft) || ($draft['step'] ?? null) !== 'input') {
            return false;
        }
        $guidance = trim(str_replace(["\r\n", "\r"], "\n", substr($text, strlen(self::PREFIX))));
        if ($guidance === '') {
            $this->render($bot, 'متن دستورالعمل جدید را پس از عنوان وارد کنید.', $this->back());

            return true;
        }

        /** @var array{model:string,guidance:string} $old */
        $old = $draft['old'];
        $this->confirm($bot, $root, $old, [...$old, 'guidance' => $guidance]);

        return true;
    }

    public function reset(Nutgram $bot): void
    {
        $root = $this->root($bot);
        if ($root !== null) {
            $this->prepare($bot, $root, 'guidance', '');
        }
    }

    public function apply(Nutgram $bot, string $token): void
    {
        $root = $this->root($bot);
        if ($root === null || ! $this->validToken($token)) {
            return;
        }

        $key = DenizSupportProfile::draftKey($root);
        try {
            $draft = Cache::lock($key.':confirm', 10)->block(2, function () use ($root, $token, $key): ?array {
                $draft = $this->draft($root, $token);
                if ($draft !== null) {
                    Cache::forget($key);
                }

                return $draft;
            });

            if ($draft === null) {
                $this->notice($bot, 'این تأیید منقضی شده یا قبلاً استفاده شده است.');

                return;
            }

            $this->profiles->save($root, $draft['old'], $draft['next']);
            $this->notice($bot, '✅ تنظیمات ذخیره شد؛ برای پیام‌های جدید اعمال می‌شود.');
        } catch (Throwable) {
            $this->notice($bot, 'تغییر ذخیره نشد؛ وضعیت فعلی را دوباره بررسی کنید.');
        }
    }

    public function test(Nutgram $bot, string $token): void
    {
        $root = $this->root($bot);
        if ($root === null || ! $this->validToken($token)) {
            return;
        }
        $draft = $this->draft($root, $token);
        if ($draft === null) {
            $this->notice($bot, 'پیش‌نویس منقضی شده است.');

            return;
        }

        $key = TestDenizSupportProfile::resultKey($root, $token);
        $result = Cache::get($key);
        if ($result === null) {
            $connection = config('queue.default');
            $cache = config('cache.default');
            if (config('denagate_ai.enabled') !== true
                || ! is_string($connection) || ! in_array(config('queue.connections.'.$connection.'.driver'), ['database', 'redis'], true)
                || (int) config('queue.connections.'.$connection.'.retry_after') <= 45
                || ! is_string($cache) || ! in_array(config('cache.stores.'.$cache.'.driver'), ['database', 'redis'], true)) {
                $this->preview($bot, $draft, 'آزمایش در حال حاضر در دسترس نیست.');

                return;
            }

            if (! Cache::add('admin:deniz-profile:test-rate:'.$root, true, now()->addMinute())) {
                $this->preview($bot, $draft, 'برای آزمایش بعدی کمی صبر کنید.');

                return;
            }

            if (Cache::add($key, ['status' => 'pending'], now()->addMinutes(3))) {
                try {
                    TestDenizSupportProfile::dispatch($root, (int) $this->private->id($bot), $token);
                } catch (Throwable) {
                    Cache::put($key, ['status' => 'failed'], now()->addMinutes(3));
                }
            }
            $result = Cache::get($key);
        }

        $message = match (is_array($result) ? ($result['status'] ?? null) : null) {
            'ready' => 'پاسخ آزمایشی: '.(is_string($result['text'] ?? null) ? $result['text'] : ''),
            'failed' => 'آزمایش ناموفق بود. تنظیمات هنوز ذخیره نشده است.',
            default => 'آزمایش در صف است؛ برای مشاهده نتیجه دوباره دکمه آزمایش را بزنید.',
        };
        $this->preview($bot, $draft, $message);
    }

    private function prepare(Nutgram $bot, int $root, string $field, string $value): void
    {
        try {
            $old = $this->profiles->current();
            $next = $field === 'model' ? [...$old, 'model' => $value] : [...$old, 'guidance' => $value];
            $this->confirm($bot, $root, $old, $next);
        } catch (Throwable) {
            $this->notice($bot, 'تنظیمات فعلاً در دسترس نیست.');
        }
    }

    /**
     * @param  array{model:string,guidance:string}  $old
     * @param  array{model:string,guidance:string}  $next
     */
    private function confirm(Nutgram $bot, int $root, array $old, array $next): void
    {
        try {
            $this->profiles->validate($next);
        } catch (Throwable) {
            $this->notice($bot, 'دستورالعمل بیش از حد طولانی یا مدل نامعتبر است؛ دوباره بررسی کنید.');

            return;
        }
        if ($old === $next) {
            $this->show($bot);

            return;
        }
        $draft = ['step' => 'confirm', 'token' => bin2hex(random_bytes(16)), 'old' => $old, 'next' => $next];
        Cache::put(DenizSupportProfile::draftKey($root), $draft, now()->addMinutes(3));
        $this->preview($bot, $draft);
    }

    /**
     * @param  array{token:string,old:array{model:string,guidance:string},next:array{model:string,guidance:string}}  $draft
     */
    private function preview(Nutgram $bot, array $draft, ?string $result = null): void
    {
        $next = $this->profiles->effective($draft['next']);
        $buttons = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('🧪 آزمایش پاسخ', callback_data: self::ROUTE.'test:'.$draft['token']))
            ->addRow(InlineKeyboardButton::make('✅ تأیید و ذخیره', callback_data: self::ROUTE.'apply:'.$draft['token'], style: ButtonStyle::SUCCESS))
            ->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: self::ROUTE.'show'));
        $title = '<b>تأیید تنظیمات پشتیبانی</b>'."\n\nمدل: ".TelegramUi::escape(self::modelLabel($next['model']));
        if ($result !== null) {
            $title .= "\n\n".TelegramUi::escape(TestDenizSupportProfile::QUESTION)."\n\n".TelegramUi::escape($result);
        } elseif ($draft['old']['guidance'] !== $draft['next']['guidance']) {
            $title .= "\n\n".TelegramUi::code($next['guidance']);
        }
        $this->render($bot, $title."\n\n".'تغییر هنوز ذخیره نشده است.', $buttons);
    }

    /** @return array{token:string,old:array{model:string,guidance:string},next:array{model:string,guidance:string}}|null */
    private function draft(int $root, string $token): ?array
    {
        $draft = Cache::get(DenizSupportProfile::draftKey($root));
        if (! is_array($draft) || ($draft['step'] ?? null) !== 'confirm' || ($draft['token'] ?? null) !== $token) {
            return null;
        }

        /** @var array{token:string,old:array{model:string,guidance:string},next:array{model:string,guidance:string}} $draft */
        return $draft;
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

    private function validToken(string $token): bool
    {
        return preg_match('/\A[a-f0-9]{32}\z/D', $token) === 1;
    }

    private static function modelLabel(string $model): string
    {
        return match ($model) {
            'gpt-6-luna' => 'GPT-6 Luna',
            'gapgpt-deepseek-v4.1-flash' => 'DeepSeek Flash',
            'gemini-2.5-flash-lite' => 'Gemini Flash Lite',
            'gpt-5-nano' => 'GPT-5 Nano',
            default => $model,
        };
    }

    private function back(): InlineKeyboardMarkup
    {
        return InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('◀️ بازگشت', callback_data: self::ROUTE.'show'));
    }

    private function notice(Nutgram $bot, string $message): void
    {
        $this->render($bot, '<b>🤖 دنیز</b>'."\n\n".TelegramUi::escape($message), $this->back());
    }

    private function render(Nutgram $bot, string $plain, InlineKeyboardMarkup $buttons, ?string $rich = null): void
    {
        if ($bot->isCallbackQuery()) {
            TelegramUi::answerCallback($bot);
            if ($rich !== null) {
                try {
                    TelegramUi::editRichText($bot, new InputRichMessage(html: $rich, is_rtl: true), $buttons);

                    return;
                } catch (TelegramException) {
                    // Preserve native fallback.
                }
            }

            TelegramUi::editText($bot, $plain, $buttons, 'HTML');

            return;
        }

        $bot->sendMessage(text: $plain, reply_markup: $buttons, parse_mode: 'HTML');
    }
}
