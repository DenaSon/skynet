<?php

declare(strict_types=1);

namespace App\Interfaces\Telegram\Support;

use App\Interfaces\Telegram\Processing\TelegramBotContext;
use App\Modules\Identity\Application\ResolveTelegramActor;
use App\Modules\Identity\Application\TelegramActor;
use App\Modules\Referral\Application\ReviewYaldaReferralAwards;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ButtonStyle;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

final readonly class AdminYaldaAwardsUi
{
    public function __construct(
        private PrivateTelegramUser $privateUser,
        private ResolveTelegramActor $actors,
        private ReviewYaldaReferralAwards $awards,
        private MenuRenderer $menus,
    ) {}

    public function show(Nutgram $bot, string $page): void
    {
        $actor = $this->actor($bot);
        if ($actor === null) {
            return;
        }

        TelegramUi::answerCallback($bot);
        try {
            $result = $this->awards->preview($actor->userId, (int) $page);
        } catch (AuthorizationException) {
            $this->menus->denyAccess($bot);

            return;
        } catch (ValidationException) {
            $this->notice($bot, 'کمپین یلدایی فعال نشده است.');

            return;
        } catch (Throwable $exception) {
            report($exception);
            $this->notice($bot, 'دریافت فهرست ممکن نیست. دوباره تلاش کنید.');

            return;
        }

        $lines = ['🍉 جوایز یلدایی', '', 'واجد شرایط: '.number_format($result['total']).' نفر',
            'مبلغ کل: '.number_format($result['total'] * $result['amount_tomans']).' تومان', ''];
        $keyboard = InlineKeyboardMarkup::make();
        foreach ($result['rows'] as $id => $count) {
            $lines[] = '#'.$id.' · '.$count.' دعوت معتبر';
        }
        if ($result['token'] !== null) {
            $lines[] = '';
            $lines[] = 'مبلغ این صفحه: '.number_format(count($result['rows']) * $result['amount_tomans']).' تومان';
            $lines[] = 'فهرست را بررسی و سپس واریز را تأیید کنید.';
            $keyboard->addRow(InlineKeyboardButton::make('✅ تأیید و واریز این صفحه', callback_data: 'finance:yalda:apply:'.$result['token'], style: ButtonStyle::SUCCESS));
        } else {
            $lines[] = 'پاداش پرداخت‌نشده‌ای برای واریز وجود ندارد.';
        }
        $arrows = [];
        if ($result['page'] > 1) {
            $arrows[] = InlineKeyboardButton::make('◀️ قبلی', callback_data: 'finance:yalda:list:'.($result['page'] - 1));
        }
        if ($result['page'] < $result['pages']) {
            $arrows[] = InlineKeyboardButton::make('بعدی ▶️', callback_data: 'finance:yalda:list:'.($result['page'] + 1));
        }
        if ($arrows !== []) {
            $keyboard->addRow(...$arrows);
        }
        $keyboard->addRow(InlineKeyboardButton::make('◀️ امور مالی', callback_data: 'menu:admin:finance'));
        TelegramUi::editText($bot, implode("\n", $lines), $keyboard);
    }

    public function apply(Nutgram $bot, string $token): void
    {
        $actor = $this->actor($bot);
        if ($actor === null) {
            return;
        }

        TelegramUi::answerCallback($bot);
        try {
            $result = $this->awards->apply($actor->userId, $token);
        } catch (AuthorizationException) {
            $this->menus->denyAccess($bot);

            return;
        } catch (ValidationException) {
            $this->notice($bot, 'تأیید نامعتبر، منقضی یا استفاده‌شده است. فهرست را دوباره بررسی کنید.');

            return;
        } catch (Throwable $exception) {
            report($exception);
            $this->notice($bot, 'واریز کامل تأیید نشد. پیش از تلاش مجدد فهرست را بررسی کنید.');

            return;
        }

        $this->notice($bot, '✅ واریز موفق: '.$result['credited'].' نفر'."\n".'واریز نشده: '.$result['skipped'].' نفر');
    }

    private function actor(Nutgram $bot): ?TelegramActor
    {
        $id = $this->privateUser->id($bot);
        if ($id === null || TelegramBotContext::current()->key !== TelegramBotContext::ADMIN) {
            return null;
        }
        $actor = $this->actors->handle($id);
        if ($actor?->canManageRoles() !== true) {
            $this->menus->denyAccess($bot);

            return null;
        }

        return $actor;
    }

    private function notice(Nutgram $bot, string $message): void
    {
        TelegramUi::editText($bot, "🍉 جوایز یلدایی\n\n".$message, InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make('مشاهده فهرست', callback_data: 'finance:yalda:list:1'))
            ->addRow(InlineKeyboardButton::make('◀️ امور مالی', callback_data: 'menu:admin:finance')));
    }
}
