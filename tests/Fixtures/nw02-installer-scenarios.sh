#!/bin/sh
# Run only against isolated fixture paths and fake system commands.
set -eu
source_script=$1
scenario=$2
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
mkdir -p "$work/bin" "$work/install" "$work/node" "$work/keyrings" "$work/sources"
printf 'ID=ubuntu\nVERSION_CODENAME=noble\n' > "$work/os-release"
if [ "$scenario" = debian ]; then
    printf 'ID=debian\nVERSION_CODENAME=bookworm\n' > "$work/os-release"
fi
: > "$work/trace"
printf '0\n' > "$work/clock"
for cmd in cat grep chmod install cp; do
    ln -s "$(command -v "$cmd")" "$work/bin/$cmd"
done
cat > "$work/bin/id" <<'STUB'
#!/bin/sh
printf '0\n'
STUB
cat > "$work/bin/date" <<'STUB'
#!/bin/sh
cat "$WORK/clock"
STUB
cat > "$work/bin/sleep" <<'STUB'
#!/bin/sh
printf '%s\n' "$(($(cat "$WORK/clock") + $1))" > "$WORK/clock"
STUB
cat > "$work/bin/dpkg" <<'STUB'
#!/bin/sh
case "$1" in
    --audit)
        printf 'audit\n' >> "$WORK/trace"
        case "$SCENARIO" in
            incomplete) printf 'Package half configured\n' ;;
            audit-busy)
                if [ "$(cat "$WORK/clock")" = 0 ]; then
                    printf 'Another process has locked the database for writing\n' >&2
                fi ;;
        esac ;;
    --print-architecture) printf 'amd64\n' ;;
    *) exit 99 ;;
esac
STUB
cat > "$work/bin/apt-get" <<'STUB'
#!/bin/sh
set -eu
[ "$DEBIAN_FRONTEND" = noninteractive ]
[ "$1" = -o ] && [ "$2" = DPkg::Lock::Timeout=120 ]
shift 2
printf 'apt %s\n' "$*" >> "$WORK/trace"
case "$1" in
    update)
        if [ "$SCENARIO" = lists-permanent ] || { [ "$SCENARIO" = lists-transient ] && [ "$(cat "$WORK/clock")" = 0 ]; }; then
            printf 'E: Unable to lock directory /var/lib/apt/lists/\n' >&2
            exit 100
        fi
        if [ "$SCENARIO" = update-failed ]; then
            printf 'E: Repository unavailable\n' >&2
            exit 100
        fi ;;
    install)
        if [ "$SCENARIO" = install-lock ]; then
            printf 'E: Unable to acquire the dpkg frontend lock\n' >&2
            exit 100
        fi
        case "$*" in
            *docker-ce*) cp "$WORK/docker-stub" "$WORK/bin/docker" ;;
        esac ;;
    *) exit 99 ;;
esac
STUB
cat > "$work/bin/curl" <<'STUB'
#!/bin/sh
set -eu
while [ "$#" -gt 0 ]; do
    if [ "$1" = -o ]; then
        shift
        printf 'fake gpg\n' > "$1"
        exit 0
    fi
    shift
done
exit 99
STUB
cat > "$work/bin/systemctl" <<'STUB'
#!/bin/sh
printf 'systemctl %s\n' "$*" >> "$WORK/trace"
STUB
cat > "$work/docker-stub" <<'STUB'
#!/bin/sh
printf 'docker %s\n' "$*" >> "$WORK/trace"
if [ "$1" = inspect ]; then
    printf 'true\n'
fi
STUB
case "$scenario" in
    cloud-*|preinstalled)
        cat > "$work/bin/cloud-init" <<'STUB'
#!/bin/sh
exit 99
STUB
        cat > "$work/bin/timeout" <<'STUB'
#!/bin/sh
[ "$*" = '-k 5s 180s cloud-init status --wait' ] || exit 99
printf 'cloud-init wait\n' >> "$WORK/trace"
case "$SCENARIO" in
    cloud-degraded) exit 2 ;;
    cloud-timeout|preinstalled) exit 124 ;;
    cloud-failed) exit 1 ;;
    *) exit 0 ;;
esac
STUB
        ;;
esac
# Never chmod symlinks to host executables (GNU chmod follows them).
for stub in "$work/bin/"*; do
    if [ ! -L "$stub" ]; then
        chmod +x "$stub"
    fi
done
chmod +x "$work/docker-stub"
if [ "$scenario" = preinstalled ]; then
    cp "$work/docker-stub" "$work/bin/docker"
fi
# Redirect every fixed host path before execution. No real apt, systemd,
# Docker, cloud-init, network or /etc mutations are possible through the stubs.
sed -e "s|/opt/parsa-node-install|$work/install|g" \
    -e "s|/opt/remnanode|$work/node|g" \
    -e "s|/etc/os-release|$work/os-release|g" \
    -e "s|/etc/apt/keyrings|$work/keyrings|g" \
    -e "s|/etc/apt/sources.list.d|$work/sources|g" \
    -e "s|/var/run/docker.sock|$work/docker.sock|g" \
    "$source_script" > "$work/installer.sh"
result=0
WORK="$work" SCENARIO="$scenario" PATH="$work/bin" /bin/sh "$work/installer.sh" > "$work/output" 2>&1 || result=$?
case "$scenario" in
    cloud-timeout) expected=cloud_init_timeout ;;
    cloud-failed) expected=cloud_init_failed ;;
    incomplete) expected=dpkg_incomplete ;;
    lists-permanent|install-lock) expected=apt_lock_timeout ;;
    update-failed) expected=apt_update_failed ;;
    *) expected=running ;;
esac
if [ "$expected" = running ]; then
    [ "$result" = 0 ]
    [ "$(cat "$work/install/status")" = running ]
    [ ! -e "$work/install/failure-reason" ]
    grep -q '^docker compose up -d --no-recreate$' "$work/trace"
else
    [ "$result" != 0 ]
    [ "$(cat "$work/install/status")" = failed ]
    [ "$(cat "$work/install/failure-reason")" = "$expected" ]
    ! grep -q '^docker ' "$work/trace"
fi
case "$scenario" in
    cloud-timeout|cloud-failed|incomplete) ! grep -q '^apt ' "$work/trace" ;;
    preinstalled) ! grep -Eq '^(apt |audit|cloud-init )' "$work/trace" ;;
    install-lock) [ "$(grep -c '^apt install ' "$work/trace")" = 1 ] ;;
    lists-permanent) [ "$(cat "$work/clock")" = 120 ] && ! grep -q '^apt install ' "$work/trace" ;;
    lists-transient|audit-busy) [ "$(cat "$work/clock")" = 2 ] ;;
    *) [ "$(cat "$work/clock")" = 0 ] ;;
esac
printf '%s: %s\n' "$scenario" "$expected"
