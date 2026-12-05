#!/bin/sh
# ParsaGate NW-02: fixed, unattended Remnawave Node install on an already-approved VPS.
# Invoked by systemd; does not register a Node or mutate existing workloads.
set -eu
umask 077
STATUS=/opt/parsa-node-install/status
REASON=/opt/parsa-node-install/failure-reason
reason=install_failed
printf 'installing\n' > "$STATUS"
trap 'printf "%s\n" "$reason" > "$REASON" || :; printf "failed\n" > "$STATUS"' EXIT

# APT owns its locks; never remove them or interrupt another package transaction.
apt_step() {
    deadline=$(($(date +%s) + 120))
    while :; do
        if output=$(apt-get -o DPkg::Lock::Timeout=120 "$@" 2>&1); then
            printf '%s\n' "$output"
            return 0
        fi
        printf '%s\n' "$output" >&2
        if printf '%s\n' "$output" | grep -qi 'dpkg was interrupted'; then
            reason=dpkg_incomplete
            return 1
        fi
        if ! printf '%s\n' "$output" | grep -Ei 'Could not get lock|Unable to (acquire|lock).*lock|Unable to lock directory' >/dev/null; then
            return 1
        fi
        # APT's native timeout handles install locks. Only retry a read-only
        # index update blocked by the lists lock, never an install transaction.
        if [ "$1" != update ] || [ "$(date +%s)" -ge "$deadline" ]; then
            reason=apt_lock_timeout
            return 1
        fi
        sleep 2
    done
}

audit_packages() {
    deadline=$(($(date +%s) + 120))
    while :; do
        reason=dpkg_incomplete
        if ! output=$(dpkg --audit 2>&1); then
            printf '%s\n' "$output" >&2
            return 1
        fi
        [ -n "$output" ] || return 0
        printf '%s\n' "$output" >&2
        if ! printf '%s\n' "$output" | grep -q 'Another process has locked the database'; then
            return 1
        fi
        if [ "$(date +%s)" -ge "$deadline" ]; then
            reason=apt_lock_timeout
            return 1
        fi
        sleep 2
    done
}

# Recover only the two known unattended firewall-save dialogs from the
# provider's first-boot runcmd. Never signal apt, dpkg or cloud-init itself.
wait_cloud_init() {
    if ! command -v python3 >/dev/null 2>&1; then
        timeout -k 5s 180s cloud-init status --wait
        return $?
    fi
    timeout -k 5s 180s python3 - <<'NW02_CLOUD_INIT'
import os
import re
import signal
import subprocess
from pathlib import Path


def process(pid):
    try:
        p = Path("/proc") / str(pid)
        stat = (p / "stat").read_text().rsplit(")", 1)[1].split()
        args = (p / "cmdline").read_bytes().rstrip(b"\0").decode().split("\0")
        if p.stat().st_uid != 0:
            return None
        return int(stat[1]), int(stat[19]), args
    except (OSError, ValueError, IndexError, UnicodeError):
        return None


def matches(pid):
    chain = []
    for _ in range(6):
        info = process(pid)
        if not info:
            return None
        chain.append((pid, info))
        pid = info[0]
    dialog, frontend, dpkg, apt, script, cloud = [i[1][2] for i in chain]
    try:
        if os.readlink("/proc/%d/exe" % chain[0][0]) not in (
            "/usr/bin/whiptail", "/bin/whiptail"
        ):
            return None
        if "--yesno" not in dialog or dialog[dialog.index("--title") + 1] != "Configuring iptables-persistent":
            return None
        questions = re.findall(r"Save current IPv([46]) rules\?", " ".join(dialog))
        if len(questions) != 1:
            return None
        if frontend[-3:] != ["/usr/share/debconf/frontend",
                             "/var/lib/dpkg/info/iptables-persistent.postinst", "configure"]:
            return None
        if os.path.basename(dpkg[0]) != "dpkg" or dpkg[-2:] != ["--configure", "--pending"]:
            return None
        if os.path.basename(apt[0]) != "apt-get" or apt[1:] != ["install", "-y", "iptables-persistent"]:
            return None
        if script[-1] != "/var/lib/cloud/instance/scripts/runcmd":
            return None
        if cloud[-3:] != ["/usr/bin/cloud-init", "modules", "--mode=final"]:
            return None
        # A fresh host only: never risk replacing existing saved rules.
        if any(os.path.lexists("/etc/iptables/rules.v" + v) for v in ("4", "6")):
            return None
        age = float(Path("/proc/uptime").read_text().split()[0]) - chain[0][1][1] / os.sysconf("SC_CLK_TCK")
        if age < 15:
            return None
        return questions[0], chain
    except (OSError, ValueError, IndexError):
        return None


def recover(seen):
    if not hasattr(os, "pidfd_open") or not hasattr(signal, "pidfd_send_signal"):
        return
    candidates = []
    for entry in Path("/proc").iterdir():
        if not entry.name.isdecimal():
            continue
        pid = int(entry.name)
        info = process(pid)
        if not info or os.path.basename(info[2][0]) != "whiptail":
            continue
        match = matches(pid)
        if match:
            candidates.append((pid, match))
    if len(candidates) != 1:
        return
    pid, match = candidates[0]
    family = match[0]
    if family in seen:
        return
    try:
        fd = os.pidfd_open(pid)
    except OSError:
        return
    try:
        # Revalidate ancestry and start times after opening the stable PID handle.
        if matches(pid) != match:
            return
        signal.pidfd_send_signal(fd, signal.SIGTERM)
        seen.add(family)
        print("NW02: released verified first-boot IPv%s save dialog" % family, flush=True)
    except OSError:
        return
    finally:
        os.close(fd)


def main():
    waiter = subprocess.Popen(["cloud-init", "status", "--wait"])
    seen = set()
    while True:
        try:
            return waiter.wait(timeout=2)
        except subprocess.TimeoutExpired:
            if len(seen) < 2:
                try:
                    recover(seen)
                except OSError:
                    # If inspection is unavailable, retain the bounded wait.
                    pass


if __name__ == "__main__":
    raise SystemExit(main())
NW02_CLOUD_INIT
}

if [ "$(id -u)" -ne 0 ]; then exit 10; fi
. /etc/os-release
case "$ID" in ubuntu|debian) ;; *) exit 11 ;; esac
if [ -e /var/run/docker.sock ] && ! command -v docker >/dev/null 2>&1; then exit 12; fi
if ! command -v docker >/dev/null 2>&1; then
    export DEBIAN_FRONTEND=noninteractive LC_ALL=C
    if command -v cloud-init >/dev/null 2>&1; then
        reason=cloud_init_failed
        if wait_cloud_init; then
            :
        else
            case "$?" in
                2) ;; # Completed with recoverable warnings; verify packages below.
                124|137) reason=cloud_init_timeout; exit 1 ;;
                *) exit 1 ;;
            esac
        fi
    fi
    audit_packages
    reason=apt_update_failed
    apt_step update -qq
    reason=docker_install_failed
    apt_step install -y ca-certificates curl
    audit_packages
    reason=docker_install_failed
    install -d -m 0755 /etc/apt/keyrings
    curl --fail --silent --show-error --location --connect-timeout 10 --max-time 60 "https://download.docker.com/linux/$ID/gpg" -o /etc/apt/keyrings/docker.asc
    chmod 0644 /etc/apt/keyrings/docker.asc
    arch="$(dpkg --print-architecture)"
    . /etc/os-release
    printf 'Types: deb\nURIs: https://download.docker.com/linux/%s\nSuites: %s\nComponents: stable\nArchitectures: %s\nSigned-By: /etc/apt/keyrings/docker.asc\n' "$ID" "$VERSION_CODENAME" "$arch" > /etc/apt/sources.list.d/parsa-docker.sources
    reason=apt_update_failed
    apt_step update -qq
    reason=docker_install_failed
    apt_step install -y docker-ce docker-ce-cli containerd.io docker-compose-plugin
fi
reason=docker_install_failed
systemctl enable --now docker
docker compose version >/dev/null
reason=node_start_failed
printf 'starting\n' > "$STATUS"
cd /opt/remnanode
docker compose config -q
docker compose up -d --no-recreate
[ "$(docker inspect --format '{{.State.Running}}' remnanode)" = true ]
printf 'running\n' > "$STATUS"
trap - EXIT
