"""Conservative MySQL/Redis CI scope for the exact PR merge-result diff."""
import os
import sys
from pathlib import Path


# Only audited presentation/dispatch files and independent non-smoke test files.
# Never put application actions, shared fixtures, or unknown paths here.
PRESENTATION_ONLY = {
    "app/Interfaces/Telegram/Support/SalesSupportUi.php",
    "app/Interfaces/Telegram/Support/TelegramUi.php",
    "app/Interfaces/Telegram/Support/SalesNativeMenu.php",
    "app/Interfaces/Telegram/Support/ReplyMenuLabels.php",
    "app/Interfaces/Telegram/routes/admin.php",
    "app/Interfaces/Telegram/routes/sales.php",
    "app/Interfaces/Telegram/routes/shared.php",
    "app/Interfaces/Telegram/routes/legacy_sales.php",
    "resources/css/app.css",
    "resources/css/crm.css",
    "tests/Feature/Telegram/TelegramRouterIsolationTest.php",
    "app/Interfaces/Telegram/Handlers/ReplyMenuHandler.php",
    "app/Interfaces/Telegram/Support/MenuRenderer.php",
    "app/Interfaces/Telegram/Support/ReplyMenuRenderer.php",
    "app/Interfaces/Telegram/Support/AdminProviderOverviewUi.php",
    "app/Interfaces/Telegram/Support/AdminCommandCenterUi.php",
    "app/Interfaces/Telegram/Support/AdminHealthUi.php",
    "app/Interfaces/Telegram/Support/AdminNodeMetricsUi.php",
    "app/Interfaces/Telegram/Support/AdminDashboardUi.php",
    "app/Interfaces/Telegram/Support/AdminBusinessReportUi.php",
    "tests/Feature/Provisioning/AdminNodeGeoCheckTest.php",
    "tests/Feature/Provisioning/AdminNodeMetricsMet01Test.php",
    "tests/Feature/Provisioning/AdminProviderReadinessOfflineTest.php",
    "tests/Feature/Telegram/TelegramAdminArianetCloudAri02aTest.php",
    "tests/Feature/Telegram/TelegramAdminBusinessStat02Test.php",
    "tests/Feature/Telegram/TelegramAdminControlPanelPhase2Test.php",
    "tests/Feature/Telegram/TelegramAdminDashboardStat01Test.php",
    "tests/Feature/Telegram/TelegramAdminFilteringUiTest.php",
    "tests/Feature/Telegram/TelegramAdminManagementKpiUiTest.php",
    "tests/Feature/Telegram/TelegramDedicatedAdminUxTest.php",
    "tests/Feature/Telegram/TelegramDenabanHealthUiTest.php",
    "tests/Feature/Telegram/TelegramDenabanOpsCmd01Test.php",
    "tests/Feature/Telegram/TelegramHybridMenuTest.php",
}

# These files are directly executed on MySQL; they cannot skip their own group.
CRM_TESTS = {
    "tests/Feature/CRM/CrmDirectoryTest.php",
    "tests/Feature/CRM/CrmPerformanceTest.php",
}

NETWORK_TESTS = {
    "tests/Feature/Provisioning/ArianetIpv4CoordinationAri03c2Test.php",
    "tests/Feature/Provisioning/ArianetFloatingIpOperationsTest.php",
    "tests/Feature/Provisioning/NetworkIpRegistryTest.php",
    "tests/Feature/Provisioning/ReadNetworkIpRegistryTest.php",
    "tests/Feature/Provisioning/AdminNodesNode01Test.php",
    "tests/Feature/Provisioning/AdminNodeReplacementNw05Test.php",
}


def documentation(path):
    return path in {"README.md", "AGENTS.md"} or path.startswith("docs/")


def classify(paths):
    """Return docs_only, mysql_crm, mysql_network. Unknown means both groups."""
    if not paths or any(not path for path in paths):
        return False, True, True
    docs_only = all(documentation(path) for path in paths)
    crm = network = False
    for path in paths:
        if documentation(path) or path in PRESENTATION_ONLY:
            continue
        if path in CRM_TESTS:
            crm = True
        elif path in NETWORK_TESTS:
            network = True
        else:
            print(f"Requires full MySQL/Redis smoke: {path!r}")
            return False, True, True
    return docs_only, crm, network


def read_paths(data):
    # git diff --name-only --no-renames -z emits both rename sides as D/A.
    # Empty/malformed input must not skip the full suite.
    if not data or not data.endswith(b"\0"):
        return []
    return [os.fsdecode(path) for path in data[:-1].split(b"\0")]


def main():
    docs_only, crm, network = classify(read_paths(Path(sys.argv[1]).read_bytes()))
    outputs = {
        "docs_only": docs_only,
        "mysql": crm or network,
        "mysql_crm": crm,
        "mysql_network": network,
    }
    with open(os.environ["GITHUB_OUTPUT"], "a", encoding="utf-8") as output:
        for key, value in outputs.items():
            line = f"{key}={str(value).lower()}"
            print(line)
            print(line, file=output)


if __name__ == "__main__":
    main()
