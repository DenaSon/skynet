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

if [ "$(id -u)" -ne 0 ]; then exit 10; fi
. /etc/os-release
case "$ID" in ubuntu|debian) ;; *) exit 11 ;; esac
if [ -e /var/run/docker.sock ] && ! command -v docker >/dev/null 2>&1; then exit 12; fi
if ! command -v docker >/dev/null 2>&1; then
    export DEBIAN_FRONTEND=noninteractive LC_ALL=C
    if command -v cloud-init >/dev/null 2>&1; then
        reason=cloud_init_failed
        if timeout -k 5s 180s cloud-init status --wait; then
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
