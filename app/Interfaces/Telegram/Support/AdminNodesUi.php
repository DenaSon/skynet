<?php

declare(strict_types=1);

namespace App\Interfaces\Telegram\Support;

use App\Interfaces\Telegram\Processing\TelegramBotContext;
use App\Modules\Identity\Application\ResolveTelegramActor;
use App\Modules\Provisioning\Application\ManageAdminArianetFloatingIps;
use App\Modules\Provisioning\Application\ManageAdminNodes;
use App\Modules\Provisioning\Application\ManageNodeInstallation;
use App\Modules\Provisioning\Application\ManageSmartFloatingIpRotation;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;
use SergiX44\Nutgram\Telegram\Properties\ButtonStyle;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use SergiX44\Nutgram\Telegram\Types\RichMessage\InputRichMessage;
use Throwable;

/** NODE-01: private Super Admin Node read and one-time guided CREATE. */
final readonly class AdminNodesUi
{
    public function __construct(
        private PrivateTelegramUser $private,
        private ResolveTelegramActor $actors,
        private ManageAdminNodes $nodes,
        private ManageNodeInstallation $installations,
        private MenuRenderer $menus,
    ) {}

    public function browse(Nutgram $bot, string $requested = '1'): void
    {
        $root = $this->root($bot);
        if ($root === null) {
            return;
        }
        $page = ctype_digit($requested) && strlen($requested) <= 3 ? (int) $requested : 0;
        if ($page < 1 || $page > 100) {
            $this->render($bot, 'صفحه معتبر نیست.', $this->home());

            return;
        }

        try {
            $nodes = $this->nodes->all($root);
        } catch (Throwable) {
            $keyboard = $this->home();
            if (config('services.remnawave.node_ssh_setup_enabled') === true
                && config('services.remnawave.node_ssh_install_enabled') === true
                && $this->installations->recent($root) !== null) {
                $keyboard->addRow(InlineKeyboardButton::make('↪️ ادامه راه‌اندازی اخیر', callback_data: 'nw4:recent'));
            }
            $this->render($bot, '🖥️ مدیریت نودها'."\n\n".'دریافت فهرست ممکن نیست. می‌توانید وضعیت راه‌اندازی اخیر را جداگانه بررسی کنید.', $keyboard);

            return;
        }

        $pages = max(1, (int) ceil(count($nodes) / 10));
        $page = min($page, $pages);
        $keyboard = InlineKeyboardMarkup::make();
        $enabled = count(array_filter($nodes, static fn (array $node): bool => ! $node['disabled']));
        $online = count(array_filter($nodes, static fn (array $node): bool => ! $node['disabled'] && $node['connected']));
        $lines = ['🖥️ مدیریت نودها',
            'کل: '.count($nodes).' | فعال: '.$enabled.' | متصل: '.$online,
            "صفحه {$page} از {$pages}", '',
            $nodes === [] ? 'هنوز سروری اضافه نشده است.' : 'برای مشاهده جزئیات، یک سرور را انتخاب کنید.',
        ];
        foreach (array_slice($nodes, ($page - 1) * 10, 10) as $node) {
            $status = $node['disabled'] ? '⏸️' : ($node['connected'] ? '🟢' : '🔴');
            $keyboard->addRow(InlineKeyboardButton::make(
                $status.' '.$this->safe($node['name']), callback_data: 'node1:view:'.$node['uuid'],
            ));
        }
        $nav = [];
        if ($page > 1) {
            $nav[] = InlineKeyboardButton::make('◀️ قبلی', callback_data: 'node1:list:'.($page - 1));
        }
        if ($page < $pages) {
            $nav[] = InlineKeyboardButton::make('بعدی ▶️', callback_data: 'node1:list:'.($page + 1));
        }
        if ($nav !== []) {
            $keyboard->addRow(...$nav);
        }
        if (config('services.remnawave.node_ssh_setup_enabled') === true
            && config('services.remnawave.node_ssh_install_enabled') === true
            && $this->installations->recent($root) !== null) {
            $keyboard->addRow(InlineKeyboardButton::make('↪️ ادامه راه‌اندازی اخیر', callback_data: 'nw4:recent'));
        }
        if (config('services.remnawave.writes_enabled') === true) {
            $keyboard->addRow(
                InlineKeyboardButton::make('➕ ثبت نود آماده', callback_data: 'node1:begin'),
                InlineKeyboardButton::make('⚙️ عملیات گروهی', callback_data: 'node3:list'),
            );
        } else {
            $lines[] = '';
            $lines[] = '🔒 تغییرات فعلاً غیرفعال است؛ اطلاعات فقط قابل مشاهده‌اند.';
        }
        if (config('services.remnawave.node_ssh_setup_enabled') === true
            && config('services.remnawave.writes_enabled') === true) {
            $lines[] = '';
            $lines[] = 'افزودن سرور جدید از «شبکه» انجام می‌شود.';
            $lines[] = 'این بخش برای مدیریت نودها و ثبت نود از قبل نصب‌شده است.';
        }
        $keyboard->addRow(InlineKeyboardButton::make('🏷️ تگ‌ها', callback_data: 'node1:tags'));
        $keyboard->addRow(InlineKeyboardButton::make('🌐 مدیریت هاست‌ها', callback_data: 'host1:list:1'));
        $keyboard->addRow(InlineKeyboardButton::make('🧩 پروفایل‌های اتصال', callback_data: 'cfg1:list:1'));
        $keyboard->addRow(InlineKeyboardButton::make('📊 مانیتورینگ', callback_data: 'metrics:refresh'));
        $keyboard->addRow(InlineKeyboardButton::make('🔄 تازه‌سازی', callback_data: 'node1:list:'.$page));
        $keyboard->addRow(InlineKeyboardButton::make('◀️ شبکه', callback_data: 'menu:admin:servers'));

        $this->render($bot, implode("\n", $lines), $keyboard);
    }

    public function detail(Nutgram $bot, string $uuid): void
    {
        $root = $this->root($bot);
        if ($root === null) {
            return;
        }
        try {
            $node = $this->nodes->one($root, $uuid);
        } catch (Throwable) {
            $this->render($bot, 'اطلاعات این نود در دسترس نیست.', $this->listKeyboard());

            return;
        }
        $status = $node['disabled'] ? '⏸️ غیرفعال' : '🟢 فعال';
        $connected = $node['connected'] ? '🟢 متصل' : '🔴 قطع';
        $keyboard = InlineKeyboardMarkup::make();
        if (config('services.remnawave.writes_enabled') === true) {
            $keyboard->addRow(InlineKeyboardButton::make('✏️ ویرایش مشخصات', callback_data: 'node2:prepare:'.$node['uuid'].':edit'));
            $keyboard->addRow(InlineKeyboardButton::make('تغییر ریمارک هاست‌ها', callback_data: 'node1:remarks:'.$node['uuid']));
            $keyboard->addRow(InlineKeyboardButton::make(
                $node['disabled'] ? '▶️ فعال‌سازی' : '⏸️ غیرفعال‌سازی',
                callback_data: 'node2:prepare:'.$node['uuid'].($node['disabled'] ? ':enable' : ':disable'),
            ));
            $keyboard->addRow(
                InlineKeyboardButton::make('🔄 راه‌اندازی مجدد', callback_data: 'node2:prepare:'.$node['uuid'].':restart'),
                InlineKeyboardButton::make('📊 صفرکردن ترافیک', callback_data: 'node2:prepare:'.$node['uuid'].':reset'),
            );
            if ($node['disabled']) {
                $keyboard->addRow(InlineKeyboardButton::make('🗑️ حذف سرور', callback_data: 'node2:prepare:'.$node['uuid'].':delete'));
            }
            if (! $node['disabled'] && ManageAdminArianetFloatingIps::activationEnabled()) {
                $keyboard->addRow(InlineKeyboardButton::make('🌐 تعویض آی‌پی آماده', callback_data: 'f4:list:'.$node['uuid'].':1', style: ButtonStyle::SUCCESS));
            }
            if (! $node['disabled'] && config('services.remnawave.node_ssh_setup_enabled') === true
                && config('services.remnawave.node_ssh_install_enabled') === true) {
                $keyboard->addRow(InlineKeyboardButton::make('🔁 جایگزینی سرور', callback_data: 'nw5:begin:'.$node['uuid'], style: ButtonStyle::SUCCESS));
            }
        }
        $rotation = app(ManageSmartFloatingIpRotation::class);
        $recent = $rotation->recent($root, $node['uuid']);
        $pending = false;
        if ($recent !== null) {
            $result = $rotation->status($root, $recent);
            $state = $result['status'];
            $cleanupReview = $state === 'review' && in_array($result['snapshot']['reviewStage'] ?? null,
                ['retiring_guest', 'retiring_assignment', 'retiring_resource'], true);
            $pending = ! $cleanupReview && ! in_array($state, ['switched', 'duplicate', 'reviewed', 'retained', 'completed', 'failed'], true);
            $keyboard->addRow(InlineKeyboardButton::make('📋 وضعیت تعویض هوشمند', callback_data: 'f5:status:'.$recent));
        }
        if (! $pending && ! $node['disabled'] && ManageSmartFloatingIpRotation::enabled()) {
            $keyboard->addRow(InlineKeyboardButton::make('⚡ تعویض هوشمند آی‌پی', callback_data: 'f5:begin:'.$node['uuid'], style: ButtonStyle::SUCCESS));
        }
        $keyboard->addRow(InlineKeyboardButton::make('🔄 تازه‌سازی', callback_data: 'node1:view:'.$node['uuid']));
        $keyboard->addRow(InlineKeyboardButton::make('◀️ فهرست نودها', callback_data: 'node1:list:1'));
        $this->render($bot,
            '🖥️ جزئیات سرور'."\n\n"
            .'نام: '.$this->safe($node['name'])."\n"
            .'وضعیت: '.$status."\n"
            .'اتصال: '.$connected
            .(config('services.remnawave.writes_enabled') === true ? '' : "\n\n🔒 تغییرات فعلاً غیرفعال است."),
            $keyboard,
        );
    }

    public function tags(Nutgram $bot): void
    {
        $root = $this->root($bot);
        if ($root === null) {
            return;
        }
        try {
            $tags = $this->nodes->tags($root);
            $text = "🏷️ تگ‌های نودها\n\n".($tags === []
                ? 'تگی ثبت نشده است.'
                : implode("\n", array_map(fn (string $tag): string => '• '.$this->safe($tag), $tags)));
        } catch (Throwable) {
            $text = 'دریافت تگ‌ها ممکن نیست.';
        }
        $this->render($bot, $text, $this->listKeyboard());
    }

    public function begin(Nutgram $bot): void
    {
        $root = $this->root($bot);
        if ($root === null) {
            return;
        }
        if (config('services.remnawave.writes_enabled') !== true) {
            $this->render($bot, "➕ ثبت نود آماده\n\nافزودن سرور فعلاً غیرفعال است.", $this->listKeyboard());

            return;
        }
        // A single pending Node text wizard per operator avoids misrouting input.
        Cache::forget(TelegramBotContext::current()->cacheKey('cfg02:draft:'.$root));
        Cache::forget(TelegramBotContext::current()->cacheKey('host01:draft:'.$root));
        Cache::forget(TelegramBotContext::current()->cacheKey('host02:draft:'.$root));
        Cache::forget(TelegramBotContext::current()->cacheKey('host02:batch:'.$root));
        Cache::forget(TelegramBotContext::current()->cacheKey('node02:draft:'.$root));
        Cache::forget(TelegramBotContext::current()->cacheKey('node03:draft:'.$root));
        $this->save($root, ['stage' => 'info']);
        $this->render($bot,
            "➕ ثبت نود آماده — گام ۱ از ۴\n\nاین مسیر برای سروری است که نود روی آن نصب شده است.\nنام و IP عمومی سرور را در یک پیام بفرستید:\n\n"
            .TelegramUi::code('Germany-01 | 194.5.192.133')."\n\nفقط IPv4 عمومی سرور؛ بدون دامنه و پورت.",
            $this->cancelKeyboard(), 'HTML');
    }

    /** Consume only a pending NODE-01 name/address input; preserve all original text handlers otherwise. */
    public function text(Nutgram $bot, string $input): bool
    {
        $telegramId = $this->private->id($bot);
        if ($telegramId === null) {
            return false;
        }
        $actor = $this->actors->handle($telegramId);
        if ($actor?->canManageRoles() !== true) {
            return false;
        }
        $root = $actor->userId;
        $state = $this->draft($root);
        if ($state === null || ! in_array($state['stage'] ?? null, ['info', 'node_port'], true)) {
            return false;
        }

        if ($state['stage'] === 'node_port') {
            if (! ctype_digit($input) || strlen($input) > 5
                || (int) $input < 1 || (int) $input > 65535) {
                $this->render($bot, 'پورت ارتباط نود باید عددی بین ۱ تا ۶۵۵۳۵ باشد. نمونه: 2222', $this->cancelKeyboard());

                return true;
            }
            try {
                $profiles = $this->nodes->profiles($root);
            } catch (Throwable) {
                $this->render($bot, 'دریافت پروفایل‌ها ممکن نشد. دوباره تلاش کنید.', $this->cancelKeyboard());

                return true;
            }
            $state['port'] = (int) $input;
            $state['stage'] = 'profile';
            $state['profiles'] = $profiles;
            $this->save($root, $state);
            $this->showProfiles($bot, $profiles);

            return true;
        }

        $parts = explode('|', $input);
        if (count($parts) !== 2 || strlen($input) > 330) {
            $this->render($bot, 'نام و IP را با یک | جدا کنید. نمونه: Germany-01 | 194.5.192.133', $this->cancelKeyboard());

            return true;
        }
        $name = trim($parts[0]);
        $address = trim($parts[1]);
        try {
            $this->nodes->validateRegistrationIdentity($root, $name, $address);
        } catch (Throwable) {
            $this->render($bot, 'نام یا IP عمومی سرور معتبر نیست. دامنه پذیرفته نمی‌شود.', $this->cancelKeyboard());

            return true;
        }
        $this->save($root, ['stage' => 'node_port', 'name' => $name, 'address' => $address]);
        $this->render($bot, "➕ ثبت نود آماده — گام ۲ از ۴\n\nپورت ارتباط نود با پنل را ارسال کنید.\nپورت پیش‌فرض نصب دناگیت: 2222\n\nاین پورت با پورت SSH و اتصال کاربران متفاوت است.".NetworkIpWarning::suffix($address), $this->cancelKeyboard());

        return true;
    }

    public function profile(Nutgram $bot, string $index): void
    {
        $root = $this->root($bot);
        if ($root === null) {
            return;
        }
        $state = $this->draft($root);
        $i = ctype_digit($index) && strlen($index) < 3 ? (int) $index : -1;
        if (($state['stage'] ?? null) !== 'profile' || ! isset($state['profiles'][$i]['uuid'])) {
            $this->expired($bot);

            return;
        }
        $selected = $state['profiles'][$i];
        try {
            $inbounds = $this->nodes->inbounds($root, $selected['uuid']);
        } catch (Throwable) {
            $this->render($bot, 'دریافت ورودی‌های این پروفایل ممکن نیست.', $this->cancelKeyboard());

            return;
        }
        $state['stage'] = 'inbounds';
        $state['profile'] = $selected;
        $state['inbounds'] = $inbounds;
        $state['selected'] = [];
        $this->save($root, $state);
        $this->showInbounds($bot, $state);
    }

    public function toggle(Nutgram $bot, string $index): void
    {
        $root = $this->root($bot);
        if ($root === null) {
            return;
        }
        $state = $this->draft($root);
        $i = ctype_digit($index) && strlen($index) < 3 ? (int) $index : -1;
        if (($state['stage'] ?? null) !== 'inbounds' || ! isset($state['inbounds'][$i]['uuid'])) {
            $this->expired($bot);

            return;
        }
        $uuid = $state['inbounds'][$i]['uuid'];
        $selected = $state['selected'];
        if (in_array($uuid, $selected, true)) {
            $selected = array_values(array_filter($selected, static fn (string $item): bool => $item !== $uuid));
        } else {
            $selected[] = $uuid;
        }
        $state['selected'] = $selected;
        $this->save($root, $state);
        $this->showInbounds($bot, $state);
    }

    public function preview(Nutgram $bot): void
    {
        $root = $this->root($bot);
        if ($root === null) {
            return;
        }
        $state = $this->draft($root);
        if (($state['stage'] ?? null) !== 'inbounds' || ($state['selected'] ?? []) === []) {
            $this->render($bot, 'حداقل یک ورودی را انتخاب کنید.', $this->cancelKeyboard());

            return;
        }
        if (! is_int($state['port'] ?? null) || $state['port'] < 1 || $state['port'] > 65535) {
            $this->render($bot, 'پورت نود مشخص نیست. ثبت را از ابتدا آغاز کنید.', $this->cancelKeyboard());

            return;
        }
        try {
            $this->nodes->validateRegistrationIdentity($root, $state['name'], $state['address']);
        } catch (ValidationException) {
            $this->render($bot, 'IP عمومی سرور معتبر نیست. ثبت را از ابتدا آغاز کنید.', $this->cancelKeyboard());

            return;
        }
        $token = bin2hex(random_bytes(16));
        $state['stage'] = 'preview';
        $state['token'] = $token;
        $this->save($root, $state);
        $title = '➕ ثبت نود آماده — گام ۴ از ۴';
        $notice = 'با تأیید، درخواست ساخت نود ارسال می‌شود. از تأیید دوباره خودداری کنید.';
        $warning = NetworkIpWarning::forAddress($state['address']);
        $fields = [
            'نام' => $this->safe($state['name']),
            'IP مدیریتی' => $this->safe($state['address']),
            'پورت ارتباط نود' => (string) $state['port'],
            'پروفایل' => $this->safe($state['profile']['name']),
            'ورودی‌های انتخاب‌شده' => (string) count($state['selected']),
        ];
        $rows = '';
        $fallback = '<b>'.$title."</b>\n\n";
        foreach ($fields as $label => $value) {
            $escaped = TelegramUi::escape($value);
            $rows .= '<tr><td>'.$label.'</td><td><b>'.$escaped.'</b></td></tr>';
            $fallback .= $label.': '.$escaped."\n";
        }
        $fallback .= "\n".$notice.($warning === '' ? '' : "\n\n".$warning);
        $rich = '<h2>'.$title.'</h2><table bordered striped compact>'.$rows.'</table>'
            .($warning === '' ? '' : '<p>'.$warning.'</p>').'<footer>'.$notice.'</footer>';
        $keyboard = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('✅ تأیید ساخت', callback_data: 'node1:apply:'.$token, style: ButtonStyle::SUCCESS))
            ->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: 'node1:cancel'));
        $this->renderPreview($bot, $rich, $fallback, $keyboard);
    }

    public function apply(Nutgram $bot, string $token): void
    {
        $root = $this->root($bot);
        if ($root === null) {
            return;
        }
        if (preg_match('/\A[a-f0-9]{32}\z/D', $token) !== 1) {
            $this->expired($bot);

            return;
        }
        $key = $this->key($root);
        $state = Cache::lock($key.':lock', 10)->block(2, static function () use ($key, $token): mixed {
            $draft = Cache::get($key);
            if (! is_array($draft) || ($draft['stage'] ?? null) !== 'preview'
                || ! is_string($draft['token'] ?? null) || ! hash_equals($draft['token'], $token)) {
                return null;
            }
            Cache::forget($key);

            return $draft;
        });
        if (! is_array($state)) {
            $this->expired($bot);

            return;
        }
        try {
            if (! is_int($state['port'] ?? null) || $state['port'] < 1 || $state['port'] > 65535) {
                throw ValidationException::withMessages(['node' => 'Node management port is missing.']);
            }
            $uuid = $this->nodes->create(
                $root, $state['name'], $state['address'],
                $state['profile']['uuid'], $state['selected'], $state['port'],
            );
            $this->render($bot, "✅ نود در پنل ثبت شد.\n\nاتصال واقعی سرور را جداگانه بررسی کنید.",
                InlineKeyboardMarkup::make()
                    ->addRow(InlineKeyboardButton::make('📄 جزئیات نود', callback_data: 'node1:view:'.$uuid))
                    ->addRow(InlineKeyboardButton::make('◀️ فهرست نودها', callback_data: 'node1:list:1')));
        } catch (ValidationException) {
            $this->render($bot, "درخواست اجرا نشد؛ مشخصات یا دسترسی تغییر کرده است.\n\nفهرست سرورها را تازه‌سازی کنید.",
                $this->listKeyboard());
        } catch (LockTimeoutException) {
            $this->render($bot, "عملیات دیگری روی سرورها در حال انجام است.\n\nابتدا فهرست را بررسی کنید.",
                $this->listKeyboard());
        } catch (Throwable) {
            // The remote POST might have succeeded despite a timeout or malformed
            // response. The consumed token MUST NEVER be reused to retry it.
            $this->render($bot, "نتیجه ثبت سرور مشخص نیست.\n\nپیش از هر اقدام، فهرست سرورها را بررسی کنید.",
                $this->listKeyboard());
        }
    }

    public function cancel(Nutgram $bot): void
    {
        $root = $this->root($bot);
        if ($root === null) {
            return;
        }
        Cache::forget($this->key($root));
        $this->browse($bot);
    }

    /** @param list<array{uuid:string,name:string}> $profiles */
    private function showProfiles(Nutgram $bot, array $profiles): void
    {
        $keyboard = InlineKeyboardMarkup::make();
        foreach ($profiles as $i => $profile) {
            $keyboard->addRow(InlineKeyboardButton::make(
                $this->safe($profile['name']), callback_data: 'node1:profile:'.$i,
            ));
        }
        $keyboard->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: 'node1:cancel'));
        $this->render($bot, "➕ ثبت نود آماده — گام ۳ از ۴\n\nپروفایل را انتخاب کنید."
            .($profiles === [] ? "\n\nهنوز پروفایلی در پنل وجود ندارد." : ''), $keyboard);
    }

    /** @param array<string, mixed> $state */
    private function showInbounds(Nutgram $bot, array $state): void
    {
        $keyboard = InlineKeyboardMarkup::make();
        foreach ($state['inbounds'] as $i => $inbound) {
            $marked = in_array($inbound['uuid'], $state['selected'], true) ? '✅' : '▫️';
            $keyboard->addRow(InlineKeyboardButton::make(
                $marked.' '.$this->safe($inbound['name']), callback_data: 'node1:inbound:'.$i,
            ));
        }
        if ($state['selected'] !== []) {
            $keyboard->addRow(InlineKeyboardButton::make('✅ بررسی نهایی', callback_data: 'node1:preview'));
        }
        $keyboard->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: 'node1:cancel'));
        $this->render($bot, "🔌 انتخاب ورودی‌ها\n\nیک یا چند ورودی را انتخاب کنید."
            .($state['inbounds'] === [] ? "\n\nاین پروفایل ورودی ندارد؛ انصراف دهید و پروفایل دیگری انتخاب کنید." : ''), $keyboard);
    }

    private function root(Nutgram $bot): ?int
    {
        $id = $this->private->id($bot);
        if ($id === null) {
            return null;
        }
        $actor = $this->actors->handle($id);
        if ($actor?->canManageRoles() !== true) {
            $this->menus->denyAccess($bot);

            return null;
        }

        return $actor->userId;
    }

    /** @return array<string, mixed>|null */
    private function draft(int $root): ?array
    {
        $value = Cache::get($this->key($root));

        return is_array($value) ? $value : null;
    }

    /** @param array<string, mixed> $value */
    private function save(int $root, array $value): void
    {
        Cache::put($this->key($root), $value, now()->addMinutes(10));
    }

    private function key(int $root): string
    {
        return TelegramBotContext::current()->cacheKey('node01:draft:'.$root);
    }

    private function safe(string $value): string
    {
        return mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value)), 0, 80);
    }

    private function expired(Nutgram $bot): void
    {
        $this->render($bot, 'این مرحله منقضی شده یا قبلاً انجام شده است.', $this->listKeyboard());
    }

    private function cancelKeyboard(): InlineKeyboardMarkup
    {
        return InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make(
            '❌ انصراف', callback_data: 'node1:cancel',
        ));
    }

    private function listKeyboard(): InlineKeyboardMarkup
    {
        return InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make(
            '◀️ فهرست نودها', callback_data: 'node1:list:1',
        ));
    }

    private function home(): InlineKeyboardMarkup
    {
        return InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make(
            '◀️ مدیریت', callback_data: 'menu:admin',
        ));
    }

    private function renderPreview(Nutgram $bot, string $rich, string $fallback, InlineKeyboardMarkup $keyboard): void
    {
        TelegramUi::answerCallback($bot);
        try {
            TelegramUi::editRichText($bot, new InputRichMessage(html: $rich, is_rtl: true), $keyboard);

            return;
        } catch (TelegramException $exception) {
            // Only fall back after an explicit Telegram rejection, not an ambiguous transport failure.
            if ($exception->getCode() < 400 || $exception->getCode() >= 500) {
                throw $exception;
            }
        }
        if ($bot->isCallbackQuery()) {
            TelegramUi::editText($bot, $fallback, $keyboard, 'HTML');

            return;
        }
        $bot->sendMessage(text: $fallback, reply_markup: $keyboard, parse_mode: 'HTML');
    }

    private function render(Nutgram $bot, string $message, InlineKeyboardMarkup $keyboard, ?string $parseMode = null): void
    {
        if ($bot->isCallbackQuery()) {
            TelegramUi::answerCallback($bot);
            TelegramUi::editText($bot, $message, $keyboard, $parseMode);

            return;
        }
        $bot->sendMessage(text: $message, reply_markup: $keyboard, parse_mode: $parseMode);
    }
}
