<?php

use App\Interfaces\Telegram\Handlers\AdminHandler;
use App\Interfaces\Telegram\Handlers\AdminRolesHandler;
use App\Interfaces\Telegram\Handlers\AdminUsersHandler;
use App\Interfaces\Telegram\Handlers\DenizBusinessSupportSettingsHandler;
use App\Interfaces\Telegram\Handlers\OperationalSettingsHandler;
use App\Interfaces\Telegram\Handlers\SettingsHandler;
use App\Interfaces\Telegram\Support\AdminAccountingUi;
use App\Interfaces\Telegram\Support\AdminAnnouncementsUi;
use App\Interfaces\Telegram\Support\AdminArianetCloudLinksUi;
use App\Interfaces\Telegram\Support\AdminArianetCloudUi;
use App\Interfaces\Telegram\Support\AdminArianetFloatingIpUi;
use App\Interfaces\Telegram\Support\AdminArianetIpv4CoordinationUi;
use App\Interfaces\Telegram\Support\AdminArianetIpv4DependenciesUi;
use App\Interfaces\Telegram\Support\AdminArianetIpv4PreviewUi;
use App\Interfaces\Telegram\Support\AdminArianetIpv4WriteUi;
use App\Interfaces\Telegram\Support\AdminArianetPurchaseUi;
use App\Interfaces\Telegram\Support\AdminBusinessReportUi;
use App\Interfaces\Telegram\Support\AdminCloudflareDnsUi;
use App\Interfaces\Telegram\Support\AdminCommandCenterUi;
use App\Interfaces\Telegram\Support\AdminConfigProfileOperationsUi;
use App\Interfaces\Telegram\Support\AdminConfigProfilesUi;
use App\Interfaces\Telegram\Support\AdminDashboardUi;
use App\Interfaces\Telegram\Support\AdminFilteringUi;
use App\Interfaces\Telegram\Support\AdminFinanceWalletUi;
use App\Interfaces\Telegram\Support\AdminFulfillmentUi;
use App\Interfaces\Telegram\Support\AdminHealthUi;
use App\Interfaces\Telegram\Support\AdminHostBatchUi;
use App\Interfaces\Telegram\Support\AdminHostOperationsUi;
use App\Interfaces\Telegram\Support\AdminHostsUi;
use App\Interfaces\Telegram\Support\AdminManagementKpiUi;
use App\Interfaces\Telegram\Support\AdminNetworkIpUi;
use App\Interfaces\Telegram\Support\AdminNodeBatchUi;
use App\Interfaces\Telegram\Support\AdminNodeGeoCheckUi;
use App\Interfaces\Telegram\Support\AdminNodeMetricsUi;
use App\Interfaces\Telegram\Support\AdminNodeOperationsUi;
use App\Interfaces\Telegram\Support\AdminNodeSetupUi;
use App\Interfaces\Telegram\Support\AdminNodesUi;
use App\Interfaces\Telegram\Support\AdminNotificationFailuresUi;
use App\Interfaces\Telegram\Support\AdminNotificationTopicUi;
use App\Interfaces\Telegram\Support\AdminOrderLookupUi;
use App\Interfaces\Telegram\Support\AdminPanelUsersUi;
use App\Interfaces\Telegram\Support\AdminPendingReceiptFollowupUi;
use App\Interfaces\Telegram\Support\AdminProviderOverviewUi;
use App\Interfaces\Telegram\Support\AdminRwBackupUi;
use App\Interfaces\Telegram\Support\AdminSalesPanelRequestsUi;
use App\Interfaces\Telegram\Support\AdminScopedReadUi;
use App\Interfaces\Telegram\Support\AdminSectionsUi;
use App\Interfaces\Telegram\Support\AdminSubscriptionStatusUi;
use App\Interfaces\Telegram\Support\AdminSystemLogsUi;
use App\Interfaces\Telegram\Support\AdminTrafficReportUi;
use App\Interfaces\Telegram\Support\AdminWalletReversalUi;
use App\Interfaces\Telegram\Support\BillingUi;
use App\Interfaces\Telegram\Support\CustomerServiceDiagnosticsUi;
use App\Interfaces\Telegram\Support\CustomerSupportProfileUi;
use App\Interfaces\Telegram\Support\ManualPaymentUi;
use App\Interfaces\Telegram\Support\PlanAdminUi;
use App\Interfaces\Telegram\Support\PlanSquadUi;
use App\Interfaces\Telegram\Support\PrivateTelegramUser;
use App\Interfaces\Telegram\Support\ProductAdminUi;
use App\Interfaces\Telegram\Support\RbacUi;
use App\Interfaces\Telegram\Support\UserManagementUi;
use App\Modules\Identity\Application\ResolveTelegramActor;
use SergiX44\Nutgram\Nutgram;

/** @var Nutgram $bot */
// Admin-only registrations. Existing authorization and confirmation checks remain inside the handlers.

// Root-only Deniz Business support switch; no Business AI replies in this phase.
$bot->onCallbackQueryData('admin:deniz-support:show', function (Nutgram $bot): void {
    app(DenizBusinessSupportSettingsHandler::class)->show($bot);
});
$bot->onCallbackQueryData('admin:deniz-support:prepare:{state}', function (Nutgram $bot, string $state): void {
    app(DenizBusinessSupportSettingsHandler::class)->prepare($bot, $state);
});
$bot->onCallbackQueryData('admin:deniz-support:apply:{token}', function (Nutgram $bot, string $token): void {
    app(DenizBusinessSupportSettingsHandler::class)->apply($bot, $token);
});

// Root-only Sales welcome text settings on the existing Admin Bot.
$bot->onCallbackQueryData('admin:welcome:show', function (Nutgram $bot): void {
    app(SettingsHandler::class)->show($bot);
});
$bot->onCallbackQueryData('admin:welcome:edit:{kind}', function (Nutgram $bot, string $kind): void {
    app(SettingsHandler::class)->edit($bot, $kind);
});
$bot->onCallbackQueryData('admin:welcome:cancel', function (Nutgram $bot): void {
    app(SettingsHandler::class)->cancel($bot);
});

// Trusted-root announcement management and explicitly confirmed reseller-only Sales Bot notices.
$bot->onCallbackQueryData('admin:ann:list:{page}', function (Nutgram $bot, string $page): void {
    app(AdminAnnouncementsUi::class)->browse($bot, $page);
});
$bot->onCallbackQueryData('admin:ann:view:{id}', function (Nutgram $bot, string $id): void {
    app(AdminAnnouncementsUi::class)->detail($bot, $id);
});
$bot->onCallbackQueryData('admin:ann:new', function (Nutgram $bot): void {
    app(AdminAnnouncementsUi::class)->begin($bot);
});
$bot->onCallbackQueryData('admin:ann:reseller:new', function (Nutgram $bot): void {
    app(AdminAnnouncementsUi::class)->beginReseller($bot);
});
$bot->onCallbackQueryData('admin:ann:reseller:prepare:{token}', function (Nutgram $bot, string $token): void {
    app(AdminAnnouncementsUi::class)->prepareReseller($bot, $token);
});
$bot->onCallbackQueryData('admin:ann:reseller:commit:{token}', function (Nutgram $bot, string $token): void {
    app(AdminAnnouncementsUi::class)->commitReseller($bot, $token);
});

$bot->onCallbackQueryData('admin:ann:edit:{id}:{field}', function (Nutgram $bot, string $id, string $field): void {
    app(AdminAnnouncementsUi::class)->edit($bot, $id, $field);
});
$bot->onCallbackQueryData('admin:ann:save:{token}', function (Nutgram $bot, string $token): void {
    app(AdminAnnouncementsUi::class)->save($bot, $token);
});
$bot->onCallbackQueryData('admin:ann:prepare-new:{token}', function (Nutgram $bot, string $token): void {
    app(AdminAnnouncementsUi::class)->prepareNew($bot, $token);
});
$bot->onCallbackQueryData('admin:ann:commit:{token}', function (Nutgram $bot, string $token): void {
    app(AdminAnnouncementsUi::class)->commitNew($bot, $token);
});
$bot->onCallbackQueryData('admin:ann:prepare:{id}:{action}', function (Nutgram $bot, string $id, string $action): void {
    app(AdminAnnouncementsUi::class)->prepare($bot, $id, $action);
});
$bot->onCallbackQueryData('admin:ann:apply:{token}', function (Nutgram $bot, string $token): void {
    app(AdminAnnouncementsUi::class)->apply($bot, $token);
});
$bot->onCallbackQueryData('admin:ann:cancel', function (Nutgram $bot): void {
    app(AdminAnnouncementsUi::class)->cancel($bot);
});

// Root-only runtime management of three operational settings. Independent from Topics.
$bot->onCallbackQueryData('admin:ops:show', function (Nutgram $bot): void {
    app(OperationalSettingsHandler::class)->show($bot);
});
$bot->onCallbackQueryData('admin:ops:edit:{kind}', function (Nutgram $bot, string $kind): void {
    app(OperationalSettingsHandler::class)->edit($bot, $kind);
});
$bot->onCallbackQueryData('admin:ops:trial:{state}', function (Nutgram $bot, string $state): void {
    app(OperationalSettingsHandler::class)->prepareTrial($bot, $state);
});
$bot->onCallbackQueryData('admin:ops:apply:{token}', function (Nutgram $bot, string $token): void {
    app(OperationalSettingsHandler::class)->apply($bot, $token);
});

// Root-only runtime switch for reseller service pause/resume. No Provider write in these callbacks.
$bot->onCallbackQueryData('admin:reseller-status:show', function (Nutgram $bot): void {
    app(SettingsHandler::class)->resellerStatus($bot);
});
$bot->onCallbackQueryData('admin:reseller-status:prepare:{state}', function (Nutgram $bot, string $state): void {
    app(SettingsHandler::class)->prepareResellerStatus($bot, $state);
});
$bot->onCallbackQueryData('admin:reseller-status:apply:{token}', function (Nutgram $bot, string $token): void {
    app(SettingsHandler::class)->applyResellerStatus($bot, $token);
});

// Opt-in private notification Topic; unrelated to business callbacks or billing.
$bot->onCommand('adminnotifications', function (Nutgram $bot): void {
    app(AdminNotificationTopicUi::class)->show($bot);
});
$bot->onCallbackQueryData('admin:notice-topic:show', function (Nutgram $bot): void {
    app(AdminNotificationTopicUi::class)->show($bot);
});
$bot->onCallbackQueryData('admin:notice-topic:enable', function (Nutgram $bot): void {
    app(AdminNotificationTopicUi::class)->enable($bot);
});

// Operator-only provider reads. Status writes are separate, confirmed and default-disabled.
// SP-02: private Super Admin review of Sales Panel applications.
$bot->onCommand('panelrequests', function (Nutgram $bot): void {
    app(AdminSalesPanelRequestsUi::class)->browse($bot);
});
$bot->onCallbackQueryData('sp:list:{page}', function (Nutgram $bot, string $page): void {
    app(AdminSalesPanelRequestsUi::class)->browse($bot, $page);
});
$bot->onCallbackQueryData('sp:detail:{id}', function (Nutgram $bot, string $id): void {
    app(AdminSalesPanelRequestsUi::class)->detail($bot, $id);
});
$bot->onCallbackQueryData('sp:prepare:{id}:{decision}', function (Nutgram $bot, string $id, string $decision): void {
    app(AdminSalesPanelRequestsUi::class)->prepare($bot, $id, $decision);
});
$bot->onCallbackQueryData('sp:apply:{token}', function (Nutgram $bot, string $token): void {
    app(AdminSalesPanelRequestsUi::class)->apply($bot, $token);
});

$bot->onCommand('panelusers', function (Nutgram $bot): void {
    app(AdminPanelUsersUi::class)->browse($bot);
});

$bot->onCallbackQueryData('menu:admin:panelusers', function (Nutgram $bot): void {
    app(AdminPanelUsersUi::class)->browse($bot);
});

$bot->onCallbackQueryData('rw:users:page:{page}', function (Nutgram $bot, string $page): void {
    app(AdminPanelUsersUi::class)->browse($bot, $page);
});

$bot->onCallbackQueryData('rw:users:view:{id}:{page}', function (Nutgram $bot, string $id, string $page): void {
    app(AdminPanelUsersUi::class)->detail($bot, $id, $page);
});

// CF-02: small Super Admin DNS directory and one-use A mutations.
$bot->onCommand('dns', function (Nutgram $bot): void {
    app(AdminCloudflareDnsUi::class)->browse($bot);
});
$bot->onCallbackQueryData('cf2:zones', function (Nutgram $bot): void {
    app(AdminCloudflareDnsUi::class)->browse($bot);
});
$bot->onCallbackQueryData('cf2:zone:{index}', function (Nutgram $bot, string $index): void {
    app(AdminCloudflareDnsUi::class)->selectZone($bot, $index);
});
$bot->onCallbackQueryData('cf2:list:{page}', function (Nutgram $bot, string $page): void {
    app(AdminCloudflareDnsUi::class)->records($bot, $page);
});
$bot->onCallbackQueryData('cf2:view:{index}:{token}', function (Nutgram $bot, string $index, string $token): void {
    app(AdminCloudflareDnsUi::class)->detail($bot, $index, $token);
});
$bot->onCallbackQueryData('cf2:create', function (Nutgram $bot): void {
    app(AdminCloudflareDnsUi::class)->create($bot);
});
$bot->onCallbackQueryData('cf2:edit:{mode}:{token}', function (Nutgram $bot, string $mode, string $token): void {
    app(AdminCloudflareDnsUi::class)->edit($bot, $mode, $token);
});
$bot->onCallbackQueryData('cf2:apply:{token}', function (Nutgram $bot, string $token): void {
    app(AdminCloudflareDnsUi::class)->apply($bot, $token);
});
$bot->onCallbackQueryData('cf2:cancel', function (Nutgram $bot): void {
    app(AdminCloudflareDnsUi::class)->cancel($bot);
});

// NODE-01: private Super Admin Node browsing and guarded, one-use CREATE.
// CFG-01: read-only existing Config Profiles and their Inbounds.
$bot->onCommand('profiles', function (Nutgram $bot): void {
    app(AdminConfigProfilesUi::class)->browse($bot);
});
$bot->onCallbackQueryData('cfg1:list:{page}', function (Nutgram $bot, string $page): void {
    app(AdminConfigProfilesUi::class)->browse($bot, $page);
});
$bot->onCallbackQueryData('cfg1:view:{uuid}:{page}', function (Nutgram $bot, string $uuid, string $page): void {
    app(AdminConfigProfilesUi::class)->detail($bot, $uuid, $page);
});

// CFG-02: confirmed root-only create/rename/delete. No raw Xray editor.
$bot->onCallbackQueryData('cfg2:begin', function (Nutgram $bot): void {
    app(AdminConfigProfileOperationsUi::class)->begin($bot);
});
$bot->onCallbackQueryData('cfg2:prepare:{uuid}:{mode}', function (Nutgram $bot, string $uuid, string $mode): void {
    app(AdminConfigProfileOperationsUi::class)->prepare($bot, $uuid, $mode);
});
$bot->onCallbackQueryData('cfg2:apply:{token}', function (Nutgram $bot, string $token): void {
    app(AdminConfigProfileOperationsUi::class)->apply($bot, $token);
});
$bot->onCallbackQueryData('cfg2:cancel', function (Nutgram $bot): void {
    app(AdminConfigProfileOperationsUi::class)->cancel($bot);
});

// HOST-01: private root-only Host list/detail and guarded create wizard.
$bot->onCommand('hosts', function (Nutgram $bot): void {
    app(AdminHostsUi::class)->browse($bot);
});
$bot->onCallbackQueryData('host1:list:{page}', function (Nutgram $bot, string $page): void {
    app(AdminHostsUi::class)->browse($bot, $page);
});
$bot->onCallbackQueryData('host1:view:{uuid}', function (Nutgram $bot, string $uuid): void {
    app(AdminHostsUi::class)->detail($bot, $uuid);
});
$bot->onCallbackQueryData('host1:begin', function (Nutgram $bot): void {
    app(AdminHostsUi::class)->begin($bot);
});
$bot->onCallbackQueryData('host1:profile:{index}', function (Nutgram $bot, string $index): void {
    app(AdminHostsUi::class)->profile($bot, $index);
});
$bot->onCallbackQueryData('host1:inbound:{index}', function (Nutgram $bot, string $index): void {
    app(AdminHostsUi::class)->inbound($bot, $index);
});
$bot->onCallbackQueryData('host1:apply:{token}', function (Nutgram $bot, string $token): void {
    app(AdminHostsUi::class)->apply($bot, $token);
});
$bot->onCallbackQueryData('host1:cancel', function (Nutgram $bot): void {
    app(AdminHostsUi::class)->cancel($bot);
});

// HOST-02: guarded single-Host operations and bounded group enable/disable.
$bot->onCallbackQueryData('host2:prepare:{uuid}:{mode}', function (Nutgram $bot, string $uuid, string $mode): void {
    app(AdminHostOperationsUi::class)->prepare($bot, $uuid, $mode);
});
$bot->onCallbackQueryData('host2:remark:{token}:{country}', function (Nutgram $bot, string $token, string $country): void {
    app(AdminHostOperationsUi::class)->remark($bot, $token, $country);
});
$bot->onCallbackQueryData('host2:apply:{token}', function (Nutgram $bot, string $token): void {
    app(AdminHostOperationsUi::class)->apply($bot, $token);
});
$bot->onCallbackQueryData('host2:cancel', function (Nutgram $bot): void {
    app(AdminHostOperationsUi::class)->cancel($bot);
});
$bot->onCallbackQueryData('host2:batch:begin', function (Nutgram $bot): void {
    app(AdminHostBatchUi::class)->begin($bot);
});
$bot->onCallbackQueryData('host2:batch:page:{page}', function (Nutgram $bot, string $page): void {
    app(AdminHostBatchUi::class)->page($bot, $page);
});
$bot->onCallbackQueryData('host2:batch:toggle:{index}', function (Nutgram $bot, string $index): void {
    app(AdminHostBatchUi::class)->toggle($bot, $index);
});
$bot->onCallbackQueryData('host2:batch:choose:{mode}', function (Nutgram $bot, string $mode): void {
    app(AdminHostBatchUi::class)->choose($bot, $mode);
});
$bot->onCallbackQueryData('host2:batch:apply:{token}', function (Nutgram $bot, string $token): void {
    app(AdminHostBatchUi::class)->apply($bot, $token);
});
$bot->onCallbackQueryData('host2:batch:cancel', function (Nutgram $bot): void {
    app(AdminHostBatchUi::class)->cancel($bot);
});

$bot->onCommand('ipbank', function (Nutgram $bot): void {
    app(AdminNetworkIpUi::class)->page($bot);
});
$bot->onCommand('ipadd {status} {addresses}', function (Nutgram $bot, string $status, string $addresses): void {
    app(AdminNetworkIpUi::class)->add($bot, $status, $addresses);
})->where('status', '[a-z]+')->where('addresses', '(?:[\s\S]+\z){1}');
$bot->onCommand('iplookup {address}', function (Nutgram $bot, string $address): void {
    app(AdminNetworkIpUi::class)->search($bot, $address);
});
$bot->onCallbackQueryData('ipbank:list:{cursor}', function (Nutgram $bot, string $cursor): void {
    app(AdminNetworkIpUi::class)->page($bot, $cursor);
});
$bot->onCallbackQueryData('ipbank:add', function (Nutgram $bot): void {
    app(AdminNetworkIpUi::class)->addHelp($bot);
});
$bot->onCallbackQueryData('ipbank:save:{token}:{status}', function (Nutgram $bot, string $token, string $status): void {
    app(AdminNetworkIpUi::class)->save($bot, $token, $status);
})->where('token', '[a-f0-9]{24}')->where('status', '(?:healthy|impaired|unknown){1}');
$bot->onCallbackQueryData('ipbank:search', function (Nutgram $bot): void {
    app(AdminNetworkIpUi::class)->searchHelp($bot);
});
$bot->onCallbackQueryData('ipbank:view:{id}:{cursor}', function (Nutgram $bot, string $id, string $cursor): void {
    app(AdminNetworkIpUi::class)->detail($bot, $id, $cursor);
});

$bot->onCommand('nodes', function (Nutgram $bot): void {
    app(AdminNodesUi::class)->browse($bot);
});

// Standalone, root-only on-demand GeoCheck. Never a filtering incident.
$bot->onCallbackQueryData('geoc:list:{page}', function (Nutgram $bot, string $page): void {
    app(AdminNodeGeoCheckUi::class)->listing($bot, $page);
});
$bot->onCallbackQueryData('geoc:node:{uuid}', function (Nutgram $bot, string $uuid): void {
    app(AdminNodeGeoCheckUi::class)->node($bot, $uuid);
});
$bot->onCallbackQueryData('geoc:start:{uuid}', function (Nutgram $bot, string $uuid): void {
    app(AdminNodeGeoCheckUi::class)->start($bot, $uuid);
});
$bot->onCallbackQueryData('geoc:status:{uuid}', function (Nutgram $bot, string $uuid): void {
    app(AdminNodeGeoCheckUi::class)->status($bot, $uuid);
});
$bot->onCallbackQueryData('geoc:section:{uuid}:{section}:{page}', function (Nutgram $bot, string $uuid, string $section, string $page): void {
    app(AdminNodeGeoCheckUi::class)->section($bot, $uuid, $section, $page);
});
$bot->onCallbackQueryData('geoc:route:{uuid}:{index}', function (Nutgram $bot, string $uuid, string $index): void {
    app(AdminNodeGeoCheckUi::class)->route($bot, $uuid, $index);
});

$bot->onCallbackQueryData('node1:list:{page}', function (Nutgram $bot, string $page): void {
    app(AdminNodesUi::class)->browse($bot, $page);
});

$bot->onCallbackQueryData('node1:remarks:{uuid}', function (Nutgram $bot, string $uuid): void {
    app(AdminHostOperationsUi::class)->prepareNodeRemarks($bot, $uuid);
});
$bot->onCallbackQueryData('node1:view:{uuid}', function (Nutgram $bot, string $uuid): void {
    app(AdminNodesUi::class)->detail($bot, $uuid);
});

$bot->onCallbackQueryData('node1:tags', function (Nutgram $bot): void {
    app(AdminNodesUi::class)->tags($bot);
});

$bot->onCallbackQueryData('nw1:begin', function (Nutgram $bot): void {
    app(AdminNodeSetupUi::class)->begin($bot);
});
$bot->onCallbackQueryData('nw1:step:back', function (Nutgram $bot): void {
    app(AdminNodeSetupUi::class)->stepBack($bot);
});
$bot->onCallbackQueryData('nw1:default:{field}', function (Nutgram $bot, string $field): void {
    app(AdminNodeSetupUi::class)->defaultValue($bot, $field);
});
$bot->onCallbackQueryData('nw1:auth:{mode}', function (Nutgram $bot, string $mode): void {
    app(AdminNodeSetupUi::class)->chooseAuth($bot, $mode);
});
$bot->onCallbackQueryData('nw1:dns:zones', function (Nutgram $bot): void {
    app(AdminNodeSetupUi::class)->dnsZones($bot);
});
$bot->onCallbackQueryData('nw1:dns:zone:{index}', function (Nutgram $bot, string $index): void {
    app(AdminNodeSetupUi::class)->dnsZone($bot, $index);
});
$bot->onCallbackQueryData('nw1:dns:records:{page}', function (Nutgram $bot, string $page): void {
    app(AdminNodeSetupUi::class)->dnsRecords($bot, $page);
});
$bot->onCallbackQueryData('nw1:dns:record:{index}:{token}', function (Nutgram $bot, string $index, string $token): void {
    app(AdminNodeSetupUi::class)->dnsRecord($bot, $index, $token);
});
$bot->onCallbackQueryData('nw1:dns:new', function (Nutgram $bot): void {
    app(AdminNodeSetupUi::class)->dnsNew($bot);
});
$bot->onCallbackQueryData('nw1:dns:skip', function (Nutgram $bot): void {
    app(AdminNodeSetupUi::class)->dnsSkip($bot);
});
$bot->onCallbackQueryData('nw1:profile:{index}', function (Nutgram $bot, string $index): void {
    app(AdminNodeSetupUi::class)->profile($bot, $index);
});
$bot->onCallbackQueryData('nw1:inbound:{index}', function (Nutgram $bot, string $index): void {
    app(AdminNodeSetupUi::class)->inbound($bot, $index);
});
$bot->onCallbackQueryData('nw1:scan:{token}', function (Nutgram $bot, string $token): void {
    app(AdminNodeSetupUi::class)->scan($bot, $token);
});
$bot->onCallbackQueryData('nw1:trust:{token}', function (Nutgram $bot, string $token): void {
    app(AdminNodeSetupUi::class)->trust($bot, $token);
});
$bot->onCallbackQueryData('nw5:begin:{uuid}', function (Nutgram $bot, string $uuid): void {
    app(AdminNodeSetupUi::class)->beginReplacement($bot, $uuid);
});
$bot->onCallbackQueryData('nw5:install:{uuid}', function (Nutgram $bot, string $uuid): void {
    app(AdminNodeSetupUi::class)->beginInstallReplacement($bot, $uuid);
});
$bot->onCallbackQueryData('nw5:ready:confirm:{token}', function (Nutgram $bot, string $token): void {
    app(AdminNodeSetupUi::class)->confirmReadyReplacement($bot, $token);
})->where('token', '[a-f0-9]{32}');
$bot->onCallbackQueryData('nw5:ready:{uuid}', function (Nutgram $bot, string $uuid): void {
    app(AdminNodeSetupUi::class)->beginReadyReplacement($bot, $uuid);
})->where('uuid', '[0-9a-fA-F]{8}(?:-[0-9a-fA-F]{4}){3}-[0-9a-fA-F]{12}');
$bot->onCallbackQueryData('nw5:resume:{identifier}', function (Nutgram $bot, string $identifier): void {
    app(AdminNodeSetupUi::class)->replacementOverview($bot, $identifier);
});
$bot->onCallbackQueryData('nw5:apply:{token}', function (Nutgram $bot, string $token): void {
    app(AdminNodeSetupUi::class)->applyReplacement($bot, $token);
});
$bot->onCallbackQueryData('nw5:accept:{identifier}', function (Nutgram $bot, string $identifier): void {
    app(AdminNodeSetupUi::class)->acceptReplacement($bot, $identifier);
});
$bot->onCallbackQueryData('nw5:reconcile:{identifier}', function (Nutgram $bot, string $identifier): void {
    app(AdminNodeSetupUi::class)->reconcileReplacement($bot, $identifier);
});

$bot->onCallbackQueryData('nw4:recent', function (Nutgram $bot): void {
    app(AdminNodeSetupUi::class)->resumeRecent($bot);
});
$bot->onCallbackQueryData('nw4:close:{identifier}', function (Nutgram $bot, string $identifier): void {
    app(AdminNodeSetupUi::class)->closeRecent($bot, $identifier);
});

$bot->onCallbackQueryData('nw3:resume:{identifier}', function (Nutgram $bot, string $identifier): void {
    app(AdminNodeSetupUi::class)->completionOverview($bot, $identifier);
});
$bot->onCallbackQueryData('nw3:node:prepare:{identifier}', function (Nutgram $bot, string $identifier): void {
    app(AdminNodeSetupUi::class)->prepareNodeRegistration($bot, $identifier);
});
$bot->onCallbackQueryData('nw3:node:apply:{token}', function (Nutgram $bot, string $token): void {
    app(AdminNodeSetupUi::class)->applyNodeRegistration($bot, $token);
});
$bot->onCallbackQueryData('nw3:dns:prepare:{identifier}', function (Nutgram $bot, string $identifier): void {
    app(AdminNodeSetupUi::class)->prepareDns($bot, $identifier);
});
$bot->onCallbackQueryData('nw3:dns:apply:{token}', function (Nutgram $bot, string $token): void {
    app(AdminNodeSetupUi::class)->applyDns($bot, $token);
});
$bot->onCallbackQueryData('nw3:dns:reconcile:{identifier}', function (Nutgram $bot, string $identifier): void {
    app(AdminNodeSetupUi::class)->reconcileDns($bot, $identifier);
});
$bot->onCallbackQueryData('nw3:host:begin:{identifier}', function (Nutgram $bot, string $identifier): void {
    app(AdminNodeSetupUi::class)->beginHostCreation($bot, $identifier);
});
$bot->onCallbackQueryData('nw3:host:apply:{token}', function (Nutgram $bot, string $token): void {
    app(AdminNodeSetupUi::class)->applyHostCreation($bot, $token);
});

$bot->onCallbackQueryData('nw2:start:{token}', function (Nutgram $bot, string $token): void {
    app(AdminNodeSetupUi::class)->install($bot, $token);
});
$bot->onCallbackQueryData('nw2:status:{identifier}', function (Nutgram $bot, string $identifier): void {
    app(AdminNodeSetupUi::class)->installationStatus($bot, $identifier);
});

$bot->onCallbackQueryData('nw1:cancel', function (Nutgram $bot): void {
    app(AdminNodeSetupUi::class)->cancel($bot);
});

$bot->onCallbackQueryData('node1:begin', function (Nutgram $bot): void {
    app(AdminNodesUi::class)->begin($bot);
});

$bot->onCallbackQueryData('node1:profile:{index}', function (Nutgram $bot, string $index): void {
    app(AdminNodesUi::class)->profile($bot, $index);
});

$bot->onCallbackQueryData('node1:inbound:{index}', function (Nutgram $bot, string $index): void {
    app(AdminNodesUi::class)->toggle($bot, $index);
});

$bot->onCallbackQueryData('node1:preview', function (Nutgram $bot): void {
    app(AdminNodesUi::class)->preview($bot);
});

$bot->onCallbackQueryData('node1:apply:{token}', function (Nutgram $bot, string $token): void {
    app(AdminNodesUi::class)->apply($bot, $token);
});

$bot->onCallbackQueryData('node1:cancel', function (Nutgram $bot): void {
    app(AdminNodesUi::class)->cancel($bot);
});

// NODE-02: trusted single-node mutations; no bulk operations.
$bot->onCallbackQueryData('node2:prepare:{uuid}:{mode}', function (Nutgram $bot, string $uuid, string $mode): void {
    app(AdminNodeOperationsUi::class)->prepare($bot, $uuid, $mode);
});

$bot->onCallbackQueryData('node2:apply:{token}', function (Nutgram $bot, string $token): void {
    app(AdminNodeOperationsUi::class)->apply($bot, $token);
});

$bot->onCallbackQueryData('node2:cancel', function (Nutgram $bot): void {
    app(AdminNodeOperationsUi::class)->cancel($bot);
});

// NODE-03: private Super Admin batch controls.
$bot->onCallbackQueryData('node3:list', function (Nutgram $bot): void {
    app(AdminNodeBatchUi::class)->browse($bot);
});
$bot->onCallbackQueryData('node3:toggle:{index}', function (Nutgram $bot, string $index): void {
    app(AdminNodeBatchUi::class)->toggle($bot, $index);
});
$bot->onCallbackQueryData('node3:choose:{mode}', function (Nutgram $bot, string $mode): void {
    app(AdminNodeBatchUi::class)->choose($bot, $mode);
});
$bot->onCallbackQueryData('node3:move:{index}:{direction}', function (Nutgram $bot, string $index, string $direction): void {
    app(AdminNodeBatchUi::class)->move($bot, $index, $direction);
});
$bot->onCallbackQueryData('node3:profile:{index}', function (Nutgram $bot, string $index): void {
    app(AdminNodeBatchUi::class)->profile($bot, $index);
});
$bot->onCallbackQueryData('node3:inbound:{index}', function (Nutgram $bot, string $index): void {
    app(AdminNodeBatchUi::class)->inbound($bot, $index);
});
$bot->onCallbackQueryData('node3:field:{index}', function (Nutgram $bot, string $index): void {
    app(AdminNodeBatchUi::class)->field($bot, $index);
});
$bot->onCallbackQueryData('node3:preview', function (Nutgram $bot): void {
    app(AdminNodeBatchUi::class)->preview($bot);
});
$bot->onCallbackQueryData('node3:apply:{token}', function (Nutgram $bot, string $token): void {
    app(AdminNodeBatchUi::class)->apply($bot, $token);
});
$bot->onCallbackQueryData('node3:cancel', function (Nutgram $bot): void {
    app(AdminNodeBatchUi::class)->cancel($bot);
});

// FLT-04: private trusted-root filtering center; reads never execute provider probes.
$bot->onCommand('filtering', function (Nutgram $bot): void {
    app(AdminFilteringUi::class)->show($bot);
});
$bot->onCallbackQueryData('flt:home', function (Nutgram $bot): void {
    app(AdminFilteringUi::class)->show($bot);
});
$bot->onCallbackQueryData('flt:home:simple', function (Nutgram $bot): void {
    app(AdminFilteringUi::class)->show($bot);
});
$bot->onCallbackQueryData('flt:nodes:simple:{page}', function (Nutgram $bot, string $page): void {
    app(AdminFilteringUi::class)->nodes($bot, $page);
});
$bot->onCallbackQueryData('flt:nodes:{page}', function (Nutgram $bot, string $page): void {
    app(AdminFilteringUi::class)->nodes($bot, $page);
});
$bot->onCallbackQueryData('flt:access:simple:{page}', function (Nutgram $bot, string $page): void {
    app(AdminFilteringUi::class)->access($bot, $page);
});
$bot->onCallbackQueryData('flt:access:{page}', function (Nutgram $bot, string $page): void {
    app(AdminFilteringUi::class)->access($bot, $page);
});
$bot->onCallbackQueryData('flt:node:simple:{uuid}', function (Nutgram $bot, string $uuid): void {
    app(AdminFilteringUi::class)->node($bot, $uuid);
});
$bot->onCallbackQueryData('flt:node:{uuid}', function (Nutgram $bot, string $uuid): void {
    app(AdminFilteringUi::class)->node($bot, $uuid);
});
$bot->onCallbackQueryData('flt:history:simple:{page}', function (Nutgram $bot, string $page): void {
    app(AdminFilteringUi::class)->history($bot, $page);
});
$bot->onCallbackQueryData('flt:history:{page}', function (Nutgram $bot, string $page): void {
    app(AdminFilteringUi::class)->history($bot, $page);
});
$bot->onCallbackQueryData('flt:incident:simple:{id}', function (Nutgram $bot, string $id): void {
    app(AdminFilteringUi::class)->incident($bot, $id);
});
$bot->onCallbackQueryData('flt:incident:{id}', function (Nutgram $bot, string $id): void {
    app(AdminFilteringUi::class)->incident($bot, $id);
});
$bot->onCallbackQueryData('flt:recheck:{uuid}', function (Nutgram $bot, string $uuid): void {
    app(AdminFilteringUi::class)->recheck($bot, $uuid);
});

// OPS-CMD-01: private Super Admin Denaban snapshot and refresh.
$bot->onCallbackQueryData('denaban:show', function (Nutgram $bot): void {
    app(AdminCommandCenterUi::class)->show($bot);
});
$bot->onCallbackQueryData('denaban:simple', function (Nutgram $bot): void {
    app(AdminCommandCenterUi::class)->show($bot, simple: true);
});

// HEALTH-UI-01: only private trusted Super Admins may read the persisted snapshot.
$bot->onCallbackQueryData('denaban:health', function (Nutgram $bot): void {
    app(AdminHealthUi::class)->show($bot);
});
$bot->onCallbackQueryData('denaban:health:simple', function (Nutgram $bot): void {
    app(AdminHealthUi::class)->show($bot, simple: true);
});
$bot->onCallbackQueryData('denaban:health-log:{page}', function (Nutgram $bot, string $page): void {
    app(AdminHealthUi::class)->history($bot, $page);
});
$bot->onCallbackQueryData('denaban:health-log-simple:{page}', function (Nutgram $bot, string $page): void {
    app(AdminHealthUi::class)->history($bot, $page, simple: true);
});

// OPS-CMD-01A: private, read-only investigation of terminal notification deliveries.
$bot->onCallbackQueryData('denaban:notifications:{page}', function (Nutgram $bot, string $page): void {
    app(AdminNotificationFailuresUi::class)->show($bot, $page);
});

// KPI-UI-01: separate, private trusted-root management comparisons.
$bot->onCallbackQueryData('kpi:period:{period}', function (Nutgram $bot, string $period): void {
    app(AdminManagementKpiUi::class)->show($bot, $period);
});

// STAT-01: read-only, private Super Admin dashboard with bounded provider GETs.
$bot->onCommand('stats', function (Nutgram $bot): void {
    app(AdminDashboardUi::class)->show($bot);
});
$bot->onCallbackQueryData('stats:overview', function (Nutgram $bot): void {
    app(AdminDashboardUi::class)->show($bot);
});
$bot->onCallbackQueryData('stats:refresh', function (Nutgram $bot): void {
    app(AdminDashboardUi::class)->show($bot);
});

// STAT-02: Admin-only, read-only 7/30 day Sales and Telegram summaries.
$bot->onCallbackQueryData('stats:detail:{section}:{days}', function (Nutgram $bot, string $section, string $days): void {
    app(AdminBusinessReportUi::class)->show($bot, $section, $days);
});

// MET-01: root-only, read-only Node and traffic snapshot.
$bot->onCommand('metrics', function (Nutgram $bot): void {
    app(AdminNodeMetricsUi::class)->show($bot);
});
$bot->onCallbackQueryData('metrics:refresh', function (Nutgram $bot): void {
    app(AdminNodeMetricsUi::class)->show($bot);
});
$bot->onCallbackQueryData('metrics:simple', function (Nutgram $bot): void {
    app(AdminNodeMetricsUi::class)->show($bot, true);
});
$bot->onCallbackQueryData('metrics:widget', function (Nutgram $bot): void {
    app(AdminNodeMetricsUi::class)->showWidget($bot);
});

// MET-02: bounded on-demand historical reads, never provider mutations.
$bot->onCommand('traffic', function (Nutgram $bot): void {
    app(AdminTrafficReportUi::class)->summary($bot);
});
$bot->onCallbackQueryData('metrics:range:{days}', function (Nutgram $bot, string $days): void {
    app(AdminTrafficReportUi::class)->summary($bot, $days);
});
$bot->onCallbackQueryData('metrics:node:{days}:{uuid}', function (Nutgram $bot, string $days, string $uuid): void {
    app(AdminTrafficReportUi::class)->node($bot, $days, $uuid);
});
$bot->onCallbackQueryData('metrics:page:{days}:{page}', function (Nutgram $bot, string $days, string $page): void {
    app(AdminTrafficReportUi::class)->summary($bot, $days, $page);
});

$bot->onCommand('servers', function (Nutgram $bot): void {
    app(AdminProviderOverviewUi::class)->show($bot);
});

// ARI-03: one automatic Node-IP then Cloudflare-DNS continuation.
$bot->onCallbackQueryData('ari7:status:{id}:{page}', function (Nutgram $bot, string $id, string $page): void {
    app(AdminArianetIpv4CoordinationUi::class)->show($bot, $id, $page);
})->whereNumber('id')->whereNumber('page');
$bot->onCallbackQueryData('ari7:continue:{id}:{page}:{operationId}', function (Nutgram $bot, string $id, string $page, string $operationId): void {
    app(AdminArianetIpv4CoordinationUi::class)->act($bot, 'continue', $id, $page, $operationId);
})->whereNumber('id')->whereNumber('page')->whereNumber('operationId');
$bot->onCallbackQueryData('ari7:reconcile:{id}:{page}:{operationId}', function (Nutgram $bot, string $id, string $page, string $operationId): void {
    app(AdminArianetIpv4CoordinationUi::class)->act($bot, 'reconcile', $id, $page, $operationId);
})->whereNumber('id')->whereNumber('page')->whereNumber('operationId');

$bot->onCallbackQueryData('ari7:recover:{id}:{page}:{operationId}', function (Nutgram $bot, string $id, string $page, string $operationId): void {
    app(AdminArianetIpv4CoordinationUi::class)->act($bot, 'recover', $id, $page, $operationId);
})->whereNumber('id')->whereNumber('page')->whereNumber('operationId');
$bot->onCallbackQueryData('ari7:recover-confirm:{id}:{page}:{token}', function (Nutgram $bot, string $id, string $page, string $token): void {
    app(AdminArianetIpv4CoordinationUi::class)->confirmRecovery($bot, $id, $page, $token);
})->whereNumber('id')->whereNumber('page');

// Stale keyboards only refresh the current status; they cannot authorize writes.
$bot->onCallbackQueryData('ari7:plan:{id}:{page}:{operationId}:{version}', function (Nutgram $bot, string $id, string $page, string $operationId, string $version): void {
    app(AdminArianetIpv4CoordinationUi::class)->show($bot, $id, $page);
})->whereNumber('id')->whereNumber('page');
$bot->onCallbackQueryData('ari7:continue:{id}:{page}:{operationId}:{version}', function (Nutgram $bot, string $id, string $page, string $operationId, string $version): void {
    app(AdminArianetIpv4CoordinationUi::class)->show($bot, $id, $page);
})->whereNumber('id')->whereNumber('page');
$bot->onCallbackQueryData('ari7:reconcile:{id}:{page}:{operationId}:{version}', function (Nutgram $bot, string $id, string $page, string $operationId, string $version): void {
    app(AdminArianetIpv4CoordinationUi::class)->show($bot, $id, $page);
})->whereNumber('id')->whereNumber('page');
$bot->onCallbackQueryData('ari7:step:{id}:{page}:{index}:{operationId}:{version}', function (Nutgram $bot, string $id, string $page, string $index, string $operationId, string $version): void {
    app(AdminArianetIpv4CoordinationUi::class)->show($bot, $id, $page);
})->whereNumber('id')->whereNumber('page');
$bot->onCallbackQueryData('ari7:verify-manual:{id}:{page}:{operationId}:{version}', function (Nutgram $bot, string $id, string $page, string $operationId, string $version): void {
    app(AdminArianetIpv4CoordinationUi::class)->show($bot, $id, $page);
})->whereNumber('id')->whereNumber('page');
$bot->onCallbackQueryData('ari7:accept:{id}:{page}:{operationId}:{version}', function (Nutgram $bot, string $id, string $page, string $operationId, string $version): void {
    app(AdminArianetIpv4CoordinationUi::class)->show($bot, $id, $page);
})->whereNumber('id')->whereNumber('page');
$bot->onCallbackQueryData('ari7:prepare:{id}:{page}', function (Nutgram $bot, string $id, string $page): void {
    app(AdminArianetIpv4CoordinationUi::class)->show($bot, $id, $page);
})->whereNumber('id')->whereNumber('page');
$bot->onCallbackQueryData('ari7:plan:{id}:{page}', function (Nutgram $bot, string $id, string $page): void {
    app(AdminArianetIpv4CoordinationUi::class)->show($bot, $id, $page);
})->whereNumber('id')->whereNumber('page');
$bot->onCallbackQueryData('ari7:continue:{id}:{page}', function (Nutgram $bot, string $id, string $page): void {
    app(AdminArianetIpv4CoordinationUi::class)->show($bot, $id, $page);
})->whereNumber('id')->whereNumber('page');
$bot->onCallbackQueryData('ari7:step:{id}:{page}:{index}', function (Nutgram $bot, string $id, string $page): void {
    app(AdminArianetIpv4CoordinationUi::class)->show($bot, $id, $page);
})->whereNumber('id')->whereNumber('page');
$bot->onCallbackQueryData('ari7:reconcile:{id}:{page}', function (Nutgram $bot, string $id, string $page): void {
    app(AdminArianetIpv4CoordinationUi::class)->show($bot, $id, $page);
})->whereNumber('id')->whereNumber('page');
$bot->onCallbackQueryData('ari7:accept:{id}:{page}', function (Nutgram $bot, string $id, string $page): void {
    app(AdminArianetIpv4CoordinationUi::class)->show($bot, $id, $page);
})->whereNumber('id')->whereNumber('page');

// ARI-03C: root-only GET impact audit of related Nodes, Hosts and DNS.
$bot->onCallbackQueryData('ari6:impact:{id}:{page}', function (Nutgram $bot, string $id, string $page): void {
    app(AdminArianetIpv4DependenciesUi::class)->show($bot, $id, $page);
});

// ARI-03: private one-use IPv4 confirmation and read-only recovery.
$bot->onCallbackQueryData('ari5:begin:{id}:{page}', function (Nutgram $bot, string $id, string $page): void {
    app(AdminArianetIpv4WriteUi::class)->prepare($bot, $id, $page);
});
$bot->onCallbackQueryData('ari5:apply:{id}:{page}:{token}', function (Nutgram $bot, string $id, string $page, string $token): void {
    app(AdminArianetIpv4WriteUi::class)->apply($bot, $id, $page, $token);
});
$bot->onCallbackQueryData('ari5:cancel:{id}:{page}:{token}', function (Nutgram $bot, string $id, string $page, string $token): void {
    app(AdminArianetIpv4WriteUi::class)->cancel($bot, $id, $page, $token);
});
$bot->onCallbackQueryData('ari5:status:{id}:{page}', function (Nutgram $bot, string $id, string $page): void {
    app(AdminArianetIpv4WriteUi::class)->status($bot, $id, $page);
});
$bot->onCallbackQueryData('ari5:reconcile:{id}:{page}', function (Nutgram $bot, string $id, string $page): void {
    app(AdminArianetIpv4WriteUi::class)->status($bot, $id, $page, true);
});

$bot->onCallbackQueryData('ari5:review:{id}:{page}', function (Nutgram $bot, string $id, string $page): void {
    app(AdminArianetIpv4WriteUi::class)->review($bot, $id, $page);
});
$bot->onCallbackQueryData('ari5:close:{id}:{page}:{token}', function (Nutgram $bot, string $id, string $page, string $token): void {
    app(AdminArianetIpv4WriteUi::class)->closeReview($bot, $id, $page, $token);
});

// ARI-03A: root-only read-only IPv4 change preview (no confirmation or writes).
$bot->onCallbackQueryData('ari4:preview:{id}:{page}', function (Nutgram $bot, string $id, string $page): void {
    app(AdminArianetIpv4PreviewUi::class)->show($bot, $id, $page);
});

// ARI-02B: local Cloud/Node identity mapping with one-use root confirmation.
// No Arianet, Remnawave or Cloudflare writes.
$bot->onCallbackQueryData('ari3:nodes:{id}:{parent}:{page}', function (Nutgram $bot, string $id, string $parent, string $page): void {
    app(AdminArianetCloudLinksUi::class)->candidates($bot, $id, $parent, $page);
});
$bot->onCallbackQueryData('ari3:pick:{id}:{parent}:{index}:{token}', function (Nutgram $bot, string $id, string $parent, string $index, string $token): void {
    app(AdminArianetCloudLinksUi::class)->pick($bot, $id, $parent, $index, $token);
});
$bot->onCallbackQueryData('ari3:unlink:{id}:{parent}', function (Nutgram $bot, string $id, string $parent): void {
    app(AdminArianetCloudLinksUi::class)->unlink($bot, $id, $parent);
});
$bot->onCallbackQueryData('ari3:apply:{token}', function (Nutgram $bot, string $token): void {
    app(AdminArianetCloudLinksUi::class)->apply($bot, $token);
});
$bot->onCallbackQueryData('ari3:cancel:{token}:{id}:{parent}', function (Nutgram $bot, string $token, string $id, string $parent): void {
    app(AdminArianetCloudLinksUi::class)->cancel($bot, $token, $id, $parent);
});

// ARI-02A: private trusted-root Cloud inventory and costs; GET-only.
// ARI-04A: private, GET-only quote. No Cloud POST or Node handoff.
$bot->onCallbackQueryData('ari8:begin', function (Nutgram $bot): void {
    app(AdminArianetPurchaseUi::class)->begin($bot);
});
$bot->onCallbackQueryData('ari8:plans:{dc}:{page}', function (Nutgram $bot, string $dc, string $page): void {
    app(AdminArianetPurchaseUi::class)->plans($bot, $dc, $page);
});
$bot->onCallbackQueryData('ari8:images:{dc}:{plan}', function (Nutgram $bot, string $dc, string $plan): void {
    app(AdminArianetPurchaseUi::class)->images($bot, $dc, $plan);
});
$bot->onCallbackQueryData('ari8:image:{dc}:{plan}:{image}', function (Nutgram $bot, string $dc, string $plan, string $image): void {
    app(AdminArianetPurchaseUi::class)->image($bot, $dc, $plan, $image);
});
$bot->onCallbackQueryData('ari8:keys:{page}', function (Nutgram $bot, string $page): void {
    app(AdminArianetPurchaseUi::class)->keys($bot, $page);
});
$bot->onCallbackQueryData('ari8:key:{id}:{page}', function (Nutgram $bot, string $id, string $page): void {
    app(AdminArianetPurchaseUi::class)->selectKey($bot, $id, $page);
});
$bot->onCallbackQueryData('ari8:purchase:prepare', function (Nutgram $bot): void {
    app(AdminArianetPurchaseUi::class)->preparePurchase($bot);
});
$bot->onCallbackQueryData('ari8:purchase:apply:{id}:{token}', function (Nutgram $bot, string $id, string $token): void {
    app(AdminArianetPurchaseUi::class)->applyPurchase($bot, $id, $token);
});
$bot->onCallbackQueryData('ari8:purchase:cancel:{id}:{token}', function (Nutgram $bot, string $id, string $token): void {
    app(AdminArianetPurchaseUi::class)->cancelPurchase($bot, $id, $token);
});
$bot->onCallbackQueryData('ari8:purchase:status:{id}', function (Nutgram $bot, string $id): void {
    app(AdminArianetPurchaseUi::class)->statusPurchase($bot, $id);
});
$bot->onCallbackQueryData('ari8:purchase:reconcile:{id}', function (Nutgram $bot, string $id): void {
    app(AdminArianetPurchaseUi::class)->reconcilePurchase($bot, $id);
});
$bot->onCallbackQueryData('ari8:purchase:recent', function (Nutgram $bot): void {
    app(AdminArianetPurchaseUi::class)->recentPurchase($bot);
});
$bot->onCallbackQueryData('ari8:ready:{id}:{page}', function (Nutgram $bot, string $id, string $page): void {
    app(AdminArianetPurchaseUi::class)->readinessPurchase($bot, $id, $page);
});
$bot->onCallbackQueryData('ari8:r:{id}:{uuid}', function (Nutgram $bot, string $id, string $uuid): void {
    app(AdminNodeSetupUi::class)->beginPurchasedReplacement($bot, $id, $uuid);
});
$bot->onCallbackQueryData('ari8:review', function (Nutgram $bot): void {
    app(AdminArianetPurchaseUi::class)->review($bot);
});
$bot->onCallbackQueryData('ari8:cancel', function (Nutgram $bot): void {
    app(AdminArianetPurchaseUi::class)->cancel($bot);
});

$bot->onCallbackQueryData('ari9:discard:{id}:{page}', function (Nutgram $bot, string $id, string $page): void {
    app(AdminArianetCloudUi::class)->discardOperation($bot, $id, $page);
});
$bot->onCallbackQueryData('ari9:review:{id}:{page}', function (Nutgram $bot, string $id, string $page): void {
    app(AdminArianetCloudUi::class)->reviewOperation($bot, $id, $page);
});
$bot->onCallbackQueryData('ari9:close:{id}:{page}:{token}', function (Nutgram $bot, string $id, string $page, string $token): void {
    app(AdminArianetCloudUi::class)->reviewOperation($bot, $id, $page, $token);
});
$bot->onCallbackQueryData('ari9:menu:{id}:{page}', function (Nutgram $bot, string $id, string $page): void {
    app(AdminArianetCloudUi::class)->operations($bot, $id, $page);
});
$bot->onCallbackQueryData('ari9:refresh:{id}:{page}', function (Nutgram $bot, string $id, string $page): void {
    app(AdminArianetCloudUi::class)->operations($bot, $id, $page, true);
});
$bot->onCallbackQueryData('ari9:choices:{id}:{page}:{operation}:{choicePage}', function (Nutgram $bot, string $id, string $page, string $operation, string $choicePage): void {
    app(AdminArianetCloudUi::class)->maintenanceChoices($bot, $id, $page, $operation, $choicePage);
});
$bot->onCallbackQueryData('ari9:pick:{token}:{index}', function (Nutgram $bot, string $token, string $index): void {
    app(AdminArianetCloudUi::class)->maintenancePick($bot, $token, $index);
});
$bot->onCallbackQueryData('ari9:p:{id}:{page}:{operation}', function (Nutgram $bot, string $id, string $page, string $operation): void {
    app(AdminArianetCloudUi::class)->prepareOperation($bot, $id, $page, $operation);
});
$bot->onCallbackQueryData('ari9:a:{id}:{page}:{token}', function (Nutgram $bot, string $id, string $page, string $token): void {
    app(AdminArianetCloudUi::class)->finishOperation($bot, $id, $page, $token);
});
$bot->onCallbackQueryData('ari9:c:{id}:{page}:{token}', function (Nutgram $bot, string $id, string $page, string $token): void {
    app(AdminArianetCloudUi::class)->finishOperation($bot, $id, $page, $token, true);
});
$bot->onCallbackQueryData('fip:list:{page}', function (Nutgram $bot, string $page): void {
    app(AdminArianetCloudUi::class)->floatingIps($bot, $page);
});
$bot->onCallbackQueryData('fip:view:{id}:{page}', function (Nutgram $bot, string $id, string $page): void {
    app(AdminArianetCloudUi::class)->floatingIp($bot, $id, $page);
});
$bot->onCallbackQueryData('fip:catalog:{page}', function (Nutgram $bot, string $page): void {
    app(AdminArianetCloudUi::class)->floatingCatalog($bot, $page);
});
$bot->onCallbackQueryData('fip2:buy:{dc}', function (Nutgram $bot, string $dc): void {
    app(AdminArianetFloatingIpUi::class)->purchase($bot, $dc);
});
$bot->onCallbackQueryData('fip2:targets:{id}:{page}', function (Nutgram $bot, string $id, string $page): void {
    app(AdminArianetFloatingIpUi::class)->targets($bot, $id, $page);
});
$bot->onCallbackQueryData('fip2:assign:{id}:{server}', function (Nutgram $bot, string $id, string $server): void {
    app(AdminArianetFloatingIpUi::class)->prepare($bot, $id, 'assign', $server);
});
$bot->onCallbackQueryData('fip2:prepare:{id}:{operation}', function (Nutgram $bot, string $id, string $operation): void {
    app(AdminArianetFloatingIpUi::class)->prepare($bot, $id, $operation);
});
$bot->onCallbackQueryData('fip2:confirm:{id}:{token}', function (Nutgram $bot, string $id, string $token): void {
    app(AdminArianetFloatingIpUi::class)->confirm($bot, $id, $token);
});
$bot->onCallbackQueryData('fip2:cancel:{id}:{token}', function (Nutgram $bot, string $id, string $token): void {
    app(AdminArianetFloatingIpUi::class)->cancel($bot, $id, $token);
});
$bot->onCallbackQueryData('fip2:history:{before}', function (Nutgram $bot, string $before): void {
    app(AdminArianetFloatingIpUi::class)->history($bot, $before);
});
$bot->onCallbackQueryData('fip2:status:{id}', function (Nutgram $bot, string $id): void {
    app(AdminArianetFloatingIpUi::class)->status($bot, $id);
});
$bot->onCallbackQueryData('fip2:check:{id}', function (Nutgram $bot, string $id): void {
    app(AdminArianetFloatingIpUi::class)->status($bot, $id, true);
});
$bot->onCallbackQueryData('fip2:review:{id}', function (Nutgram $bot, string $id): void {
    app(AdminArianetFloatingIpUi::class)->review($bot, $id);
});
$bot->onCallbackQueryData('fip2:close:{id}', function (Nutgram $bot, string $id): void {
    app(AdminArianetFloatingIpUi::class)->review($bot, $id, true);
});
$bot->onCallbackQueryData('fip3:guest:{id}:{operation}', function (Nutgram $bot, string $id, string $operation): void {
    app(AdminArianetFloatingIpUi::class)->guest($bot, $id, $operation);
});
$bot->onCallbackQueryData('f5:begin:{uuid}', function (Nutgram $bot, string $uuid): void {
    app(AdminArianetFloatingIpUi::class)->rotationSelect($bot, $uuid);
});
$bot->onCallbackQueryData('f5:pick:{uuid}:{id}', function (Nutgram $bot, string $uuid, string $id): void {
    app(AdminArianetFloatingIpUi::class)->rotationPreview($bot, $uuid, $id);
});
$bot->onCallbackQueryData('f5:confirm:{id}:{token}', function (Nutgram $bot, string $id, string $token): void {
    app(AdminArianetFloatingIpUi::class)->rotationConfirm($bot, $id, $token);
});
$bot->onCallbackQueryData('f5:cancel:{id}:{token}', function (Nutgram $bot, string $id, string $token): void {
    app(AdminArianetFloatingIpUi::class)->rotationConfirm($bot, $id, $token, true);
});
$bot->onCallbackQueryData('f5:status:{id}', function (Nutgram $bot, string $id): void {
    app(AdminArianetFloatingIpUi::class)->rotationStatus($bot, $id);
});
$bot->onCallbackQueryData('f5:resume:{id}', function (Nutgram $bot, string $id): void {
    app(AdminArianetFloatingIpUi::class)->rotationStatus($bot, $id, 'resume');
});
$bot->onCallbackQueryData('f5:inspect:{id}', function (Nutgram $bot, string $id): void {
    app(AdminArianetFloatingIpUi::class)->rotationStatus($bot, $id, 'inspect');
});
$bot->onCallbackQueryData('f5:accept:{id}', function (Nutgram $bot, string $id): void {
    app(AdminArianetFloatingIpUi::class)->rotationStatus($bot, $id, 'accept');
});
$bot->onCallbackQueryData('f5:close:{id}', function (Nutgram $bot, string $id): void {
    app(AdminArianetFloatingIpUi::class)->rotationStatus($bot, $id, 'close');
});
$bot->onCallbackQueryData('f4:list:{uuid}:{page}', function (Nutgram $bot, string $uuid, string $page): void {
    app(AdminArianetFloatingIpUi::class)->activationCandidates($bot, $uuid, $page);
});
$bot->onCallbackQueryData('f4:pick:{uuid}:{id}', function (Nutgram $bot, string $uuid, string $id): void {
    app(AdminArianetFloatingIpUi::class)->activationPreview($bot, $uuid, $id);
});
$bot->onCallbackQueryData('ari2:list:{page}', function (Nutgram $bot, string $page): void {
    app(AdminArianetCloudUi::class)->browse($bot, $page);
});
$bot->onCallbackQueryData('ari2:view:{id}:{page}', function (Nutgram $bot, string $id, string $page): void {
    app(AdminArianetCloudUi::class)->detail($bot, $id, $page);
});
$bot->onCallbackQueryData('ari2:cost:{id}:{page}', function (Nutgram $bot, string $id, string $page): void {
    app(AdminArianetCloudUi::class)->costs($bot, $id, $page);
});
$bot->onCallbackQueryData('ari2:history:{id}:{listPage}:{page}', function (Nutgram $bot, string $id, string $listPage, string $page): void {
    app(AdminArianetCloudUi::class)->history($bot, $id, $listPage, $page);
});
$bot->onCallbackQueryData('ari2:dc', function (Nutgram $bot): void {
    app(AdminArianetCloudUi::class)->datacenters($bot);
});
$bot->onCallbackQueryData('ari2:plans:{datacenter}:{page}', function (Nutgram $bot, string $datacenter, string $page): void {
    app(AdminArianetCloudUi::class)->plans($bot, $datacenter, $page);
});

$bot->onCallbackQueryData('menu:admin:servers', function (Nutgram $bot): void {
    app(AdminProviderOverviewUi::class)->show($bot);
});
$bot->onCallbackQueryData('servers:simple', function (Nutgram $bot): void {
    app(AdminProviderOverviewUi::class)->show($bot, true);
});

$bot->onCallbackQueryData('servers:refresh', function (Nutgram $bot): void {
    app(AdminProviderOverviewUi::class)->show($bot);
});

$bot->onCommand('fulfillment', function (Nutgram $bot): void {
    app(AdminFulfillmentUi::class)->browse($bot);
});

$bot->onCallbackQueryData('menu:admin:reviews', function (Nutgram $bot): void {
    app(AdminSectionsUi::class)->reviews($bot);
});

$bot->onCallbackQueryData('rbac2:reports', function (Nutgram $bot): void {
    app(AdminScopedReadUi::class)->reports($bot);
});

$bot->onCallbackQueryData('rbac2:finance:{page}', function (Nutgram $bot, string $page): void {
    app(AdminScopedReadUi::class)->finance($bot, $page);
});

$bot->onCallbackQueryData('rbac2:servers', function (Nutgram $bot): void {
    app(AdminScopedReadUi::class)->servers($bot);
});

$bot->onCommand('payments', function (Nutgram $bot): void {
    app(ManualPaymentUi::class)->list($bot);
});

$bot->onCommand('topups', function (Nutgram $bot): void {
    $telegramId = app(PrivateTelegramUser::class)->id($bot);
    $actor = $telegramId === null ? null
        : app(ResolveTelegramActor::class)->handle($telegramId);
    if ($actor?->canManageRoles() === true) {
        app(BillingUi::class)->reviews($bot);
    } else {
        app(AdminFinanceWalletUi::class)->pending($bot);
    }
});

$bot->onCommand('admin', AdminHandler::class);

$bot->onCommand('users', AdminUsersHandler::class);

$bot->onCommand('roles', AdminRolesHandler::class);

$bot->onCommand('products', function (Nutgram $bot): void {
    app(ProductAdminUi::class)->browse($bot);
});

$bot->onCommand('plans', function (Nutgram $bot): void {
    app(PlanAdminUi::class)->browse($bot);
});

$bot->onCommand('plancancel', function (Nutgram $bot): void {
    app(PlanAdminUi::class)->cancel($bot);
});

$bot->onCommand('newrole {name}', function (Nutgram $bot, string $name): void {
    app(RbacUi::class)->createRequest($bot, $name);
});

$bot->onCommand('finduser {query}', function (Nutgram $bot, string $query): void {
    app(UserManagementUi::class)->search($bot, $query);
});

$bot->onCallbackQueryData('menu:admin:fulfillment', function (Nutgram $bot): void {
    app(AdminFulfillmentUi::class)->browse($bot);
});

$bot->onCallbackQueryData('full:list', function (Nutgram $bot): void {
    app(AdminFulfillmentUi::class)->browse($bot);
});

$bot->onCallbackQueryData('full:completed', function (Nutgram $bot): void {
    app(AdminFulfillmentUi::class)->browse($bot, true);
});

$bot->onCallbackQueryData('full:attention:{page}', function (Nutgram $bot, string $page): void {
    app(AdminFulfillmentUi::class)->attention($bot, $page);
});

$bot->onCallbackQueryData('full:view:{id}', function (Nutgram $bot, string $id): void {
    app(AdminFulfillmentUi::class)->detail($bot, $id);
});

$bot->onCallbackQueryData('full:prepare:{id}:{mode}', function (Nutgram $bot, string $id, string $mode): void {
    app(AdminFulfillmentUi::class)->prepare($bot, $id, $mode);
});

$bot->onCallbackQueryData('full:apply:{token}', function (Nutgram $bot, string $token): void {
    app(AdminFulfillmentUi::class)->apply($bot, $token);
});

// Super Admin-only customer follow-up for pending direct orders without claims.
$bot->onCallbackQueryData('receipt:followup:list:{page}', function (Nutgram $bot, string $page): void {
    app(AdminPendingReceiptFollowupUi::class)->browse($bot, $page);
});
$bot->onCallbackQueryData('receipt:followup:user:{user}:{page}', function (Nutgram $bot, string $user, string $page): void {
    app(AdminPendingReceiptFollowupUi::class)->browse($bot, $page, $user);
});
$bot->onCallbackQueryData('receipt:followup:view:{id}', function (Nutgram $bot, string $id): void {
    app(AdminPendingReceiptFollowupUi::class)->detail($bot, $id);
});
$bot->onCallbackQueryData('receipt:followup:prepare:{id}', function (Nutgram $bot, string $id): void {
    app(AdminPendingReceiptFollowupUi::class)->prepare($bot, $id);
});
$bot->onCallbackQueryData('receipt:followup:apply:{token}', function (Nutgram $bot, string $token): void {
    app(AdminPendingReceiptFollowupUi::class)->apply($bot, $token);
});

$bot->onCallbackQueryData('bank:history:{page}', function (Nutgram $bot, string $page): void {
    app(ManualPaymentUi::class)->bankHistory($bot, $page);
});
$bot->onCallbackQueryData('bank:inspect:{claim}', function (Nutgram $bot, string $claim): void {
    app(ManualPaymentUi::class)->inspectBankReceipt($bot, $claim);
});
$bot->onCallbackQueryData('bank:reverse:{token}', function (Nutgram $bot, string $token): void {
    app(ManualPaymentUi::class)->reverseBankReceipt($bot, $token);
});

$bot->onCallbackQueryData('bank:list', function (Nutgram $bot): void {
    app(ManualPaymentUi::class)->list($bot);
});

$bot->onCallbackQueryData('bank:list:{page}', function (Nutgram $bot, string $page): void {
    app(ManualPaymentUi::class)->list($bot, $page);
});

$bot->onCallbackQueryData('bank:show:{claim}', function (Nutgram $bot, string $claim): void {
    app(ManualPaymentUi::class)->show($bot, $claim);
});

$bot->onCallbackQueryData('bank:decide:{claim}:{decision}', function (Nutgram $bot, string $claim, string $decision): void {
    app(ManualPaymentUi::class)->decide($bot, $claim, $decision);
});
$bot->onCallbackQueryData('bank:amount:{amount}', function (Nutgram $bot, string $amount): void {
    app(ManualPaymentUi::class)->selectAmount($bot, $amount);
});
$bot->onCallbackQueryData('bank:reference:generate', function (Nutgram $bot): void {
    app(ManualPaymentUi::class)->generateReference($bot);
});

$bot->onCallbackQueryData('bank:apply:{token}', function (Nutgram $bot, string $token): void {
    app(ManualPaymentUi::class)->apply($bot, $token);
});

// FIN-01: protected wallet reads and top-up photo review, separate from purchase receipts.
// ACC-01: Super Admin-only, private accounting notes; never moves actual money.
$bot->onCallbackQueryData('finance:cash:{period}', function (Nutgram $bot, string $period): void {
    app(AdminAccountingUi::class)->cashReport($bot, $period);
});

$bot->onCallbackQueryData('acc:report:{period}', function (Nutgram $bot, string $period): void {
    app(AdminAccountingUi::class)->report($bot, $period);
});

$bot->onCallbackQueryData('acc:home', function (Nutgram $bot): void {
    app(AdminAccountingUi::class)->home($bot);
});
$bot->onCallbackQueryData('acc:begin:{kind}', function (Nutgram $bot, string $kind): void {
    app(AdminAccountingUi::class)->begin($bot, $kind);
});
$bot->onCallbackQueryData('acc:category:{category}', function (Nutgram $bot, string $category): void {
    app(AdminAccountingUi::class)->category($bot, $category);
});
$bot->onCallbackQueryData('acc:apply:{token}', function (Nutgram $bot, string $token): void {
    app(AdminAccountingUi::class)->apply($bot, $token);
});
$bot->onCallbackQueryData('acc:history:{page}', function (Nutgram $bot, string $page): void {
    app(AdminAccountingUi::class)->history($bot, $page);
});
$bot->onCallbackQueryData('acc:reverse:prepare:{id}', function (Nutgram $bot, string $id): void {
    app(AdminAccountingUi::class)->prepareReverse($bot, $id);
});
$bot->onCallbackQueryData('acc:reverse:apply:{id}:{token}', function (Nutgram $bot, string $id, string $token): void {
    app(AdminAccountingUi::class)->applyReverse($bot, $id, $token);
});
$bot->onCallbackQueryData('acc:cancel', function (Nutgram $bot): void {
    app(AdminAccountingUi::class)->cancel($bot);
});

$bot->onCallbackQueryData('finance:wallets:{page}', function (Nutgram $bot, string $page): void {
    app(AdminFinanceWalletUi::class)->wallets($bot, $page);
});
$bot->onCallbackQueryData('finance:wallet-detail:{id}:{origin}:{page}:{mode}', function (
    Nutgram $bot, string $id, string $origin, string $page, string $mode,
): void {
    app(AdminFinanceWalletUi::class)->detail($bot, $id, $origin, $page, $mode);
});
$bot->onCallbackQueryData('finance:wallet:{id}', function (Nutgram $bot, string $id): void {
    app(AdminFinanceWalletUi::class)->detail($bot, $id);
});

$bot->onCallbackQueryData('finance:credit:begin:{id}', function (Nutgram $bot, string $id): void {
    app(AdminFinanceWalletUi::class)->beginManual($bot, $id);
});
$bot->onCallbackQueryData('finance:credit:apply:{token}', function (Nutgram $bot, string $token): void {
    app(AdminFinanceWalletUi::class)->applyManual($bot, $token);
});
$bot->onCallbackQueryData('finance:reverse:list:{user}:{page}', function (Nutgram $bot, string $user, string $page): void {
    app(AdminWalletReversalUi::class)->history($bot, $user, $page);
});
$bot->onCallbackQueryData('finance:reverse:prepare:{user}:{topup}', function (Nutgram $bot, string $user, string $topup): void {
    app(AdminWalletReversalUi::class)->prepare($bot, $user, $topup);
});
$bot->onCallbackQueryData('finance:reverse:apply:{token}', function (Nutgram $bot, string $token): void {
    app(AdminWalletReversalUi::class)->apply($bot, $token);
});
$bot->onCallbackQueryData('finance:find-wallet', function (Nutgram $bot): void {
    app(AdminFinanceWalletUi::class)->find($bot);
});
$bot->onCallbackQueryData('finance:topups:{page}', function (Nutgram $bot, string $page): void {
    app(AdminFinanceWalletUi::class)->pending($bot, $page);
});
$bot->onCallbackQueryData('finance:topup:photo:{id}', function (Nutgram $bot, string $id): void {
    app(AdminFinanceWalletUi::class)->showPhoto($bot, $id);
});
$bot->onCallbackQueryData('finance:topup:decision:{id}:{decision}', function (Nutgram $bot, string $id, string $decision): void {
    app(AdminFinanceWalletUi::class)->decision($bot, $id, $decision);
});
$bot->onCallbackQueryData('finance:topup:amount:{amount}', function (Nutgram $bot, string $amount): void {
    app(AdminFinanceWalletUi::class)->selectBankAmount($bot, $amount);
});
$bot->onCallbackQueryData('finance:topup:reference:generate', function (Nutgram $bot): void {
    app(AdminFinanceWalletUi::class)->generateReference($bot);
});
$bot->onCallbackQueryData('finance:topup:apply:{token}', function (Nutgram $bot, string $token): void {
    app(AdminFinanceWalletUi::class)->apply($bot, $token);
});

$bot->onCallbackQueryData('menu:billing-reviews', function (Nutgram $bot): void {
    app(BillingUi::class)->reviews($bot);
});

$bot->onCallbackQueryData('billing:review:{id}:{decision}', function (Nutgram $bot, string $id, string $decision): void {
    app(BillingUi::class)->reviewRequest($bot, $id, $decision);
});

$bot->onCallbackQueryData('billing:apply:{token}', function (Nutgram $bot, string $token): void {
    app(BillingUi::class)->applyReview($bot, $token);
});

$bot->onCallbackQueryData('menu:admin', AdminHandler::class);

// Read-only private root system log viewer.
$bot->onCallbackQueryData('syslog:list:{filter}:{page}', function (Nutgram $bot, string $filter, string $page): void {
    app(AdminSystemLogsUi::class)->show($bot, $filter, $page);
});
$bot->onCallbackQueryData('syslog:view:{filter}:{page}:{id}', function (Nutgram $bot, string $filter, string $page, string $id): void {
    app(AdminSystemLogsUi::class)->show($bot, $filter, $page, $id);
});
$bot->onCallbackQueryData('syslog:download', function (Nutgram $bot): void {
    app(AdminSystemLogsUi::class)->download($bot);
});

$bot->onCallbackQueryData('menu:admin:control', function (Nutgram $bot): void {
    app(AdminSectionsUi::class)->control($bot);
});

$bot->onCallbackQueryData('menu:admin:users', AdminUsersHandler::class);

$bot->onCallbackQueryData('menu:admin:roles', AdminRolesHandler::class);

$bot->onCallbackQueryData('menu:admin:sales', function (Nutgram $bot): void {
    app(AdminSectionsUi::class)->sales($bot);
});

$bot->onCallbackQueryData('menu:admin:finance', function (Nutgram $bot): void {
    app(AdminSectionsUi::class)->finance($bot);
});

$bot->onCallbackQueryData('menu:admin:plans', function (Nutgram $bot): void {
    app(PlanAdminUi::class)->browse($bot);
});

$bot->onCallbackQueryData('plan:list:{page}', function (Nutgram $bot, string $page): void {
    app(PlanAdminUi::class)->browse($bot, ctype_digit($page) ? (int) $page : 1);
});

$bot->onCallbackQueryData('plan:examples', function (Nutgram $bot): void {
    app(PlanAdminUi::class)->examples($bot);
});

$bot->onCallbackQueryData('menu:admin:products', function (Nutgram $bot): void {
    app(ProductAdminUi::class)->browse($bot);
});

$bot->onCallbackQueryData('product:list:{page}', function (Nutgram $bot, string $page): void {
    app(ProductAdminUi::class)->browse($bot, ctype_digit($page) ? min(10000, (int) $page) : 1);
});

$bot->onCallbackQueryData('product:view:{id}', function (Nutgram $bot, string $id): void {
    app(ProductAdminUi::class)->detail($bot, $id);
});

$bot->onCallbackQueryData('product:form:{operation}:{id}:{days}', function (Nutgram $bot, string $operation, string $id, string $days): void {
    app(ProductAdminUi::class)->form($bot, $operation, $id, $days);
});

$bot->onCallbackQueryData('product:status:{operation}:{id}:{days}', function (Nutgram $bot, string $operation, string $id, string $days): void {
    app(ProductAdminUi::class)->status($bot, $operation, $id, $days);
});

$bot->onCallbackQueryData('product:apply:{token}', function (Nutgram $bot, string $token): void {
    app(ProductAdminUi::class)->apply($bot, $token);
});

$bot->onCallbackQueryData('product:quick', function (Nutgram $bot): void {
    app(ProductAdminUi::class)->quick($bot);
});

$bot->onCallbackQueryData('product:back', function (Nutgram $bot): void {
    app(ProductAdminUi::class)->back($bot);
});

$bot->onCallbackQueryData('product:cancel', function (Nutgram $bot): void {
    app(ProductAdminUi::class)->cancel($bot);
});

$bot->onCallbackQueryData('plan:products', function (Nutgram $bot): void {
    app(PlanAdminUi::class)->products($bot);
});

$bot->onCallbackQueryData('plan:view:{id}', function (Nutgram $bot, string $id): void {
    app(PlanAdminUi::class)->detail($bot, $id);
});

$bot->onCallbackQueryData('plan:begin:{type}:{id}', function (Nutgram $bot, string $type, string $id): void {
    app(PlanAdminUi::class)->begin($bot, $type, $id);
});

$bot->onCallbackQueryData('plan:save:{token}', function (Nutgram $bot, string $token): void {
    app(PlanAdminUi::class)->save($bot, $token);
});

$bot->onCallbackQueryData('plan:status:{id}:{operation}', function (Nutgram $bot, string $id, string $operation): void {
    app(PlanAdminUi::class)->requestStatus($bot, $id, $operation);
});

$bot->onCallbackQueryData('plan:apply:{type}:{token}', function (Nutgram $bot, string $type, string $token): void {
    app(PlanAdminUi::class)->applyStatus($bot, $type, $token);
});

$bot->onCallbackQueryData('plan:editquick', function (Nutgram $bot): void {
    app(PlanAdminUi::class)->editQuick($bot);
});

$bot->onCallbackQueryData('plan:editfields', function (Nutgram $bot): void {
    app(PlanAdminUi::class)->editFields($bot);
});

$bot->onCallbackQueryData('plan:editfield:{index}', function (Nutgram $bot, string $index): void {
    app(PlanAdminUi::class)->editField($bot, $index);
});

$bot->onCallbackQueryData('plan:editchoice:{value}', function (Nutgram $bot, string $value): void {
    app(PlanAdminUi::class)->editChoice($bot, $value);
});

$bot->onCallbackQueryData('plan:choose:{value}', function (Nutgram $bot, string $value): void {
    app(PlanAdminUi::class)->choose($bot, $value);
});

$bot->onCallbackQueryData('plan:quick', function (Nutgram $bot): void {
    app(PlanAdminUi::class)->quick($bot);
});

$bot->onCallbackQueryData('plan:back', function (Nutgram $bot): void {
    app(PlanAdminUi::class)->previous($bot);
});

$bot->onCallbackQueryData('plan:cancel', function (Nutgram $bot): void {
    app(PlanAdminUi::class)->cancel($bot);
});

// Trusted Super Admin: global exact-ID order lookup, separate from fulfillment operations.
$bot->onCallbackQueryData('admin:order:start', function (Nutgram $bot): void {
    app(AdminOrderLookupUi::class)->start($bot);
});

$bot->onCallbackQueryData('admin:order:view:{id}', function (Nutgram $bot, string $id): void {
    app(AdminOrderLookupUi::class)->detail($bot, $id);
});

$bot->onCallbackQueryData('admin:order:cancel', function (Nutgram $bot): void {
    app(AdminOrderLookupUi::class)->cancel($bot);
});

$bot->onCallbackQueryData('users:page:{page}', function (Nutgram $bot, string $page): void {
    app(UserManagementUi::class)->browse($bot, (int) $page);
});

$bot->onCallbackQueryData('users:findpage:{page}', function (Nutgram $bot, string $page): void {
    app(UserManagementUi::class)->browse($bot, (int) $page, true);
});

$bot->onCallbackQueryData('users:resellers:{page}', function (Nutgram $bot, string $page): void {
    app(UserManagementUi::class)->browse($bot, (int) $page, false, true);
});

// Trusted root-only directory segment and financial ranking callbacks.
$bot->onCallbackQueryData('users:filtered:{mode}:{page}', function (Nutgram $bot, string $mode, string $page): void {
    app(UserManagementUi::class)->filtered($bot, $mode, $page);
});

$bot->onCallbackQueryData('users:sort:{mode}', function (Nutgram $bot, string $mode): void {
    app(UserManagementUi::class)->sortHelp($bot, $mode);
});

$bot->onCallbackQueryData('users:filters:{mode}', function (Nutgram $bot, string $mode): void {
    app(UserManagementUi::class)->filterHelp($bot, $mode);
});

$bot->onCallbackQueryData('users:cancelsearch', function (Nutgram $bot): void {
    app(UserManagementUi::class)->cancelSearch($bot);
});

$bot->onCallbackQueryData('users:search', function (Nutgram $bot): void {
    app(UserManagementUi::class)->searchHelp($bot);
});

$bot->onCallbackQueryData('users:view:{id}:{page}:{mode}', function (Nutgram $bot, string $id, string $page, string $mode): void {
    app(UserManagementUi::class)->details($bot, $id, $page, $mode);
});

$bot->onCallbackQueryData('c360:l:{id}:{userPage}:{mode}:{servicePage}', function (Nutgram $bot, string $id, string $userPage, string $mode, string $servicePage): void {
    app(CustomerSupportProfileUi::class)->services($bot, $id, $userPage, $mode, $servicePage);
});

$bot->onCallbackQueryData('c360:v:{id}:{orderId}:{userPage}:{mode}:{servicePage}', function (Nutgram $bot, string $id, string $orderId, string $userPage, string $mode, string $servicePage): void {
    app(CustomerSupportProfileUi::class)->service($bot, $id, $orderId, $userPage, $mode, $servicePage);
});

// SUP-DIAG-01: one root-only, owner-verified diagnostic surface. No raw provider IDs in callbacks.
$bot->onCallbackQueryData('sd:{kind}:{id}:{orderId}:{userPage}:{mode}:{servicePage}:{days}', function (Nutgram $bot, string $kind, string $id, string $orderId, string $userPage, string $mode, string $servicePage, string $days): void {
    app(CustomerServiceDiagnosticsUi::class)->show($bot, $kind, $id, $orderId, $userPage, $mode, $servicePage, $days);
});

$bot->onCallbackQueryData('users:profile:{id}:{page}:{mode}', function (Nutgram $bot, string $id, string $page, string $mode): void {
    app(CustomerSupportProfileUi::class)->show($bot, $id, $page, $mode);
});

$bot->onCallbackQueryData('users:confirm:{id}:{page}:{mode}', function (Nutgram $bot, string $id, string $page, string $mode): void {
    app(UserManagementUi::class)->confirm($bot, $id, $page, $mode);
});

$bot->onCallbackQueryData('users:apply:{token}', function (Nutgram $bot, string $token): void {
    app(UserManagementUi::class)->apply($bot, $token);
});

$bot->onCallbackQueryData('rbac:page:{page}', function (Nutgram $bot, string $page): void {
    app(RbacUi::class)->browse($bot, (int) $page);
});

$bot->onCallbackQueryData('rbac:role:{id}:{page}', function (Nutgram $bot, string $id, string $page): void {
    app(RbacUi::class)->detail($bot, $id, $page);
});

$bot->onCallbackQueryData('rbac:new', function (Nutgram $bot): void {
    app(RbacUi::class)->createHelp($bot);
});

$bot->onCallbackQueryData('rbac:perm:{role}:{permission}', function (Nutgram $bot, string $role, string $permission): void {
    app(RbacUi::class)->permissionRequest($bot, $role, $permission);
});

$bot->onCallbackQueryData('rbac:user:{id}:{page}', function (Nutgram $bot, string $id, string $page): void {
    app(RbacUi::class)->userRoles($bot, $id, $page);
});

$bot->onCallbackQueryData('rbac:member:{user}:{role}:{page}', function (Nutgram $bot, string $user, string $role, string $page): void {
    app(RbacUi::class)->userRoleRequest($bot, $user, $role, $page);
});

$bot->onCallbackQueryData('rbac:apply:{token}', function (Nutgram $bot, string $token): void {
    app(RbacUi::class)->apply($bot, $token);
});

$bot->onCallbackQueryData('rbac:p:{id}:{page}:{permissionPage}', function (Nutgram $bot, string $id, string $page, string $permissionPage): void {
    app(RbacUi::class)->detail($bot, $id, $page, $permissionPage);
});

// OP-02: trusted Admin-only Plan–Squad selection. No remote writes.
$bot->onCallbackQueryData('plan:squad:list:{id}', function (Nutgram $bot, string $id): void {
    app(PlanSquadUi::class)->browse($bot, $id);
});

$bot->onCallbackQueryData('plan:squad:select:{id}:{choice}', function (Nutgram $bot, string $id, string $choice): void {
    app(PlanSquadUi::class)->select($bot, $id, $choice);
});

$bot->onCallbackQueryData('plan:squad:apply:{token}', function (Nutgram $bot, string $token): void {
    app(PlanSquadUi::class)->apply($bot, $token);
});

// MVP-04: Admin-only status operations for locally linked, fulfilled subscriptions.
$bot->onCallbackQueryData('full:service:view:{id}', function (Nutgram $bot, string $id): void {
    app(AdminSubscriptionStatusUi::class)->view($bot, $id);
});

$bot->onCallbackQueryData('full:service:prepare:{id}:{mode}', function (Nutgram $bot, string $id, string $mode): void {
    app(AdminSubscriptionStatusUi::class)->prepare($bot, $id, $mode);
});

$bot->onCallbackQueryData('full:service:reason:{token}:{reason}', function (Nutgram $bot, string $token, string $reason): void {
    app(AdminSubscriptionStatusUi::class)->reason($bot, $token, $reason);
});

$bot->onCallbackQueryData('full:service:apply:{token}', function (Nutgram $bot, string $token): void {
    app(AdminSubscriptionStatusUi::class)->apply($bot, $token);
});

$bot->onCallbackQueryData('full:service:history:{id}:{page}', function (Nutgram $bot, string $id, string $page): void {
    app(AdminSubscriptionStatusUi::class)->history($bot, $id, $page);
});

$bot->onCallbackQueryData('full:service:check:{id}', function (Nutgram $bot, string $id): void {
    app(AdminSubscriptionStatusUi::class)->check($bot, $id);
});

$bot->onCallbackQueryData('full:service:resend-confirm:{token}', function (Nutgram $bot, string $token): void {
    app(AdminSubscriptionStatusUi::class)->applyResend($bot, $token);
});

$bot->onCallbackQueryData('full:service:resend:{id}', function (Nutgram $bot, string $id): void {
    app(AdminSubscriptionStatusUi::class)->prepareResend($bot, $id);
});

// RW-BACKUP-01: trusted private root-only backup administration.
$bot->onCallbackQueryData('admin:rwbackup:list:{page}', function (Nutgram $bot, string $page): void {
    app(AdminRwBackupUi::class)->listing($bot, $page);
});
$bot->onCallbackQueryData('admin:rwbackup:view:{id}', function (Nutgram $bot, string $id): void {
    app(AdminRwBackupUi::class)->detail($bot, $id);
});
$bot->onCallbackQueryData('admin:rwbackup:prepare', function (Nutgram $bot): void {
    app(AdminRwBackupUi::class)->prepare($bot);
});
$bot->onCallbackQueryData('admin:rwbackup:apply:{token}', function (Nutgram $bot, string $token): void {
    app(AdminRwBackupUi::class)->apply($bot, $token);
});
$bot->onCallbackQueryData('admin:rwbackup:download:{id}', function (Nutgram $bot, string $id): void {
    app(AdminRwBackupUi::class)->download($bot, $id);
});
$bot->onCallbackQueryData('admin:rwbackup:delete:{id}', function (Nutgram $bot, string $id): void {
    app(AdminRwBackupUi::class)->prepareDelete($bot, $id);
});
$bot->onCallbackQueryData('admin:rwbackup:remove:{token}', function (Nutgram $bot, string $token): void {
    app(AdminRwBackupUi::class)->remove($bot, $token);
});
