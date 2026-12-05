"""Exercise the actual embedded recovery code with isolated process fixtures.

No real process is signalled and no host firewall configuration is changed.
"""
import pathlib
import subprocess
import sys
import unittest
from unittest.mock import Mock, patch

SOURCE = pathlib.Path(sys.argv.pop(1)).read_text()
CODE = SOURCE.split("<<'NW02_CLOUD_INIT'\n", 1)[1].split("\nNW02_CLOUD_INIT\n", 1)[0]
NS = {"__name__": "nw02_test"}
exec(compile(CODE, "nw02-cloud-init", "exec"), NS)


class RecoveryTest(unittest.TestCase):
    def setUp(self):
        self.table = {
            60: (50, 100, ["whiptail", "--title", "Configuring iptables-persistent",
                          "--yesno", "Save current IPv4 rules?"]),
            50: (40, 90, ["/usr/bin/perl", "/usr/share/debconf/frontend",
                          "/var/lib/dpkg/info/iptables-persistent.postinst", "configure"]),
            40: (30, 80, ["/usr/bin/dpkg", "--status-fd", "43", "--configure", "--pending"]),
            30: (20, 70, ["apt-get", "install", "-y", "iptables-persistent"]),
            20: (10, 60, ["/bin/sh", "/var/lib/cloud/instance/scripts/runcmd"]),
            10: (1, 50, ["/usr/bin/python3", "/usr/bin/cloud-init", "modules", "--mode=final"]),
        }
        self.paths = Mock()
        self.paths.return_value.iterdir.side_effect = lambda: [
            pathlib.PurePath("/proc") / str(pid) for pid in self.table
        ]
        self.paths.return_value.read_text.return_value = "1000 0"
        self.saved = Mock(return_value=False)
        self.send = Mock()
        self.open = Mock(return_value=123)
        self.close = Mock()
        for p in (
            patch.dict(NS, {"process": self.table.get, "Path": self.paths}),
            patch.object(NS["os"], "readlink", return_value="/usr/bin/whiptail"),
            patch.object(NS["os"].path, "lexists", self.saved),
            patch.object(NS["os"], "sysconf", return_value=100),
            patch.object(NS["os"], "pidfd_open", self.open, create=True),
            patch.object(NS["os"], "close", self.close),
            patch.object(NS["signal"], "pidfd_send_signal", self.send, create=True),
        ):
            p.start()
            self.addCleanup(p.stop)

    def test_exact_v4_and_v6_once_each(self):
        seen = set()
        NS["recover"](seen)
        NS["recover"](seen)
        self.assertEqual(self.send.call_count, 1)
        self.table[60] = (50, 200, ["whiptail", "--title", "Configuring iptables-persistent",
                                   "--yesno", "Save current IPv6 rules?"])
        NS["recover"](seen)
        NS["recover"](seen)
        self.assertEqual(self.send.call_count, 2)
        self.assertEqual(seen, {"4", "6"})
        self.send.assert_called_with(123, NS["signal"].SIGTERM)
        self.assertEqual(self.close.call_count, 2)

    def test_unrelated_package_or_apt_command_not_touched(self):
        self.table[30] = (20, 70, ["apt-get", "upgrade", "-y"])
        NS["recover"](set())
        self.send.assert_not_called()

    def test_manual_install_not_touched(self):
        self.table[20] = (10, 60, ["/bin/bash"])
        NS["recover"](set())
        self.send.assert_not_called()

    def test_wrong_question_not_touched(self):
        self.table[60][2][-1] = "Replace existing firewall configuration?"
        NS["recover"](set())
        self.send.assert_not_called()

    def test_existing_saved_rules_not_touched(self):
        self.saved.return_value = True
        NS["recover"](set())
        self.send.assert_not_called()

    def test_young_prompt_not_touched(self):
        self.paths.return_value.read_text.return_value = "10 0"
        NS["recover"](set())
        self.send.assert_not_called()

    def test_ambiguous_prompt_not_touched(self):
        self.table[61] = self.table[60]
        NS["recover"](set())
        self.send.assert_not_called()

    def test_changed_process_not_signalled(self):
        def replace_process(pid):
            self.table[pid] = (50, 999, self.table[pid][2])
            return 123
        self.open.side_effect = replace_process
        NS["recover"](set())
        self.send.assert_not_called()
        self.close.assert_called_once_with(123)

    def test_unsupported_pidfd_not_signalled(self):
        with patch.object(NS["os"], "pidfd_open", side_effect=OSError):
            NS["recover"](set())
        self.send.assert_not_called()

    def test_waiter_success_and_warning_propagate(self):
        for result in (0, 1, 2):
            waiter = Mock()
            waiter.wait.return_value = result
            with patch.object(NS["subprocess"], "Popen", return_value=waiter) as launch:
                self.assertEqual(NS["main"](), result)
                launch.assert_called_once_with(["cloud-init", "status", "--wait"])
            self.send.assert_not_called()

    def test_waiter_resumes_after_two_dialogs(self):
        waiter = Mock()
        calls = 0

        def wait(timeout):
            nonlocal calls
            calls += 1
            if calls == 1:
                raise subprocess.TimeoutExpired("cloud-init", timeout)
            if calls == 2:
                self.table[60][2][-1] = "Save current IPv6 rules?"
                raise subprocess.TimeoutExpired("cloud-init", timeout)
            return 2

        waiter.wait.side_effect = wait
        with patch.object(NS["subprocess"], "Popen", return_value=waiter):
            self.assertEqual(NS["main"](), 2)
        self.assertEqual(self.send.call_count, 2)


if __name__ == "__main__":
    unittest.main()
