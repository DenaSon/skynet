<?php

namespace App\Interfaces\Telegram\Support;

use App\Modules\Identity\Application\TelegramActor;
use App\Modules\Sales\Application\ReadPublishedAnnouncements;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ButtonStyle;
use SergiX44\Nutgram\Telegram\Types\Keyboard\KeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\ReplyKeyboardMarkup;
use SergiX44\Nutgram\Telegram\Types\Keyboard\ReplyKeyboardRemove;

final class ReplyMenuRenderer
{
    public function __construct(private readonly MenuRenderer $inlineMenus) {}

    public function showHome(Nutgram $bot, TelegramActor $actor): void
    {
        if ($actor->canEnterAdmin()) {
            $this->showAdmin($bot, $actor);

            return;
        }

        $this->inlineMenus->showHome($bot, $actor);
    }

    public function showAdmin(Nutgram $bot, TelegramActor $actor): void
    {
        $bot->sendMessage(
            text: "🛡️ مدیریت DenaGate\n\nبخش موردنظر را از منوی پایین انتخاب کنید.",
            reply_markup: $this->adminKeyboard($actor),
        );
    }

    public function showUnauthenticated(Nutgram $bot, ?string $payload = null): void
    {
        $this->inlineMenus->showHome($bot, null, $payload);
    }

    public function homeKeyboard(TelegramActor $actor): ReplyKeyboardMarkup|ReplyKeyboardRemove
    {
        return $actor->canEnterAdmin() ? $this->adminKeyboard($actor) : ReplyKeyboardRemove::make(true);
    }

    public function adminKeyboard(TelegramActor $actor): ReplyKeyboardMarkup
    {
        if ($actor->canManageRoles()) {
            $keyboard = $this->keyboard([
                ReplyMenuLabels::DENABAN_RADAR,
                ReplyMenuLabels::NETWORK,
                ReplyMenuLabels::USERS,
                ReplyMenuLabels::FINANCE_SECTION,
                ReplyMenuLabels::CONTROL_PANEL,
            ]);
            $keyboard->keyboard[0][0]->style = ButtonStyle::SUCCESS;
            $keyboard->keyboard[0][1]->style = ButtonStyle::PRIMARY;

            return $keyboard;
        }

        // Delegated administrators retain all existing permission-scoped shortcuts.
        $labels = [];
        if ($actor->allows('users.view') || $actor->allows('support.view')) {
            $labels[] = ReplyMenuLabels::USERS;
        }
        if ($actor->allows('plans.manage') || $actor->allows('resellers.review')) {
            $labels[] = ReplyMenuLabels::SALES_SECTION;
        }
        if ($actor->allows('reports.view')) {
            $labels[] = ReplyMenuLabels::STATS;
        }
        if ($actor->allows('finance.view')) {
            $labels[] = ReplyMenuLabels::FINANCE_SECTION;
        }
        if ($actor->allows('servers.view')) {
            $labels[] = ReplyMenuLabels::SERVERS;
        }
        if ($actor->allows('purchases.view')) {
            $labels[] = ReplyMenuLabels::RECEIPTS;
        }
        if ($actor->allows('topups.view')) {
            $labels[] = ReplyMenuLabels::TOPUPS;
        }

        // Previously delivered Reply buttons still route, without cluttering the new menu.
        return $this->keyboard($labels);
    }

    /** Sales has its own registry; never expose the legacy/Admin keyboard here. */
    public function salesKeyboard(?TelegramActor $actor = null, bool $trialVisible = false, bool $panelRequestExists = false): ReplyKeyboardMarkup
    {
        $labels = [
            ReplyMenuLabels::SALES_BUY,
            ReplyMenuLabels::SALES_SUBSCRIPTIONS,
        ];
        $isReseller = $actor !== null && in_array('reseller', $actor->roles, true);
        $hasWallet = $actor !== null && (in_array('member', $actor->roles, true) || $isReseller);

        // Put the reseller's two frequent purchase actions together.
        // Reports remain available lower down; preserve member layout.
        if ($hasWallet) {
            $labels[] = ReplyMenuLabels::SALES_WALLET;
        }
        if ($isReseller) {
            $labels[] = ReplyMenuLabels::BUILDER;
            $labels[] = ReplyMenuLabels::SALES_SUPPORT;
            $labels[] = ReplyMenuLabels::SALES_REPORTS;
        } else {
            if ($actor !== null && $actor->roles === ['member']) {
                $labels[] = ReplyMenuLabels::SALES_REWARD;
            }
            $labels[] = ReplyMenuLabels::SALES_SUPPORT;
        }
        if ($actor !== null
            && in_array('member', $actor->roles, true)
            && ! in_array('reseller', $actor->roles, true)
            && ! in_array('admin', $actor->roles, true)
            && ! in_array('super-admin', $actor->roles, true)) {
            $labels[] = $panelRequestExists
                ? ReplyMenuLabels::SALES_PANEL_STATUS
                : ReplyMenuLabels::SALES_PANEL_REQUEST;
        }
        if ($trialVisible) {
            $labels[] = ReplyMenuLabels::SALES_TRIAL;
        }
        // No announcement shortcut unless at least one item is currently published.
        if (app(ReadPublishedAnnouncements::class)->hasPublished()) {
            $labels[] = ReplyMenuLabels::SALES_ANNOUNCEMENTS;
        }
        $keyboard = $this->keyboard($labels);

        // Native Telegram styles apply only to Sales, not legacy/Admin menus.
        $keyboard->keyboard[0][0]->style = ButtonStyle::SUCCESS;
        $keyboard->keyboard[0][1]->style = ButtonStyle::PRIMARY;

        // Reply-keyboard Web Apps do not provide signed initData for login.
        // Keep the last-row entry as text; SalesLiveEntry responds with an
        // owner-checked inline Web App button that does provide initData.
        if ($isReseller && config('denagate_live.enabled') === true) {
            $keyboard->addRow(KeyboardButton::make(ReplyMenuLabels::SALES_APP));
        }

        return $keyboard;
    }

    /** Keep native self-contact visible while a private Sales intake is active. */
    public function salesSelfContactKeyboard(): ReplyKeyboardMarkup
    {
        return ReplyKeyboardMarkup::make(
            resize_keyboard: true,
            one_time_keyboard: false,
            input_field_placeholder: 'شماره خود را با دکمه زیر ارسال کنید',
            is_persistent: true,
        )
            ->addRow(KeyboardButton::make('📱 اشتراک‌گذاری شماره من', request_contact: true))
            ->addRow(KeyboardButton::make('❌ انصراف'));
    }

    /**
     * @param  list<string>  $labels
     */
    private function keyboard(array $labels): ReplyKeyboardMarkup
    {
        $keyboard = ReplyKeyboardMarkup::make(
            resize_keyboard: true,
            one_time_keyboard: false,
            input_field_placeholder: 'بخش موردنظر را انتخاب کنید',
            is_persistent: true,
        );

        foreach (array_chunk($labels, 2) as $row) {
            $keyboard->addRow(...array_map(
                static fn (string $label): KeyboardButton => KeyboardButton::make($label),
                $row,
            ));
        }

        return $keyboard;
    }
}
