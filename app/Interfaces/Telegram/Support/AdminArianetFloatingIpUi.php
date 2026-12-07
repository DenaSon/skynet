<?php

declare(strict_types=1);

namespace App\Interfaces\Telegram\Support;

use App\Modules\Filtering\Application\StandbyIpv4Observation;
use App\Modules\Identity\Application\ResolveTelegramActor;
use App\Modules\Provisioning\Application\ManageAdminArianetFloatingIps;
use App\Modules\Provisioning\Application\NodeReplacementPreflightFailed;
use App\Support\CriticalOperationLog;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;
use SergiX44\Nutgram\Telegram\Properties\ButtonStyle;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use SergiX44\Nutgram\Telegram\Types\RichMessage\InputRichMessage;
use Throwable;

/** Private Admin-only Floating IPv4 mutations with one explicit confirmation. */
final readonly class AdminArianetFloatingIpUi
{
    public function __construct(
        private PrivateTelegramUser $private,
        private ResolveTelegramActor $actors,
        private MenuRenderer $menus,
        private ManageAdminArianetFloatingIps $operations,
    ) {}

    public function purchase(Nutgram $bot, string $dc): void
    {
        $actor = $this->root($bot);
        if ($actor === null) {
            return;
        }
        try {
            $preview = $this->operations->preparePurchase($actor, $dc);
            $this->preview($bot, 'create', $preview);
        } catch (Throwable $exception) {
            $this->failure($bot, $exception);
        }
    }

    public function targets(Nutgram $bot, string $id, string $page): void
    {
        $actor = $this->root($bot);
        if ($actor === null) {
            return;
        }
        try {
            $floatingId = self::number($id);
            $result = $this->operations->targets($actor, $floatingId, self::number($page));
            $keyboard = InlineKeyboardMarkup::make();
            $fields = [];
            foreach ($result['items'] as $row) {
                $fields['#'.$row['id'].' '.$row['name']] = $row['ipv4'];
                $keyboard->addRow(InlineKeyboardButton::make($row['name'].' · '.$row['ipv4'],
                    callback_data: 'fip2:assign:'.$floatingId.':'.$row['id']));
            }
            $nav = [];
            if ($result['page'] > 1) {
                $nav[] = InlineKeyboardButton::make('◀️ قبلی', callback_data: 'fip2:targets:'.$floatingId.':'.($result['page'] - 1));
            }
            if ($result['page'] < $result['pages']) {
                $nav[] = InlineKeyboardButton::make('بعدی ▶️', callback_data: 'fip2:targets:'.$floatingId.':'.($result['page'] + 1));
            }
            if ($nav !== []) {
                $keyboard->addRow(...$nav);
            }
            $keyboard->addRow(InlineKeyboardButton::make('◀️ بازگشت', callback_data: 'fip:view:'.$floatingId.':1'));
            $this->render($bot, 'انتخاب سرور مقصد', $fields, $keyboard,
                $fields === [] ? 'سرور واجد شرایطی در این صفحه نیست.' : 'فقط سرورهای دارای آی‌پی عمومی در همان دیتاسنتر نمایش داده می‌شوند.');
        } catch (Throwable $exception) {
            $this->failure($bot, $exception);
        }
    }

    public function prepare(Nutgram $bot, string $id, string $operation, ?string $server = null): void
    {
        $actor = $this->root($bot);
        if ($actor === null) {
            return;
        }
        try {
            $preview = $operation === 'assign' && $server !== null
                ? $this->operations->prepareAssignment($actor, self::number($id), self::number($server))
                : $this->operations->prepareOperation($actor, self::number($id), $operation,
                    $server === null ? null : self::number($server));
            $this->preview($bot, $operation, $preview);
        } catch (Throwable $exception) {
            $this->failure($bot, $exception);
        }
    }

    public function guest(Nutgram $bot, string $id, string $operation): void
    {
        $actor = $this->root($bot);
        if ($actor === null) {
            return;
        }
        try {
            $preview = $this->operations->prepareGuest($actor, self::number($id), $operation);
            $this->preview($bot, $operation, $preview);
        } catch (Throwable $exception) {
            $this->failure($bot, $exception);
        }
    }

    public function activationCandidates(Nutgram $bot, string $uuid, string $rawPage): void
    {
        $actor = $this->root($bot);
        if ($actor === null) {
            return;
        }
        try {
            $page = self::number($rawPage);
            $result = $this->operations->activationCandidates($actor, $uuid);
            $pages = max(1, (int) ceil(count($result['items']) / 8));
            if ($page > $pages) {
                throw new RuntimeException('Invalid address selection page.');
            }
            $keyboard = InlineKeyboardMarkup::make();
            $fields = ['آی‌پی فعلی نود' => $result['currentIp'], 'آی‌پی اصلی سرور' => $result['primaryIp']];
            foreach (array_slice($result['items'], ($page - 1) * 8, 8) as $ip) {
                $label = $ip['id'] === 0 ? 'آی‌پی اصلی · '.$ip['ip'] : $ip['ip'];
                try {
                    $health = StandbyIpv4Observation::latest($result['serverId'], $result['uuid'], $ip['ip']);
                } catch (Throwable) {
                    $health = null;
                }
                $icon = match ($health['round'] ?? null) {
                    'clear' => '🟢',
                    'possible' => '🟡',
                    'likely' => '🔴',
                    default => '⚪',
                };
                if ($health !== null) {
                    $fields[$ip['ip']] = $icon.' آزمون TCP ایران، پورت '.$health['port'].' · '.gmdate('H:i', $health['checkedAt']).' UTC';
                } else {
                    $fields[$ip['ip']] = '⚪ آزمون تازه ثبت نشده';
                }
                $keyboard->addRow(InlineKeyboardButton::make($icon.' '.$label, callback_data: 'f4:pick:'.$result['uuid'].':'.$ip['id']));
            }
            $nav = [];
            if ($page > 1) {
                $nav[] = InlineKeyboardButton::make('◀️ قبلی', callback_data: 'f4:list:'.$result['uuid'].':'.($page - 1));
            }
            if ($page < $pages) {
                $nav[] = InlineKeyboardButton::make('بعدی ▶️', callback_data: 'f4:list:'.$result['uuid'].':'.($page + 1));
            }
            if ($nav !== []) {
                $keyboard->addRow(...$nav);
            }
            $keyboard->addRow(InlineKeyboardButton::make('◀️ بازگشت به نود', callback_data: 'node1:view:'.$result['uuid']));
            $this->render($bot, 'تعویض آی‌پی نود', $fields, $keyboard, $result['items'] === []
                ? 'آی‌پی جایگزین با تنظیم تأییدشده روی همین سرور پیدا نشد. ابتدا تنظیم آی‌پی شناور را روی سرور انجام دهید.'
                : '🟢 بدون اختلال محسوس · 🟡 اختلال محتمل · 🔴 اختلال گسترده در آزمون · ⚪ نامشخص. نتایج آزمون اخیر TCP هستند، نه تضمین اتصال؛ مقصد پیش از تغییر دوباره بررسی می‌شود.');
        } catch (Throwable $exception) {
            Log::warning('arianet.floating_activation.discovery_failed', ['exception_type' => $exception::class]);
            $this->render($bot, 'آی‌پی‌های آماده قابل بررسی نیستند', [],
                InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('◀️ نودها', callback_data: 'node1:list:1')),
                'تطابق آدرس فعلی نود با سرور ابری و تخصیص آی‌پی‌های شناور را بررسی کنید.');
        }
    }

    public function activationPreview(Nutgram $bot, string $uuid, string $id): void
    {
        $actor = $this->root($bot);
        if ($actor === null) {
            return;
        }
        try {
            $preview = $this->operations->prepareActivation($actor, $uuid, $id === '0' ? 0 : self::number($id));
            $this->preview($bot, 'activate', $preview);
        } catch (Throwable $exception) {
            Log::warning('arianet.floating_activation.preview_failed', ['exception_type' => $exception::class]);
            $this->render($bot, 'پیش‌نمایش تعویض آی‌پی ممکن نیست', [],
                InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('◀️ نودها', callback_data: 'node1:list:1')),
                'تخصیص آی‌پی، تنظیم شبکه سرور و رکوردهای مرتبط نود را بررسی کنید.');
        }
    }

    /** @param array{id:int,token:string,snapshot:array<string,mixed>} $preview */
    private function preview(Nutgram $bot, string $operation, array $preview): void
    {
        $snapshot = $preview['snapshot'];
        $fields = self::snapshotFields($snapshot);
        $warning = match ($operation) {
            'create' => 'با تأیید، یک IPv4 شناور خریداری می‌شود. حتی بدون تخصیص هزینه ساعتی دارد. مالیات احتمالی و مبلغ نهایی تابع صورتحساب است؛ موجودی قطعی نیست.',
            'assign' => 'اثر انگشت SSH را با کنسول سرور و روش افزودن /32 را با راهنمای آریاسرویس تطبیق دهید. تخصیص ابری و سپس تنظیم پایدار شبکه سرور انجام می‌شود. آی‌پی اصلی، مسیر پیش‌فرض، رمناویو و DNS تغییر نمی‌کنند. پیش از انتقال، تنظیم آدرس روی سرور قبلی را حذف کنید؛ اتصال قبلی ممکن است قطع شود.',
            'unassign' => 'اتصال کاربران روی این آی‌پی ممکن است قطع شود. آزادسازی، هزینه ساعتی را متوقف نمی‌کند. پیش از آزادسازی، تنظیم آدرس روی سرور قبلی را حذف کنید.',
            'configure' => 'اثر انگشت را با کنسول سرور تطبیق دهید و فقط اگر راهنمای آریاسرویس افزودن IPv4 با /32 روی رابط اصلی بدون تغییر Gateway را تأیید می‌کند، ادامه دهید. آدرس اصلی و مسیر پیش‌فرض حفظ می‌شوند.',
            'remove' => 'اثر انگشت را با کنسول سرور تطبیق دهید. فقط تنظیم همین آی‌پی که دناگیت ایجاد کرده حذف می‌شود. اتصال کاربران از این آدرس ممکن است قطع شود.',
            'activate' => 'فقط آدرس نود، هاست‌های مستقیم و رکوردهای مشخص‌شده تغییر می‌کنند. آی‌پی اصلی و تنظیمات لینوکس حفظ می‌شوند؛ آی‌پی قبلی آزاد نمی‌شود. ابتدا هویت سرور و دسترسی پورت‌ها بررسی می‌شود.',
            default => 'حذف دائمی است و آدرس به مخزن دیتاسنتر بازمی‌گردد. بازگرداندن همان آدرس تضمین‌شده نیست.',
        };
        if (in_array($operation, ['assign', 'activate'], true)) {
            $warning .= NetworkIpWarning::suffix($snapshot['ip']);
        }
        $keyboard = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make($operation === 'activate' ? 'تأیید و فعال‌سازی' : 'تأیید '.self::operation($operation), callback_data: 'fip2:confirm:'.$preview['id'].':'.$preview['token'],
                style: in_array($operation, ['delete', 'unassign', 'remove'], true) ? ButtonStyle::DANGER : ButtonStyle::SUCCESS))
            ->addRow(InlineKeyboardButton::make('انصراف', callback_data: 'fip2:cancel:'.$preview['id'].':'.$preview['token']));
        $this->render($bot, 'بازبینی '.self::operation($operation), $fields, $keyboard, $warning);
    }

    public function confirm(Nutgram $bot, string $rawId, string $token): void
    {
        $actor = $this->root($bot);
        if ($actor === null) {
            return;
        }
        try {
            $id = self::number($rawId);
            $this->operations->confirm($actor, $id, $token);
            $this->showStatus($bot, $actor, $id);
        } catch (NodeReplacementPreflightFailed) {
            $this->render($bot, 'تعویض شروع نشد', [], self::back(),
                'آماده بودن آی‌پی، هویت سرور، دسترسی پورت‌ها یا رکوردهای مرتبط تأیید نشد. پیش‌نمایش جدید تهیه کنید.');
        } catch (Throwable $exception) {
            $this->failure($bot, $exception);
        }
    }

    public function cancel(Nutgram $bot, string $id, string $token): void
    {
        $actor = $this->root($bot);
        if ($actor === null) {
            return;
        }
        try {
            $operationId = self::number($id);
            $row = $this->operations->status($actor, $operationId);
            $this->operations->cancel($actor, $operationId, $token);
            $back = $row['operation'] === 'activate'
                ? InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('◀️ بازگشت به نود', callback_data: 'node1:view:'.$row['snapshot']['cutover']['node']['uuid']))
                : self::back();
            $this->render($bot, 'درخواست لغو شد', [], $back);
        } catch (Throwable $exception) {
            $this->failure($bot, $exception);
        }
    }

    public function history(Nutgram $bot, string $before): void
    {
        $actor = $this->root($bot);
        if ($actor === null) {
            return;
        }
        try {
            $rows = $this->operations->history($actor, $before === '0' ? 0 : self::number($before));
            $keyboard = InlineKeyboardMarkup::make();
            $fields = [];
            foreach (array_slice($rows, 0, 8) as $row) {
                $label = '#'.$row['id'].' · '.self::operation($row['operation']);
                $fields[$label] = self::state($row['status']);
                $keyboard->addRow(InlineKeyboardButton::make($label, callback_data: 'fip2:status:'.$row['id']));
            }
            if (count($rows) > 8) {
                $keyboard->addRow(InlineKeyboardButton::make('سوابق قدیمی‌تر', callback_data: 'fip2:history:'.$rows[7]['id']));
            }
            if ($before !== '0') {
                $keyboard->addRow(InlineKeyboardButton::make('ابتدای سوابق', callback_data: 'fip2:history:0'));
            }
            $keyboard->addRow(InlineKeyboardButton::make('◀️ فهرست آی‌پی‌ها', callback_data: 'fip:list:1'));
            $this->render($bot, 'سوابق عملیات آی‌پی شناور', $fields, $keyboard, $fields === [] ? 'عملیاتی ثبت نشده است.' : '');
        } catch (Throwable $exception) {
            $this->failure($bot, $exception);
        }
    }

    public function status(Nutgram $bot, string $rawId, bool $refresh = false): void
    {
        $actor = $this->root($bot);
        if ($actor === null) {
            return;
        }
        try {
            $id = self::number($rawId);
            if ($refresh) {
                $this->operations->reconcile($actor, $id);
            }
            $this->showStatus($bot, $actor, $id);
        } catch (Throwable $exception) {
            $this->failure($bot, $exception);
        }
    }

    private function showStatus(Nutgram $bot, int $actor, int $id): void
    {
        $row = $this->operations->status($actor, $id);
        $fields = ['عملیات' => self::operation($row['operation']), 'وضعیت' => self::state($row['status'])]
            + self::snapshotFields($row['snapshot']);
        if ($row['failureCode'] !== null) {
            $fields['علت رد درخواست'] = match ($row['failureCode']) {
                'resource_unavailable' => 'موجودی آی‌پی شناور دیتاسنتر به پایان رسیده است.',
                'plan_sold_out', 'datacenter_unavailable', 'datacenter_closed' => 'ظرفیت یا ارائه آی‌پی در دیتاسنتر فعلاً ممکن نیست.',
                'quota_exceeded' => 'سهمیه حساب تکمیل شده است.',
                'insufficient_balance', 'not_enough_balance' => 'موجودی حساب کافی نیست.',
                'locked', 'server_locked' => 'منبع در حال انجام عملیات دیگری است.',
                'identity_needed' => 'احراز هویت حساب لازم است.',
                default => 'درخواست از سوی ارائه‌دهنده رد شد.',
            };
        }
        $fields += self::failureFields($row['snapshot']['lastFailure'] ?? $row['snapshot']['transferState']['lastFailure'] ?? null);
        $fields['شناسه درخواست'] = (string) $id;
        $primaryReturn = $row['operation'] === 'activate' && ($row['snapshot']['destinationPrimary'] ?? false) === true;
        if (! $primaryReturn) {
            $fields['شناسه آی‌پی'] = $row['floatingId'] === null ? 'نامشخص' : (string) $row['floatingId'];
        }
        $guest = in_array($row['operation'], ['configure', 'remove'], true);
        $activation = $row['operation'] === 'activate';
        $integrated = ($row['snapshot']['integratedAssignment'] ?? false) === true;
        if (! $guest && ! $activation) {
            $fields['شناسه عملیات ارائه‌دهنده'] = $row['actionId'] === null ? 'نامشخص' : (string) $row['actionId'];
        }
        $keyboard = InlineKeyboardMarkup::make();
        if (in_array($row['status'], ['accepted', 'prepared', 'uncertain', 'reserved'], true)
            || (($guest || $integrated) && $row['status'] === 'completed')) {
            $keyboard->addRow(InlineKeyboardButton::make('🔄 بررسی نتیجه', callback_data: 'fip2:check:'.$id));
        }
        if (in_array($row['status'], ['accepted', 'uncertain', 'reserved'], true)) {
            $keyboard->addRow(InlineKeyboardButton::make('بررسی دستی', callback_data: 'fip2:review:'.$id));
        }
        if (! $primaryReturn && $row['floatingId'] !== null && ! ($row['operation'] === 'delete' && $row['status'] === 'completed')) {
            $keyboard->addRow(InlineKeyboardButton::make('مشاهده آی‌پی', callback_data: 'fip:view:'.$row['floatingId'].':1'));
        }
        if ($activation) {
            $keyboard->addRow(InlineKeyboardButton::make('◀️ بازگشت به نود', callback_data: 'node1:view:'.$row['snapshot']['cutover']['node']['uuid']));
        }
        $keyboard->addRow(InlineKeyboardButton::make('◀️ سوابق عملیات', callback_data: 'fip2:history:0'));
        $keyboard->addRow(InlineKeyboardButton::make('◀️ فهرست آی‌پی‌ها', callback_data: 'fip:list:1'));
        $note = match ($row['status']) {
            'accepted' => 'درخواست پذیرفته شده؛ تا بررسی نتیجه واقعی، تکمیل‌شده محسوب نمی‌شود.',
            'uncertain', 'reserved' => 'نتیجه نامشخص است. درخواست را تکرار نکنید؛ ابتدا پنل آریاسرویس را بررسی کنید.',
            'completed' => 'نتیجه در آریاسرویس تأیید شد؛ فعال بودن اتصال کاربران یا تنظیم شبکه سرور تأیید نشده است.',
            default => '',
        };
        if ($guest) {
            $note = match ($row['status']) {
                'completed' => 'نتیجه عملیات روی سرور ثبت شده است. وضعیت فعلی را دوباره بررسی کنید؛ آزمون SSH از شبکه دناگیت، تضمین اتصال کاربران یا آزمون پس از راه‌اندازی مجدد نیست.',
                'uncertain', 'reserved' => 'نتیجه تنظیم شبکه نامشخص است. ابتدا بررسی نتیجه یا کنسول سرور؛ عملیات را تکرار نکنید.',
                default => '',
            };
        }
        if ($integrated) {
            $note = match ($row['status']) {
                'accepted' => 'در انتظار تأیید آریاسرویس و تنظیم خودکار شبکه. بررسی نتیجه می‌تواند ادامه عملیات را دوباره در صف قرار دهد؛ درخواست تخصیص تکرار نمی‌شود.',
                'completed' => 'تخصیص ابری و تنظیم شبکه سرور تأیید شده است. آزمون SSH تضمین اتصال کاربران نیست. فعال‌سازی روی نود جداگانه است.',
                'uncertain', 'reserved' => 'نتیجه نامشخص است. اگر تخصیص ابری تأیید شده، بررسی نتیجه فقط تنظیم لینوکس را می‌خواند؛ درخواست را تکرار نکنید.',
                'failed' => ($row['snapshot']['cloudVerified'] ?? false) === true
                    ? 'تخصیص ابری انجام شد؛ تنظیم شبکه تکمیل نشد. از جزئیات آی‌پی، تنظیم روی سرور را ادامه دهید.'
                    : 'تخصیص تأیید نشد؛ علت خطا را بررسی کنید.',
                default => '',
            };
        }
        if ($activation) {
            $note = match ($row['status']) {
                'completed' => 'تغییر آدرس‌ها تأیید شده است. آی‌پی قبلی روی سرور باقی مانده؛ اتصال واقعی کاربران را آزمایش کنید.',
                'uncertain', 'reserved' => 'ممکن است بخشی از آدرس‌ها تغییر کرده باشند. بررسی نتیجه فقط وضعیت واقعی را می‌خواند؛ درخواست را تکرار نکنید.',
                'expired' => 'پیش‌شرط‌ها تأیید نشدند یا تغییر کرده‌اند؛ پیش‌نمایش جدید تهیه کنید.',
                default => '',
            };
        }
        $this->render($bot, $activation ? 'نتیجه تعویض آی‌پی نود' : 'وضعیت عملیات آی‌پی شناور', $fields, $keyboard, $note);
    }

    public function review(Nutgram $bot, string $rawId, bool $apply = false): void
    {
        $actor = $this->root($bot);
        if ($actor === null) {
            return;
        }
        try {
            $id = self::number($rawId);
            $row = $this->operations->status($actor, $id);
            $key = 'fip2:review:'.$actor.':'.$id;
            if ($apply) {
                if (Cache::pull($key) !== true) {
                    throw new RuntimeException('Manual review confirmation expired.');
                }
                $this->operations->reviewUnknown($actor, $id);
                $this->showStatus($bot, $actor, $id);

                return;
            }
            if (! in_array($row['status'], ['accepted', 'uncertain', 'reserved'], true)) {
                throw new RuntimeException('Operation is not pending review.');
            }
            Cache::put($key, true, now()->addMinutes(5));
            $guest = in_array($row['operation'], ['configure', 'remove'], true);
            $activation = $row['operation'] === 'activate';
            $label = $activation ? 'آدرس‌ها را بررسی کردم؛ پایان پیگیری' : ($guest ? 'کنسول و پنل را بررسی کردم؛ پایان پیگیری' : 'پنل را بررسی کردم؛ پایان پیگیری');
            $keyboard = InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make($label, callback_data: 'fip2:close:'.$id, style: ButtonStyle::DANGER))
                ->addRow(InlineKeyboardButton::make('انصراف', callback_data: 'fip2:status:'.$id));
            $this->render($bot, 'بررسی دستی نتیجه', ['شناسه درخواست' => (string) $id, 'عملیات' => self::operation($row['operation'])],
                $keyboard, ($activation ? 'ابتدا آدرس نود، تمام هاست‌های مشخص‌شده، رکوردهای کلادفلر و تخصیص آی‌پی را بررسی کنید. '
                    : ($guest ? 'ابتدا کنسول سیستم‌عامل و تخصیص آی‌پی در پنل را بررسی کنید. ' : 'ابتدا نتیجه واقعی و هزینه را در پنل آریاسرویس بررسی کنید. '))
                .'پس از حداقل ۱۰ دقیقه و نبود عملیات در حال اجرا، پیگیری بسته می‌شود؛ این به معنی موفقیت یا تکرار درخواست نیست.');
        } catch (Throwable $exception) {
            $this->failure($bot, $exception);
        }
    }

    /** @param array<string,mixed> $snapshot
     * @return array<string,string>
     */
    private static function snapshotFields(array $snapshot): array
    {
        if (isset($snapshot['cutover']) && is_array($snapshot['cutover'])) {
            $plan = $snapshot['cutover'];
            $result = $snapshot['cutoverResult'] ?? null;
            $progress = $snapshot['transferState'] ?? null;
            $fields = [
                'نود' => (string) $plan['node']['name'],
                'آی‌پی قبلی' => (string) $plan['oldIp'],
                'آی‌پی جدید' => (string) $plan['newIp'],
                'آی‌پی اصلی سرور' => (string) $snapshot['targetIp'],
            ];
            if (is_array($result)) {
                $fields['آدرس فعلی نود'] = (string) $result['nodeAddress'];
                $fields['تغییر آدرس نود'] = ($plan['addressScoped'] ?? false) === true && ($plan['nodes'] ?? []) === []
                    ? 'بدون تغییر' : self::targetState($result['nodeAddressStage']);
                $fields['اتصال گزارش‌شده نود'] = $result['connected'] === true ? 'متصل' : 'تأیید نشده';
            }
            foreach ($plan['dnsRecords'] as $index => $entry) {
                $fields['دامنه '.($index + 1).' · '.$entry['hostname']] = is_array($result)
                    ? self::targetState($result['dnsRecords'][$index]['stage'] ?? 'unverified')
                    : (is_array($progress) ? self::targetState($progress['dnsRecords'][$index]['stage'] ?? 'ready') : $entry['record']['content'].' ← '.$plan['newIp']);
            }
            foreach ($plan['directHosts'] as $index => $host) {
                $fields['هاست مستقیم '.($index + 1).' · '.$host['remark']] = is_array($result)
                    ? self::targetState($result['directHosts'][$index]['stage'] ?? 'unverified')
                    : (is_array($progress) ? self::targetState($progress['directHosts'][$index]['stage'] ?? 'ready') : $host['address'].' ← '.$plan['newIp']);
            }

            if (is_array($progress)) {
                foreach ($progress['nodeTargets'] as $index => $node) {
                    $fields['نود '.($index + 1).' · '.$node['name']] = self::targetState($node['stage']);
                }
            }

            return $fields;
        }
        $fields = ['دیتاسنتر' => (string) $snapshot['datacenter'], 'نام آی‌پی' => (string) $snapshot['name']];
        if (isset($snapshot['hourly'], $snapshot['monthly'])) {
            $fields['نرخ ساعتی'] = number_format($snapshot['hourly'] / 10, 2).' تومان';
            $fields['برآورد ماهانه'] = number_format($snapshot['monthly'] / 10, 2).' تومان';
        } else {
            $fields['آدرس'] = (string) $snapshot['ip'];
            $fields['سرور فعلی'] = $snapshot['serverId'] === null ? 'بدون تخصیص' : '#'.$snapshot['serverId'];
            if (isset($snapshot['target'])) {
                $fields['سرور مقصد'] = '#'.$snapshot['target'].' · '.$snapshot['targetName'].' · '.$snapshot['targetIp'];
            }
        }

        if (($snapshot['integratedAssignment'] ?? false) === true) {
            $fields['تخصیص ابری'] = ($snapshot['cloudVerified'] ?? false) === true ? 'تأیید شده' : 'تأیید نشده';
            $fields['تنظیم لینوکس'] = isset($snapshot['guestResult'])
                ? 'نتیجه آزمون در ادامه' : 'تأیید نشده';
        }
        if (isset($snapshot['fingerprint'])) {
            $fields['آی‌پی اصلی سرور'] = (string) $snapshot['targetIp'];
            $fields['اثر انگشت SSH'] = (string) $snapshot['fingerprint'];
        }
        if (isset($snapshot['guestResult']) && is_array($snapshot['guestResult'])) {
            $result = $snapshot['guestResult'];
            $fields['سیستم‌عامل'] = (string) $result['os'];
            $fields['رابط شبکه'] = (string) $result['interface'];
            $fields['وضعیت تنظیم فعلی'] = match ($result['state']) {
                'managed' => 'فعال و ماندگار در راه‌اندازی',
                'absent' => 'بدون تنظیم',
                'foreign' => 'تنظیم خارج از دناگیت',
                default => 'ناقص یا نامشخص',
            };
            $fields['آزمون SSH آی‌پی شناور'] = match ($result['reachability']) {
                'verified' => 'هویت همان سرور تأیید شد',
                'different_host' => 'هویت متفاوت؛ نیازمند بررسی',
                'unverified' => 'تأیید نشد',
                default => 'انجام نشده',
            };
        }

        return $fields;
    }

    private static function addBlockingIpv4Review(InlineKeyboardMarkup $keyboard, mixed $failure): void
    {
        if (is_array($failure) && is_int($failure['blocking_server_id'] ?? null) && $failure['blocking_server_id'] > 0) {
            $keyboard->addRow(InlineKeyboardButton::make('بررسی عملیات قبلی آی‌پی', callback_data: 'ari7:status:'.$failure['blocking_server_id'].':1'));
        }
    }

    /** @return array<string,string> */
    private static function failureFields(mixed $failure): array
    {
        if (! is_array($failure)) {
            return [];
        }
        $fields = ['علت آخرین توقف' => CriticalOperationLog::REASONS[$failure['reason_code'] ?? ''] ?? 'نیازمند بررسی'];
        if (in_array($failure['diagnostic'] ?? null, CriticalOperationLog::INFRASTRUCTURE_DETAILS, true)) {
            $fields['جزئیات علت'] = $failure['diagnostic'];
        }
        if (is_int($failure['http_status'] ?? null) && $failure['http_status'] >= 400 && $failure['http_status'] <= 599) {
            $fields['کد پاسخ'] = (string) $failure['http_status'];
        }
        if (isset(CriticalOperationLog::STAGES[$failure['stage'] ?? ''])) {
            $fields['مرحله خطا'] = CriticalOperationLog::STAGES[$failure['stage']];
        }

        return $fields;
    }

    private static function targetState(string $state): string
    {
        return match ($state) {
            'verified' => 'تأیید شد',
            'ready' => 'اجرا نشد',
            default => 'تأیید نشده',
        };
    }

    private static function operation(string $operation): string
    {
        return match ($operation) {
            'create' => 'خرید آی‌پی',
            'assign' => 'تخصیص / انتقال',
            'unassign' => 'آزادسازی',
            'delete' => 'حذف',
            'configure' => 'تنظیم شبکه سرور',
            'remove' => 'حذف تنظیم از سرور',
            'activate' => 'تعویض آی‌پی نود',
            default => 'عملیات',
        };
    }

    private static function state(string $state): string
    {
        return match ($state) {
            'prepared' => 'در انتظار تأیید',
            'reserved', 'uncertain' => 'نتیجه نامشخص',
            'accepted' => 'در انتظار نتیجه',
            'completed' => 'تأیید شده',
            'failed' => 'ناموفق',
            'expired' => 'منقضی',
            'cancelled' => 'لغو شده',
            'reviewed' => 'پیگیری بسته شده',
            default => 'نامشخص',
        };
    }

    private static function number(string $raw): int
    {
        $number = filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($number === false || (string) $number !== $raw) {
            throw new RuntimeException('Invalid Floating IP identifier.');
        }

        return $number;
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
        TelegramUi::answerCallback($bot);

        return $actor->userId;
    }

    private function failure(Nutgram $bot, Throwable $exception): void
    {
        Log::warning('arianet.floating_operation.unavailable', ['exception_type' => $exception::class]);
        $this->render($bot, 'درخواست قابل انجام یا بررسی نیست', [], self::back(),
            'سهمیه، هزینه، وضعیت آی‌پی و سوابق عملیات را بررسی کنید. درخواست نامشخص را دوباره اجرا نکنید.');
    }

    private static function back(): InlineKeyboardMarkup
    {
        return InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('📋 سوابق عملیات', callback_data: 'fip2:history:0'))
            ->addRow(InlineKeyboardButton::make('◀️ فهرست آی‌پی‌ها', callback_data: 'fip:list:1'));
    }

    /** @param array<string,string> $fields */
    private function render(Nutgram $bot, string $title, array $fields, InlineKeyboardMarkup $keyboard, string $note = ''): void
    {
        $plain = '<b>'.TelegramUi::escape($title).'</b>';
        $rows = '';
        foreach ($fields as $label => $value) {
            $plain .= "\n".TelegramUi::escape($label.': '.$value);
            $rows .= '<tr><td>'.TelegramUi::escape($label).'</td><td><b>'.TelegramUi::escape($value).'</b></td></tr>';
        }
        $rich = '<h2>'.TelegramUi::escape($title).'</h2>'.($rows === '' ? '' : '<table bordered striped compact>'.$rows.'</table>');
        if ($note !== '') {
            $plain .= "\n\n".TelegramUi::escape($note);
            $rich .= '<footer>'.TelegramUi::escape($note).'</footer>';
        }
        try {
            TelegramUi::editRichText($bot, new InputRichMessage(html: $rich, is_rtl: true), $keyboard);
        } catch (TelegramException) {
            TelegramUi::editText($bot, $plain, $keyboard, 'HTML');
        }
    }
}
