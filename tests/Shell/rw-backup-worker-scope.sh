#!/usr/bin/env bash
# Exercise the real worker with isolated paths and a fake Docker/Restic boundary.
set -Eeuo pipefail
TEMP="$(mktemp -d)"
trap 'rm -rf -- "$TEMP"' EXIT
ID=rw-20261206T193711Z-b64d1dc2
mkdir -p "$TEMP/managed/state" "$TEMP/opt/remnawave" "$TEMP/caddy" "$TEMP/bin"
printf 'running\n' > "$TEMP/managed/state/$ID.status"
printf 'test-only\n' > "$TEMP/password"
printf 'fixture\n' > "$TEMP/caddy/cert"
sed -e "s@^BASE=/var/backups/denagate-rw-managed\$@BASE=$TEMP/managed@" \
  -e "s@^PW=/etc/denagate-backup/restic-password\$@PW=$TEMP/password@" \
  -e "s@-d /opt/remnawave@-d $TEMP/opt/remnawave@" \
  -e "s@/var/lib/docker/volumes/caddy_caddy-ssl-data/_data@$TEMP/caddy@" \
  resources/scripts/denagate-rw-backup-worker.sh > "$TEMP/worker"
bash -n "$TEMP/worker"

cat > "$TEMP/bin/docker" <<'STUB'
#!/usr/bin/env bash
set -eu
printf 'fixture %s\n' "$1"
STUB
cat > "$TEMP/bin/restic" <<'STUB'
#!/usr/bin/env bash
set -Eeuo pipefail
[[ "$1" == -r ]]
repo="$2"
shift 2
case "$1" in
  init) touch "$repo/config" ;;
  backup)
    shift
    expected=(
      /opt /etc /root /home /usr/local /boot
      --exclude=/root/.cache
      --exclude=/root/actions-runner/bin
      '--exclude=/root/actions-runner/bin.*'
      --exclude=/root/actions-runner/externals
      '--exclude=/root/actions-runner/externals.*'
      --exclude=/root/actions-runner/_work
      --exclude=/root/actions-runner/_diag
      '--exclude=/root/actions-runner/actions-runner-linux-*.tar.gz'
      '--exclude=/root/remnawave-backup-*'
      --exclude=/root/rw-backups
    )
    for arg in "${expected[@]}"; do
      found=false
      for actual in "$@"; do
        [[ "$actual" != "$arg" ]] || found=true
      done
      [[ "$found" == true ]] || { echo "Missing backup argument: $arg" >&2; exit 1; }
    done
    excludes=0
    extras=false
    for actual in "$@"; do
      case "$actual" in
        --exclude=*) excludes=$((excludes + 1)) ;;
        */extras)
          extras=true
          gzip -t "$actual/postgresql-all.sql.gz"
          tar -tzf "$actual/caddy-ssl-data.tar.gz" >/dev/null
          test -s "$actual/system-inventory.txt"
          ;;
      esac
    done
    [[ "$excludes" -eq 10 && "$extras" == true ]]
    touch "$repo/backup-validated"
    ;;
  check)
    [[ "$2" == --read-data && -f "$repo/backup-validated" ]]
    touch "$repo/check-validated"
    ;;
  *) exit 1 ;;
esac
STUB
chmod +x "$TEMP/bin/docker" "$TEMP/bin/restic"
PATH="$TEMP/bin:$PATH" bash "$TEMP/worker" "$ID" > "$TEMP/output"
archive="$TEMP/managed/$ID.tar"
[[ "$(cat "$TEMP/managed/state/$ID.status")" == ready ]]
sha256sum -c "$archive.sha256"
tar -tf "$archive" | grep -Fx 'repository/check-validated'
grep -Fx "RW backup archive bytes: $(stat -c %s "$archive")" "$TEMP/output"
echo 'RW BACKUP WORKER SCOPE REGRESSIONS PASSED (mocked Restic/Docker)'
