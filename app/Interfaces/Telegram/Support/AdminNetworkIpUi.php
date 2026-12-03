<?php

declare(strict_types=1);

namespace App\Interfaces\Telegram\Support;

use App\Modules\Identity\Application\ResolveTelegramActor;
use App\Modules\Provisioning\Application\NetworkIpRegistry;
use App\Modules\Provisioning\Application\ReadNetworkIpRegistry;
use App\Modules\Provisioning\Application\RegisterManualNetworkIps;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

/** Private Super Admin IP registry. No draft or remote requests. */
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

        try {
            $data = $this->read->page($actor, self::number($cursor));
        } catch (Throwable $exception) {
            $this->failure($bot, $exception);

            return;
        }

        $lines = ['🌐 بانک آی‌پی'];
        if ($data['total'] !== null && $data['assigned'] !== null) {
            $lines[] = 'کل آدرس‌ها: '.$data['total'];
            $lines[] = 'دارای تخصیص ثبت‌شده: '.$data['assigned'];
            $lines[] = 'بدون تخصیص ثبت‌شده: '.($data['total'] - $data['assigned']);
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
        $keyboard->addRow(InlineKeyboardButton::make('➕ افزودن آی‌پی', callback_data: 'ipbank:add'));
        $keyboard->addRow(InlineKeyboardButton::make('🔎 جست‌وجوی آی‌پی', callback_data: 'ipbank:search'));
        $keyboard->addRow(InlineKeyboardButton::make('◀️ وضعیت سرورها', callback_data: 'menu:admin:servers'));
        $this->render($bot, implode("\n", $lines), $keyboard);
    }

    public function addHelp(Nutgram $bot): void
    {
        if ($this->root($bot) === null) {
            return;
        }

        $keyboard = InlineKeyboardMarkup::make()
            ->addRow(TelegramUi::copy('/ipadd unknown ', '⚪ نامشخص · کپی دستور'))
            ->addRow(TelegramUi::copy('/ipadd healthy ', '🟢 سالم · کپی دستور'))
            ->addRow(TelegramUi::copy('/ipadd impaired ', '🔴 دارای اختلال · کپی دستور'))
            ->addRow(InlineKeyboardButton::make('◀️ بانک آی‌پی', callback_data: 'ipbank:list:0'));
        $this->render($bot, "➕ افزودن دستی آی‌پی\n\nوضعیت را انتخاب کنید و دستور کپی‌شده را همراه یک یا چند IPv4/IPv6 بفرستید (هر آی‌پی در یک خط، حداکثر ۵۰ آدرس).\n\nنمونه:\n/ipadd impaired 203.0.113.24\n203.0.113.25\n\nموارد تکراری و نتایج آزمون قبلی تغییر نمی‌کنند.", $keyboard);
    }

    public function add(Nutgram $bot, string $status, string $addresses): void
    {
        $actor = $this->root($bot);
        if ($actor === null) {
            return;
        }

        // Nutgram matches with multiline anchors. Only a command at the
        // start of the actual message may perform this local write.
        if (preg_match('/\A\/ipadd(?:@[a-zA-Z0-9_]+)? /', $bot->message()?->text ?? '') !== 1) {
            return;
        }

        $keyboard = self::back()->addRow(InlineKeyboardButton::make('➕ افزودن آی‌پی', callback_data: 'ipbank:add'));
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

        $this->render($bot, 'ثبت دستی آی‌پی'."\n\n".'افزوده‌شده: '.$result['added']."\n".'تکراری (بدون تغییر): '.$result['duplicates'], $keyboard);
    }

    public function searchHelp(Nutgram $bot): void
    {
        if ($this->root($bot) === null) {
            return;
        }

        $this->render($bot, "🔎 جست‌وجوی آی‌پی\n\nدستور زیر را همراه با آدرس موردنظر ارسال کنید:\n/iplookup 203.0.113.24", self::back());
    }

    public function search(Nutgram $bot, string $address): void
    {
        $actor = $this->root($bot);
        if ($actor === null) {
            return;
        }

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
        $lines[] = '';
        $lines[] = 'سوابق تخصیص (UTC):';
        if ($data['items'] === []) {
            $lines[] = 'سابقه تخصیصی در این صفحه ثبت نشده است.';
        }
        foreach ($data['items'] as $assignment) {
            $type = match ($assignment['type']) {
                'node_management' => 'نود',
                'server_primary' => 'سرور',
                default => 'منبع',
            };
            $lines[] = '';
            $lines[] = $type.': '.$assignment['resource'];
            $lines[] = 'تخصیص: '.$assignment['assignedAt'];
            $lines[] = 'آزادسازی: '.($assignment['releasedAt'] ?? 'ثبت نشده');
        }
        $lines[] = '';
        $lines[] = 'زمان‌ها UTC هستند. نتیجه آخرین آزمون یک درگاه، تضمین اتصال فعلی نیست. نبود تخصیص به معنی آزاد بودن آی‌پی نیست.';

        $keyboard = InlineKeyboardMarkup::make();
        if ($data['next'] !== null) {
            $keyboard->addRow(InlineKeyboardButton::make('سوابق قدیمی‌تر', callback_data: 'ipbank:view:'.$ip['id'].':'.$data['next']));
        }
        if ($before > 0) {
            $keyboard->addRow(InlineKeyboardButton::make('◀️ ابتدای سوابق', callback_data: 'ipbank:view:'.$ip['id'].':0'));
        }
        $keyboard->addRow(InlineKeyboardButton::make('◀️ بانک آی‌پی', callback_data: 'ipbank:list:0'));
        $this->render($bot, implode("\n", $lines), $keyboard);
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

    private function render(Nutgram $bot, string $text, InlineKeyboardMarkup $keyboard): void
    {
        if ($bot->isCallbackQuery()) {
            TelegramUi::editText($bot, $text, $keyboard);

            return;
        }

        $bot->sendMessage(text: $text, reply_markup: $keyboard);
    }
}
