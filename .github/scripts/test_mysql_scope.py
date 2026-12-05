import unittest

from mysql_scope import CRM_TESTS, NETWORK_TESTS, PRESENTATION_ONLY, classify, read_paths


class MysqlScopeTest(unittest.TestCase):
    def test_documentation_only(self):
        self.assertEqual(classify(["README.md", "AGENTS.md", "docs/004-STANDARDS.md"]), (True, False, False))

    def test_every_audited_presentation_path(self):
        for path in PRESENTATION_ONLY:
            with self.subTest(path=path):
                self.assertEqual(classify([path, "docs/017-TELEGRAM-UX-IDENTITY.md"]), (False, False, False))

    def test_direct_mysql_tests_cannot_skip_own_group(self):
        for path in CRM_TESTS:
            with self.subTest(path=path):
                self.assertEqual(classify([path]), (False, True, False))
        for path in NETWORK_TESTS:
            with self.subTest(path=path):
                self.assertEqual(classify([path]), (False, False, True))

    def test_groups_union_with_presentation_and_docs(self):
        self.assertEqual(classify(["tests/Feature/CRM/CrmDirectoryTest.php",
                                   "tests/Feature/Provisioning/AdminNodesNode01Test.php",
                                   "app/Interfaces/Telegram/Support/MenuRenderer.php",
                                   "docs/example.md"]), (False, True, True))

    def test_unknown_and_sensitive_paths_fail_closed(self):
        for path in ["app/Modules/Billing/Application/NewAction.php",
                     "app/Modules/Identity/Application/ReadCrmDirectory.php",
                     "app/Modules/Provisioning/Application/NetworkIpRegistry.php",
                     "app/Interfaces/Telegram/Support/UnknownUi.php",
                     "app/Jobs/InstallRemnawaveNode.php",
                     "database/migrations/new.php", "config/database.php",
                     "tests/Pest.php", "tests/TestCase.php", "tests/Fixtures/shared.php",
                     "tests/Smoke/payment_wallet_mysql_concurrency.php",
                     "tests/Feature/Telegram/NewTest.php",
                     ".github/workflows/tests.yml", ".github/scripts/mysql_scope.py",
                     "composer.lock", "package.json"]:
            with self.subTest(path=path):
                self.assertEqual(classify([path]), (False, True, True))
                self.assertEqual(classify([path, "docs/example.md"]), (False, True, True))

    def test_previous_navigation_pr_is_network_and_core_only(self):
        # The 25 changed paths from #754 (direct MySQL Node test included).
        paths = [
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
            "app/Interfaces/Telegram/Support/ReplyMenuLabels.php",
            "docs/017-TELEGRAM-UX-IDENTITY.md",
            "tests/Feature/Provisioning/AdminNodesNode01Test.php",
        ]
        self.assertEqual(len(paths), 25)
        self.assertEqual(classify(paths), (False, False, True))

    def test_both_rename_paths_and_unusual_filename(self):
        paths = read_paths(b"app/Modules/Billing/Application/Old.php\0docs/new.md\0")
        self.assertEqual(classify(paths), (False, True, True))
        paths = read_paths(b"docs/note.md\0app/unknown\nREADME.md\0")
        self.assertEqual(classify(paths), (False, True, True))

    def test_empty_or_malformed_input_fails_closed(self):
        for paths in [[], [""], read_paths(b""), read_paths(b"docs/file.md"), read_paths(b"\0")]:
            self.assertEqual(classify(paths), (False, True, True))


if __name__ == "__main__":
    unittest.main()
