#!/bin/sh
# Fixed, root-only guest IPv4 setup. Never replace the primary address or route.
set -eu
umask 077
mode=$1
id=$2
primary=$3
floating=$4
[ "$(id -u)" -eq 0 ]
case "$mode" in inspect|configure|remove) ;; *) exit 10 ;; esac
case "$id" in ''|*[!0-9]*) exit 10 ;; esac
for address in "$primary" "$floating"; do
    case "$address" in ''|*[!0-9.]*) exit 10 ;; esac
done
[ "$primary" != "$floating" ]
[ "$(uname -s)" = Linux ]
. /etc/os-release
case "$ID" in ubuntu|debian) ;; *) exit 11 ;; esac
os=$ID
[ -x /usr/sbin/ip ]
command -v systemctl >/dev/null
[ -d /run/systemd/system ]

# Exactly one interface currently owns the verified primary IPv4.
primary_state() {
    addresses=$(/usr/sbin/ip -o -4 address show) || exit 12
    printf '%s\n' "$addresses" | awk -v target="$primary" '
        { split($4, a, "/"); if (a[1] == target) print $2 "|" $4 }
    '
}
primary_before=$(primary_state)
iface=$(printf '%s\n' "$primary_before" | cut -d '|' -f 1)
case "$iface" in ''|[!a-zA-Z0-9]*|*[!a-zA-Z0-9_.-]*|lo) exit 12 ;; esac
[ "${#iface}" -le 15 ]
[ "$(printf '%s\n' "$primary_before" | wc -l)" -eq 1 ]
default_before=$(/usr/sbin/ip -4 route show default)
[ -n "$default_before" ]
printf '%s\n' "$default_before" | awk -v iface="$iface" '
    { for (i=1;i<NF;i++) if ($i=="dev" && $(i+1)==iface) found=1 }
    END { exit !found }
'

unit_name=denagate-floating-$id.service
unit=/etc/systemd/system/$unit_name
# A separate oneshot unit preserves the existing distro/cloud-init network files.
# No ExecStop: only the explicit owned-address removal path can delete it.
unit_content() {
    cat <<EOF
[Unit]
Description=DenaGate Floating IPv4 $id
Wants=network-online.target
After=network-online.target

[Service]
Type=oneshot
RemainAfterExit=yes
TimeoutStartSec=15s
ExecStartPre=/bin/sh -ec "/usr/sbin/ip -o -4 address show dev $iface | /usr/bin/grep -Fq ' $primary/'"
ExecStart=/usr/sbin/ip -4 address add $floating/32 dev $iface noprefixroute

[Install]
WantedBy=multi-user.target
EOF
}
floating_state() {
    addresses=$(/usr/sbin/ip -o -4 address show) || exit 12
    printf '%s\n' "$addresses" | awk -v target="$floating" '
        { split($4, a, "/"); if (a[1] == target) print $2 "|" $4 }
    '
}
expected="$iface|$floating/32"
owned_file() {
    [ ! -L "$unit" ] && [ -f "$unit" ] &&
        [ "$(stat -c '%u:%a' "$unit")" = '0:644' ] &&
        unit_content | cmp -s - "$unit"
}
owned() {
    owned_file &&
        [ "$(systemctl show -p FragmentPath --value "$unit_name")" = "$unit" ] &&
        [ -z "$(systemctl show -p DropInPaths --value "$unit_name")" ]
}
state() {
    current=$(floating_state) || exit 12
    if owned; then
        if [ "$current" = "$expected" ] &&
            systemctl is-enabled --quiet "$unit_name" && systemctl is-active --quiet "$unit_name"; then
            printf managed
        else
            printf incomplete
        fi
    elif [ -e "$unit" ] || [ -L "$unit" ] ||
        [ "$(systemctl show -p LoadState --value "$unit_name" 2>/dev/null || true)" != not-found ] ||
        [ -n "$current" ]; then
        printf foreign
    else
        printf absent
    fi
}
verify_primary() {
    [ "$(primary_state)" = "$primary_before" ] &&
        [ "$(/usr/sbin/ip -4 route show default)" = "$default_before" ]
}
before=$(state) || exit 12
case "$mode" in
    inspect) ;;
    configure)
        if [ "$before" = managed ]; then
            :
        elif [ "$before" = absent ]; then
            # noclobber: never overwrite a local administrator's unit.
            (set -C; unit_content > "$unit")
            chmod 0644 "$unit"
            if ! systemctl daemon-reload || ! owned || ! systemctl enable "$unit_name" >/dev/null; then
                # No address write was attempted; remove only our exact file.
                if owned_file; then
                    systemctl disable "$unit_name" >/dev/null 2>&1 || true
                    rm -f -- "$unit"
                    systemctl daemon-reload || true
                fi
                exit 13
            fi
            if ! systemctl start "$unit_name"; then
                # A failed start cannot prove ownership of a concurrent address.
                if owned && [ -z "$(floating_state)" ]; then
                    systemctl disable --now "$unit_name" >/dev/null 2>&1 || true
                    rm -f -- "$unit"
                    systemctl daemon-reload || true
                fi
                exit 13
            fi
            if [ "$(state)" != managed ] || ! verify_primary; then
                # Only reverse artifacts we just created, never a pre-existing address.
                if owned; then
                    systemctl disable --now "$unit_name" >/dev/null 2>&1 || true
                    if [ "$(floating_state)" = "$expected" ]; then
                        /usr/sbin/ip -4 address del "$floating/32" dev "$iface" || true
                    fi
                    rm -f -- "$unit"
                    systemctl daemon-reload || true
                fi
                exit 13
            fi
        else
            exit 14
        fi
        [ "$(state)" = managed ]
        ;;
    remove)
        if [ "$before" = absent ]; then
            :
        else
            owned || exit 14
            current=$(floating_state) || exit 12
            if [ -n "$current" ]; then
                [ "$current" = "$expected" ] && systemctl is-active --quiet "$unit_name" || exit 14
            fi
            systemctl disable --now "$unit_name" >/dev/null
            if [ "$(floating_state)" = "$expected" ]; then
                /usr/sbin/ip -4 address del "$floating/32" dev "$iface"
            fi
            rm -- "$unit"
            systemctl daemon-reload
            [ "$(state)" = absent ]
        fi
        ;;
esac
verify_primary
after=$(state) || exit 12
printf '%s|%s|%s\n' "$after" "$iface" "$os"
