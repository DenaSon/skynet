<?php

namespace App\Interfaces\Telegram\Handlers;

use App\Interfaces\Telegram\Support\AdminCommandCenterUi;
use App\Interfaces\Telegram\Support\AdminDashboardUi;
use App\Interfaces\Telegram\Support\AdminFilteringUi;
use App\Interfaces\Telegram\Support\AdminFinanceWalletUi;
use App\Interfaces\Telegram\Support\AdminManagementKpiUi;
use App\Interfaces\Telegram\Support\AdminNetworkIpUi;
use App\Interfaces\Telegram\Support\AdminProviderOverviewUi;
use App\Interfaces\Telegram\Support\AdminScopedReadUi;
use App\Interfaces\Telegram\Support\AdminSectionsUi;
use App\Interfaces\Telegram\Support\BillingUi;
use App\Interfaces\Telegram\Support\ManualPaymentUi;
use App\Interfaces\Telegram\Support\PendingBuilderSelection;
use App\Interfaces\Telegram\Support\PendingShopVolume;
use App\Interfaces\Telegram\Support\PlanAdminDrafts;
use App\Interfaces\Telegram\Support\PlanAdminUi;
use App\Interfaces\Telegram\Support\PlanCatalogUi;
use App\Interfaces\Telegram\Support\PrivateTelegramUser;
use App\Interfaces\Telegram\Support\ProductAdminDrafts;
use App\Interfaces\Telegram\Support\ProductAdminUi;
use App\Interfaces\Telegram\Support\RbacUi;
use App\Interfaces\Telegram\Support\ReplyMenuLabels;
use App\Interfaces\Telegram\Support\ReplyMenuRenderer;
use App\Interfaces\Telegram\Support\ResellerBuilderUi;
use App\Interfaces\Telegram\Support\ShopUi;
use App\Interfaces\Telegram\Support\SubscriptionUi;
use App\Interfaces\Telegram\Support\UserManagementUi;
use App\Modules\Identity\Application\ResolveTelegramActor;
use App\Modules\Identity\Application\TelegramActor;
use Illuminate\Support\Facades\Cache;
use SergiX44\Nutgram\Nutgram;

final class ReplyMenuHandler
{
    public function __construct(
        private readonly PrivateTelegramUser $privateUser,
        private readonly ResolveTelegramActor $resolve,
        private readonly ReplyMenuRenderer $replyMenus,
        private readonly PendingShopVolume $pendingVolume,
        private readonly PlanAdminDrafts $planDrafts,
        private readonly ProductAdminDrafts $productDrafts,
        private readonly PendingBuilderSelection $pendingBuilder,
    ) {}

    /**
     * True when the text is a recognized reply-menu action, including denied requests.
     * Unknown text continues to the existing custom-volume handler.
     */
    public function handle(Nutgram $bot, string $text): bool
    {
        if (config('telegram.hybrid_menu_enabled', false) !== true
            || ! in_array($text, ReplyMenuLabels::all(), true)) {
            return false;
        }

        $telegramId = $this->privateUser->id($bot);

        if ($telegramId === null) {
            return true; // A copied button label in a group must not elicit a response.
        }

        $actor = $this->resolve->handle($telegramId);

        if ($actor === null) {
            $this->replyMenus->showUnauthenticated($bot);

            return true;
        }

        // A button tap is navigation, never a custom volume submission.
        $this->pendingVolume->forget($actor->userId);
        $this->planDrafts->forget($actor->userId);
        $this->productDrafts->forget($actor->userId);
        $this->pendingBuilder->forget($actor->userId);
        // Navigation also retires an abandoned personal accounting text draft.
        Cache::forget('admin:accounting:draft:'.$actor->userId);
        Cache::forget('admin:ann:draft:'.$actor->userId);
        Cache::forget('admin:ann:transition:'.$actor->userId);
        Cache::forget('admin:order-lookup:'.$actor->userId);
        AdminNetworkIpUi::forgetDraft($actor->userId);

        switch ($text) {
            case ReplyMenuLabels::BUY:
                app(ShopUi::class)->open($bot);

                return true;

            case ReplyMenuLabels::BUILDER:
            case ReplyMenuLabels::PREVIOUS_BUILDER:
            case ReplyMenuLabels::LEGACY_BUILDER:
                if (! in_array('reseller', $actor->roles, true)) {
                    $this->deny($bot, $actor);

                    return true;
                }

                app(ResellerBuilderUi::class)->browse($bot);

                return true;

            case ReplyMenuLabels::CATALOG:
                app(PlanCatalogUi::class)->browse($bot);

                return true;

            case ReplyMenuLabels::SUBSCRIPTIONS:
                app(SubscriptionUi::class)->browse($bot);

                return true;

            case ReplyMenuLabels::ACCOUNT:
                app(AccountHandler::class)->__invoke($bot);

                return true;

            case ReplyMenuLabels::INVITE:
                app(InviteHandler::class)->__invoke($bot);

                return true;

            case ReplyMenuLabels::FILTERING:
                if (! $actor->canManageRoles()) {
                    $this->deny($bot, $actor);

                    return true;
                }

                app(AdminFilteringUi::class)->show($bot);

                return true;

            case ReplyMenuLabels::CONTROL_PANEL:
                if (! $actor->canManageRoles()) {
                    $this->deny($bot, $actor);

                    return true;
                }

                app(AdminSectionsUi::class)->control($bot);

                return true;

            case ReplyMenuLabels::SETTINGS:
                app(SettingsHandler::class)->__invoke($bot);

                return true;

            case ReplyMenuLabels::HOME:
                $this->replyMenus->showHome($bot, $actor);

                return true;

            case ReplyMenuLabels::ADMIN:
                if (! $actor->canEnterAdmin()) {
                    $this->deny($bot, $actor);

                    return true;
                }

                $this->replyMenus->showAdmin($bot, $actor);

                return true;

            case ReplyMenuLabels::USERS:
                if (! $actor->allows('users.view') && ! $actor->allows('support.view')) {
                    $this->deny($bot, $actor);

                    return true;
                }

                app(UserManagementUi::class)->browse($bot);

                return true;

            case ReplyMenuLabels::SALES_SECTION:
                if (! $actor->allows('plans.manage') && ! $actor->allows('resellers.review')) {
                    $this->deny($bot, $actor);

                    return true;
                }

                app(AdminSectionsUi::class)->sales($bot);

                return true;

            case ReplyMenuLabels::NETWORK:
            case ReplyMenuLabels::PREVIOUS_NETWORK:
                if (! $actor->canManageRoles()) {
                    $this->deny($bot, $actor);

                    return true;
                }

                app(AdminProviderOverviewUi::class)->show($bot);

                return true;

            case ReplyMenuLabels::SERVERS:
                if (! $actor->allows('servers.view')) {
                    $this->deny($bot, $actor);

                    return true;
                }

                if ($actor->canManageRoles()) {
                    app(AdminProviderOverviewUi::class)->show($bot);
                } else {
                    app(AdminScopedReadUi::class)->servers($bot);
                }

                return true;

            case ReplyMenuLabels::DENABAN_RADAR:
            case ReplyMenuLabels::DENABAN:
                if (! $actor->canManageRoles()) {
                    $this->deny($bot, $actor);

                    return true;
                }

                app(AdminCommandCenterUi::class)->show($bot);

                return true;

            case ReplyMenuLabels::DASHBOARD:
            case ReplyMenuLabels::MANAGEMENT_KPIS:
                if (! $actor->canManageRoles()) {
                    $this->deny($bot, $actor);

                    return true;
                }

                app(AdminManagementKpiUi::class)->show($bot);

                return true;

            case ReplyMenuLabels::REPORTS:
            case ReplyMenuLabels::STATS:
                if (! $actor->allows('reports.view')) {
                    $this->deny($bot, $actor);

                    return true;
                }

                if ($actor->canManageRoles()) {
                    app(AdminDashboardUi::class)->show($bot);
                } else {
                    app(AdminScopedReadUi::class)->reports($bot);
                }

                return true;

            case ReplyMenuLabels::FINANCE_SECTION:
                if (! $actor->allows('finance.view')) {
                    $this->deny($bot, $actor);

                    return true;
                }

                if ($actor->canManageRoles()) {
                    app(AdminSectionsUi::class)->finance($bot);
                } else {
                    app(AdminScopedReadUi::class)->finance($bot);
                }

                return true;

            case ReplyMenuLabels::PRODUCTS:
                if (! $actor->allows('plans.manage')) {
                    $this->deny($bot, $actor);

                    return true;
                }

                app(ProductAdminUi::class)->browse($bot);

                return true;

            case ReplyMenuLabels::PLANS:
                if (! $actor->allows('plans.manage')) {
                    $this->deny($bot, $actor);

                    return true;
                }

                app(PlanAdminUi::class)->browse($bot);

                return true;

            case ReplyMenuLabels::ROLES:
                if (! $actor->canManageRoles()) {
                    $this->deny($bot, $actor);

                    return true;
                }

                app(RbacUi::class)->browse($bot);

                return true;

            case ReplyMenuLabels::SALES_WALLET:
            case ReplyMenuLabels::WALLET:
            case ReplyMenuLabels::LEGACY_WALLET:
                if (! in_array('reseller', $actor->roles, true)) {
                    $this->deny($bot, $actor);

                    return true;
                }

                app(BillingUi::class)->wallet($bot);

                return true;

            case ReplyMenuLabels::TOPUPS:
                if (! $actor->allows('topups.view') || config('billing.topups_enabled', false) !== true) {
                    $this->deny($bot, $actor);

                    return true;
                }

                if ($actor->canManageRoles()) {
                    // Preserve the Super Admin's original legacy review menu.
                    app(BillingUi::class)->reviews($bot);
                } else {
                    app(AdminFinanceWalletUi::class)->pending($bot);
                }

                return true;

            case ReplyMenuLabels::RECEIPTS:
                if (! $actor->allows('purchases.view') || config('sales.manual_bank_review_enabled', false) !== true) {
                    $this->deny($bot, $actor);

                    return true;
                }

                app(ManualPaymentUi::class)->list($bot);

                return true;
        }

        return false;
    }

    private function deny(Nutgram $bot, TelegramActor $actor): void
    {
        // Stale keyboards are not authorization tokens. Refresh on any denied action.
        $bot->sendMessage(
            text: 'دسترسی مجاز نیست. منوی شما به‌روز شد.',
            reply_markup: $this->replyMenus->homeKeyboard($actor),
        );
    }
}
