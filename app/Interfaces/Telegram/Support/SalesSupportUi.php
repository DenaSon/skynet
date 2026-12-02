<?php

declare(strict_types=1);

namespace App\Interfaces\Telegram\Support;

use App\Modules\Sales\Application\SalesPanelRequests;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;
use SergiX44\Nutgram\Telegram\Properties\ButtonStyle;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use SergiX44\Nutgram\Telegram\Types\RichMessage\InputRichMessage;

/** Small static guides and one configured Telegram contact; no ticket system. */
final readonly class SalesSupportUi
{
    public function __construct(private SalesHomeUi $home) {}

    /** @var array<string, array{client: string, source: string, url: string, import: string}> */
    private const DEVICE_CLIENTS = [
        'android' => [
            'client' => 'V2Box',
            'source' => 'گوگل‌پلی',
            'url' => 'https://play.google.com/store/apps/details?id=dev.hexasoftware.v2box',
            'import' => 'در V2Box، بخش اشتراک‌ها (Subscriptions) را باز کنید، لینک را اضافه و اشتراک را به‌روزرسانی کنید.',
        ],
        'ios' => [
            'client' => 'V2Box',
            'source' => 'اپ‌استور',
            'url' => 'https://apps.apple.com/us/app/v2box-v2ray-client/id6446814690',
            'import' => 'در V2Box، بخش اشتراک‌ها (Subscriptions) را باز کنید، لینک را اضافه و اشتراک را به‌روزرسانی کنید.',
        ],
        'windows' => [
            'client' => 'v2rayN',
            'source' => 'گیت‌هاب',
            'url' => 'https://github.com/2dust/v2rayN/releases/latest',
            'import' => 'در v2rayN، بخش گروه اشتراک (Subscription group) را باز کنید، لینک را اضافه و گروه را به‌روزرسانی کنید.',
        ],
        'macos' => [
            'client' => 'V2Box',
            'source' => 'اپ‌استور',
            'url' => 'https://apps.apple.com/us/app/v2box-v2ray-client/id6446814690',
            'import' => 'در V2Box، بخش اشتراک‌ها (Subscriptions) را باز کنید، لینک را اضافه و اشتراک را به‌روزرسانی کنید.',
        ],
    ];

    public function show(Nutgram $bot, string $page = 'support', bool $rich = true): void
    {
        $actor = $this->home->navigationActor($bot);
        if ($actor === null) {
            return;
        }
        if ($page === 'builder' && ! in_array('reseller', $actor->roles, true)) {
            $this->home->fallback($bot);

            return;
        }
        $canSetupPanel = in_array('member', $actor->roles, true)
            && ! in_array('reseller', $actor->roles, true)
            && ! in_array('admin', $actor->roles, true)
            && ! in_array('super-admin', $actor->roles, true);
        if ($page === 'panel-setup' && ! $canSetupPanel) {
            $this->home->fallback($bot);

            return;
        }
        $operator = $this->operatorUrl();
        $keyboard = InlineKeyboardMarkup::make();
        switch ($page) {
            case 'support':
                $text = '<b>💬 پشتیبانی</b>'."\n\n".($operator === null
                    ? 'ارتباط مستقیم فعلاً در دسترس نیست. راهنمای اتصال و خرید را ببینید.'
                    : 'برای گفتگو با اپراتور، دکمه «ارتباط با پشتیبان» را بزنید. گفتگوی خصوصی تلگرام باز می‌شود.');
                $keyboard->addRow(InlineKeyboardButton::make('📚 آموزش اتصال و خرید', callback_data: 'sales:help:apps', style: ButtonStyle::SUCCESS))
                    ->addRow(InlineKeyboardButton::make('🔧 رفع مشکل اتصال', callback_data: 'sales:help:troubleshoot'));
                if (in_array('reseller', $actor->roles, true)) {
                    $keyboard->addRow(InlineKeyboardButton::make('🧩 آموزش پلن‌ساز', callback_data: 'sales:help:builder'));
                }
                break;

            case 'apps':
                $text = '<b>📚 آموزش‌های DenaGate</b>'."\n\n"
                    .(in_array('reseller', $actor->roles, true)
                        ? "راهنمای پلن‌ساز یا نصب و اتصال را انتخاب کنید.\n\n"
                        : "دستگاه خود را انتخاب کنید تا راهنمای نصب و اتصال را ببینید.\n\n")
                    ."🤖 اندروید: V2Box · 🍎 آیفون / آیپد: V2Box\n"
                    .'🪟 ویندوز: v2rayN · 💻 مک: V2Box';
                if (in_array('reseller', $actor->roles, true)) {
                    $keyboard->addRow(InlineKeyboardButton::make('🧩 آموزش پلن‌ساز', callback_data: 'sales:help:builder', style: ButtonStyle::PRIMARY));
                }
                $keyboard->addRow(
                    InlineKeyboardButton::make('🤖 اندروید', callback_data: 'sales:help:android'),
                    InlineKeyboardButton::make('🍎 آیفون / آیپد', callback_data: 'sales:help:ios'),
                )->addRow(
                    InlineKeyboardButton::make('🪟 ویندوز', callback_data: 'sales:help:windows'),
                    InlineKeyboardButton::make('💻 مک', callback_data: 'sales:help:macos'),
                )->addRow(InlineKeyboardButton::make('🛒 آموزش خرید', callback_data: 'sales:help:purchase'));
                if ($canSetupPanel) {
                    $keyboard->addRow(InlineKeyboardButton::make('🧩 راه‌اندازی پنل فروش', callback_data: 'sales:help:panel-setup', style: ButtonStyle::PRIMARY));
                }
                $keyboard->addRow(InlineKeyboardButton::make('🔧 رفع مشکل اتصال', callback_data: 'sales:help:troubleshoot'));
                break;

            case 'panel-setup':
                $panelMinimum = TelegramUi::tomanPersian(SalesPanelRequests::minimumWalletBalanceRials());
                $text = '<b>🧩 راه‌اندازی پنل فروش</b>'."\n\n"
                    ."<b>۱. 💰 افزایش اعتبار</b>\n"
                    ."از بخش «اعتبار من»، موجودی خود را به حداقل <b>{$panelMinimum} تومان</b> برسانید. رسید پرداخت را ارسال کنید و منتظر تأیید شارژ بمانید.\n\n"
                    ."<b>۲. 📝 ثبت درخواست</b>\n"
                    ."از منوی اصلی، «درخواست پنل فروش» را انتخاب کنید؛ قوانین را بپذیرید و نام، نام خانوادگی و شماره موبایل خود را ثبت و تأیید کنید.\n\n"
                    ."<b>۳. ✅ شروع فروش</b>\n"
                    ."درخواست شما در کمتر از <b>۱ ساعت</b> بررسی و در صورت تأیید، پنل فعال می‌شود. سپس اشتراک‌ها را با <b>۳۵٪ تخفیف نمایندگی</b> تهیه کنید.\n\n"
                    .'<blockquote>'.$panelMinimum.' تومان، اعتبار اولیه شماست؛ هزینه راه‌اندازی نیست و بابت درخواست کسر نمی‌شود. این اعتبار برای خرید اشتراک و فروش به مشتریانتان در حساب شما باقی می‌ماند.</blockquote>';
                $keyboard->addRow(InlineKeyboardButton::make('💰 افزایش اعتبار', callback_data: 'sales:wallet:topup', style: ButtonStyle::SUCCESS))
                    ->addRow(InlineKeyboardButton::make('📝 درخواست پنل فروش', callback_data: 'sales:panel:request', style: ButtonStyle::PRIMARY));
                break;

            case 'builder':
                $text = '<b>🧩 آموزش پلن‌ساز</b>'."\n\n"
                    ."با «پلن سفارشی» برای هر مشتری سرویس متناسب بسازید.\n\n"
                    ."۱. از منوی نماینده، «پلن سفارشی» را باز کنید.\n\n"
                    ."۲. ابتدا حجم را انتخاب کنید یا عدد بفرستید؛ سپس مدت را به روز مشخص کنید.\n\n"
                    ."۳. قیمت نهایی با تخفیف نمایندگی را بررسی و «ادامه خرید» را بزنید.\n\n"
                    .'۴. پس از تکمیل خرید و فعال‌سازی، سرویس در «سرویس‌های من» نمایش داده می‌شود.'
                    ."\n\n<blockquote>برای پلن زمانی فقط مدت را انتخاب کنید. محدوده حجم و مدت هر پلن در خود پلن‌ساز مشخص است.</blockquote>";
                $keyboard->addRow(InlineKeyboardButton::make('🧩 ساخت سرویس سفارشی', callback_data: 'menu:builder'));
                break;

            case 'desktop':
                // Existing keyboards may still carry the combined desktop callback.
                $text = '<b>💻 اتصال در کامپیوتر</b>'."\n\n".'سیستم‌عامل خود را انتخاب کنید.';
                $keyboard->addRow(
                    InlineKeyboardButton::make('🪟 ویندوز', callback_data: 'sales:help:windows'),
                    InlineKeyboardButton::make('💻 مک', callback_data: 'sales:help:macos'),
                );
                break;

            case 'android':
            case 'ios':
            case 'windows':
            case 'macos':
                $device = match ($page) {
                    'android' => '🤖 اندروید',
                    'ios' => '🍎 آیفون / آیپد',
                    'windows' => '🪟 ویندوز',
                    default => '💻 مک',
                };
                $guide = self::DEVICE_CLIENTS[$page];
                $client = $guide['client'];
                $text = '<b>📱 اتصال در '.$device.'</b>'."\n\n"
                    .'برنامه پیشنهادی: <b>'.$client.'</b>'."\n\n"
                    .'۱. برنامه را از '.$guide['source']." با دکمه دانلود زیر نصب کنید.\n\n"
                    ."۲. از «سرویس‌های من» یا «تست رایگان»، <b>لینک اتصال</b> خود را کپی کنید.\n\n"
                    .'۳. '.$guide['import']."\n\n"
                    ."۴. یک سرور را انتخاب و اتصال را روشن کنید. مجوز اتصال را در صورت درخواست تأیید کنید.\n\n"
                    .'<blockquote>اگر سرورها نمایش داده نشدند، اشتراک را به‌روزرسانی کنید. نام گزینه‌ها ممکن است در نسخه‌های مختلف فرق کند. لینک خود را عمومی منتشر نکنید.</blockquote>';
                $keyboard->addRow(InlineKeyboardButton::make('⬇️ دانلود '.$client.' از '.$guide['source'], url: $guide['url']));
                if ($page === 'android') {
                    // Secondary option for clients that prefer the existing Android app.
                    $keyboard->addRow(InlineKeyboardButton::make('⬇️ دانلود جایگزین v2rayNG',
                        url: 'https://github.com/2dust/v2rayNG/releases/latest'));
                }
                break;

            case 'purchase':
                $text = '<b>🛒 آموزش خرید سرویس</b>'."\n\n"
                    ."۱. از «خرید سرویس»، پلن مناسب را انتخاب کنید.\n\n"
                    ."۲. مبلغ نهایی و روش پرداخت در دسترس را بررسی کنید.\n\n"
                    ."۳. 💰 اگر اعتبار کافی دارید، «پرداخت از اعتبار» را تأیید کنید؛ نیازی به رسید نیست.\n\n"
                    ."۴. 💳 برای واریز بانکی، شماره کارت را در صفحه پرداخت ببینید؛ پس از واریز «ارسال رسید پرداخت» را بزنید و عکس رسید را بفرستید.\n\n"
                    ."۵. وضعیت پرداخت و فعال‌سازی را از «سوابق خرید» پیگیری کنید.\n\n"
                    .'<blockquote>روش‌های پرداخت بر اساس موجودی و تنظیمات فعلی نمایش داده می‌شوند. سفارش ناتمام را از «سوابق خرید» ادامه دهید؛ ارسال رسید به‌معنای تأیید پرداخت نیست.</blockquote>';
                $keyboard->addRow(InlineKeyboardButton::make(ReplyMenuLabels::SALES_BUY, callback_data: 'sales:buy', style: ButtonStyle::SUCCESS))
                    ->addRow(InlineKeyboardButton::make('🧾 سوابق خرید', callback_data: 'sales:checkout:orders'));
                break;

            case 'troubleshoot':
                $text = '<b>🔧 رفع مشکل اتصال</b>'."\n\n"
                    ."📋 وضعیت، حجم باقی‌مانده و انقضای سرویس را در «سرویس‌های من» بررسی کنید.\n\n"
                    ."🔄 پروفایل را در برنامه به‌روز کنید و یک بار اتصال را قطع و وصل کنید.\n\n"
                    ."🌐 اتصال اینترنت را بررسی کنید؛ در صورت امکان با اینترنت دیگری هم امتحان کنید.\n\n"
                    .'<blockquote>اگر مشکل ادامه داشت، شماره سرویس و نوع دستگاه را برای پشتیبان بفرستید؛ لینک اتصال را عمومی منتشر نکنید.</blockquote>';
                break;

            default:
                $this->home->fallback($bot);

                return;
        }
        if ($operator !== null) {
            $keyboard->addRow(InlineKeyboardButton::make('💬 ارتباط با پشتیبان', url: $operator));
        }
        // Keep the service shortcut below the operator on support/connection pages.
        if (in_array($page, ['support', 'android', 'ios', 'windows', 'macos', 'troubleshoot'], true)) {
            $keyboard->addRow(InlineKeyboardButton::make('📋 سرویس‌های من', callback_data: 'sales:subs:list:0'));
        }

        $richHtml = match ($page) {
            'support' => $this->richSupport($operator !== null),
            'apps' => $this->richIndex($canSetupPanel, in_array('reseller', $actor->roles, true)),
            'android', 'ios', 'windows', 'macos', 'purchase', 'troubleshoot', 'panel-setup', 'builder' => $this->richGuide($page, $text),
            default => null,
        };

        // Preserve automatic plain HTML fallback and legacy simple callbacks,
        // without adding another visible button to the Rich guide.
        $plainKeyboard = clone $keyboard;
        $this->appendNavigation($plainKeyboard, $page);
        $this->appendNavigation($keyboard, $page);

        if ($rich && $richHtml !== null) {
            try {
                TelegramUi::answerCallback($bot);
                TelegramUi::editRichText($bot, new InputRichMessage(html: $richHtml, is_rtl: true), $keyboard);
            } catch (TelegramException $exception) {
                report($exception);
                $this->renderPlain($bot, $text, $plainKeyboard, false);
            }

            return;
        }

        $this->renderPlain($bot, $text, $keyboard);
    }

    private function appendNavigation(InlineKeyboardMarkup $keyboard, string $page): void
    {
        if (in_array($page, ['android', 'ios', 'windows', 'macos', 'desktop', 'purchase', 'troubleshoot', 'builder', 'panel-setup'], true)) {
            $keyboard->addRow(InlineKeyboardButton::make('◀️ آموزش‌ها', callback_data: 'sales:help:apps'));
        } elseif ($page === 'apps') {
            $keyboard->addRow(InlineKeyboardButton::make('◀️ پشتیبانی', callback_data: 'sales:support'));
        }
        $keyboard->addRow(InlineKeyboardButton::make('🏠 خانه', callback_data: 'sales:home'));
    }

    private function renderPlain(Nutgram $bot, string $text, InlineKeyboardMarkup $keyboard, bool $acknowledge = true): void
    {
        if ($bot->isCallbackQuery()) {
            if ($acknowledge) {
                TelegramUi::answerCallback($bot);
            }
            TelegramUi::editText($bot, $text, $keyboard, 'HTML');

            return;
        }
        $bot->sendMessage(text: $text, reply_markup: $keyboard, parse_mode: 'HTML');
    }

    private function richSupport(bool $hasOperator): string
    {
        return '<h4>💬 پشتیبانی دناگیت</h4>'
            .'<p>'.($hasOperator
                ? 'برای گفتگو با پشتیبان، دکمه «ارتباط با پشتیبان» را انتخاب کنید.'
                : 'ارتباط مستقیم فعلاً در دسترس نیست. از راهنمای اتصال و خرید استفاده کنید.')
            .'</p>'
            .'<details><summary>🔧 مشکل اتصال دارید؟</summary><p>'
            .'ابتدا وضعیت و حجم سرویس را در «سرویس‌های من» بررسی کنید، '
            .'سپس راهنمای رفع مشکل اتصال را باز کنید.'
            .'</p></details>'
            .'<details><summary>📚 راهنمای دستگاه و خرید</summary><p>'
            .'راهنمای نصب برنامه، واردکردن لینک اتصال و خرید را از بخش آموزش‌ها ببینید.'
            .'</p></details>';
    }

    private function richIndex(bool $canSetupPanel, bool $reseller): string
    {
        $html = '<h4>📚 آموزش‌های دناگیت</h4>'
            .'<p>برای مشاهده مراحل کامل، دستگاه یا موضوع را از دکمه‌های پایین انتخاب کنید.</p>'
            .'<details><summary>🤖 اندروید</summary><p>V2Box را از گوگل‌پلی دانلود و لینک اشتراک را اضافه کنید؛ v2rayNG نیز گزینه جایگزین است.</p></details>'
            .'<details><summary>🍎 آیفون و آیپد</summary><p>V2Box را از اپ‌استور دانلود و اشتراک را اضافه، به‌روز و فعال کنید.</p></details>'
            .'<details><summary>🪟 ویندوز</summary><p>در v2rayN لینک را به گروه اشتراک اضافه و سرور را انتخاب کنید.</p></details>'
            .'<details><summary>💻 مک</summary><p>V2Box را از اپ‌استور دانلود، لینک سرویس را وارد و اتصال را فعال کنید.</p></details>'
            .'<details><summary>🛒 خرید سرویس</summary><p>پس از انتخاب پلن، در صورت موجودی کافی با اعتبار حساب پرداخت کنید؛ برای واریز بانکی، رسید را ارسال و نتیجه را از سوابق خرید پیگیری کنید.</p></details>'
            .'<details><summary>🔧 رفع مشکل اتصال</summary><p>وضعیت سرویس، به‌روزبودن اشتراک و اینترنت خود را بررسی کنید.</p></details>';

        if ($canSetupPanel) {
            $minimum = TelegramUi::tomanPersian(SalesPanelRequests::minimumWalletBalanceRials());
            $html .= '<details><summary>🧩 راه‌اندازی پنل فروش</summary><p>با اعتبار اولیه '.$minimum.' تومان درخواست دهید؛ پس از تأیید، تخفیف نمایندگی ۳۵٪ اعمال می‌شود.</p></details>';
        } elseif ($reseller) {
            $html .= '<details><summary>🧩 آموزش پلن‌ساز</summary><p>حجم و مدت را به ترتیب انتخاب کنید، قیمت نمایندگی را ببینید و خرید را ادامه دهید. برای پلن زمانی فقط مدت لازم است.</p></details>';
        }

        return $html;
    }

    /** Reuse the existing guide copy for Rich and plain HTML presentation. */
    private function richGuide(string $page, string $text): string
    {
        $blocks = explode("\n\n", $text);
        $title = TelegramUi::escape(strip_tags((string) array_shift($blocks)));
        $intro = '';
        if (in_array($page, ['android', 'ios', 'windows', 'macos', 'builder'], true)) {
            $intro = '<p>'.array_shift($blocks).'</p>';
        } elseif ($page === 'panel-setup') {
            $minimum = TelegramUi::tomanPersian(SalesPanelRequests::minimumWalletBalanceRials());
            $intro = '<p>اعتبار اولیه: <b>'.$minimum.' تومان</b><br>تخفیف نمایندگی: <b>۳۵٪</b></p>';
        }

        $steps = [];
        $note = '';
        foreach ($blocks as $block) {
            if (str_starts_with($block, '<blockquote>')) {
                $note = str_replace(['<blockquote>', '</blockquote>'], '', $block);
            } else {
                $steps[] = $block;
            }
        }

        $html = '<h4>'.$title.'</h4>'.$intro;
        if ($page === 'panel-setup') {
            foreach ($steps as $step) {
                if (preg_match('~\A<b>(.*?)</b>\n(.*)\z~us', $step, $matches) === 1) {
                    $html .= '<details><summary>'.$matches[1].'</summary><p>'.$matches[2].'</p></details>';
                }
            }
        } else {
            $label = match ($page) {
                'purchase' => '🛒 مراحل خرید',
                'troubleshoot' => '🔧 بررسی و رفع مشکل',
                'builder' => '🧩 مراحل خرید سفارشی',
                default => '📱 مراحل نصب و اتصال',
            };
            $html .= '<details><summary>'.$label.'</summary><p>'
                .implode('<br><br>', $steps).'</p></details>';
        }
        if ($note !== '') {
            $html .= '<details><summary>💡 نکته مهم</summary><p>'.$note.'</p></details>';
        }

        return $html;
    }

    private function operatorUrl(): ?string
    {
        $username = config('telegram.sales.support_username');
        if (! is_string($username)) {
            return null;
        }
        $username = ltrim(trim($username), '@');

        return preg_match('/\A[A-Za-z][A-Za-z0-9_]{4,31}\z/D', $username) === 1
            ? 'https://t.me/'.$username : null;
    }
}
