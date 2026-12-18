<?php

declare(strict_types=1);

namespace App\Interfaces\Telegram\Support;

use App\Interfaces\Telegram\Processing\TelegramBotContext;
use App\Modules\Identity\Application\ResolveTelegramActor;
use App\Modules\Identity\Application\SubscriptionViewer;
use App\Modules\Provisioning\Application\GetMySubscription;
use App\Modules\Provisioning\Application\GetSubscriptionLink;
use App\Modules\Provisioning\Application\GetSubscriptionUsage;
use App\Modules\Provisioning\Application\ListMyServices;
use App\Modules\Provisioning\Application\ManageResellerSubscriptionRevoke;
use App\Modules\Provisioning\Application\SubscriptionCursorPage;
use App\Modules\Provisioning\Jobs\RevokeResellerSubscriptionJob;
use App\Modules\Sales\Application\CreatePendingRenewalOrder;
use App\Modules\Sales\Application\ManageResellerServiceLabels;
use App\Modules\Sales\Application\PrepareRenewalDraft;
use App\Modules\Sales\Application\QuoteSimilarResellerService;
use App\Support\PersianCalendar;
use App\Support\SubscriptionRenewalReminder;
use DateTimeImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;
use SergiX44\Nutgram\Telegram\Properties\ButtonStyle;
use SergiX44\Nutgram\Telegram\Types\Internal\InputFile;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use SergiX44\Nutgram\Telegram\Types\Message\LinkPreviewOptions;
use SergiX44\Nutgram\Telegram\Types\RichMessage\InputRichMessage;
use Throwable;

/**
 * Sales-only navigation over the shared subscription ownership/read actions.
 * No Admin menu or raw provider DTO. Confirmed revoke delegates to the provider worker.
 */
final readonly class SalesSubscriptionsUi
{
    private const PER_PAGE = 9;

    public function __construct(
        private PrivateTelegramUser $privateUser,
        private ListMyServices $list,
        private GetMySubscription $details,
        private GetSubscriptionUsage $usage,
        private GetSubscriptionLink $link,
        private SubscriptionQrPng $qr,
        private SubscriptionExpiryDisplay $expiryDisplay,
        private SubscriptionPageLink $pages,
        private PrepareRenewalDraft $renewals,
        private CreatePendingRenewalOrder $renewalOrders,
        private ResolveTelegramActor $actors,
        private ManageResellerServiceLabels $customerLabels,
        private ManageResellerSubscriptionRevoke $revokes,
        private SalesRevokeConfirmations $revokeConfirmations,
    ) {}

    public function browse(Nutgram $bot, string $cursor = '0'): void
    {
        $viewer = $this->viewer($bot);
        if ($viewer === null) {
            return;
        }

        TelegramUi::answerCallback($bot);
        $before = $this->id($cursor, true);
        if ($before === null) {
            $this->notice($bot, 'صفحه انتخاب‌شده معتبر نیست.', $this->homeButtons(), false);

            return;
        }

        $actor = $this->actors->handle((int) $this->privateUser->id($bot));
        $resellerId = $actor !== null && in_array('reseller', $actor->roles, true) ? $actor->userId : null;

        try {
            $counts = $this->list->counts($viewer);
            $page = $this->list->handle($viewer, self::PER_PAGE, $before === 0 ? null : $before, includePrevious: $resellerId !== null);
        } catch (AuthorizationException) {
            $this->notice($bot, 'برای استفاده، حساب فعال خود را متصل کنید.', $this->homeButtons(), false);

            return;
        } catch (Throwable) {
            $this->notice($bot, 'اطلاعات سرویس‌ها فعلاً در دسترس نیست؛ دوباره تلاش کنید.', $this->homeButtons(), false);

            return;
        }

        if ($resellerId !== null) {
            $this->browseReseller($bot, $resellerId, $cursor, $counts, $page);

            return;
        }

        $lines = [
            '<b>📋 سرویس‌های من</b>',
            '',
            'سرویس‌های ثبت‌شده: <b>'.$counts['total'].'</b>',
            'فعال در سوابق: <b>'.$counts['activeRecorded'].'</b>',
        ];
        if ($counts['needsReview'] > 0) {
            $lines[] = 'در انتظار بررسی: '.$counts['needsReview'];
        }
        $lines[] = '';
        $keyboard = InlineKeyboardMarkup::make();
        $memberRich = $actor?->roles === ['member'] && $page->items !== []
            ? '<h4>📋 سرویس‌های من</h4>'
                .'<p>سرویس‌های ثبت‌شده: <b>'.$counts['total'].'</b>'
                .'<br>فعال در سوابق داخلی: <b>'.$counts['activeRecorded'].'</b>'
                .($counts['needsReview'] > 0
                    ? '<br>در انتظار بررسی: <b>'.$counts['needsReview'].'</b>' : '').'</p>'
            : null;

        if ($page->items === []) {
            $lines[] = $before === 0 ? 'هنوز سرویس فعالی برای این حساب ثبت نشده است.'
                : 'مورد دیگری در این صفحه وجود ندارد.';
            $lines[] = 'سفارش‌های در انتظار پرداخت در «سوابق خرید» هستند.';
        } else {
            foreach ($page->items as $index => $item) {
                $position = $index + 1;
                $planName = $this->clean($item->productName);
                $summary = $item->trafficGb === null ? 'حجم نامحدود' : $item->trafficGb.' گیگ';
                $lines[] = '🔹 <b>'.$position.'. '.TelegramUi::escape($planName).'</b>';
                $lines[] = $summary.' · '.$item->durationDays.' روز · '.$this->status($item->status);
                if ($memberRich !== null) {
                    $memberRich .= '<p>📦 <b>'.$position.'. '.TelegramUi::escape($planName).'</b>'
                        .'<br>'.$summary.' · '.$item->durationDays.' روز'
                        .'<br>وضعیت ثبت‌شده: '.$this->status($item->status).'</p>';
                }
                $lines[] = '';
                $keyboard->addRow(InlineKeyboardButton::make(
                    '📦 '.mb_strimwidth($planName, 0, 36, '…', 'UTF-8').' · '.$position,
                    callback_data: 'sales:subs:view:'.$item->orderId.':'.$cursor,
                ));
            }
            $lines[] = '<blockquote>وضعیت لحظه‌ای و تاریخ انقضا در جزئیات هر سرویس بررسی می‌شود.</blockquote>';
            if ($memberRich !== null) {
                $memberRich .= '<p>ℹ️ این فهرست فقط سوابق داخلی را نشان می‌دهد. '
                    .'برای بررسی وضعیت لحظه‌ای، حجم باقی‌مانده، تاریخ انقضا و اتصال، '
                    .'سرویس موردنظر را از دکمه‌های پایین باز کنید.</p>';
            }
            if ($page->nextBeforeOrderId !== null) {
                $keyboard->addRow(InlineKeyboardButton::make('موارد بیشتر ◀️',
                    callback_data: 'sales:subs:list:'.$page->nextBeforeOrderId));
            }
        }

        $keyboard->addRow(InlineKeyboardButton::make(ReplyMenuLabels::SALES_BUY, callback_data: 'sales:buy', style: ButtonStyle::SUCCESS))
            ->addRow(InlineKeyboardButton::make('🧾 سوابق خرید', callback_data: 'sales:checkout:orders'),
                InlineKeyboardButton::make('🏠 خانه', callback_data: 'sales:home'));

        $plain = trim(implode("\n", $lines));
        if ($memberRich !== null) {
            try {
                TelegramUi::editRichText($bot, new InputRichMessage(html: $memberRich, is_rtl: true), $keyboard);
            } catch (TelegramException $exception) {
                report($exception);
                $this->render($bot, $plain, $keyboard, false);
            }

            return;
        }

        $this->render($bot, $plain, $keyboard, false);
    }

    /** @param array{total:int, activeRecorded:int, needsReview:int} $counts */
    private function browseReseller(Nutgram $bot, int $resellerId, string $cursor, array $counts, SubscriptionCursorPage $page): void
    {
        $labels = $this->customerLabels->forOrders(
            $resellerId, array_map(static fn ($item): int => $item->orderId, $page->items),
        );
        $overview = '📦 کل سرویس‌ها: <b>'.$counts['total'].'</b>'
            .' · فعال در سوابق: <b>'.$counts['activeRecorded'].'</b>'
            .($counts['needsReview'] > 0 ? ' · در انتظار بررسی: <b>'.$counts['needsReview'].'</b>' : '');
        $lines = ['<b>👥 سرویس‌های مشتریان</b>', '', $overview, ''];
        $html = '<h4>👥 سرویس‌های مشتریان</h4><p>'.$overview.'</p>';
        $keyboard = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('🔎 جستجوی مشتری', callback_data: 'sales:subs:search:start', style: ButtonStyle::PRIMARY),
                InlineKeyboardButton::make('📡 وضعیت سرویس‌ها', callback_data: 'sales:health:'.$cursor));
        $detailButtons = [];
        if ($page->items === []) {
            $empty = $cursor === '0' ? 'هنوز سرویسی برای این حساب ثبت نشده است.' : 'مورد دیگری در این صفحه وجود ندارد.';
            $lines[] = $empty;
            $lines[] = 'سفارش‌های در انتظار پرداخت در «سوابق خرید» هستند.';
            $html .= '<p>'.$empty.'<br>سفارش‌های در انتظار پرداخت در «سوابق خرید» هستند.</p>';
        } else {
            $html .= '<table bordered striped compact><tr><th>مشتری</th><th>سرویس و وضعیت</th></tr>';
            foreach ($page->items as $index => $item) {
                $position = $index + 1;
                $customerName = $this->clean($labels[$item->orderId] ?? 'مشتری بدون نام');
                $name = TelegramUi::escape($customerName);
                $plan = TelegramUi::escape($this->clean($item->productName));
                $spec = ($item->trafficGb === null ? 'حجم نامحدود' : $item->trafficGb.' گیگ').' · '.$item->durationDays.' روز';
                $status = $this->status($item->status);
                $lines[] = '<b>'.$position.'. '.$name.'</b>'."\n".$plan.' · '.$spec."\n".$status;
                $lines[] = '';
                $html .= '<tr><td><b>'.$position.'. '.$name.'</b></td><td>'.$plan.'<br>'.$spec.'<br>'.$status.'</td></tr>';
                $detailButtons[] = InlineKeyboardButton::make($this->customerButtonText($position, $customerName),
                    callback_data: 'sales:subs:view:'.$item->orderId.':'.$cursor);
            }
            $html .= '</table>';
            foreach (array_chunk($detailButtons, 2) as $row) {
                $keyboard->addRow(...$row);
            }
            $hint = 'وضعیت‌های این فهرست از سوابق داخلی‌اند. وضعیت لحظه‌ای، حجم باقی‌مانده و انقضا در جزئیات هر سرویس بررسی می‌شوند.';
            $lines[] = '<blockquote>'.$hint.'</blockquote>';
            $html .= '<p>'.$hint.'</p>';
        }

        $navigation = [];
        if ($page->previousBeforeOrderId !== null) {
            $navigation[] = InlineKeyboardButton::make('◀️ قبلی', callback_data: 'sales:subs:list:'.$page->previousBeforeOrderId);
        }
        if ($page->nextBeforeOrderId !== null) {
            $navigation[] = InlineKeyboardButton::make('بعدی ▶️', callback_data: 'sales:subs:list:'.$page->nextBeforeOrderId);
        }
        if ($navigation !== []) {
            $keyboard->addRow(...$navigation);
        }

        $keyboard->addRow(InlineKeyboardButton::make(ReplyMenuLabels::SALES_BUY, callback_data: 'sales:buy', style: ButtonStyle::SUCCESS))
            ->addRow(InlineKeyboardButton::make('🧾 سوابق خرید', callback_data: 'sales:checkout:orders'),
                InlineKeyboardButton::make('🏠 خانه', callback_data: 'sales:home'));

        $plainKeyboard = clone $keyboard;
        try {
            TelegramUi::editRichText($bot, new InputRichMessage(html: $html, is_rtl: true), $keyboard);
        } catch (TelegramException $exception) {
            report($exception);
            $this->render($bot, trim(implode("\n", $lines)), $plainKeyboard, false);
        }
    }

    public function detail(Nutgram $bot, string $id, string $cursor = '0', bool $rich = true, ?string $searchCursor = null): void
    {
        $viewer = $this->viewer($bot);
        if ($viewer === null) {
            return;
        }

        TelegramUi::answerCallback($bot);
        if ($searchCursor === null && str_starts_with($cursor, 's')) {
            $searchCursor = substr($cursor, 1);
            $cursor = '0';
        }
        $orderId = $this->id($id);
        if ($orderId === null || $this->id($cursor, true) === null || ($searchCursor !== null && $this->id($searchCursor, true) === null)) {
            $this->notice($bot, 'اشتراک انتخاب‌شده معتبر نیست.', $this->homeButtons(), false);

            return;
        }

        $cursor = $searchCursor === null ? $cursor : 's'.$searchCursor;
        $back = $this->listCallback($cursor);
        $backKeyboard = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('◀️ بازگشت', callback_data: $back))
            ->addRow(InlineKeyboardButton::make('🏠 خانه', callback_data: 'sales:home'));

        try {
            $details = $this->details->handle($viewer, $orderId);
        } catch (AuthorizationException|ValidationException) {
            $this->notice($bot, 'این اشتراک در دسترس حساب شما نیست.', $backKeyboard, false);

            return;
        } catch (Throwable) {
            $this->notice($bot, 'نمایش جزئیات فعلاً ممکن نیست.', $backKeyboard, false);

            return;
        }

        $item = $details->summary;
        $actor = $this->actors->handle((int) $this->privateUser->id($bot));
        if ($actor === null) {
            $this->notice($bot, 'این اشتراک در دسترس حساب شما نیست.', $backKeyboard, false);

            return;
        }

        $this->clearCustomerLabelDraft($actor->userId);
        $resellerId = in_array('reseller', $actor->roles, true) ? $actor->userId : null;
        $isOrdinaryMember = $resellerId === null && in_array('member', $actor->roles, true);
        $customerLabel = $resellerId === null ? null : $this->customerLabels->get($resellerId, $orderId);
        $lines = [
            '<b>📋 '.($customerLabel === null ? TelegramUi::escape($this->clean($item->productName)) : '👤 '.TelegramUi::escape($this->clean($customerLabel))).'</b>',
            '',
            'پلن: '.TelegramUi::escape($this->clean($item->productName)),
            ...($details->canRequestLink ? [] : ['وضعیت ثبت‌شده: '.$this->status($item->status)]),
            'حجم خرید: '.($item->trafficGb === null ? 'نامحدود' : $item->trafficGb.' گیگابایت'),
            'مدت خرید: '.$item->durationDays.' روز',
            'مبلغ: <b>'.TelegramUi::tomanPersian($item->totalPriceRials).' تومان</b>',
            '',
        ];
        $keyboard = InlineKeyboardMarkup::make();
        $richStatus = '';
        $richRemaining = '';
        $richUsage = 'مصرف این سرویس هنوز قابل بررسی نیست.';
        $richExpiry = '';
        $memberOverview = '';
        $memberGuidance = '';
        $resellerOverview = '';
        $resellerGuidance = '';
        $reminder = null;
        $usageUnavailable = false;

        if ($details->canRequestLink) {
            TelegramUi::activity($bot);
            try {
                $live = $this->usage->handle($viewer, $orderId);
                $expiresAt = new DateTimeImmutable($live->expireAt);
                $now = new DateTimeImmutable('now');
                $expired = $expiresAt <= $now;
                $exhausted = $live->limitBytes > 0 && $live->usedBytes >= $live->limitBytes;
                $usable = $live->status === 'ACTIVE' && ! $expired && ! $exhausted;

                $status = match (true) {
                    $live->status === 'EXPIRED', $expired => '🔴 منقضی شده',
                    $live->status === 'DISABLED' => '⏸️ غیرفعال',
                    $live->status === 'LIMITED' => '🟠 محدود شده',
                    $exhausted => '🟠 حجم به پایان رسیده',
                    default => '🟢 فعال',
                };
                $remaining = $live->limitBytes === 0
                    ? 'نامحدود'
                    : $this->gb(max(0, $live->limitBytes - $live->usedBytes)).' گیگابایت';
                $used = $this->gb($live->usedBytes).' گیگابایت';
                $expiryLines = $this->expiryDisplay->lines($expiresAt, $now);
                $lines[] = 'وضعیت سرویس: <b>'.$status.'</b>';
                $lines[] = 'مصرف: '.$used;
                $lines[] = 'باقی‌مانده: '.$remaining;
                array_push($lines, ...$expiryLines);
                $richStatus = 'وضعیت سرویس: <b>'.$status.'</b>';
                $richRemaining = 'باقی‌مانده: <b>'.$remaining.'</b>';
                $richUsage = 'مصرف: '.$used.'<br>باقی‌مانده: '.$remaining;
                $richExpiry = implode('<br>', $expiryLines);
                if ($resellerId !== null) {
                    $resellerRemaining = $live->limitBytes === 0
                        ? 'نامحدود'
                        : self::memberVolume(max(0, $live->limitBytes - $live->usedBytes));
                    $resellerOverview = '<p>وضعیت سرویس: <b>'.$status.'</b></p>'
                        .'<p>📊 حجم باقی‌مانده: <b>'.$resellerRemaining.'</b><br>'
                        .$expiryLines[1].'<br>'.$expiryLines[0].'</p>';
                    $richUsage = 'مصرف: '.$used.'<br>باقی‌مانده: '.$resellerRemaining;
                    $resellerGuidance = match (true) {
                        $expired, $live->status === 'EXPIRED' => 'اعتبار زمانی سرویس تمام شده است. در صورت امکان، همین سرویس را تمدید کنید.',
                        $exhausted => 'حجم سرویس تمام شده است. در صورت امکان، همین سرویس را تمدید کنید.',
                        $live->status === 'LIMITED' => 'سرویس محدود شده است. وضعیت را بررسی کنید و در صورت امکان تمدید کنید.',
                        $live->status === 'DISABLED' => 'سرویس غیرفعال است. برای بررسی علت از پشتیبانی کمک بگیرید.',
                        default => '',
                    };
                }
                if ($isOrdinaryMember) {
                    $memberRemaining = $live->limitBytes === 0
                        ? 'نامحدود'
                        : self::memberVolume(max(0, $live->limitBytes - $live->usedBytes));
                    $memberOverview = '<p>وضعیت سرویس: <b>'.$status.'</b></p>'
                        .'<p>📊 حجم باقی‌مانده: <b>'.$memberRemaining.'</b><br>'
                        .$expiryLines[1].'<br>'.$expiryLines[0].'</p>';
                    $richUsage = 'مصرف: '.$used.'<br>باقی‌مانده: '.$memberRemaining;
                    $memberGuidance = match (true) {
                        $expired, $live->status === 'EXPIRED' => 'اعتبار زمانی سرویس به پایان رسیده است. برای ادامه، تمدید یا خرید سرویس جدید را بررسی کنید.',
                        $exhausted => 'حجم سرویس به پایان رسیده است. برای ادامه، تمدید یا خرید سرویس جدید را بررسی کنید.',
                        $live->status === 'LIMITED' => 'این سرویس محدود شده است. برای ادامه، تمدید یا خرید سرویس جدید را بررسی کنید.',
                        $live->status === 'DISABLED' => 'این سرویس غیرفعال است. برای راهنمایی، بخش آموزش یا پشتیبانی را بررسی کنید.',
                        default => '',
                    };
                }
                if ($resellerId !== null) {
                    $reminder = SubscriptionRenewalReminder::text($customerLabel, $live);
                }
                $canRenew = in_array($live->status, ['ACTIVE', 'LIMITED', 'EXPIRED'], true)
                    && $this->renewals->available($viewer, $orderId);
                // Connection is primary while usable; renewal comes first
                // when unavailable. The existing renewability checks are unchanged.
                if ($canRenew && ! $usable) {
                    $keyboard->addRow(InlineKeyboardButton::make(
                        '🔄 بررسی تمدید',
                        callback_data: 'sales:subs:renew:'.$orderId.':'.$cursor,
                        style: $resellerId !== null ? ButtonStyle::SUCCESS : ButtonStyle::PRIMARY,
                    ));
                }
                if ($usable) {
                    $keyboard->addRow(InlineKeyboardButton::make(
                        '🔐 نمایش کد اتصال',
                        callback_data: 'sales:subs:link:'.$orderId.':'.$cursor,
                        style: $resellerId !== null ? ButtonStyle::SUCCESS : null,
                    ));
                    if ($this->pages->configured()) {
                        $keyboard->addRow(InlineKeyboardButton::make(
                            '🌐 صفحه اشتراک',
                            callback_data: 'sales:subs:page:'.$orderId.':'.$cursor,
                        ));
                    }
                } else {
                    $lines[] = '';
                    $lines[] = '<blockquote>این سرویس در حال حاضر قابل اتصال نیست. برای خرید سرویس جدید یا دریافت راهنمایی از دکمه‌های زیر استفاده کنید.</blockquote>';
                    $keyboard->addRow(InlineKeyboardButton::make(ReplyMenuLabels::SALES_BUY, callback_data: 'sales:buy', style: ButtonStyle::SUCCESS));
                }
                if ($canRenew && $usable) {
                    $keyboard->addRow(InlineKeyboardButton::make(
                        '🔄 بررسی تمدید',
                        callback_data: 'sales:subs:renew:'.$orderId.':'.$cursor,
                        style: ButtonStyle::PRIMARY,
                    ));
                }
            } catch (Throwable) {
                $usageUnavailable = true;
                $reminder = null;
                $lines[] = 'وضعیت سرویس: <b>⚪ فعلاً قابل بررسی نیست</b>';
                $lines[] = '<blockquote>دریافت وضعیت لحظه‌ای ممکن نشد. کمی بعد «بررسی دوباره» را بزنید.</blockquote>';
                $richStatus = 'وضعیت سرویس: <b>⚪ فعلاً قابل بررسی نیست</b>';
                $richUsage = 'دریافت وضعیت لحظه‌ای ممکن نشد. کمی بعد بررسی دوباره را بزنید.';
                if ($isOrdinaryMember) {
                    $memberGuidance = 'وضعیت و مصرف لحظه‌ای نامشخص است. برای بررسی مجدد، دکمه «بررسی دوباره» را بزنید.';
                }
                if ($resellerId !== null) {
                    $resellerGuidance = 'وضعیت و مصرف لحظه‌ای مشخص نیست. برای استعلام مجدد، «بررسی دوباره» را بزنید.';
                }
            }
        } else {
            $richStatus = 'وضعیت ثبت‌شده: '.$this->status($item->status);
            $richUsage = 'آمار مصرف پس از فعال‌سازی سرویس در دسترس خواهد بود.';
            $lines[] = 'لینک اتصال فقط پس از پرداخت و فعال‌سازی در دسترس است.';
            $keyboard->addRow(InlineKeyboardButton::make(
                '📋 وضعیت سفارش و پرداخت',
                callback_data: 'sales:checkout:view:'.$orderId,
            ));
        }

        if ($resellerId !== null) {
            if ($reminder !== null && mb_strlen($reminder) <= 256) {
                $keyboard->addRow(TelegramUi::copy($reminder, '📋 کپی یادآوری تمدید'));
            }
            $keyboard->addRow(InlineKeyboardButton::make(
                '✏️ ویرایش نام مشتری',
                callback_data: 'sales:subs:label:edit:'.$orderId.':'.$cursor,
            ), InlineKeyboardButton::make('🛒 خرید مشابه',
                callback_data: 'sales:subs:similar:'.$orderId.':'.$cursor));
        }

        // Both layouts retain exactly the same authorized service actions.
        // A failed Rich edit must fall back to buttons that refresh simple HTML.
        $simpleRefresh = $searchCursor === null
            ? 'sales:subs:simple:'.$orderId.':'.$cursor
            : 'sales:subs:search:detail:'.$orderId.':'.$searchCursor.':simple';
        $richRefresh = $searchCursor === null
            ? 'sales:subs:view:'.$orderId.':'.$cursor
            : 'sales:subs:search:detail:'.$orderId.':'.$searchCursor.':rich';
        $simpleKeyboard = clone $keyboard;
        $simpleKeyboard->addRow(InlineKeyboardButton::make('📚 آموزش اتصال', callback_data: 'sales:help:apps'));
        if ($usageUnavailable) {
            $simpleKeyboard->addRow(InlineKeyboardButton::make('🔄 بررسی دوباره', callback_data: $simpleRefresh));
        }
        $simpleKeyboard->addRow(InlineKeyboardButton::make('◀️ بازگشت', callback_data: $back),
            InlineKeyboardButton::make('🏠 خانه', callback_data: 'sales:home'));

        if (! $rich) {
            $this->render($bot, implode("\n", $lines), $simpleKeyboard, false);

            return;
        }

        $keyboard->addRow(InlineKeyboardButton::make('📚 آموزش اتصال', callback_data: 'sales:help:apps'));
        if ($usageUnavailable) {
            $keyboard->addRow(InlineKeyboardButton::make('🔄 بررسی دوباره', callback_data: $richRefresh));
        }
        $keyboard->addRow(InlineKeyboardButton::make('◀️ بازگشت', callback_data: $back),
            InlineKeyboardButton::make('🏠 خانه', callback_data: 'sales:home'));

        $heading = $resellerId !== null
            ? '👤 '.($customerLabel === null
                ? 'مشتری بدون نام'
                : TelegramUi::escape($this->clean($customerLabel)))
            : '📦 '.TelegramUi::escape($this->clean($item->productName));
        $richHtml = '<h4>'.$heading.'</h4>'
            .($resellerId !== null
                ? '<p>📦 پلن: '.TelegramUi::escape($this->clean($item->productName))
                    .' · '.($item->trafficGb === null ? 'نامحدود' : $item->trafficGb.' گیگابایت')
                    .' · '.$item->durationDays.' روز</p>'
                : '')
            .($resellerId !== null && $resellerOverview !== ''
                ? $resellerOverview
                : ($isOrdinaryMember && $memberOverview !== ''
                    ? $memberOverview
                    : '<p>'.$richStatus.($richRemaining === '' ? '' : '<br>'.$richRemaining)
                        .($richExpiry === '' ? '' : '<br>'.$richExpiry).'</p>'))
            .($isOrdinaryMember && $memberGuidance !== '' ? '<p>💡 '.$memberGuidance.'</p>' : '')
            .($resellerId !== null && $resellerGuidance !== '' ? '<p>💡 '.$resellerGuidance.'</p>' : '')
            .'<details><summary>📊 جزئیات مصرف</summary><p>'.$richUsage.'</p></details>'
            .'<details><summary>🧾 مشخصات سفارش</summary><p>پلن: '.TelegramUi::escape($this->clean($item->productName))
            .'<br>حجم خرید: '.($item->trafficGb === null ? 'نامحدود' : $item->trafficGb.' گیگابایت')
            .'<br>مدت خرید: '.$item->durationDays.' روز'
            .'<br>مبلغ: <b>'.TelegramUi::tomanPersian($item->totalPriceRials).' تومان</b></p></details>'
            .'<details><summary>📱 راهنمای اتصال</summary><p>برای دریافت کد اتصال یا دیدن آموزش دستگاه خود از دکمه‌های همین صفحه استفاده کنید.</p></details>';
        try {
            TelegramUi::editRichText($bot, new InputRichMessage(html: $richHtml, is_rtl: true), $keyboard);
        } catch (TelegramException $exception) {
            // Rich transport failures remain observable; the buyer keeps a usable simple view.
            report($exception);
            $this->render($bot, implode("\n", $lines), $simpleKeyboard, false);
        }
    }

    /** Reuse purchased quantities in a current-price, read-only preview. */
    public function similar(Nutgram $bot, string $id, string $cursor): void
    {
        $viewer = $this->viewer($bot);
        if ($viewer === null || $this->resellerId($bot) === null || $this->id($id) === null || ! $this->validServiceCursor($cursor)) {
            return;
        }
        try {
            $quote = app(QuoteSimilarResellerService::class)->handle($viewer, (int) $id);
        } catch (AuthorizationException|ValidationException) {
            $this->notice($bot, 'این ترکیب دیگر قابل خرید نیست. از بخش خرید، پلن دیگری انتخاب کنید.', $this->backButtons($cursor));

            return;
        }
        $text = '<b>خرید مشابه برای مشتری جدید</b>'
            ."\n".TelegramUi::escape($quote->planName)
            ."\n".($quote->trafficGb === null ? 'حجم نامحدود' : $quote->trafficGb.' گیگابایت').' · '.$quote->durationDays.' روز'
            ."\nقیمت فعلی: <b>".TelegramUi::tomanPersian($quote->totalPriceRials).' تومان</b>'
            ."\nنام مشتری جدید را در مرحله بعد وارد کنید. پرداخت نیاز به تأیید جداگانه دارد.";
        $keyboard = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('ادامه خرید برای مشتری جدید', callback_data: 'sales:subs:similar-buy:'.$id.':'.$cursor, style: ButtonStyle::SUCCESS))
            ->addRow(InlineKeyboardButton::make('بازگشت به سرویس', callback_data: 'sales:subs:view:'.$id.':'.$cursor));
        try {
            TelegramUi::answerCallback($bot);
            TelegramUi::editRichText($bot, new InputRichMessage(html: '<p>'.str_replace("\n", '<br>', $text).'</p>', is_rtl: true), $keyboard);
        } catch (TelegramException $exception) {
            report($exception);
            $this->render($bot, $text, $keyboard, false);
        }
    }

    public function purchaseSimilar(Nutgram $bot, string $id, string $cursor): void
    {
        $viewer = $this->viewer($bot);
        if ($viewer === null || $this->resellerId($bot) === null || $this->id($id) === null || ! $this->validServiceCursor($cursor)) {
            return;
        }
        try {
            app(QuoteSimilarResellerService::class)->handle($viewer, (int) $id);
        } catch (AuthorizationException|ValidationException) {
            $this->notice($bot, 'این ترکیب دیگر قابل خرید نیست. از بخش خرید، پلن دیگری انتخاب کنید.', $this->backButtons($cursor));

            return;
        }
        app(SalesCheckoutUi::class)->newPurchase($bot, $id);
    }

    /** REN-01: quote a non-payable renewal draft; no bank, wallet or RW mutation. */
    public function renewal(Nutgram $bot, string $id, string $cursor = '0', bool $rich = true): void
    {
        $viewer = $this->viewer($bot);
        if ($viewer === null) {
            return;
        }

        $sourceId = $this->id($id);
        if ($sourceId === null || ! $this->validServiceCursor($cursor)) {
            $this->notice($bot, 'این سرویس برای تمدید در دسترس نیست.', $this->homeButtons());

            return;
        }

        TelegramUi::answerCallback($bot);
        $acknowledged = $bot->isCallbackQuery();
        TelegramUi::activity($bot);

        try {
            $draft = $this->renewals->handle($viewer, $sourceId);
        } catch (AuthorizationException|ValidationException) {
            $this->notice($bot, 'تمدید این سرویس با پلن فعلی ممکن نیست. برای راهنمایی از پشتیبانی کمک بگیرید.',
                $this->renewalButtons($sourceId, $cursor));

            return;
        } catch (Throwable) {
            $this->notice($bot, 'استعلام تمدید فعلاً در دسترس نیست. کمی بعد دوباره تلاش کنید.',
                $this->renewalButtons($sourceId, $cursor));

            return;
        }

        $name = TelegramUi::escape($this->clean($draft->planName));
        $traffic = $draft->trafficGb === null ? 'نامحدود' : $draft->trafficGb.' گیگابایت';
        $resellerId = $this->resellerId($bot);
        $customerLabel = null;
        if ($resellerId !== null) {
            try {
                $customerLabel = $this->customerLabels->get($resellerId, $sourceId);
            } catch (Throwable) {
                // Optional display metadata must not block a verified renewal preview.
            }
        }
        $heading = $resellerId === null
            ? '🔄 پیش‌نمایش تمدید سرویس #'.$draft->sourceOrderId
            : '🔄 پیش‌نمایش تمدید سرویس'.($customerLabel === null
                ? '' : ' «'.TelegramUi::escape($this->clean($customerLabel)).'»');
        $orderReference = $resellerId === null ? '' : "\nشماره سفارش: #{$draft->sourceOrderId}";
        $message = '<b>'.$heading.'</b>'
            ."\n\nپلن: {$name}"
            ."\nمدت تمدید: {$draft->durationDays} روز"
            ."\nحجم پلن: {$traffic}"
            .$orderReference
            ."\nقیمت فعلی: <b>".TelegramUi::tomanPersian($draft->priceRials).' تومان</b>'
            ."\n\n<blockquote>این پیش‌نمایش فقط برای همین سرویس ذخیره شد."
            .(config('sales.renewal_enabled', false) === true
                ? ' پرداخت بعد از تأیید شما آغاز می‌شود؛ اعتبار همان سرویس افزایش خواهد یافت.</blockquote>'
                : ' پرداخت تمدید هنوز فعال نیست و هیچ مبلغی دریافت نشده است.</blockquote>');

        $buttons = $this->renewalButtons($sourceId, $cursor, retry: false);
        if (config('sales.renewal_enabled', false) === true) {
            $buttons = InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('✅ ادامه و انتخاب پرداخت',
                    callback_data: 'sales:subs:renew:checkout:'.$sourceId.':'.$cursor,
                    style: ButtonStyle::SUCCESS))
                ->addRow(InlineKeyboardButton::make('◀️ بازگشت به سرویس',
                    callback_data: 'sales:subs:view:'.$sourceId.':'.$cursor))
                ->addRow(InlineKeyboardButton::make('🏠 خانه', callback_data: 'sales:home'));
        }

        if ($rich) {
            $html = '<h4>'.$heading.'</h4>'
                .'<p>پلن: <b>'.$name.'</b>'
                .'<br>مدت تمدید: '.$draft->durationDays.' روز'
                .'<br>حجم پلن: '.$traffic.'</p>'
                .'<p>💰 قیمت فعلی: <b>'.TelegramUi::tomanPersian($draft->priceRials).' تومان</b></p>'
                .($resellerId === null ? '' : '<details><summary>🧾 مشخصات سفارش</summary><p>شماره سفارش: #'.$draft->sourceOrderId.'</p></details>')
                .'<details><summary>📋 شرایط تمدید</summary><p>'
                .(config('sales.renewal_enabled', false) === true
                    ? 'این پیش‌نمایش فقط برای همین سرویس است. پرداخت فقط بعد از انتخاب و تأیید شما آغاز می‌شود و اعتبار همان اشتراک افزایش می‌یابد.'
                    : 'پرداخت تمدید فعلاً فعال نیست؛ هیچ مبلغی بابت این پیش‌نمایش دریافت نشده است.')
                .'</p></details>';
            $plainButtons = clone $buttons;
            try {
                TelegramUi::editRichText($bot, new InputRichMessage(html: $html, is_rtl: true), $buttons);
            } catch (TelegramException $exception) {
                report($exception);
                if ($bot->isCallbackQuery()) {
                    TelegramUi::editText($bot, $message, $plainButtons, 'HTML');
                } else {
                    $bot->sendMessage(text: $message, reply_markup: $plainButtons, parse_mode: 'HTML');
                }
            }

            return;
        }

        $this->render($bot, $message, $buttons, ! $acknowledged);
    }

    /** Explicit, private conversion. Never posts a payment without a separate confirmation. */
    public function renewalCheckout(Nutgram $bot, string $id, string $cursor = '0'): void
    {
        $viewer = $this->viewer($bot);
        if ($viewer === null) {
            return;
        }
        $sourceId = $this->id($id);
        if ($sourceId === null || ! $this->validServiceCursor($cursor)) {
            $this->notice($bot, 'این سرویس برای تمدید در دسترس نیست.', $this->homeButtons());

            return;
        }

        try {
            $order = $this->renewalOrders->handle($viewer, $sourceId);
        } catch (AuthorizationException|ValidationException) {
            $this->notice($bot, 'قیمت یا وضعیت اشتراک تغییر کرده است. دوباره تمدید را بررسی کنید.',
                $this->renewalButtons($sourceId, $cursor));

            return;
        } catch (Throwable) {
            $this->notice($bot, 'آماده‌سازی تمدید فعلاً ممکن نیست. دوباره تلاش کنید.',
                $this->renewalButtons($sourceId, $cursor));

            return;
        }

        app(SalesCheckoutUi::class)->viewOrder($bot, (string) $order->id);
    }

    private function renewalButtons(int $sourceId, string $cursor, bool $retry = true): InlineKeyboardMarkup
    {
        $keyboard = InlineKeyboardMarkup::make();
        if ($retry) {
            $keyboard->addRow(InlineKeyboardButton::make('🔄 بررسی دوباره',
                callback_data: 'sales:subs:renew:'.$sourceId.':'.$cursor));
        }

        return $keyboard->addRow(InlineKeyboardButton::make('◀️ بازگشت به سرویس',
            callback_data: 'sales:subs:view:'.$sourceId.':'.$cursor))
            ->addRow(InlineKeyboardButton::make('🏠 خانه', callback_data: 'sales:home'));
    }

    public function link(Nutgram $bot, string $id, string $cursor = '0'): void
    {
        $viewer = $this->viewer($bot);
        if ($viewer === null) {
            return;
        }

        $orderId = $this->id($id);
        if ($orderId === null || ! $this->validServiceCursor($cursor)) {
            $this->notice($bot, 'درخواست معتبر نیست.', $this->homeButtons());

            return;
        }

        try {
            // A visible button is never authorization; every request rechecks
            // local ownership, active provider identity and expiry.
            $link = $this->link->handle($viewer, $orderId);
            if (strlen($link->subscriptionUrl) > 2048) {
                throw new \RuntimeException('Invalid connection URL length.');
            }
        } catch (AuthorizationException|ValidationException) {
            $this->notice($bot, 'لینک این اشتراک برای حساب شما در دسترس نیست.', $this->backButtons($cursor));

            return;
        } catch (Throwable) {
            $this->notice($bot, 'لینک اتصال فعلاً در دسترس نیست. کمی بعد دوباره تلاش کنید.', $this->backButtons($cursor));

            return;
        }

        // Both roles use the same owner-checked Action and presentation path.
        // The media caption contains the exact URL below its QR, not a second
        // independent credential message.
        TelegramUi::answerCallback($bot);
        $this->deliverLinkCard($bot, $viewer, $orderId, $link->subscriptionUrl, $cursor, false);
    }

    public function page(Nutgram $bot, string $id, string $cursor = '0'): void
    {
        $viewer = $this->viewer($bot);
        if ($viewer === null) {
            return;
        }

        $orderId = $this->id($id);
        if ($orderId === null || ! $this->validServiceCursor($cursor)) {
            $this->notice($bot, 'درخواست معتبر نیست.', $this->homeButtons());

            return;
        }

        if (! $this->pages->configured()) {
            $this->notice($bot, 'صفحه اشتراک هنوز آماده نیست. از نمایش کد اتصال استفاده کنید.',
                $this->backButtons($cursor));

            return;
        }

        try {
            // The existing credential Action freshly verifies the private buyer,
            // linked order, current provider status, expiry and unchanged identity.
            $url = $this->link->handle($viewer, $orderId)->subscriptionUrl;
            if (! $this->pages->matches($url)) {
                throw new \RuntimeException('Subscription Page host mismatch.');
            }
        } catch (AuthorizationException|ValidationException) {
            $this->notice($bot, 'صفحه این اشتراک برای حساب شما در دسترس نیست.', $this->backButtons($cursor));

            return;
        } catch (Throwable) {
            $this->notice($bot, 'صفحه اشتراک فعلاً در دسترس نیست. برای اتصال از لینک اختصاصی استفاده کنید.',
                $this->backButtons($cursor));

            return;
        }

        TelegramUi::answerCallback($bot);
        $this->deliverLinkCard($bot, $viewer, $orderId, $url, $cursor, true);
    }

    public function prepareRevoke(Nutgram $bot, string $id, string $cursor): void
    {
        $viewer = $this->viewer($bot);
        if ($viewer === null) {
            return;
        }
        $actor = $this->resellerId($bot);
        $order = $this->id($id);
        if ($actor === null || $order === null || ! $this->validServiceCursor($cursor)) {
            $this->notice($bot, 'این عملیات برای حساب شما در دسترس نیست.', $this->homeButtons());

            return;
        }
        try {
            $version = $this->revokes->authorizeChange($viewer, $order);
            $token = $this->revokeConfirmations->issue($actor, (int) $viewer->telegramUserId, $order, $cursor, $version);
        } catch (Throwable) {
            $this->notice($bot, 'تعویض لینک این سرویس در حال حاضر ممکن نیست.', $this->labelBackButtons($order, $cursor));

            return;
        }

        $context = $this->connectionCardContext($bot, $viewer, $order);
        $this->render($bot, '<b>⚠️ تعویض لینک اشتراک</b>'
            .($context === '' ? '' : "\n".$context)
            ."\n\nبا تأیید، لینک و اطلاعات اتصال قبلی باطل می‌شوند. مشتری باید لینک جدید را دریافت کند."
            ."\n\nحجم و مدت اعتبار سرویس تغییر نمی‌کند.",
            InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('تأیید و تعویض لینک', callback_data: 'sales:rev:confirm:'.$token, style: ButtonStyle::DANGER))
                ->addRow(InlineKeyboardButton::make('انصراف', callback_data: 'sales:rev:cancel:'.$token)));
    }

    public function confirmRevoke(Nutgram $bot, string $token): void
    {
        $viewer = $this->viewer($bot);
        if ($viewer === null) {
            return;
        }
        $actor = $this->resellerId($bot);
        if ($actor === null || ! $this->revokes->enabled()) {
            $this->notice($bot, 'این عملیات برای حساب شما در دسترس نیست.', $this->homeButtons());

            return;
        }
        try {
            $receipt = $this->revokeConfirmations->consume($token, $actor, (int) $viewer->telegramUserId);
        } catch (Throwable) {
            $receipt = null;
        }
        if ($receipt === null) {
            $this->notice($bot, 'این تأیید منقضی شده یا قبلاً استفاده شده است.', $this->homeButtons());

            return;
        }
        $order = $receipt['order'];
        $key = $this->revokeOperationKey($order, $actor, $token);
        try {
            RevokeResellerSubscriptionJob::dispatch($actor, (int) $viewer->telegramUserId, $order, $key, $receipt['version'], $receipt['deadline']);
            $message = 'درخواست تعویض لینک ثبت شد. برای دریافت لینک جدید، نتیجه را بررسی کنید.';
        } catch (Throwable) {
            // Queue transport may fail after acceptance. Never dispatch again.
            $message = 'نتیجه ثبت درخواست نامشخص است. فقط نتیجه را بررسی کنید.';
        }
        $this->notice($bot, $message, $this->revokeResultButtons($token, $order, $receipt['cursor']));
    }

    public function cancelRevoke(Nutgram $bot, string $token): void
    {
        $viewer = $this->viewer($bot);
        if ($viewer === null) {
            return;
        }
        $actor = $this->resellerId($bot);
        try {
            $draft = $actor === null ? null : $this->revokeConfirmations->consume($token, $actor, (int) $viewer->telegramUserId, true);
        } catch (Throwable) {
            $draft = null;
        }
        if ($draft === null) {
            $this->notice($bot, 'این تأیید دیگر در دسترس نیست.', $this->homeButtons());

            return;
        }

        $this->link($bot, (string) $draft['order'], $draft['cursor']);
    }

    public function revokeResult(Nutgram $bot, string $token): void
    {
        $viewer = $this->viewer($bot);
        if ($viewer === null) {
            return;
        }
        $actor = $this->resellerId($bot);
        if ($actor === null || ! $this->revokes->enabled()) {
            $this->notice($bot, 'نتیجه برای حساب شما در دسترس نیست.', $this->homeButtons());

            return;
        }
        try {
            $receipt = $this->revokeConfirmations->receipt($token, $actor, (int) $viewer->telegramUserId);
            if ($receipt === null) {
                throw new AuthorizationException;
            }
            $order = $receipt['order'];
            $key = $this->revokeOperationKey($order, $actor, $token);
            $status = $this->revokes->status($viewer, $order, $key);
            if ($status === 'completed') {
                $link = $this->revokes->result($viewer, $order, $key);
                TelegramUi::answerCallback($bot);
                $this->deliverLinkCard($bot, $viewer, $order, $link->subscriptionUrl, $receipt['cursor'], false, true);

                return;
            }
        } catch (Throwable) {
            $this->notice($bot, 'نتیجه یا لینک جدید فعلاً در دسترس نیست. از صفحه سرویس وضعیت را بررسی کنید.', $this->homeButtons());

            return;
        }

        $message = match ($status) {
            'review' => 'نتیجه تعویض لینک نامشخص است و نیازمند بررسی پشتیبانی است. درخواست جدید ثبت نکنید.',
            'processing' => now()->timestamp >= $receipt['deadline'] + 60
                ? 'نتیجه هنوز قطعی نیست و نیازمند بررسی است. درخواست جدید ثبت نکنید.'
                : 'درخواست در حال پردازش است. کمی بعد نتیجه را بررسی کنید.',
            'superseded' => 'وضعیت سرویس پس از این درخواست تغییر کرده است. از صفحه سرویس لینک فعلی را دریافت کنید.',
            default => now()->timestamp >= $receipt['deadline'] + 60
                ? 'نتیجه‌ای برای این درخواست ثبت نشده است. وضعیت سرویس را بررسی کنید.'
                : 'نتیجه هنوز ثبت نشده است. کمی بعد دوباره بررسی کنید.',
        };
        $this->notice($bot, $message, $this->revokeResultButtons($token, $order, $receipt['cursor']));
    }

    private function revokeOperationKey(int $order, int $actor, string $token): string
    {
        return 'sales:revoke:'.$order.':'.$actor.':'.$token;
    }

    private function revokeResultButtons(string $token, int $order, string $cursor): InlineKeyboardMarkup
    {
        return InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('بررسی نتیجه', callback_data: 'sales:rev:result:'.$token))
            ->addRow(InlineKeyboardButton::make('💬 پشتیبانی', callback_data: 'sales:support'))
            ->addRow(InlineKeyboardButton::make('◀️ بازگشت به سرویس', callback_data: 'sales:subs:view:'.$order.':'.$cursor));
    }

    /**
     * Presentation only: never retrieve or persist credentials here. Caller has
     * already passed fresh ownership and remote subscription verification.
     */
    private function deliverLinkCard(
        Nutgram $bot,
        SubscriptionViewer $viewer,
        int $orderId,
        string $url,
        string $cursor,
        bool $subscriptionPage,
        bool $revoked = false,
    ): void {
        $canCopy = mb_strlen($url) <= 256;
        $keyboard = InlineKeyboardMarkup::make();
        if ($canCopy) {
            $keyboard->addRow(TelegramUi::copy($url, '📋 کپی لینک اتصال'));
        }
        if ($subscriptionPage) {
            $keyboard->addRow(InlineKeyboardButton::make('🌐 باز کردن صفحه اشتراک', url: $url));
        }
        if ($subscriptionPage) {
            $keyboard->addRow(InlineKeyboardButton::make('🔐 نمایش کد اتصال',
                callback_data: 'sales:subs:link:'.$orderId.':'.$cursor));
        }
        if (! $subscriptionPage && ! $revoked && $this->revokes->canOffer($viewer, $orderId)) {
            $keyboard->addRow(InlineKeyboardButton::make('🔄 تعویض لینک اشتراک',
                callback_data: 'sales:subs:revoke:'.$orderId.':'.$cursor, style: ButtonStyle::DANGER));
        }
        $keyboard->addRow(InlineKeyboardButton::make('📚 آموزش اتصال', callback_data: 'sales:help:apps'));
        if (! $subscriptionPage) {
            $keyboard->addRow(InlineKeyboardButton::make('💬 پشتیبانی', callback_data: 'sales:support'));
        }
        $keyboard->addRow(InlineKeyboardButton::make(
            '◀️ بازگشت به سرویس', callback_data: 'sales:subs:view:'.$orderId.':'.$cursor,
        ));

        $heading = $revoked ? '✅ لینک اشتراک با موفقیت تعویض شد' : ($subscriptionPage ? '🌐 صفحه اشتراک' : '🔐 اتصال سرویس');
        $context = $this->connectionCardContext($bot, $viewer, $orderId);
        $intro = '<b>'.$heading.'</b>'.($context === '' ? '' : "\n".$context)
            .($revoked ? "\nلینک جدید را برای مشتری ارسال کنید." : '');
        $caption = $intro."\n\n🔗 <b>لینک اشتراک</b>\n".TelegramUi::code($url)
            ."\n\n📱 QR را اسکن کنید یا لینک را در برنامه اتصال وارد کنید."
            ."\n🔒 لینک اختصاصی است؛ فقط با مشتری همین سرویس به اشتراک بگذارید.";

        // Telegram limits media captions to 1024 UTF-16 code units *after*
        // entity parsing. Use a conservative ceiling for emoji and Unicode.
        // Ordinary URLs fit in one photo+caption; exceptionally long URLs
        // retain their full selectable message and receive a separate QR.
        if (mb_strlen($caption) <= 900
            && $this->sendLinkPhoto($bot, $url, $caption, $keyboard)) {
            return;
        }

        if (mb_strlen($caption) > 900) {
            $this->sendLinkPhoto(
                $bot, $url, $intro."\n📷 QR اتصال این سرویس", null,
            );
        }

        // A failed GD render or Telegram media upload must never hide the URL.
        $bot->sendMessage(
            text: $intro."\n\n🔗 <b>لینک اشتراک</b>\n".TelegramUi::code($url)
                ."\n\n".($canCopy ? 'برای کپی از دکمه زیر استفاده کنید.' : 'برای کپی، متن لینک را نگه دارید.')
                ."\n🔒 لینک اختصاصی است؛ فقط با مشتری همین سرویس به اشتراک بگذارید.",
            parse_mode: 'HTML',
            link_preview_options: LinkPreviewOptions::make(is_disabled: true),
            reply_markup: $keyboard,
        );
    }

    /**
     * Optional local-only presentation metadata. Never turn a successful,
     * verified connection request into a failure because a label is unavailable.
     */
    private function connectionCardContext(Nutgram $bot, SubscriptionViewer $viewer, int $orderId): string
    {
        try {
            $plan = TelegramUi::escape($this->clean(
                $this->details->handle($viewer, $orderId)->summary->productName,
            ));
            $resellerId = $this->resellerId($bot);
            if ($resellerId === null) {
                return '📦 '.$plan;
            }

            $name = $this->customerLabels->get($resellerId, $orderId) ?? 'مشتری بدون نام';

            return '👤 '.TelegramUi::escape($this->clean($name))."\n📦 ".$plan;
        } catch (Throwable) {
            // The verified URL and existing controls must remain deliverable.
            return '';
        }
    }

    private function sendLinkPhoto(
        Nutgram $bot,
        string $url,
        string $caption,
        ?InlineKeyboardMarkup $keyboard,
    ): bool {
        $stream = null;
        try {
            $png = $this->qr->render($url);
            $stream = fopen('php://memory', 'w+b');
            if ($stream === false || fwrite($stream, $png) !== strlen($png)) {
                throw new \RuntimeException('Unable to prepare connection QR.');
            }
            rewind($stream);
            $bot->sendPhoto(
                photo: InputFile::make($stream, 'denagate-subscription-qr.png'),
                caption: $caption,
                parse_mode: 'HTML',
                reply_markup: $keyboard,
            );

            return true;
        } catch (Throwable) {
            // Media is best-effort. Never log the subscription URL or PNG.
            return false;
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    /** Begin a short private customer-name search; no query is exposed in callback data. */
    public function beginCustomerSearch(Nutgram $bot): void
    {
        $buyerId = $this->resellerId($bot);
        if ($buyerId === null) {
            if ($this->privateUser->id($bot) !== null) {
                $this->notice($bot, 'جستجو فقط برای نمایندگان فعال است.', $this->homeButtons());
            }

            return;
        }

        $this->clearCustomerLabelDraft($buyerId);
        $this->clearCustomerPhoneDraft($buyerId);
        app(PendingBuilderSelection::class)->forget($buyerId);
        app(SalesPanelRequestUi::class)->clear($buyerId);
        Cache::forget(TelegramBotContext::current()->cacheKey('telegram:wallet:topup:'.$buyerId));
        Cache::put($this->searchKey($buyerId), ['mode' => 'input'], now()->addMinutes(10));

        $this->render($bot, '<b>🔎 جستجوی مشتری</b>'
            ."\n\nنام مشتری یا بخشی از آن را ارسال کنید."
            ."\nفقط اطلاعات مشتریان سرویس‌های شما جستجو می‌شوند."
            ."\n\n<blockquote>فرم تا ۱۰ دقیقه اعتبار دارد.</blockquote>",
            InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('◀️ انصراف و بازگشت', callback_data: 'sales:subs:search:cancel')));
    }

    /** Consume only the pending search input; unrelated free-text routes remain untouched. */
    public function customerSearchText(Nutgram $bot, string $text): bool
    {
        $telegramId = $this->privateUser->id($bot);
        if ($telegramId === null || str_starts_with(trim($text), '/')) {
            return false;
        }

        $actor = $this->actors->handle($telegramId);
        if ($actor === null) {
            return false;
        }

        $state = Cache::get($this->searchKey($actor->userId));
        if (! is_array($state) || ($state['mode'] ?? null) !== 'input') {
            return false;
        }

        if (! in_array('reseller', $actor->roles, true)) {
            $this->clearCustomerSearch($actor->userId);
            $this->notice($bot, 'دسترسی پنل فروش برای این حساب فعال نیست.', $this->homeButtons());

            return true;
        }

        try {
            // Reuse the owner-scoped Action to validate search input before caching it.
            $this->customerLabels->search($actor->userId, $text, 1);
        } catch (ValidationException) {
            $this->notice($bot, 'عبارت جستجو باید بین ۱ تا ۶۰ کاراکتر و در یک خط باشد. دوباره وارد کنید.',
                InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: 'sales:subs:search:cancel')));

            return true;
        } catch (AuthorizationException) {
            $this->clearCustomerSearch($actor->userId);
            $this->notice($bot, 'جستجو برای این حساب در دسترس نیست.', $this->homeButtons());

            return true;
        }

        Cache::put($this->searchKey($actor->userId),
            ['mode' => 'results', 'term' => trim($text)], now()->addMinutes(10));
        $this->customerSearchResults($bot);

        return true;
    }

    public function customerSearchResults(Nutgram $bot, string $cursor = '0', bool $rich = true): void
    {
        if ($this->privateUser->id($bot) === null) {
            return;
        }
        TelegramUi::answerCallback($bot);
        $buyerId = $this->resellerId($bot);
        if ($buyerId === null) {
            $this->notice($bot, 'جستجو برای این حساب در دسترس نیست.', $this->homeButtons(), false);

            return;
        }

        $before = $this->id($cursor, true);
        if ($before === null) {
            $this->notice($bot, 'صفحه انتخاب‌شده معتبر نیست.', $this->searchButtons(), false);

            return;
        }

        $state = Cache::get($this->searchKey($buyerId));
        if (! is_array($state) || ($state['mode'] ?? null) !== 'results'
            || ! is_string($state['term'] ?? null)) {
            $this->notice($bot, 'زمان جستجو پایان یافته است. دوباره جستجو کنید.', $this->searchButtons(), false);

            return;
        }

        try {
            $page = $this->customerLabels->search($buyerId, $state['term'], self::PER_PAGE, $before ?: null);
            $viewer = $this->viewer($bot);
            if ($viewer === null) {
                return;
            }

            $summaries = $this->details->summaries($viewer, array_column($page['items'], 'orderId'));
            $items = [];
            foreach ($summaries as $index => $summary) {
                $items[] = [
                    'orderId' => $summary->orderId, 'name' => $page['items'][$index]['label'], 'summary' => $summary,
                ];
            }
        } catch (Throwable) {
            $this->notice($bot, 'نمایش نتایج فعلاً ممکن نیست. دوباره تلاش کنید.', $this->searchButtons(), false);

            return;
        }

        $lines = ['<b>🔎 نتایج جستجو</b>', 'جستجو: <b>'.TelegramUi::escape($state['term']).'</b>', ''];
        $html = '<h4>🔎 نتایج جستجوی مشتری</h4><p>عبارت: <b>'
            .TelegramUi::escape($state['term']).'</b></p>';
        $keyboard = InlineKeyboardMarkup::make();
        $plainKeyboard = InlineKeyboardMarkup::make();
        if ($items === []) {
            $lines[] = 'سرویسی با این نام در سرویس‌های شما پیدا نشد.';
        } else {
            $detailButtons = [];
            $plainDetailButtons = [];
            foreach ($items as $index => $item) {
                $position = $index + 1;
                $summary = $item['summary'];
                $display = $this->clean($item['name'] ?? 'مشتری بدون نام');
                $lines[] = '🔹 <b>'.$position.'. 👤 '.TelegramUi::escape($display).'</b>';
                $lines[] = TelegramUi::escape($this->clean($summary->productName))
                    .' · '.($summary->trafficGb === null ? 'نامحدود' : $summary->trafficGb.' گیگ')
                    .' · '.$this->status($summary->status);
                $lines[] = '';
                $html .= '<p>👤 <b>'.$position.'. '.TelegramUi::escape($display).'</b>'
                    .'<br>'.TelegramUi::escape($this->clean($summary->productName))
                    .' · '.($summary->trafficGb === null ? 'نامحدود' : $summary->trafficGb.' گیگ')
                    .'<br>وضعیت ثبت‌شده: '.TelegramUi::escape($this->status($summary->status)).'</p>';
                $callback = 'sales:subs:search:detail:'.$item['orderId'].':'.$cursor.':';
                $buttonText = $this->customerButtonText($position, $display);
                $detailButtons[] = InlineKeyboardButton::make($buttonText,
                    callback_data: $callback.($rich ? 'rich' : 'simple'));
                $plainDetailButtons[] = InlineKeyboardButton::make($buttonText,
                    callback_data: $callback.'simple');
            }
            foreach (array_chunk($detailButtons, 2) as $row) {
                $keyboard->addRow(...$row);
            }
            foreach (array_chunk($plainDetailButtons, 2) as $row) {
                $plainKeyboard->addRow(...$row);
            }
        }

        foreach ([$keyboard, $plainKeyboard] as $buttons) {
            if ($page['nextBeforeOrderId'] !== null) {
                $buttons->addRow(InlineKeyboardButton::make('موارد بیشتر ◀️',
                    callback_data: 'sales:subs:search:page:'.$page['nextBeforeOrderId']));
            }
            $buttons->addRow(InlineKeyboardButton::make('🔎 جستجوی جدید', callback_data: 'sales:subs:search:start'))
                ->addRow(InlineKeyboardButton::make('◀️ بازگشت به سرویس‌ها', callback_data: 'sales:subs:search:cancel'))
                ->addRow(InlineKeyboardButton::make('🏠 خانه', callback_data: 'sales:home'));
        }

        $text = trim(implode("\n", $lines));
        if ($rich && $items !== []) {
            $html .= '<p>برای بررسی وضعیت لحظه‌ای یا ویرایش نام، مشتری موردنظر را انتخاب کنید.</p>';
            try {
                TelegramUi::editRichText($bot, new InputRichMessage(html: $html, is_rtl: true), $keyboard);
            } catch (TelegramException $exception) {
                report($exception);
                $this->render($bot, $text, $plainKeyboard, false);
            }

            return;
        }

        $this->render($bot, $text, $keyboard, false);
    }

    public function cancelCustomerSearch(Nutgram $bot): void
    {
        $id = $this->privateUser->id($bot);
        if ($id === null) {
            return;
        }
        $actor = $this->actors->handle($id);
        if ($actor !== null) {
            $this->clearCustomerSearch($actor->userId);
        }
        $this->browse($bot);
    }

    public function clearCustomerSearch(int $userId): void
    {
        Cache::forget($this->searchKey($userId));
    }

    private function searchKey(int $userId): string
    {
        return TelegramBotContext::current()->cacheKey('telegram:subs:customer_search:'.$userId);
    }

    private function searchButtons(): InlineKeyboardMarkup
    {
        return InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('🔎 جستجوی جدید', callback_data: 'sales:subs:search:start'))
            ->addRow(InlineKeyboardButton::make('◀️ بازگشت', callback_data: 'sales:subs:list:0'));
    }

    /** Private, 10-minute phone editor for an owned, provisioned reseller service. */
    public function beginCustomerPhone(Nutgram $bot, string $id, string $cursor): void
    {
        $buyerId = $this->resellerId($bot);
        $orderId = $this->id($id);
        if ($buyerId === null || $orderId === null || $this->id($cursor, true) === null) {
            $this->notice($bot, 'این سرویس برای ویرایش اطلاعات مشتری در دسترس نیست.', $this->homeButtons());

            return;
        }
        try {
            $phone = $this->customerLabels->phone($buyerId, $orderId);
        } catch (AuthorizationException|ValidationException) {
            $this->notice($bot, 'این سرویس متعلق به حساب شما نیست.', $this->homeButtons());

            return;
        }
        $this->clearCustomerLabelDraft($buyerId);
        $this->clearCustomerSearch($buyerId);
        app(PendingBuilderSelection::class)->forget($buyerId);
        app(SalesPanelRequestUi::class)->clear($buyerId);
        Cache::put($this->phoneKey($buyerId), [
            'order_id' => $orderId, 'cursor' => $cursor,
        ], now()->addMinutes(10));

        $buttons = InlineKeyboardMarkup::make();
        if ($phone !== null) {
            $buttons->addRow(InlineKeyboardButton::make('🗑 حذف شماره',
                callback_data: "sales:subs:phone:remove:{$orderId}:{$cursor}"));
        }
        $buttons->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: 'sales:subs:phone:cancel'))
            ->addRow(InlineKeyboardButton::make('◀️ بازگشت به سرویس', callback_data: "sales:subs:view:{$orderId}:{$cursor}"));
        $this->render($bot, '<b>📱 شماره موبایل مشتری</b>'
            .($phone === null ? '' : "\nشماره فعلی: <code>".TelegramUi::escape($phone).'</code>')
            ."\n\nشماره موبایل ایرانی را ارسال کنید."
            ."\nمثال: <code>09123456789</code>"
            ."\n\n<blockquote>این شماره فقط برای مدیریت مشتریان خودتان نمایش داده می‌شود.</blockquote>",
            $buttons);
    }

    public function customerPhoneText(Nutgram $bot, string $text): bool
    {
        $telegramId = $this->privateUser->id($bot);
        if ($telegramId === null || str_starts_with(trim($text), '/')) {
            return false;
        }
        $actor = $this->actors->handle($telegramId);
        if ($actor === null) {
            return false;
        }
        $draft = Cache::get($this->phoneKey($actor->userId));
        if (! is_array($draft) || ! is_int($draft['order_id'] ?? null)
            || ! is_string($draft['cursor'] ?? null)) {
            return false;
        }
        if (! in_array('reseller', $actor->roles, true)) {
            $this->clearCustomerPhoneDraft($actor->userId);
            $this->notice($bot, 'این بخش فقط برای نمایندگان فعال است.', $this->homeButtons());

            return true;
        }
        try {
            $this->customerLabels->savePhone($actor->userId, $draft['order_id'], $text);
        } catch (ValidationException) {
            $this->notice($bot, 'شماره معتبر نیست. لطفاً یک موبایل ایرانی مثل ۰۹۱۲۳۴۵۶۷۸۹ بفرستید.',
                InlineKeyboardMarkup::make()->addRow(
                    InlineKeyboardButton::make('❌ انصراف', callback_data: 'sales:subs:phone:cancel'),
                ));

            return true;
        } catch (AuthorizationException) {
            $this->clearCustomerPhoneDraft($actor->userId);
            $this->notice($bot, 'امکان ویرایش اطلاعات این سرویس وجود ندارد.', $this->homeButtons());

            return true;
        }
        $this->clearCustomerPhoneDraft($actor->userId);
        $this->notice($bot, '✅ شماره موبایل مشتری ذخیره شد.',
            $this->labelBackButtons($draft['order_id'], $draft['cursor']));

        return true;
    }

    public function confirmCustomerPhoneRemoval(Nutgram $bot, string $id, string $cursor): void
    {
        $buyerId = $this->resellerId($bot);
        $orderId = $this->id($id);
        if ($buyerId === null || $orderId === null || $this->id($cursor, true) === null) {
            $this->notice($bot, 'این سرویس در دسترس شما نیست.', $this->homeButtons());

            return;
        }
        try {
            $phone = $this->customerLabels->phone($buyerId, $orderId);
        } catch (AuthorizationException|ValidationException) {
            $this->notice($bot, 'امکان ویرایش اطلاعات این سرویس وجود ندارد.', $this->homeButtons());

            return;
        }
        if ($phone === null) {
            $this->notice($bot, 'شماره‌ای برای این سرویس ثبت نشده است.', $this->labelBackButtons($orderId, $cursor));

            return;
        }
        $this->render($bot, 'شماره <code>'.TelegramUi::escape($phone).'</code> از اطلاعات مشتری حذف شود؟'
            ."\n\nخود سرویس و نام مشتری بدون تغییر باقی می‌مانند.",
            InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('🗑 تأیید حذف شماره',
                    callback_data: "sales:subs:phone:clear:{$orderId}:{$cursor}", style: ButtonStyle::DANGER))
                ->addRow(InlineKeyboardButton::make('◀️ انصراف',
                    callback_data: "sales:subs:view:{$orderId}:{$cursor}")));
    }

    public function clearCustomerPhone(Nutgram $bot, string $id, string $cursor): void
    {
        $buyerId = $this->resellerId($bot);
        $orderId = $this->id($id);
        if ($buyerId === null || $orderId === null || $this->id($cursor, true) === null) {
            $this->notice($bot, 'این سرویس در دسترس شما نیست.', $this->homeButtons());

            return;
        }
        try {
            $this->customerLabels->savePhone($buyerId, $orderId, null);
        } catch (AuthorizationException|ValidationException) {
            $this->notice($bot, 'امکان حذف این شماره وجود ندارد.', $this->homeButtons());

            return;
        }
        $this->clearCustomerPhoneDraft($buyerId);
        $this->notice($bot, '✅ شماره حذف شد؛ نام مشتری و سرویس تغییری نکرد.',
            $this->labelBackButtons($orderId, $cursor));
    }

    public function cancelCustomerPhone(Nutgram $bot): void
    {
        $buyerId = $this->resellerId($bot);
        if ($buyerId === null) {
            return;
        }
        $this->clearCustomerPhoneDraft($buyerId);
        $this->notice($bot, 'ویرایش شماره لغو شد.', $this->homeButtons());
    }

    public function clearCustomerPhoneDraft(int $userId): void
    {
        Cache::forget($this->phoneKey($userId));
    }

    private function phoneKey(int $userId): string
    {
        return TelegramBotContext::current()->cacheKey('telegram:subs:customer_phone:'.$userId);
    }

    /** Start a private, 10-minute customer-name draft for an existing owned service. */
    public function beginCustomerLabel(Nutgram $bot, string $id, string $cursor): void
    {
        if ($this->privateUser->id($bot) === null) {
            return;
        }

        $buyerId = $this->resellerId($bot);
        $orderId = $this->id($id);
        if ($buyerId === null || $orderId === null || ! $this->validServiceCursor($cursor)) {
            $this->notice($bot, 'این سرویس برای ثبت نام مشتری در دسترس نیست.', $this->homeButtons());

            return;
        }

        try {
            $current = $this->customerLabels->get($buyerId, $orderId);
        } catch (AuthorizationException|ValidationException) {
            $this->notice($bot, 'این سرویس برای حساب شما در دسترس نیست.', $this->homeButtons());

            return;
        }

        // This form takes precedence over other pending Sales text forms.
        $search = Cache::get($this->searchKey($buyerId));
        if (! str_starts_with($cursor, 's') || ! is_array($search) || ($search['mode'] ?? null) !== 'results') {
            $this->clearCustomerSearch($buyerId);
        }
        $this->clearCustomerPhoneDraft($buyerId);
        app(PendingBuilderSelection::class)->forget($buyerId);
        app(SalesPanelRequestUi::class)->clear($buyerId);
        Cache::forget(TelegramBotContext::current()->cacheKey('telegram:wallet:topup:'.$buyerId));
        Cache::put($this->labelKey($buyerId), ['order_id' => $orderId, 'cursor' => $cursor], now()->addMinutes(10));

        $buttons = InlineKeyboardMarkup::make();
        if ($current !== null) {
            $buttons->addRow(InlineKeyboardButton::make('🗑 حذف نام مشتری', callback_data: "sales:subs:label:remove:{$orderId}:{$cursor}"));
        }
        $buttons->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: 'sales:subs:label:cancel'))
            ->addRow(InlineKeyboardButton::make('◀️ بازگشت به سرویس', callback_data: "sales:subs:view:{$orderId}:{$cursor}"));

        $this->render($bot, '<b>👤 نام مشتری سرویس #'.$orderId.'</b>'
            .($current === null ? '' : "\nنام فعلی: <b>".TelegramUi::escape($current).'</b>')
            ."\n\nنام یا عنوان دلخواه مشتری را ارسال کنید (حداکثر ۶۰ کاراکتر)."
            ."\nاین نام فقط برای مدیریت داخلی سرویس‌های شماست و مالکیت سرویس را تغییر نمی‌دهد."
            ."\n\n<blockquote>این فرم ۱۰ دقیقه اعتبار دارد.</blockquote>", $buttons);
    }

    /** Consume text only while the authenticated reseller has a live label form. */
    public function customerLabelText(Nutgram $bot, string $text): bool
    {
        $telegramId = $this->privateUser->id($bot);
        if ($telegramId === null || str_starts_with(trim($text), '/')) {
            return false;
        }
        $actor = $this->actors->handle($telegramId);
        if ($actor === null) {
            return false;
        }

        $draft = Cache::get($this->labelKey($actor->userId));
        if (! is_array($draft) || ! is_int($draft['order_id'] ?? null) || ! is_string($draft['cursor'] ?? null)) {
            return false;
        }
        if (! in_array('reseller', $actor->roles, true)) {
            $this->clearCustomerLabelDraft($actor->userId);
            $this->notice($bot, 'دسترسی پنل فروش برای این حساب فعال نیست.', $this->homeButtons());

            return true;
        }

        try {
            $this->customerLabels->save($actor->userId, $draft['order_id'], $text);
        } catch (ValidationException) {
            $this->notice($bot, 'نام مشتری باید بین ۱ تا ۶۰ کاراکتر و بدون خط جدید باشد. دوباره ارسال کنید یا انصراف بزنید.',
                InlineKeyboardMarkup::make()->addRow(InlineKeyboardButton::make('❌ انصراف', callback_data: 'sales:subs:label:cancel')));

            return true;
        } catch (AuthorizationException) {
            $this->clearCustomerLabelDraft($actor->userId);
            $this->notice($bot, 'امکان ویرایش این سرویس وجود ندارد.', $this->homeButtons());

            return true;
        }
        $this->clearCustomerLabelDraft($actor->userId);
        $this->notice($bot, '✅ نام مشتری ذخیره شد.', $this->labelBackButtons($draft['order_id'], $draft['cursor']));

        return true;
    }

    public function confirmCustomerLabelRemoval(Nutgram $bot, string $id, string $cursor): void
    {
        if ($this->privateUser->id($bot) === null) {
            return;
        }

        $buyerId = $this->resellerId($bot);
        $orderId = $this->id($id);
        if ($buyerId === null || $orderId === null || ! $this->validServiceCursor($cursor)) {
            $this->notice($bot, 'درخواست معتبر نیست.', $this->homeButtons());

            return;
        }
        try {
            $current = $this->customerLabels->get($buyerId, $orderId);
        } catch (AuthorizationException|ValidationException) {
            $this->notice($bot, 'این سرویس در دسترس شما نیست.', $this->homeButtons());

            return;
        }
        if ($current === null) {
            $this->notice($bot, 'نامی برای این سرویس ثبت نشده است.', $this->labelBackButtons($orderId, $cursor));

            return;
        }
        $this->render($bot, 'نام مشتری «'.TelegramUi::escape($current).'» از این سرویس حذف شود؟'
            ."\n\nخود سرویس و اشتراک مشتری بدون تغییر باقی می‌مانند.",
            InlineKeyboardMarkup::make()
                ->addRow(InlineKeyboardButton::make('🗑 تأیید حذف نام', callback_data: "sales:subs:label:clear:{$orderId}:{$cursor}", style: ButtonStyle::DANGER))
                ->addRow(InlineKeyboardButton::make('◀️ انصراف', callback_data: "sales:subs:view:{$orderId}:{$cursor}")));
    }

    public function clearCustomerLabel(Nutgram $bot, string $id, string $cursor): void
    {
        if ($this->privateUser->id($bot) === null) {
            return;
        }

        $buyerId = $this->resellerId($bot);
        $orderId = $this->id($id);
        if ($buyerId === null || $orderId === null || ! $this->validServiceCursor($cursor)) {
            $this->notice($bot, 'درخواست معتبر نیست.', $this->homeButtons());

            return;
        }
        try {
            $this->customerLabels->save($buyerId, $orderId, null);
        } catch (AuthorizationException|ValidationException) {
            $this->notice($bot, 'امکان حذف این نام وجود ندارد.', $this->homeButtons());

            return;
        }
        $this->clearCustomerLabelDraft($buyerId);
        $this->notice($bot, '✅ نام مشتری حذف شد؛ سرویس تغییری نکرد.', $this->labelBackButtons($orderId, $cursor));
    }

    public function cancelCustomerLabel(Nutgram $bot): void
    {
        if ($this->privateUser->id($bot) === null) {
            return;
        }

        $buyerId = $this->resellerId($bot);
        $buttons = $this->homeButtons();
        if ($buyerId !== null) {
            $draft = Cache::get($this->labelKey($buyerId));
            $this->clearCustomerLabelDraft($buyerId);
            if (is_array($draft) && is_int($draft['order_id'] ?? null) && is_string($draft['cursor'] ?? null)
                && $this->validServiceCursor($draft['cursor'])) {
                $buttons = $this->labelBackButtons($draft['order_id'], $draft['cursor']);
            }
        }
        $this->notice($bot, 'ثبت نام مشتری لغو شد.', $buttons);
    }

    public function clearCustomerLabelDraft(int $userId): void
    {
        Cache::forget($this->labelKey($userId));
    }

    private function labelKey(int $userId): string
    {
        return TelegramBotContext::current()->cacheKey('telegram:subs:customer_label:'.$userId);
    }

    private function resellerId(Nutgram $bot): ?int
    {
        $id = $this->privateUser->id($bot);
        if ($id === null) {
            return null;
        }
        $actor = $this->actors->handle($id);

        return $actor !== null && in_array('reseller', $actor->roles, true) ? $actor->userId : null;
    }

    private function labelBackButtons(int $orderId, string $cursor): InlineKeyboardMarkup
    {
        return InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('◀️ بازگشت به سرویس', callback_data: "sales:subs:view:{$orderId}:{$cursor}"))
            ->addRow(InlineKeyboardButton::make('🏠 خانه', callback_data: 'sales:home'));
    }

    private function viewer(Nutgram $bot): ?SubscriptionViewer
    {
        $id = $this->privateUser->id($bot);

        return $id === null ? null : SubscriptionViewer::telegram($id);
    }

    private function validServiceCursor(string $cursor): bool
    {
        return $this->id(str_starts_with($cursor, 's') ? substr($cursor, 1) : $cursor, true) !== null;
    }

    private function listCallback(string $cursor): string
    {
        return str_starts_with($cursor, 's')
            ? 'sales:subs:search:page:'.substr($cursor, 1)
            : 'sales:subs:list:'.$cursor;
    }

    private function id(string $value, bool $allowZero = false): ?int
    {
        if ($allowZero && $value === '0') {
            return 0;
        }

        return preg_match('/\A[1-9][0-9]{0,14}\z/D', $value) === 1 ? (int) $value : null;
    }

    private function customerButtonText(int $position, string $name): string
    {
        return $position.'. '.mb_strimwidth($name !== '' ? $name : 'مشتری بدون نام', 0, 24, '…', 'UTF-8');
    }

    private function clean(string $value): string
    {
        return mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F\x{202A}-\x{202E}]+/u', ' ', $value)), 0, 70);
    }

    private function status(string $status): string
    {
        return match ($status) {
            'pending_payment' => '🟠 در انتظار پرداخت',
            'provisioning' => '🔵 در انتظار فعال‌سازی',
            'active' => '🟢 فعال ثبت‌شده',
            'needs_review' => '🟡 در حال بررسی',
            'failed' => '🔴 غیرفعال یا ناموفق',
            default => '⚪ نامشخص',
        };
    }

    /** Exact remaining quota for customers; a small nonzero amount is never displayed as 0.00 GB. */
    private static function memberVolume(int $bytes): string
    {
        if ($bytes === 0) {
            return '۰ مگابایت';
        }

        if ($bytes < 1048576) {
            return 'کمتر از ۱ مگابایت';
        }

        if ($bytes < 1073741824) {
            $decimals = $bytes < 10485760 ? 1 : 0;

            return PersianCalendar::digits(number_format($bytes / 1048576, $decimals)).' مگابایت';
        }

        return PersianCalendar::digits(number_format($bytes / 1073741824, 2)).' گیگابایت';
    }

    private function gb(int $bytes): string
    {
        return number_format($bytes / 1073741824, 2);
    }

    private function homeButtons(): InlineKeyboardMarkup
    {
        return InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make(ReplyMenuLabels::SALES_SUBSCRIPTIONS, callback_data: 'sales:subs:list:0'))
            ->addRow(InlineKeyboardButton::make('🏠 خانه', callback_data: 'sales:home'));
    }

    private function backButtons(string $cursor): InlineKeyboardMarkup
    {
        return InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('◀️ بازگشت', callback_data: $this->listCallback($cursor)))
            ->addRow(InlineKeyboardButton::make('🏠 خانه', callback_data: 'sales:home'));
    }

    private function notice(Nutgram $bot, string $message, InlineKeyboardMarkup $keyboard, bool $acknowledge = true): void
    {
        $this->render($bot, "📋 سرویس‌های من\n\n".$message, $keyboard, $acknowledge);
    }

    private function render(Nutgram $bot, string $message, InlineKeyboardMarkup $keyboard, bool $acknowledge = true): void
    {
        if ($bot->isCallbackQuery()) {
            if ($acknowledge) {
                TelegramUi::answerCallback($bot);
            }
            TelegramUi::editText($bot, $message, $keyboard, 'HTML');

            return;
        }

        $bot->sendMessage(text: $message, reply_markup: $keyboard, parse_mode: 'HTML');
    }
}
