<?php

declare(strict_types=1);

namespace App\Interfaces\Telegram\Support;

use App\Modules\Identity\Application\ResolveTelegramActor;
use App\Modules\Identity\Application\SubscriptionViewer;
use App\Modules\Identity\Application\TelegramActor;
use App\Modules\Provisioning\Application\ManageResellerWhiteLabel;
use App\Modules\Provisioning\Jobs\SaveResellerWhiteLabelJob;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;
use SergiX44\Nutgram\Telegram\Properties\ButtonStyle;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use SergiX44\Nutgram\Telegram\Types\RichMessage\InputRichMessage;
use Throwable;

/** Private Sales navigation and two-field reseller branding form. */
final readonly class ResellerSettingsUi
{
    public function __construct(
        private SalesHomeUi $home,
        private PrivateTelegramUser $private,
        private ResolveTelegramActor $actors,
        private ManageResellerWhiteLabel $branding,
    ) {}

    public function hub(Nutgram $bot): void
    {
        $actor = $this->home->navigationActor($bot);
        if ($actor === null) {
            return;
        }
        TelegramUi::answerCallback($bot);
        if (! in_array('reseller', $actor->roles, true)) {
            $this->denied($bot);

            return;
        }
        $keyboard = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make(ReplyMenuLabels::SALES_REPORTS, callback_data: 'sales:report:30'),
                InlineKeyboardButton::make('🧩 تنظیمات نمایندگی', callback_data: 'sales:wl:show', style: ButtonStyle::PRIMARY))
            ->addRow(InlineKeyboardButton::make('🏠 خانه', callback_data: 'sales:home'));
        $this->render($bot, '⚙️ تنظیمات', ['بخش موردنظر را انتخاب کنید.'], $keyboard);
    }

    public function show(Nutgram $bot): void
    {
        $actor = $this->navigationReseller($bot);
        if ($actor === null) {
            return;
        }
        $this->showFor($bot, $actor);
    }

    public function begin(Nutgram $bot, string $field): void
    {
        $actor = $this->navigationReseller($bot);
        if ($actor === null) {
            return;
        }
        $telegramId = (int) $this->private->id($bot);
        try {
            $current = $this->branding->read(SubscriptionViewer::telegram($telegramId));
            if (! $this->editable($actor->userId, $current['state']) || ! in_array($field, ['title', 'support', 'reset'], true)) {
                $this->showFor($bot, $actor);

                return;
            }
        } catch (Throwable) {
            $this->unavailable($bot);

            return;
        }

        $draft = [
            'telegramId' => $telegramId,
            'field' => $field,
            'title' => $current['title'],
            'supportUrl' => $current['supportUrl'],
            'version' => ManageResellerWhiteLabel::version($current),
            'token' => bin2hex(random_bytes(16)),
            'step' => 'input',
        ];
        if ($field === 'reset') {
            $draft['title'] = null;
            $draft['supportUrl'] = null;
            $draft['step'] = 'confirm';
            Cache::put($this->draftKey($actor->userId), $draft, now()->addMinutes(3));
            $this->preview($bot, $draft);

            return;
        }
        Cache::put($this->draftKey($actor->userId), $draft, now()->addMinutes(5));
        $prompt = $field === 'title'
            ? 'نام دلخواه اشتراک را وارد کنید (حداکثر ۸۰ نویسه). برای نام پیش‌فرض، - ارسال کنید.'
            : 'نام کاربری تلگرام خود را بدون @ وارد کنید؛ مثلاً support_example. برای حذف لینک، - ارسال کنید.';
        $this->render($bot, '✏️ ویرایش تنظیمات نمایندگی', [$prompt], $this->back());
    }

    public function text(Nutgram $bot, string $value): bool
    {
        $telegramId = $this->private->id($bot);
        if ($telegramId === null) {
            return false;
        }
        $actor = $this->actors->handle($telegramId);
        if ($actor === null) {
            return false;
        }
        $draft = Cache::get($this->draftKey($actor->userId));
        if (! is_array($draft) || ($draft['telegramId'] ?? null) !== $telegramId || ($draft['step'] ?? null) !== 'input') {
            return false;
        }
        if (! in_array('reseller', $actor->roles, true) || config('services.remnawave.writes_enabled') !== true) {
            $this->clear($actor->userId);
            $this->denied($bot);

            return true;
        }

        $value = trim($value);
        $value = $value === '-' ? null : $value;
        if ($draft['field'] === 'title') {
            $draft['title'] = $value;
        } else {
            if ($value !== null && preg_match('/\A[A-Za-z][A-Za-z0-9_]{4,31}\z/D', $value) !== 1) {
                $this->render($bot, '⚠️ نام کاربری نامعتبر', ['نام کاربری تلگرام را بدون @ و لینک وارد کنید؛ یا - بفرستید.'], $this->back());

                return true;
            }
            $draft['supportUrl'] = $value === null ? null : 'https://t.me/'.$value;
        }
        try {
            $this->branding->validateBranding($draft['title'], $draft['supportUrl']);
        } catch (InvalidArgumentException) {
            $this->render($bot, '⚠️ مقدار نامعتبر', ['مقدار معتبر یا - را دوباره ارسال کنید.'], $this->back());

            return true;
        }

        $draft['step'] = 'confirm';
        Cache::put($this->draftKey($actor->userId), $draft, now()->addMinutes(3));
        $this->preview($bot, $draft);

        return true;
    }

    public function confirm(Nutgram $bot, string $token): void
    {
        $telegramId = $this->private->id($bot);
        if ($telegramId === null) {
            return;
        }
        TelegramUi::answerCallback($bot);
        $actor = $this->actors->handle($telegramId);
        if ($actor === null || ! in_array('reseller', $actor->roles, true) || config('services.remnawave.writes_enabled') !== true) {
            $this->denied($bot);

            return;
        }

        $key = SaveResellerWhiteLabelJob::receiptKey($actor->userId);
        try {
            $submitted = Cache::lock($key.':lock', 10)->block(2, function () use ($actor, $telegramId, $token, $key): bool {
                $draft = Cache::get($this->draftKey($actor->userId));
                if (! is_array($draft) || ($draft['telegramId'] ?? null) !== $telegramId
                    || ($draft['step'] ?? null) !== 'confirm' || ($draft['token'] ?? null) !== $token
                    || $this->queued($actor->userId)) {
                    return false;
                }

                $this->clear($actor->userId);
                Cache::put($key, ['token' => $token, 'status' => 'queued'], now()->addMinutes(10));
                try {
                    SaveResellerWhiteLabelJob::dispatch($actor->userId, $telegramId, $draft['title'], $draft['supportUrl'], $draft['version'], $token, now()->addMinutes(3)->timestamp);
                } catch (Throwable) {
                    Cache::put($key, ['token' => $token, 'status' => 'failed'], now()->addMinutes(10));

                    return false;
                }

                return true;
            });
        } catch (Throwable) {
            $submitted = false;
        }

        $this->render($bot, $submitted ? '🕒 در انتظار ثبت تنظیمات' : 'تنظیمات ثبت نشد',
            [$submitted ? 'برای مشاهده نتیجه، صفحه را تازه‌سازی کنید.' : 'درخواست منقضی یا نامعتبر است؛ وضعیت را دوباره بررسی کنید.'],
            InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('🔄 مشاهده وضعیت', callback_data: 'sales:wl:show')));
    }

    public function clear(int $actorId): void
    {
        Cache::forget($this->draftKey($actorId));
    }

    private function navigationReseller(Nutgram $bot): ?TelegramActor
    {
        $actor = $this->home->navigationActor($bot);
        if ($actor === null) {
            return null;
        }
        TelegramUi::answerCallback($bot);
        if (! in_array('reseller', $actor->roles, true)) {
            $this->denied($bot);

            return null;
        }

        return $actor;
    }

    private function showFor(Nutgram $bot, TelegramActor $actor): void
    {
        try {
            $data = $this->branding->read(SubscriptionViewer::telegram((int) $this->private->id($bot)));
        } catch (Throwable) {
            $this->unavailable($bot);

            return;
        }
        $receipt = Cache::get(SaveResellerWhiteLabelJob::receiptKey($actor->userId));
        $status = match ($data['state']) {
            'needs_review' => 'نتیجه نیازمند بررسی پشتیبانی است.',
            'reserved', 'creating', 'updating' => 'در حال ثبت یا بررسی تنظیمات.',
            default => match (is_array($receipt) ? ($receipt['status'] ?? null) : null) {
                'queued' => 'در انتظار ثبت تنظیمات.',
                'saved' => 'تنظیمات با موفقیت ثبت شد.',
                'failed' => 'ثبت تنظیمات تأیید نشد.',
                default => 'تنظیمات ثبت‌شده نمایندگی شما.',
            },
        };
        $keyboard = InlineKeyboardMarkup::make();
        if ($this->editable($actor->userId, $data['state'])) {
            $keyboard->addRow(InlineKeyboardButton::make('✏️ نام اشتراک', callback_data: 'sales:wl:edit:title'),
                InlineKeyboardButton::make('🔗 لینک پشتیبانی', callback_data: 'sales:wl:edit:support'));
            $keyboard->addRow(InlineKeyboardButton::make('بازگردانی پیش‌فرض', callback_data: 'sales:wl:reset'));
        }
        $keyboard->addRow(InlineKeyboardButton::make('🔄 تازه‌سازی', callback_data: 'sales:wl:show'))
            ->addRow(InlineKeyboardButton::make('↩️ تنظیمات', callback_data: 'sales:settings'));
        $this->render($bot, '🧩 تنظیمات نمایندگی', [
            'نام اشتراک: '.($data['title'] ?? 'پیش‌فرض'),
            ['supportUrl' => $data['supportUrl']],
            $status,
            ...(config('services.remnawave.writes_enabled') === true ? [] : ['ویرایش تنظیمات فعلاً غیرفعال است.']),
            'این تنظیمات روی اشتراک‌های جدید و سرویس‌های متصل به برند شما اعمال می‌شوند. سرویس‌های قبلیِ بدون برند تغییر نمی‌کنند.',
        ], $keyboard);
    }

    /** @param array<string, mixed> $draft */
    private function preview(Nutgram $bot, array $draft): void
    {
        $this->render($bot, '🧩 تأیید تنظیمات نمایندگی', [
            'نام اشتراک: '.($draft['title'] ?? 'پیش‌فرض'),
            ['supportUrl' => $draft['supportUrl']],
            'فقط تنظیمات نمایندگی شما ثبت می‌شود.',
        ], InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('✅ ثبت تنظیمات', callback_data: 'sales:wl:save:'.$draft['token'], style: ButtonStyle::SUCCESS))
            ->addRow(InlineKeyboardButton::make('انصراف', callback_data: 'sales:wl:show')));
    }

    private function editable(int $actorId, string $state): bool
    {
        return config('services.remnawave.writes_enabled') === true
            && in_array($state, ['unconfigured', 'ready'], true) && ! $this->queued($actorId);
    }

    private function queued(int $actorId): bool
    {
        $receipt = Cache::get(SaveResellerWhiteLabelJob::receiptKey($actorId));

        return is_array($receipt) && ($receipt['status'] ?? null) === 'queued';
    }

    private function draftKey(int $actorId): string
    {
        return 'telegram:sales:wl:draft:'.$actorId;
    }

    private function back(): InlineKeyboardMarkup
    {
        return InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('انصراف / بازگشت', callback_data: 'sales:wl:show'));
    }

    private function denied(Nutgram $bot): void
    {
        $this->render($bot, 'تنظیمات نمایندگی', ['این بخش فقط برای نمایندگان فعال در دسترس است.'],
            InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('🏠 خانه', callback_data: 'sales:home')));
    }

    private function unavailable(Nutgram $bot): void
    {
        $this->render($bot, 'تنظیمات نمایندگی', ['اطلاعات فعلاً در دسترس نیست؛ بعداً دوباره تلاش کنید.'],
            InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('↩️ تنظیمات', callback_data: 'sales:settings')));
    }

    private function supportLine(?string $url): string
    {
        if ($url === null) {
            return 'لینک پشتیبانی: بدون لینک اختصاصی';
        }

        $escaped = TelegramUi::escape($url);
        if (! str_starts_with($url, 'https://') || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return 'لینک پشتیبانی: '.$escaped;
        }

        return 'لینک پشتیبانی: <a href="'.$escaped.'">'.$escaped.'</a>';
    }

    /** @param list<string|array{supportUrl: ?string}> $lines */
    private function render(Nutgram $bot, string $title, array $lines, InlineKeyboardMarkup $keyboard): void
    {
        $escaped = array_map(fn (string|array $line): string => is_string($line) ? TelegramUi::escape($line) : $this->supportLine($line['supportUrl']), $lines);
        $heading = TelegramUi::escape($title);
        $plain = '<b>'.$heading.'</b>'."\n\n".implode("\n", $escaped);
        $rich = '<h4>'.$heading.'</h4><p>'.implode('<br>', $escaped).'</p>';
        try {
            TelegramUi::editRichText($bot, new InputRichMessage(html: $rich, is_rtl: true), $keyboard);
        } catch (TelegramException) {
            if ($bot->isCallbackQuery()) {
                TelegramUi::editText($bot, $plain, $keyboard, 'HTML');
            } else {
                $bot->sendMessage(text: $plain, reply_markup: $keyboard, parse_mode: 'HTML');
            }
        }
    }
}
