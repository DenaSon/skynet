<?php

declare(strict_types=1);

namespace App\Interfaces\Telegram\Support;

use App\Modules\Identity\Application\ResolveTelegramActor;
use App\Modules\Provisioning\Application\ManageAdminArianetCloudLinks;
use App\Modules\Provisioning\Application\ManageAdminArianetFloatingIps;
use App\Modules\Provisioning\Application\ManageAdminArianetOperations;
use App\Modules\Provisioning\Application\ManageAdminNodes;
use App\Modules\Provisioning\Application\ReadAdminArianetCloud;
use App\Support\PersianCalendar;
use Illuminate\Support\Facades\Cache;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use SergiX44\Nutgram\Telegram\Types\RichMessage\InputRichMessage;
use Throwable;

/**
 * Private trusted-root Cloud inventory and explicitly confirmed server operations.
 */
final readonly class AdminArianetCloudUi
{
    public function __construct(
        private PrivateTelegramUser $private,
        private ResolveTelegramActor $actors,
        private ReadAdminArianetCloud $cloud,
        private ManageAdminArianetCloudLinks $links,
        private ManageAdminNodes $nodes,
        private MenuRenderer $menus,
        private ManageAdminArianetOperations $operations,
    ) {}

    public function browse(Nutgram $bot, string $requested = '1'): void
    {
        $root = $this->root($bot);
        if ($root === null) {
            return;
        }
        $page = self::number($requested, 100);
        $back = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('🔄 تلاش مجدد', callback_data: 'ari2:list:1'))
            ->addRow(InlineKeyboardButton::make('◀️ شبکه', callback_data: 'menu:admin:servers'));
        if ($page === null) {
            $this->render($bot, 'صفحه معتبر نیست.', $back);

            return;
        }

        try {
            $result = $this->cloud->browse($root, $page);
        } catch (Throwable) {
            $this->render($bot, '☁️ سرورهای ابری'."\n\n".'دریافت فهرست ممکن نیست؛ اتصال API را بررسی و دوباره تلاش کنید.', $back);

            return;
        }

        $buttons = InlineKeyboardMarkup::make();
        foreach ($result['items'] as $server) {
            $buttons->addRow(InlineKeyboardButton::make(
                self::statusIcon($server['status']).' '.self::short($server['name'], 32),
                callback_data: 'ari2:view:'.$server['id'].':'.$page,
            ));
        }
        $nav = [];
        if ($page > 1) {
            $nav[] = InlineKeyboardButton::make('◀️ قبلی', callback_data: 'ari2:list:'.($page - 1));
        }
        if ($page < $result['pages']) {
            $nav[] = InlineKeyboardButton::make('بعدی ▶️', callback_data: 'ari2:list:'.($page + 1));
        }
        if ($nav !== []) {
            $buttons->addRow(...$nav);
        }
        $purchaseEnabled = config('services.arianet_cloud.purchase_enabled') === true
            && filled(config('services.arianet_cloud.read_token'));
        $buttons->addRow(InlineKeyboardButton::make(
            $purchaseEnabled ? '🛒 سفارش سرور جدید' : '🔎 پیش‌نمایش سفارش سرور',
            callback_data: 'ari8:begin',
        ));
        $buttons->addRow(InlineKeyboardButton::make('📋 آخرین سفارش', callback_data: 'ari8:purchase:recent'));
        try {
            $recentOperation = $this->operations->recent($root);
            if ($recentOperation !== null) {
                $buttons->addRow(InlineKeyboardButton::make('📋 آخرین عملیات سرور', callback_data: 'ari9:menu:'.$recentOperation.':'.$page));
            }
        } catch (Throwable) {
            // A missing journal must not hide the existing server inventory.
        }
        $buttons->addRow(InlineKeyboardButton::make('🌐 آی‌پی‌های شناور', callback_data: 'fip:list:1'));
        $buttons->addRow(InlineKeyboardButton::make('📦 پلن‌های ابری', callback_data: 'ari2:dc'));
        $buttons->addRow(InlineKeyboardButton::make('🔄 تازه‌سازی', callback_data: 'ari2:list:'.$page));
        $buttons->addRow(InlineKeyboardButton::make('◀️ شبکه', callback_data: 'menu:admin:servers'));

        $count = count($result['items']);
        $running = count(array_filter($result['items'], static fn (array $server): bool => $server['status'] === 'running'));
        $label = $result['total'] === null ? 'تعداد این صفحه' : 'کل سرورها';
        $total = $result['total'] ?? $count;
        $rows = self::row($label, self::digits($total))
            .self::row('روشن در این صفحه', self::digits($running).' از '.self::digits($count))
            .self::row('صفحه', self::digits($page).' از '.self::digits($result['pages']));
        if ($result['monthlyRials'] !== null) {
            $rows .= self::row('برآورد ماهانه حساب تک‌سروری', self::toman($result['monthlyRials']));
        }

        $list = '';
        $simpleList = '';
        foreach ($result['items'] as $server) {
            $name = self::short($server['name'], 48);
            $description = ($server['datacenter'] === 'نامشخص' ? '—' : $server['datacenter'])
                .' · '.($server['ipv4'] ?? 'IPv4 نامشخص');
            $list .= '<tr><td>'.TelegramUi::escape(self::statusIcon($server['status']).' '.$name)
                .'</td><td>'.TelegramUi::escape($description).'</td></tr>';
            $simpleList .= "\n".self::statusIcon($server['status']).' '.TelegramUi::escape($name)
                .' · '.TelegramUi::escape($description);
        }
        $rich = '<h2>☁️ سرورهای ابری</h2><p>آریاسرویس · وضعیت زمان درخواست</p>'
            .'<table bordered striped compact>'.$rows.'</table>'
            .($list === '' ? '<p>هنوز سرور ابری ثبت نشده است.</p>'
                : '<table bordered striped compact>'.$list.'</table>');
        $simple = '<b>☁️ سرورهای ابری</b>'."\n\n"
            .TelegramUi::escape($label).': '.self::digits($total)
            ."\nروشن در این صفحه: ".self::digits($running).' از '.self::digits($count)
            ."\nصفحه: ".self::digits($page).' از '.self::digits($result['pages'])
            .($result['monthlyRials'] === null ? '' : "\nبرآورد ماهانه: ".self::toman($result['monthlyRials']))
            ."\n".($simpleList === '' ? "\nهنوز سرور ابری ثبت نشده است." : $simpleList);
        $this->render($bot, $simple, $buttons, $rich);
    }

    public function floatingIps(Nutgram $bot, string $requested): void
    {
        $root = $this->root($bot);
        if ($root === null) {
            return;
        }
        $page = self::number($requested, 100);
        $buttons = InlineKeyboardMarkup::make();
        if ($page === null) {
            $this->render($bot, 'صفحه معتبر نیست.', self::floatingBack(1));

            return;
        }

        try {
            $result = $this->cloud->floatingIps($root, $page);
        } catch (Throwable) {
            $this->render($bot, 'دریافت فهرست آی‌پی‌های شناور ممکن نیست.', self::floatingBack($page));

            return;
        }

        $assigned = 0;
        $rows = '';
        $plain = '';
        foreach ($result['items'] as $ip) {
            $address = $ip['ip'] ?? 'آدرس نامشخص';
            $assignment = self::floatingAssignment($ip['serverId']);
            $assigned += $ip['serverId'] === null ? 0 : 1;
            $buttons->addRow(InlineKeyboardButton::make(($ip['serverId'] === null ? '⚪ ' : '🔗 ').$address,
                callback_data: 'fip:view:'.$ip['id'].':'.$page));
            $rows .= self::row($address, $ip['datacenter'].' · '.$assignment);
            $plain .= "\n".TelegramUi::escape($address.' · '.$ip['datacenter'].' · '.$assignment);
        }
        $this->floatingNavigation($buttons, 'fip:list:', $page, $result['pages']);
        if (ManageAdminArianetFloatingIps::enabled()) {
            $buttons->addRow(InlineKeyboardButton::make('➕ خرید آی‌پی شناور', callback_data: 'fip:catalog:1'));
        } else {
            $buttons->addRow(InlineKeyboardButton::make('💰 هزینه‌ها و سهمیه', callback_data: 'fip:catalog:1'));
        }
        $buttons->addRow(InlineKeyboardButton::make('📋 سوابق عملیات آی‌پی', callback_data: 'fip2:history:0'));
        $buttons->addRow(InlineKeyboardButton::make('◀️ سرورهای ابری', callback_data: 'ari2:list:1'));
        $count = count($result['items']);
        $summary = ($result['total'] === null ? '' : 'کل: '.self::digits($result['total']).' · ')
            .'صفحه: '.self::digits($page).' از '.self::digits($result['pages'])
            ."\nتخصیص‌یافته در این صفحه: ".self::digits($assigned).' · آزاد: '.self::digits($count - $assigned);
        $note = 'تخصیص در آریاسرویس به معنی فعال بودن آدرس در سیستم‌عامل یا نود نیست. آی‌پی آزاد نیز هزینه دارد.';
        $title = '🌐 آی‌پی‌های شناور';
        $this->render($bot, '<b>'.$title."</b>\n\n".TelegramUi::escape($summary)
            .($plain === '' ? "\n\nآی‌پی شناوری یافت نشد." : $plain)."\n\n".$note, $buttons,
            '<h2>'.$title.'</h2><p>'.TelegramUi::escape($summary).'</p>'
            .($rows === '' ? '<p>آی‌پی شناوری یافت نشد.</p>' : '<table bordered striped compact>'.$rows.'</table>')
            .'<footer>'.$note.'</footer>');
    }

    public function floatingIp(Nutgram $bot, string $requestedId, string $requestedPage): void
    {
        $root = $this->root($bot);
        if ($root === null) {
            return;
        }
        $id = self::number($requestedId, PHP_INT_MAX);
        $page = self::number($requestedPage, 100);
        $buttons = self::floatingBack($page ?? 1);
        if ($id === null || $page === null) {
            $this->render($bot, 'شناسه یا صفحه معتبر نیست.', $buttons);

            return;
        }

        try {
            $ip = $this->cloud->floatingIp($root, $id);
        } catch (Throwable) {
            $this->render($bot, 'جزئیات آی‌پی شناور در دسترس نیست.', $buttons);

            return;
        }
        $buttons = InlineKeyboardMarkup::make();
        if ($ip['ip'] !== null) {
            $buttons->addRow(TelegramUi::copy($ip['ip'], '📋 کپی آی‌پی'));
        }
        if ($ip['serverId'] !== null) {
            $buttons->addRow(InlineKeyboardButton::make('🖥 مشاهده سرور مرتبط',
                callback_data: 'ari2:view:'.$ip['serverId'].':1'));
        }
        if (ManageAdminArianetFloatingIps::guestEnabled() && $ip['type'] === 'ipv4' && $ip['ip'] !== null && $ip['serverId'] !== null) {
            $buttons->addRow(InlineKeyboardButton::make('⚙️ تنظیم آی‌پی روی سرور', callback_data: 'fip3:guest:'.$id.':configure'));
            $buttons->addRow(InlineKeyboardButton::make('حذف تنظیم از سرور', callback_data: 'fip3:guest:'.$id.':remove'));
        }
        if (ManageAdminArianetFloatingIps::enabled() && $ip['type'] === 'ipv4' && $ip['ip'] !== null) {
            $buttons->addRow(InlineKeyboardButton::make($ip['serverId'] === null ? '🔗 تخصیص به سرور' : '🔁 انتقال به سرور دیگر',
                callback_data: 'fip2:targets:'.$id.':1'));
            if ($ip['serverId'] !== null) {
                $buttons->addRow(InlineKeyboardButton::make('آزادسازی از سرور', callback_data: 'fip2:prepare:'.$id.':unassign'));
            } elseif ($ip['protected'] === false) {
                $buttons->addRow(InlineKeyboardButton::make('🗑 حذف آی‌پی', callback_data: 'fip2:prepare:'.$id.':delete'));
            }
        }
        $buttons->addRow(InlineKeyboardButton::make('◀️ فهرست آی‌پی‌ها', callback_data: 'fip:list:'.$page));
        $fields = [
            ['آدرس', $ip['ip'] ?? 'نامشخص'],
            ['نام', $ip['name']],
            ['نوع', strtoupper($ip['type'])],
            ['دیتاسنتر', $ip['datacenter']],
            ['تخصیص ابری', self::floatingAssignment($ip['serverId'])],
            ['وضعیت ارائه‌دهنده', self::statusLabel($ip['status'], false)],
            ['زمان ایجاد', self::date($ip['createdAt'])],
            ['DNS معکوس', $ip['ptr']],
            ['محافظت از حذف', self::yesNo($ip['protected'])],
            ['نرخ ساعتی', self::floatingRate($ip['price']['hourly'] ?? null)],
            ['نرخ ماهانه', self::floatingRate($ip['price']['monthly'] ?? null)],
        ];
        if ($ip['type'] === 'ipv4' && $ip['ip'] !== null && $ip['serverId'] !== null) {
            $evidence = null;
            try {
                $evidence = app(ManageAdminArianetFloatingIps::class)->guestEvidence($root, $id, $ip['serverId'], $ip['ip']);
            } catch (Throwable) {
                // The Cloud inventory remains usable without local history.
            }
            $result = $evidence['result'] ?? null;
            $fields[] = ['آخرین وضعیت ثبت‌شده لینوکس', match ($result['state'] ?? null) {
                'managed' => 'تنظیم ماندگار',
                'absent' => 'بدون تنظیم',
                'foreign' => 'تنظیم خارج از دناگیت',
                'incomplete' => 'ناقص',
                default => 'تأیید نشده',
            }];
            $fields[] = ['آخرین آزمون SSH', match ($result['reachability'] ?? null) {
                'verified' => 'هویت همان سرور تأیید شد',
                'different_host' => 'هویت متفاوت',
                default => 'تأیید نشده',
            }];
        }
        $rows = '';
        $plain = '<b>🌐 جزئیات آی‌پی شناور</b>';
        foreach ($fields as [$label, $value]) {
            $rows .= self::row($label, $value);
            $plain .= "\n".TelegramUi::escape($label.': '.$value);
        }
        $note = 'وضعیت لینوکس و SSH مربوط به آخرین بررسی ثبت‌شده است، نه آزمون زنده. نرخ اعلامی حساب؛ هزینه واقعی تابع مدت استفاده است. آزاد بودن آی‌پی هزینه را متوقف نمی‌کند.';
        $this->render($bot, $plain."\n\n".$note, $buttons,
            '<h2>🌐 جزئیات آی‌پی شناور</h2><table bordered striped compact>'.$rows.'</table><footer>'.$note.'</footer>');
    }

    public function floatingCatalog(Nutgram $bot, string $requested): void
    {
        $root = $this->root($bot);
        if ($root === null) {
            return;
        }
        $page = self::number($requested, 100);
        $buttons = self::floatingBack(1);
        if ($page === null) {
            $this->render($bot, 'صفحه معتبر نیست.', $buttons);

            return;
        }
        try {
            $result = $this->cloud->floatingCatalog($root, $page);
        } catch (Throwable) {
            $this->render($bot, 'دریافت هزینه‌ها و سهمیه ممکن نیست؛ دوباره تلاش کنید.', $buttons);

            return;
        }
        $rows = '';
        $plain = '<b>💰 هزینه‌ها و سهمیه آی‌پی شناور</b>';
        foreach ($result['items'] as $dc) {
            $supported = $dc['supported'] === null ? 'نامشخص' : ($dc['supported'] ? 'پشتیبانی می‌شود' : 'ارائه نمی‌شود');
            $quota = self::amount($dc['used']).' از '.self::amount($dc['limit']);
            $ipv4 = self::floatingRate($dc['ipv4']['hourly'] ?? null).' / '.self::floatingRate($dc['ipv4']['monthly'] ?? null);
            $ipv6 = self::floatingRate($dc['ipv6']['hourly'] ?? null).' / '.self::floatingRate($dc['ipv6']['monthly'] ?? null);
            $label = $dc['name'].' ('.$dc['datacenter'].')';
            $rows .= self::row($label, $supported.' · سهمیه مصرف‌شده: '.$quota)
                .self::row('IPv4 (ساعتی / ماهانه)', $ipv4)
                .self::row('IPv6 (ساعتی / ماهانه)', $ipv6);
            $plain .= "\n\n".TelegramUi::escape($label."\n".$supported.' · سهمیه مصرف‌شده: '.$quota
                ."\nIPv4: ".$ipv4."\nIPv6: ".$ipv6);
        }
        $buttons = InlineKeyboardMarkup::make();
        if (ManageAdminArianetFloatingIps::enabled()) {
            foreach ($result['items'] as $dc) {
                if ($dc['supported'] === true && $dc['ipv4'] !== null && $dc['used'] !== null
                    && $dc['limit'] !== null && $dc['used'] < $dc['limit']) {
                    $buttons->addRow(InlineKeyboardButton::make('➕ خرید IPv4 · '.$dc['datacenter'], callback_data: 'fip2:buy:'.$dc['datacenter']));
                }
            }
        }
        $this->floatingNavigation($buttons, 'fip:catalog:', $page, $result['pages']);
        $buttons->addRow(InlineKeyboardButton::make('◀️ فهرست آی‌پی‌ها', callback_data: 'fip:list:1'));
        $note = 'سهمیه مربوط به حساب در هر دیتاسنتر است؛ سقف تخصیص روی یک سرور از این داده قابل تعیین نیست. نرخ‌ها به‌ازای هر آی‌پی هستند.';
        $this->render($bot, $plain.($rows === '' ? "\nاطلاعاتی یافت نشد." : '')."\n\n".$note, $buttons,
            '<h2>💰 هزینه‌ها و سهمیه آی‌پی شناور</h2>'
            .($rows === '' ? '<p>اطلاعاتی یافت نشد.</p>' : '<table bordered striped compact>'.$rows.'</table>')
            .'<footer>'.$note.'</footer>');
    }

    private static function floatingBack(int $page): InlineKeyboardMarkup
    {
        return InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('◀️ فهرست آی‌پی‌ها', callback_data: 'fip:list:'.$page))
            ->addRow(InlineKeyboardButton::make('◀️ سرورهای ابری', callback_data: 'ari2:list:1'));
    }

    private function floatingNavigation(InlineKeyboardMarkup $buttons, string $prefix, int $page, int $pages): void
    {
        $nav = [];
        if ($page > 1) {
            $nav[] = InlineKeyboardButton::make('◀️ قبلی', callback_data: $prefix.($page - 1));
        }
        if ($page < $pages) {
            $nav[] = InlineKeyboardButton::make('بعدی ▶️', callback_data: $prefix.($page + 1));
        }
        if ($nav !== []) {
            $buttons->addRow(...$nav);
        }
    }

    private static function floatingAssignment(?int $serverId): string
    {
        return $serverId === null ? 'بدون تخصیص' : 'سرور #'.$serverId;
    }

    private static function floatingRate(int|float|null $rials): string
    {
        if ($rials === null) {
            return 'نامشخص';
        }
        $formatted = rtrim(rtrim(number_format($rials / 10, 2, '.', ','), '0'), '.');

        return PersianCalendar::number($formatted).' تومان';
    }

    public function detail(Nutgram $bot, string $requestedId, string $requestedPage): void
    {
        $root = $this->root($bot);
        if ($root === null) {
            return;
        }
        $id = self::number($requestedId, PHP_INT_MAX);
        $page = self::number($requestedPage, 100);
        if ($id === null || $page === null) {
            $this->render($bot, 'شناسه یا صفحه معتبر نیست.', self::listBack(1));

            return;
        }
        $buttons = InlineKeyboardMarkup::make();
        $buttons->addRow(InlineKeyboardButton::make('🔄 تازه‌سازی', callback_data: 'ari2:view:'.$id.':'.$page));
        $buttons->addRow(InlineKeyboardButton::make('◀️ فهرست سرورها', callback_data: 'ari2:list:'.$page));

        try {
            $server = $this->cloud->detail($root, $id);
        } catch (Throwable) {
            $this->render($bot, 'جزئیات سرور در دسترس نیست؛ دوباره تلاش کنید.', $buttons);

            return;
        }

        $cost = null;
        try {
            $cost = $this->cloud->costs($root, $id);
        } catch (Throwable) {
            // Cost failure must not hide the already-verified server identity.
        }
        $link = null;
        $linkUnavailable = false;
        $nodeName = null;
        try {
            $link = $this->links->linked($root, $id);
            if ($link !== null) {
                try {
                    $node = $this->nodes->cloudLinkNode($root, $link['nodeUuid']);
                    $nodeName = $node['name'];
                } catch (Throwable) {
                    // The saved identity remains visible even during RW downtime.
                }
            }
        } catch (Throwable) {
            $linkUnavailable = true;
        }

        $buttons = InlineKeyboardMarkup::make();
        if ($server['ipv4'] !== null) {
            $buttons->addRow(TelegramUi::copy($server['ipv4'], '📋 کپی IPv4'));
        }
        $buttons->addRow(
            InlineKeyboardButton::make('💰 هزینه‌ها', callback_data: 'ari2:cost:'.$id.':'.$page),
            InlineKeyboardButton::make('🕒 سوابق عملیات', callback_data: 'ari2:history:'.$id.':'.$page.':1'),
        );
        $buttons->addRow(InlineKeyboardButton::make('⚙️ عملیات سرور', callback_data: 'ari9:menu:'.$id.':'.$page));
        $buttons->addRow(InlineKeyboardButton::make('🔎 پیش‌نمایش تعویض IPv4',
            callback_data: 'ari4:preview:'.$id.':'.$page));
        if (! $linkUnavailable) {
            if ($link === null) {
                $buttons->addRow(InlineKeyboardButton::make('🔗 اتصال به نود',
                    callback_data: 'ari3:nodes:'.$id.':'.$page.':1'));
            } else {
                $buttons->addRow(InlineKeyboardButton::make('🖥️ مشاهده نود مرتبط',
                    callback_data: 'node1:view:'.$link['nodeUuid']));
                $buttons->addRow(
                    InlineKeyboardButton::make('🔁 تغییر نود',
                        callback_data: 'ari3:nodes:'.$id.':'.$page.':1'),
                    InlineKeyboardButton::make('⛓️ قطع ارتباط',
                        callback_data: 'ari3:unlink:'.$id.':'.$page),
                );
            }
        }
        $buttons->addRow(InlineKeyboardButton::make('🔄 تازه‌سازی', callback_data: 'ari2:view:'.$id.':'.$page));
        $buttons->addRow(InlineKeyboardButton::make('◀️ فهرست سرورها', callback_data: 'ari2:list:'.$page));

        $fee = self::changeFee($server);
        $fields = [
            ['وضعیت', self::statusLabel($server['status'], false)],
            ['شناسه', (string) $id],
            ['دیتاسنتر', $server['datacenter']],
            ['پلن', $server['planId'] === null ? 'نامشخص' : '#'.$server['planId']],
            ['دیسک', $server['diskGb'] === null ? 'نامشخص' : self::digits($server['diskGb']).' گیگابایت'],
            ['IPv4', $server['ipv4'] ?? 'نامشخص'],
            ['IPv6', $server['ipv6'] ?? 'نامشخص'],
            ['تعویض رایگان باقی‌مانده', $server['freeLeft'] === null ? 'نامشخص' : self::digits($server['freeLeft'])],
            ['هزینه تعویض بعدی', $fee],
            ['امکان تعویض IP', self::yesNo($server['changeAllowed'])],
            ['عملیات IP معلق', self::yesNo($server['pending'])],
            ['برآورد ماهانه', $cost === null || $cost['monthlyRials'] === null
                ? 'نامشخص' : self::toman($cost['monthlyRials'])],
            ['نود مرتبط', $linkUnavailable ? 'در دسترس نیست'
                : ($link === null ? 'ثبت نشده' : ($nodeName ?? 'ثبت شده؛ اطلاعات نود در دسترس نیست'))],
        ];

        $richRows = '';
        $simple = '<b>☁️ '.TelegramUi::escape($server['name']).'</b>'."\n";
        foreach ($fields as [$label, $value]) {
            $richRows .= self::row($label, $value);
            $simple .= "\n".TelegramUi::escape($label).': '.TelegramUi::escape($value);
        }
        $rich = '<h2>☁️ '.TelegramUi::escape($server['name']).'</h2>'
            .'<table bordered striped compact>'.$richRows.'</table>';
        $this->render($bot, $simple, $buttons, $rich);
    }

    public function operations(Nutgram $bot, string $rawId, string $rawPage, bool $refresh = false): void
    {
        $actor = $this->root($bot);
        if ($actor === null) {
            return;
        }
        $id = self::number($rawId, PHP_INT_MAX);
        $page = self::number($rawPage, 100);
        if ($id === null || $page === null) {
            $this->render($bot, 'انتخاب معتبر نیست.', self::listBack(1));

            return;
        }
        $buttons = InlineKeyboardMarkup::make();
        $back = InlineKeyboardButton::make('◀️ جزئیات سرور', callback_data: 'ari2:view:'.$id.':'.$page);
        try {
            if ($refresh) {
                $this->operations->reconcile($actor, $id);
            }
            $last = $this->operations->status($actor, $id);
            if ($last !== null && $last['operation'] === 'delete' && $last['status'] === 'completed') {
                $this->render($bot, 'حذف سرور تأیید شد.', self::listBack($page));

                return;
            }
            try {
                $server = $this->cloud->detail($actor, $id);
            } catch (Throwable) {
                if ($last === null) {
                    throw new \RuntimeException('Cloud status unavailable.');
                }
                $server = ['name' => 'سرور شماره '.self::digits($id), 'status' => 'نامشخص'];
            }
        } catch (Throwable) {
            $buttons->addRow(InlineKeyboardButton::make('🔄 بررسی وضعیت', callback_data: 'ari9:refresh:'.$id.':'.$page));
            $buttons->addRow(InlineKeyboardButton::make('◀️ فهرست سرورها', callback_data: 'ari2:list:'.$page));
            $this->render($bot, 'دریافت وضعیت عملیات ممکن نیست؛ نتیجه را دوباره بررسی کنید.', $buttons->addRow($back));

            return;
        }
        $busy = $last !== null && in_array($last['status'], ['prepared', 'reserved', 'accepted', 'uncertain'], true);
        if ($this->operations->enabled() && ! $busy) {
            foreach (ManageAdminArianetOperations::available($server['status']) as $operation) {
                $buttons->addRow(InlineKeyboardButton::make(self::operation($operation),
                    callback_data: 'ari9:p:'.$id.':'.$page.':'.$operation));
            }
        }
        if ($this->operations->maintenanceEnabled() && ! $busy && ManageAdminArianetOperations::available($server['status']) !== []) {
            $buttons->addRow(InlineKeyboardButton::make('💿 نصب مجدد سیستم‌عامل', callback_data: 'ari9:choices:'.$id.':'.$page.':rebuild:1'));
            if ($server['status'] !== 'running') {
                $buttons->addRow(InlineKeyboardButton::make('📦 تغییر پلن', callback_data: 'ari9:choices:'.$id.':'.$page.':change_plan:1'));
            }
            $buttons->addRow(InlineKeyboardButton::make('🔴 حذف سرور', callback_data: 'ari9:p:'.$id.':'.$page.':delete'));
        }
        $buttons->addRow(InlineKeyboardButton::make('🔄 بررسی وضعیت', callback_data: 'ari9:refresh:'.$id.':'.$page));
        if (($last['status'] ?? null) === 'prepared') {
            $buttons->addRow(InlineKeyboardButton::make('❌ لغو پیش‌نمایش', callback_data: 'ari9:discard:'.$id.':'.$page));
        }
        if ($last !== null && in_array($last['status'], ['reserved', 'uncertain', 'accepted'], true)) {
            $buttons->addRow(InlineKeyboardButton::make('بررسی دستی نتیجه', callback_data: 'ari9:review:'.$id.':'.$page));
        }
        $buttons->addRow($back);
        $buttons->addRow(InlineKeyboardButton::make('◀️ فهرست سرورها', callback_data: 'ari2:list:'.$page));
        $message = $server['name']."\n".self::statusLabel($server['status'], false);
        if ($last !== null) {
            $message .= "\n".self::operation($last['operation']).': '.match ($last['status']) {
                'prepared' => 'در انتظار تأیید',
                'accepted' => 'در حال انجام',
                'reserved', 'uncertain' => 'نامشخص؛ عملیات را تکرار نکنید',
                'completed' => 'تأیید شد',
                'failed' => 'ناموفق',
                'expired' => 'منقضی شد',
                'cancelled' => 'لغو شد',
                'reviewed' => 'بررسی دستی خاتمه یافت؛ موفقیت تأیید نشده',
                default => 'نامشخص',
            };
        }
        if (! $this->operations->enabled()) {
            $message .= "\nعملیات سرور فعلاً غیرفعال است.";
        } elseif (! $this->operations->maintenanceEnabled()) {
            $message .= "\nنصب مجدد، تغییر پلن و حذف فعلاً غیرفعال‌اند.";
        }
        $this->render($bot, '<b>⚙️ عملیات سرور</b>'."\n\n".TelegramUi::escape($message), $buttons,
            '<h2>⚙️ عملیات سرور</h2><p>'.TelegramUi::escape($message).'</p>');
    }

    public function discardOperation(Nutgram $bot, string $rawId, string $rawPage): void
    {
        $actor = $this->root($bot);
        $id = self::number($rawId, PHP_INT_MAX);
        $page = self::number($rawPage, 100);
        if ($actor === null || $id === null || $page === null) {
            return;
        }
        try {
            $this->operations->discardPrepared($actor, $id);
        } catch (Throwable) {
            $this->render($bot, 'پیش‌نمایش قابل لغو نیست یا به مدیر دیگری تعلق دارد.',
                InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('◀️ عملیات سرور',
                    callback_data: 'ari9:menu:'.$id.':'.$page)));

            return;
        }
        $this->operations($bot, $rawId, $rawPage);
    }

    public function reviewOperation(Nutgram $bot, string $rawId, string $rawPage, ?string $token = null): void
    {
        $actor = $this->root($bot);
        $id = self::number($rawId, PHP_INT_MAX);
        $page = self::number($rawPage, 100);
        if ($actor === null || $id === null || $page === null) {
            return;
        }
        $back = InlineKeyboardButton::make('◀️ عملیات سرور', callback_data: 'ari9:menu:'.$id.':'.$page);
        try {
            if ($token !== null) {
                $this->operations->closeUnknown($actor, $id, $token);
                $this->operations($bot, $rawId, $rawPage);

                return;
            }
            $review = $this->operations->reviewUnknown($actor, $id);
            $buttons = InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('نتیجه را در پنل بررسی کردم', callback_data: 'ari9:close:'.$id.':'.$page.':'.$review['token']))
                ->addRow($back);
            $this->render($bot, 'فقط اگر نتیجه درخواست قبلی را در پنل آریاسرویس بررسی کرده‌اید و مطمئن هستید عملیات معلق نیست، تأیید کنید. این کار درخواست قبلی را تکرار نمی‌کند و به معنی موفقیت آن نیست.', $buttons);
        } catch (Throwable) {
            $this->render($bot, 'بررسی دستی هنوز ممکن نیست. پس از گذشت ده دقیقه و پایان عملیات در پنل، دوباره بررسی کنید.', InlineKeyboardMarkup::make()->addRow($back));
        }
    }

    public function maintenanceChoices(Nutgram $bot, string $rawId, string $rawPage, string $operation, string $rawChoicePage): void
    {
        $actor = $this->root($bot);
        if ($actor === null) {
            return;
        }
        $id = self::number($rawId, PHP_INT_MAX);
        $page = self::number($rawPage, 100);
        $choicePage = self::number($rawChoicePage, 100);
        if ($id === null || $page === null || $choicePage === null) {
            return;
        }
        $buttons = InlineKeyboardMarkup::make();
        $back = InlineKeyboardButton::make('◀️ عملیات سرور', callback_data: 'ari9:menu:'.$id.':'.$page);
        try {
            $choices = $this->operations->choices($actor, $id, $operation);
            $pages = max(1, (int) ceil(count($choices) / 6));
            if ($choicePage > $pages) {
                throw new \RuntimeException('Invalid selection page.');
            }
            $token = bin2hex(random_bytes(8));
            $items = array_slice($choices, ($choicePage - 1) * 6, 6);
            Cache::put('ari9:choices:'.$actor.':'.$token, [
                'server' => $id, 'page' => $page, 'operation' => $operation, 'items' => $items,
            ], now()->addMinutes(10));
            foreach ($items as $index => $item) {
                $buttons->addRow(InlineKeyboardButton::make($item['label'], callback_data: 'ari9:pick:'.$token.':'.$index));
            }
            if ($choicePage > 1) {
                $buttons->addRow(InlineKeyboardButton::make('◀️ قبلی', callback_data: 'ari9:choices:'.$id.':'.$page.':'.$operation.':'.($choicePage - 1)));
            }
            if ($choicePage < $pages) {
                $buttons->addRow(InlineKeyboardButton::make('بعدی ▶️', callback_data: 'ari9:choices:'.$id.':'.$page.':'.$operation.':'.($choicePage + 1)));
            }
            $message = $items === [] ? 'گزینه قابل انتخاب وجود ندارد.' : 'گزینه موردنظر را انتخاب کنید.';
            $this->render($bot, '<b>'.TelegramUi::escape(self::operation($operation)).'</b>'."\n\n".$message,
                $buttons->addRow($back));
        } catch (Throwable) {
            $this->render($bot, 'دریافت گزینه‌ها ممکن نیست؛ وضعیت سرور را بررسی کنید.', $buttons->addRow($back));
        }
    }

    public function maintenancePick(Nutgram $bot, string $token, string $rawIndex): void
    {
        $actor = $this->root($bot);
        if ($actor === null || preg_match('/\A[a-f0-9]{16}\z/D', $token) !== 1
            || preg_match('/\A[0-5]\z/D', $rawIndex) !== 1) {
            return;
        }
        $draft = Cache::get('ari9:choices:'.$actor.':'.$token);
        $target = is_array($draft) ? ($draft['items'][(int) $rawIndex]['value'] ?? null) : null;
        if (! is_string($target)) {
            $this->render($bot, 'انتخاب منقضی شده است.', self::listBack(1));

            return;
        }
        $this->prepareOperation($bot, (string) $draft['server'], (string) $draft['page'], $draft['operation'], $target);
    }

    public function prepareOperation(Nutgram $bot, string $rawId, string $rawPage, string $operation, string $target = ''): void
    {
        $actor = $this->root($bot);
        if ($actor === null) {
            return;
        }
        $id = self::number($rawId, PHP_INT_MAX);
        $page = self::number($rawPage, 100);
        if ($id === null || $page === null) {
            return;
        }
        $back = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('◀️ عملیات سرور', callback_data: 'ari9:menu:'.$id.':'.$page));
        try {
            $prepared = $this->operations->prepare($actor, $id, $operation, $target);
        } catch (Throwable) {
            $this->render($bot, 'آماده‌سازی عملیات ممکن نیست؛ وضعیت سرور و درخواست قبلی را بررسی کنید.', $back);

            return;
        }
        $snapshot = $prepared['snapshot'];
        $suffix = $id.':'.$page.':'.$prepared['token'];
        $buttons = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('تأیید '.self::operation($operation), callback_data: 'ari9:a:'.$suffix))
            ->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: 'ari9:c:'.$suffix));
        $warning = match ($operation) {
            'poweron' => 'روشن شدن سرور به معنی سلامت اتصال کاربران نیست.',
            'delete' => 'حذف دائمی است؛ دیسک اصلی و پشتیبان‌های وابسته پاک می‌شوند. اسنپ‌شات‌ها و منابع مستقل باقی می‌مانند و ممکن است هزینه داشته باشند.',
            'rebuild' => 'تمام داده‌های دیسک اصلی پاک می‌شوند. رمز جدید در بات نمایش داده نمی‌شود؛ در صورت نیاز از پنل آریاسرویس رمز را بازنشانی کنید و دسترسی و Fingerprint جدید SSH را بررسی کنید.',
            'change_plan' => 'نرخ پایه جدید پلن اعمال می‌شود. بازگشت به پلن کوچک‌تر ممکن نیست؛ روشن کردن سرور تأیید جداگانه دارد.',
            default => 'این عملیات ممکن است اتصال کاربران را قطع کند. هزینه سرور با خاموش شدن متوقف نمی‌شود.',
        };
        $extra = match ($operation) {
            'rebuild' => "\nسیستم‌عامل: ".$snapshot['image'],
            'change_plan' => "\nپلن فعلی: ".$snapshot['oldPlan']['name'].' · '.self::toman($snapshot['oldPlan']['hourlyRials']).' / ساعت'
                ."\nپلن جدید: ".$snapshot['newPlan']['name'].' · '.self::toman($snapshot['newPlan']['hourlyRials']).' / ساعت'
                ."\nبرآورد ماهانه جدید: ".self::toman($snapshot['newPlan']['monthlyRials']).' (نرخ پایه)',
            'delete' => "\nبرآورد ماهانه فعلی: ".self::toman($snapshot['monthlyRials']),
            default => '',
        };
        $message = self::operation($operation)."\n".$snapshot['name']."\n".$snapshot['ipv4'].$extra."\n\n".$warning;
        $this->render($bot, TelegramUi::escape($message), $buttons,
            '<h2>'.TelegramUi::escape(self::operation($operation)).'</h2><p>'.TelegramUi::escape($snapshot['name'])
            .'</p><p>'.TelegramUi::escape($snapshot['ipv4'].$extra).'</p><footer>'.TelegramUi::escape($warning).'</footer>');
    }

    public function finishOperation(Nutgram $bot, string $rawId, string $rawPage, string $token, bool $cancel = false): void
    {
        $actor = $this->root($bot);
        if ($actor === null) {
            return;
        }
        $id = self::number($rawId, PHP_INT_MAX);
        $page = self::number($rawPage, 100);
        if ($id === null || $page === null) {
            return;
        }
        try {
            if ($cancel) {
                $this->operations->cancel($actor, $id, $token);
            } else {
                $this->operations->confirm($actor, $id, $token);
            }
        } catch (Throwable) {
            $this->render($bot, 'تأیید معتبر نیست یا وضعیت تغییر کرده است؛ نتیجه عملیات را بررسی کنید.',
                InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('◀️ عملیات سرور',
                    callback_data: 'ari9:menu:'.$id.':'.$page)));

            return;
        }
        $this->operations($bot, $rawId, $rawPage);
    }

    public function costs(Nutgram $bot, string $requestedId, string $requestedPage): void
    {
        $root = $this->root($bot);
        if ($root === null) {
            return;
        }
        $id = self::number($requestedId, PHP_INT_MAX);
        $page = self::number($requestedPage, 100);
        if ($id === null || $page === null) {
            $this->render($bot, 'شناسه معتبر نیست.', self::listBack(1));

            return;
        }
        $buttons = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('🔄 تازه‌سازی', callback_data: 'ari2:cost:'.$id.':'.$page))
            ->addRow(InlineKeyboardButton::make('◀️ جزئیات سرور', callback_data: 'ari2:view:'.$id.':'.$page));
        try {
            $cost = $this->cloud->costs($root, $id);
        } catch (Throwable) {
            $this->render($bot, 'دریافت هزینه‌ها ممکن نیست؛ دوباره تلاش کنید.', $buttons);

            return;
        }

        $values = [
            ['نرخ ساعتی', self::money($cost['hourlyRials'])],
            ['برآورد ماهانه', self::money($cost['monthlyRials'])],
            ['مبنای محاسبه ماهانه', $cost['hoursPerMonth'] === null ? 'نامشخص'
                : self::digits($cost['hoursPerMonth']).' ساعت'],
            ['اسنپ‌شات‌ها', self::amount($cost['snapshots'])],
            ['پشتیبان‌های نگه‌داری‌شده', self::amount($cost['backups'])],
        ];
        $rows = '';
        $simple = '<b>💰 هزینه‌های سرور</b>';
        foreach ($values as [$name, $value]) {
            $rows .= self::row($name, $value);
            $simple .= "\n".TelegramUi::escape($name).': '.TelegramUi::escape($value);
        }
        $detail = '';
        foreach ($cost['lines'] as $line) {
            $label = $line['name'].' · '.$line['type'];
            $amount = self::money($line['monthlyRials']);
            $detail .= self::row($label, $amount);
            $simple .= "\n".TelegramUi::escape($label).': '.TelegramUi::escape($amount);
        }
        if ($cost['additionalLines'] > 0) {
            $simple .= "\n".'ردیف‌های بیشتر در پنل ارائه‌دهنده: '.self::digits($cost['additionalLines']);
        }

        $rich = '<h2>💰 هزینه‌های سرور</h2><table bordered striped compact>'.$rows.'</table>'
            .($detail === '' ? '' : '<h3>📋 ردیف‌های هزینه</h3><table bordered striped compact>'.$detail.'</table>')
            .'<footer>این مبالغ نرخ‌های فعلی آریاسرویس هستند، نه صورتحساب قطعی مصرف گذشته.</footer>';
        $this->render($bot, $simple, $buttons, $rich);
    }

    public function history(Nutgram $bot, string $requestedId, string $requestedListPage, string $requestedPage): void
    {
        $root = $this->root($bot);
        if ($root === null) {
            return;
        }
        $id = self::number($requestedId, PHP_INT_MAX);
        $listPage = self::number($requestedListPage, 100);
        $page = self::number($requestedPage, 100);
        if ($id === null || $listPage === null || $page === null) {
            $this->render($bot, 'درخواست معتبر نیست.', self::listBack(1));

            return;
        }
        $buttons = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('🔄 تازه‌سازی',
                callback_data: 'ari2:history:'.$id.':'.$listPage.':'.$page))
            ->addRow(InlineKeyboardButton::make('◀️ جزئیات سرور', callback_data: 'ari2:view:'.$id.':'.$listPage));
        try {
            $history = $this->cloud->history($root, $id, $page);
        } catch (Throwable) {
            $this->render($bot, 'دریافت سوابق عملیات ممکن نیست؛ دوباره تلاش کنید.', $buttons);

            return;
        }
        $buttons = InlineKeyboardMarkup::make();
        $nav = [];
        if ($page > 1) {
            $nav[] = InlineKeyboardButton::make('◀️ قبلی',
                callback_data: 'ari2:history:'.$id.':'.$listPage.':'.($page - 1));
        }
        if ($page < $history['pages']) {
            $nav[] = InlineKeyboardButton::make('بعدی ▶️',
                callback_data: 'ari2:history:'.$id.':'.$listPage.':'.($page + 1));
        }
        if ($nav !== []) {
            $buttons->addRow(...$nav);
        }
        $buttons->addRow(InlineKeyboardButton::make('🔄 تازه‌سازی',
            callback_data: 'ari2:history:'.$id.':'.$listPage.':'.$page));
        $buttons->addRow(InlineKeyboardButton::make('◀️ جزئیات سرور',
            callback_data: 'ari2:view:'.$id.':'.$listPage));

        $rows = '';
        $simple = '<b>🕒 سوابق عملیات سرور</b>'."\nصفحه ".self::digits($page).' از '.self::digits($history['pages']);
        foreach ($history['items'] as $action) {
            $label = self::operation($action['command']).' #'.$action['id'];
            $value = self::statusLabel($action['status'], true).' · '.self::date($action['startedAt']);
            $rows .= self::row($label, $value);
            $simple .= "\n".TelegramUi::escape($label).' — '.TelegramUi::escape($value);
        }
        $rich = '<h2>🕒 سوابق عملیات سرور</h2><p>صفحه '.self::digits($page)
            .' از '.self::digits($history['pages']).'</p>'
            .($rows === '' ? '<p>عملیاتی ثبت نشده است.</p>'
                : '<table bordered striped compact>'.$rows.'</table>')
            .'<footer>وضعیت عملیات از API آریاسرویس دریافت شده است؛ عملیات جدیدی اجرا نمی‌شود.</footer>';
        $this->render($bot, $simple.($rows === '' ? "\nعملیاتی ثبت نشده است." : ''), $buttons, $rich);
    }

    public function datacenters(Nutgram $bot): void
    {
        $root = $this->root($bot);
        if ($root === null) {
            return;
        }
        $buttons = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('🔄 تلاش مجدد', callback_data: 'ari2:dc'))
            ->addRow(InlineKeyboardButton::make('◀️ سرورهای ابری', callback_data: 'ari2:list:1'));
        try {
            $datacenters = $this->cloud->datacenters($root);
        } catch (Throwable) {
            $this->render($bot, 'دریافت دیتاسنترها ممکن نیست؛ دوباره تلاش کنید.', $buttons);

            return;
        }
        $buttons = InlineKeyboardMarkup::make();
        foreach ($datacenters as $dc) {
            $buttons->addRow(InlineKeyboardButton::make('🌍 '.self::short($dc['name'], 35),
                callback_data: 'ari2:plans:'.$dc['code'].':1'));
        }
        $buttons->addRow(InlineKeyboardButton::make('🔄 تازه‌سازی', callback_data: 'ari2:dc'));
        $buttons->addRow(InlineKeyboardButton::make('◀️ سرورهای ابری', callback_data: 'ari2:list:1'));
        $rich = '<h2>📦 پلن‌های سرور ابری</h2><p>دیتاسنتر را انتخاب کنید.</p>'
            .'<footer>پلن‌ها فقط برای مشاهده هستند؛ خریدی انجام نمی‌شود.</footer>';
        $this->render($bot, "📦 پلن‌های سرور ابری\n\n"
            .($datacenters === [] ? 'فعلاً دیتاسنتری قابل انتخاب نیست.' : 'یک دیتاسنتر انتخاب کنید.'), $buttons, $rich);
    }

    public function plans(Nutgram $bot, string $datacenter, string $requestedPage): void
    {
        $root = $this->root($bot);
        if ($root === null) {
            return;
        }
        $page = self::number($requestedPage, 100);
        if ($page === null || preg_match('/^[a-z][a-z0-9-]{0,31}$/D', $datacenter) !== 1) {
            $this->render($bot, 'انتخاب معتبر نیست.', InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('◀️ دیتاسنترها', callback_data: 'ari2:dc')));

            return;
        }
        $buttons = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('🔄 تلاش مجدد', callback_data: 'ari2:plans:'.$datacenter.':'.$page))
            ->addRow(InlineKeyboardButton::make('◀️ دیتاسنترها', callback_data: 'ari2:dc'));
        try {
            $plans = $this->cloud->plans($root, $datacenter, $page);
        } catch (Throwable) {
            $this->render($bot, 'دریافت پلن‌ها ممکن نیست؛ دوباره تلاش کنید.', $buttons);

            return;
        }
        $buttons = InlineKeyboardMarkup::make();
        $nav = [];
        if ($page > 1) {
            $nav[] = InlineKeyboardButton::make('◀️ قبلی', callback_data: 'ari2:plans:'.$datacenter.':'.($page - 1));
        }
        if ($page < $plans['pages']) {
            $nav[] = InlineKeyboardButton::make('بعدی ▶️', callback_data: 'ari2:plans:'.$datacenter.':'.($page + 1));
        }
        if ($nav !== []) {
            $buttons->addRow(...$nav);
        }
        $buttons->addRow(InlineKeyboardButton::make('🔄 تازه‌سازی', callback_data: 'ari2:plans:'.$datacenter.':'.$page));
        $buttons->addRow(InlineKeyboardButton::make('◀️ دیتاسنترها', callback_data: 'ari2:dc'));

        $rows = '';
        $simple = '<b>📦 پلن‌های '.TelegramUi::escape($datacenter).'</b>'
            ."\nصفحه ".self::digits($page).' از '.self::digits($plans['pages']);
        foreach ($plans['items'] as $plan) {
            $name = $plan['name'].' #'.$plan['id'];
            $ram = $plan['memoryMb'] === null ? 'N/A RAM'
                : ($plan['memoryMb'] % 1024 === 0
                    ? number_format(intdiv($plan['memoryMb'], 1024)).' GB RAM'
                    : number_format($plan['memoryMb']).' MB RAM');
            $specs = "\u{2066}".($plan['cores'] === null ? 'N/A' : number_format($plan['cores'])).' vCPU · '
                .$ram.' · '.($plan['diskGb'] === null ? 'N/A' : number_format($plan['diskGb'])).' GB Disk'."\u{2069}";
            $price = 'ساعتی: '.self::money($plan['hourlyRials'])
                .' · ماهانه: '.self::money($plan['monthlyRials']);
            $rows .= self::row($name, $specs).self::row('هزینه پایه', $price);
            $simple .= "\n\n<b>".TelegramUi::escape($name).'</b>'
                ."\n".TelegramUi::escape($specs)
                ."\n".TelegramUi::escape($price);
        }
        $rich = '<h2>📦 پلن‌های '.TelegramUi::escape($datacenter).'</h2><p>صفحه '
            .self::digits($page).' از '.self::digits($plans['pages']).'</p>'
            .($rows === '' ? '<p>پلنی برای نمایش وجود ندارد.</p>'
                : '<table bordered striped compact>'.$rows.'</table>');
        $this->render($bot, $simple.($rows === '' ? "\nپلنی یافت نشد." : ''), $buttons, $rich);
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

    private function render(
        Nutgram $bot,
        string $fallback,
        InlineKeyboardMarkup $buttons,
        ?string $rich = null,
    ): void {
        if ($bot->isCallbackQuery()) {
            TelegramUi::answerCallback($bot);
        }
        if ($rich !== null) {
            try {
                TelegramUi::editRichText($bot, new InputRichMessage(html: $rich, is_rtl: true), $buttons);

                return;
            } catch (TelegramException) {
                // Render the same trusted projection with native HTML on unsupported clients.
            }
        }
        if ($bot->isCallbackQuery()) {
            TelegramUi::editText($bot, $fallback, $buttons, 'HTML');

            return;
        }
        $bot->sendMessage(text: $fallback, reply_markup: $buttons, parse_mode: 'HTML');
    }

    private static function listBack(int $page): InlineKeyboardMarkup
    {
        return InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('◀️ فهرست سرورها', callback_data: 'ari2:list:'.$page));
    }

    private static function row(string $label, string $value): string
    {
        return '<tr><td>'.TelegramUi::escape($label).'</td><td><b>'
            .TelegramUi::escape($value).'</b></td></tr>';
    }

    private static function number(string $value, int $max): ?int
    {
        if (preg_match('/^[1-9][0-9]*$/D', $value) !== 1
            || strlen($value) > strlen((string) $max)) {
            return null;
        }
        $number = filter_var($value, FILTER_VALIDATE_INT);

        return is_int($number) && $number <= $max ? $number : null;
    }

    private static function short(string $value, int $max): string
    {
        $clean = trim((string) preg_replace('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]+/u', ' ', $value));

        return mb_substr($clean, 0, $max);
    }

    private static function digits(int $value): string
    {
        return PersianCalendar::number(number_format($value));
    }

    private static function amount(?int $value): string
    {
        return $value === null ? 'نامشخص' : self::digits($value);
    }

    private static function money(?int $rials): string
    {
        return $rials === null ? 'نامشخص' : self::toman($rials);
    }

    private static function toman(int $rials): string
    {
        return TelegramUi::tomanPersian($rials).' تومان';
    }

    private static function statusIcon(string $status): string
    {
        return match ($status) {
            'running' => '🟢',
            'off', 'stopped', 'powered_off', 'poweredoff' => '⏸️',
            'building', 'starting', 'pending' => '🟡',
            'error', 'failed' => '🔴',
            default => '⚪',
        };
    }

    private static function statusLabel(string $status, bool $action): string
    {
        if ($status === 'running') {
            return $action ? '🟡 در حال انجام' : '🟢 روشن';
        }

        return match ($status) {
            'success', 'completed' => '🟢 موفق',
            'off', 'stopped', 'powered_off', 'poweredoff' => '⏸️ خاموش',
            'building', 'starting', 'pending', 'running_action', 'in_progress' => '🟡 در حال انجام',
            'error', 'failed' => '🔴 ناموفق',
            default => $status === 'نامشخص' ? 'نامشخص' : '⚪ '.self::short($status, 24),
        };
    }

    private static function yesNo(?bool $value): string
    {
        return $value === null ? 'نامشخص' : ($value ? 'بله' : 'خیر');
    }

    /** @param array<string,mixed> $server */
    private static function changeFee(array $server): string
    {
        if ($server['freeLeft'] !== null && $server['freeLeft'] > 0) {
            return 'رایگان ('.self::digits($server['freeLeft']).' مرتبه باقی‌مانده)';
        }
        if ($server['changeFeeRials'] !== null) {
            return self::toman($server['changeFeeRials']);
        }

        return 'نامشخص';
    }

    private static function date(string $utc): string
    {
        if ($utc === 'نامشخص') {
            return $utc;
        }

        return PersianCalendar::utcDateTime($utc);
    }

    private static function operation(string $command): string
    {
        return match ($command) {
            'create' => 'ایجاد سرور',
            'change_ipv4' => 'تعویض IPv4',
            'reboot', 'reset' => 'راه‌اندازی مجدد',
            'poweron' => 'روشن‌کردن',
            'poweroff', 'shutdown' => 'خاموش‌کردن',
            'rebuild' => 'نصب مجدد سیستم‌عامل',
            'change_plan' => 'تغییر پلن',
            'delete' => 'حذف سرور',
            default => self::short($command, 30),
        };
    }
}
