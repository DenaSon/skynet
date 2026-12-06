<?php

declare(strict_types=1);

namespace App\Interfaces\Telegram\Support;

use App\Interfaces\Telegram\Processing\TelegramBotContext;
use App\Modules\Identity\Application\ResolveTelegramActor;
use App\Modules\Provisioning\Application\NetworkIpRegistry;
use App\Modules\Provisioning\Application\ReadNetworkIpRegistry;
use App\Modules\Provisioning\Application\RegisterManualNetworkIps;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;
use SergiX44\Nutgram\Telegram\Properties\ButtonStyle;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use SergiX44\Nutgram\Telegram\Types\RichMessage\InputRichMessage;
use Throwable;

/** Private Super Admin IP registry and bounded two-step manual registration. */
final readonly class AdminNetworkIpUi
{
    public function __construct(
        private PrivateTelegramUser $private,
        private ResolveTelegramActor $actors,
        private ReadNetworkIpRegistry $read,
        private MenuRenderer $menus,
        private RegisterManualNetworkIps $register,
    ) {}

    public function page(Nutgram $bot, string $cursor = '0'): void
    {
        $actor = $this->root($bot);
        if ($actor === null) {
            return;
        }

        self::forgetDraft($actor);
        try {
            $data = $this->read->page($actor, self::number($cursor));
        } catch (Throwable $exception) {
            $this->failure($bot, $exception);

            return;
        }

        $lines = ['🌐 بانک آی‌پی'];
        $rich = '<h2>🌐 بانک آی‌پی</h2>';
        if ($data['total'] !== null && $data['assigned'] !== null) {
            $lines[] = 'کل آدرس‌ها: '.$data['total'];
            $lines[] = 'دارای تخصیص ثبت‌شده: '.$data['assigned'];
            $lines[] = 'بدون تخصیص ثبت‌شده: '.($data['total'] - $data['assigned']);
            $rich .= '<table bordered striped compact>'.self::row('کل آدرس‌ها', (string) $data['total'])
                .self::row('دارای تخصیص ثبت‌شده', (string) $data['assigned'])
                .self::row('بدون تخصیص ثبت‌شده', (string) ($data['total'] - $data['assigned'])).'</table>';
        }
        $lines[] = '';
        $lines[] = $data['items'] === [] ? 'آدرسی در این صفحه نیست.' : 'برای مشاهده جزئیات، یک آدرس را انتخاب کنید.';

        $keyboard = InlineKeyboardMarkup::make();
        foreach ($data['items'] as $item) {
            $keyboard->addRow(InlineKeyboardButton::make(
                self::symbol($item['health']).' '.$item['address'].($item['active'] ? ' · تخصیص‌یافته' : '')
                    .($item['manualAddedAt'] === null ? '' : ' · دستی: '.NetworkIpWarning::manualHealth($item['manualHealth'])),
                callback_data: 'ipbank:view:'.$item['id'].':0',
            ));
        }
        if ($data['next'] !== null) {
            $keyboard->addRow(InlineKeyboardButton::make('آدرس‌های قدیمی‌تر', callback_data: 'ipbank:list:'.$data['next']));
        }
        if ($cursor !== '0') {
            $keyboard->addRow(InlineKeyboardButton::make('◀️ ابتدای فهرست', callback_data: 'ipbank:list:0'));
        }
        $keyboard->addRow(InlineKeyboardButton::make('➕ افزودن آی‌پی', callback_data: 'ipbank:add', style: ButtonStyle::SUCCESS));
        $keyboard->addRow(InlineKeyboardButton::make('🔎 جست‌وجوی آی‌پی', callback_data: 'ipbank:search'));
        $keyboard->addRow(InlineKeyboardButton::make('◀️ شبکه', callback_data: 'menu:admin:servers'));
        $rich .= '<p>'.($data['items'] === [] ? 'آدرسی در این صفحه نیست.' : 'برای مشاهده جزئیات، یک آدرس را انتخاب کنید.').'</p>';
        $this->render($bot, implode("\n", $lines), $keyboard, $rich);
    }

    public function addHelp(Nutgram $bot): void
    {
        $actor = $this->root($bot);
        if ($actor === null) {
            return;
        }

        Cache::put(self::draftKey($actor), ['stage' => 'input'], now()->addMinutes(10));
        $this->inputPrompt($bot);
    }

    private function inputPrompt(Nutgram $bot, bool $invalid = false): void
    {
        $sample = "203.0.113.24\n203.0.113.25";
        $hint = $invalid
            ? 'یک یا چند آدرس معتبر IPv4 یا IPv6 ارسال کنید؛ حداکثر ۵۰ آدرس. هیچ آدرسی ثبت نشده است.'
            : 'آدرس‌ها را بدون دستور ارسال کنید. برای ثبت گروهی هر آی‌پی در یک خط (حداکثر ۵۰ آدرس).';
        $keyboard = InlineKeyboardMarkup::make()
            ->addRow(TelegramUi::copy($sample, '📋 کپی نمونه'))
            ->addRow(InlineKeyboardButton::make('◀️ انصراف', callback_data: 'ipbank:list:0'));
        $this->render($bot, "➕ افزودن آی‌پی — مرحله ۱ از ۲\n\n".$hint."\n\n".$sample, $keyboard,
            '<h2>➕ افزودن آی‌پی</h2><p><b>مرحله ۱ از ۲</b></p><p>'.$hint.'</p><pre>'.$sample.'</pre>');
    }

    /** Consume plain text only for an active private root IP input draft. */
    public function text(Nutgram $bot, string $input): bool
    {
        if (TelegramBotContext::current()->key !== TelegramBotContext::ADMIN || str_starts_with(ltrim($input), '/')) {
            return false;
        }
        $telegramId = $this->private->id($bot);
        $actor = $telegramId === null ? null : $this->actors->handle($telegramId);
        if ($actor?->canManageRoles() !== true) {
            return false;
        }
        $key = self::draftKey($actor->userId);
        $draft = Cache::get($key);
        if (! is_array($draft) || ($draft['stage'] ?? null) !== 'input') {
            return false;
        }

        try {
            $preview = $this->register->preview($actor->userId, $input);
        } catch (InvalidArgumentException) {
            $this->inputPrompt($bot, true);

            return true;
        } catch (Throwable $exception) {
            Log::warning('network_ip_registry.manual_preview_failed', ['exception_type' => $exception::class]);
            $this->render($bot, 'بررسی آدرس‌ها فعلاً ممکن نیست؛ دوباره ارسال کنید.', self::back());

            return true;
        }

        $token = bin2hex(random_bytes(12));
        Cache::put($key, ['stage' => 'status', 'addresses' => $input, 'token' => $token], now()->addMinutes(10));
        $keyboard = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('🟢 سالم', callback_data: 'ipbank:save:'.$token.':healthy', style: ButtonStyle::SUCCESS))
            ->addRow(InlineKeyboardButton::make('🔴 دارای اختلال', callback_data: 'ipbank:save:'.$token.':impaired', style: ButtonStyle::DANGER))
            ->addRow(InlineKeyboardButton::make('⚪ نامشخص', callback_data: 'ipbank:save:'.$token.':unknown'))
            ->addRow(InlineKeyboardButton::make('◀️ اصلاح آدرس‌ها', callback_data: 'ipbank:add'),
                InlineKeyboardButton::make('انصراف', callback_data: 'ipbank:list:0'));
        $hint = 'با انتخاب وضعیت، ثبت انجام می‌شود. آی‌پی‌های تکراری تغییر نمی‌کنند.';
        $this->render($bot, "وضعیت آی‌پی‌ها — مرحله ۲ از ۲\n\nآدرس جدید: ".$preview['new']
            ."\nتکراری: ".$preview['duplicates']."\n\n".$hint, $keyboard,
            '<h2>وضعیت آی‌پی‌ها</h2><p><b>مرحله ۲ از ۲</b></p><table bordered striped compact>'
            .self::row('آدرس جدید', (string) $preview['new']).self::row('تکراری', (string) $preview['duplicates'])
            .'</table><p>'.$hint.'</p>');

        return true;
    }

    public function save(Nutgram $bot, string $token, string $status): void
    {
        $actor = $this->root($bot);
        if ($actor === null) {
            return;
        }
        $draft = Cache::get(self::draftKey($actor));
        if (! is_array($draft) || ($draft['stage'] ?? null) !== 'status'
            || ! is_string($draft['token'] ?? null) || ! hash_equals($draft['token'], $token)
            || ! is_string($draft['addresses'] ?? null) || ! in_array($status, ['healthy', 'impaired', 'unknown'], true)) {
            $this->render($bot, 'این درخواست منقضی یا قبلاً ثبت شده است.', self::back());

            return;
        }

        $this->registerAddresses($bot, $actor, $status, $draft['addresses']);
    }

    public static function forgetDraft(int $actorId): void
    {
        Cache::forget(self::draftKey($actorId));
    }

    private static function draftKey(int $actorId): string
    {
        return TelegramBotContext::current()->cacheKey('ipbank:draft:'.$actorId);
    }

    public function add(Nutgram $bot, string $status, string $addresses): void
    {
        $actor = $this->root($bot);
        if ($actor === null) {
            return;
        }

        // Nutgram matches with multiline anchors. Only a command at the
        // start of the actual message may perform this local write.
        if (preg_match('/\A\/ipadd(?:@[a-zA-Z0-9_]+)? /', $bot->message()->text ?? '') !== 1) {
            return;
        }

        $this->registerAddresses($bot, $actor, $status, $addresses);
    }

    private function registerAddresses(Nutgram $bot, int $actor, string $status, string $addresses): void
    {
        $keyboard = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('➕ ثبت آی‌پی جدید', callback_data: 'ipbank:add', style: ButtonStyle::SUCCESS))
            ->addRow(InlineKeyboardButton::make('◀️ بانک آی‌پی', callback_data: 'ipbank:list:0'));
        try {
            $result = $this->register->handle($actor, $status, $addresses);
        } catch (InvalidArgumentException) {
            $this->render($bot, 'ورودی نامعتبر است؛ وضعیت و حداکثر ۵۰ آدرس معتبر IPv4 یا IPv6 را بررسی کنید. هیچ آدرسی ثبت نشد.', $keyboard);

            return;
        } catch (Throwable $exception) {
            Log::warning('network_ip_registry.manual_registration_failed', ['exception_type' => $exception::class]);
            $this->render($bot, 'ثبت دستی آی‌پی فعلاً ممکن نیست.', $keyboard);

            return;
        }

        self::forgetDraft($actor);
        $this->render($bot, "✅ نتیجه ثبت آی‌پی\n\nافزوده‌شده: ".$result['added']."\nتکراری (بدون تغییر): ".$result['duplicates'], $keyboard,
            '<h2>✅ نتیجه ثبت آی‌پی</h2><table bordered striped compact>'.self::row('افزوده‌شده', (string) $result['added'])
            .self::row('تکراری (بدون تغییر)', (string) $result['duplicates']).'</table>');
    }

    public function searchHelp(Nutgram $bot): void
    {
        $actor = $this->root($bot);
        if ($actor === null) {
            return;
        }
        self::forgetDraft($actor);

        $this->render($bot, "🔎 جست‌وجوی آی‌پی\n\nدستور زیر را همراه با آدرس موردنظر ارسال کنید:\n/iplookup 203.0.113.24", self::back());
    }

    public function search(Nutgram $bot, string $address): void
    {
        $actor = $this->root($bot);
        if ($actor === null) {
            return;
        }

        self::forgetDraft($actor);
        try {
            $data = $this->read->search($actor, trim($address));
        } catch (InvalidArgumentException) {
            $this->render($bot, 'آدرس IPv4 یا IPv6 معتبر نیست.', self::back());

            return;
        } catch (Throwable $exception) {
            $this->failure($bot, $exception);

            return;
        }

        $this->showDetail($bot, $data, 0);
    }

    public function detail(Nutgram $bot, string $id, string $cursor): void
    {
        $actor = $this->root($bot);
        if ($actor === null) {
            return;
        }

        self::forgetDraft($actor);
        try {
            $before = self::number($cursor);
            $data = $this->read->detail($actor, self::number($id), $before);
        } catch (Throwable $exception) {
            $this->failure($bot, $exception);

            return;
        }

        $this->showDetail($bot, $data, $before);
    }

    /** @param array{ip:array{id:int,address:string,health:int,firstSeen:string,lastSeen:string,checkedAt:?string,active:bool,manualAddedAt:?string,manualHealth:?int},items:list<array{id:int,type:string,resource:string,assignedAt:string,releasedAt:?string}>,next:?int}|null $data */
    private function showDetail(Nutgram $bot, ?array $data, int $before): void
    {
        if ($data === null) {
            $this->render($bot, 'این آی‌پی در بانک ثبت نشده است.', self::back());

            return;
        }

        $ip = $data['ip'];
        $lines = ['🌐 '.$ip['address'],
            'وضعیت تخصیص ثبت‌شده: '.($ip['active'] ? 'دارای تخصیص' : 'بدون تخصیص'),
            'آخرین آزمون منطقه‌ای: '.self::health($ip['health']),
            'زمان آزمون: '.($ip['checkedAt'] ?? 'بررسی نشده'),
            'اولین مشاهده: '.$ip['firstSeen'],
            'آخرین مشاهده: '.$ip['lastSeen'],
        ];
        if ($ip['manualAddedAt'] !== null) {
            $lines[] = 'منبع ثبت: دستی';
            $lines[] = 'زمان ثبت دستی: '.$ip['manualAddedAt'];
            $lines[] = 'وضعیت اعلامی مدیر: '.NetworkIpWarning::manualHealth($ip['manualHealth']);
        }
        $rich = '<h2>🌐 '.TelegramUi::escape($ip['address']).'</h2><table bordered striped compact>';
        foreach (array_slice($lines, 1) as $line) {
            [$label, $value] = explode(': ', $line, 2);
            $rich .= self::row($label, $value);
        }
        $rich .= '</table><h3>سوابق تخصیص (UTC)</h3>';
        $lines[] = '';
        $lines[] = 'سوابق تخصیص (UTC):';
        if ($data['items'] === []) {
            $lines[] = 'سابقه تخصیصی در این صفحه ثبت نشده است.';
            $rich .= '<p>سابقه تخصیصی در این صفحه ثبت نشده است.</p>';
        }
        foreach ($data['items'] as $assignment) {
            $type = match ($assignment['type']) {
                'node_management' => 'نود',
                'floating_ingress' => 'آی‌پی شناور ورودی',
                'server_primary' => 'سرور',
                default => 'منبع',
            };
            $lines[] = '';
            $lines[] = $type.': '.$assignment['resource'];
            $lines[] = 'تخصیص: '.$assignment['assignedAt'];
            $lines[] = 'آزادسازی: '.($assignment['releasedAt'] ?? 'ثبت نشده');
            $rich .= '<table bordered compact>'.self::row($type, $assignment['resource'])
                .self::row('تخصیص', $assignment['assignedAt']).self::row('آزادسازی', $assignment['releasedAt'] ?? 'ثبت نشده').'</table>';
        }
        $lines[] = '';
        $footer = 'زمان‌ها UTC هستند. نتیجه آخرین آزمون یک درگاه، تضمین اتصال فعلی نیست. نبود تخصیص به معنی آزاد بودن آی‌پی نیست.';
        $lines[] = $footer;
        $rich .= '<footer>'.$footer.'</footer>';

        $keyboard = InlineKeyboardMarkup::make();
        if ($data['next'] !== null) {
            $keyboard->addRow(InlineKeyboardButton::make('سوابق قدیمی‌تر', callback_data: 'ipbank:view:'.$ip['id'].':'.$data['next']));
        }
        if ($before > 0) {
            $keyboard->addRow(InlineKeyboardButton::make('◀️ ابتدای سوابق', callback_data: 'ipbank:view:'.$ip['id'].':0'));
        }
        $keyboard->addRow(InlineKeyboardButton::make('◀️ بانک آی‌پی', callback_data: 'ipbank:list:0'));
        $this->render($bot, implode("\n", $lines), $keyboard, $rich);
    }

    private static function health(int $status): string
    {
        return match ($status) {
            NetworkIpRegistry::HEALTH_CLEAR => 'بدون اختلال محسوس',
            NetworkIpRegistry::HEALTH_POSSIBLE => 'اختلال محتمل',
            NetworkIpRegistry::HEALTH_LIKELY => 'اختلال گسترده در آزمون',
            default => 'نامشخص',
        };
    }

    private static function symbol(int $status): string
    {
        return match ($status) {
            NetworkIpRegistry::HEALTH_CLEAR => '🟢',
            NetworkIpRegistry::HEALTH_POSSIBLE => '🟡',
            NetworkIpRegistry::HEALTH_LIKELY => '🔴',
            default => '⚪',
        };
    }

    private static function number(string $raw): int
    {
        if (! ctype_digit($raw) || strlen($raw) > 18) {
            throw new InvalidArgumentException('Invalid IP registry cursor.');
        }

        return (int) $raw;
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
        if ($bot->isCallbackQuery()) {
            TelegramUi::answerCallback($bot);
        }

        return $actor->userId;
    }

    private function failure(Nutgram $bot, Throwable $exception): void
    {
        Log::warning('network_ip_registry.read_failed', ['exception_type' => $exception::class]);
        $this->render($bot, 'دریافت اطلاعات بانک آی‌پی فعلاً ممکن نیست.', self::back());
    }

    private static function back(): InlineKeyboardMarkup
    {
        return InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('◀️ بانک آی‌پی', callback_data: 'ipbank:list:0'));
    }

    private static function row(string $label, string $value): string
    {
        return '<tr><td>'.TelegramUi::escape($label).'</td><td><b>'.TelegramUi::escape($value).'</b></td></tr>';
    }

    private function render(Nutgram $bot, string $text, InlineKeyboardMarkup $keyboard, ?string $rich = null): void
    {
        if ($rich !== null) {
            try {
                TelegramUi::editRichText($bot, new InputRichMessage(html: $rich, is_rtl: true), $keyboard);

                return;
            } catch (TelegramException) {
                // Preserve the same data and controls on clients without Rich support.
            }
        }
        if ($bot->isCallbackQuery()) {
            TelegramUi::editText($bot, $text, $keyboard);

            return;
        }

        $bot->sendMessage(text: $text, reply_markup: $keyboard);
    }
}
