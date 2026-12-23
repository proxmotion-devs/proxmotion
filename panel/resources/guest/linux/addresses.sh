#!/bin/sh
# Proxmotion: the additional IP addresses of this server and a primary address
# that differs from cloud-init's (docs/adr/0009, 0010 and 0011 in the
# Proxmotion repository). Installed and run by Proxmotion through the QEMU
# guest agent; changes to this file are overwritten.
#
# /etc/proxmotion/addresses.vars (written by Proxmotion):
#   mac=52:54:00:12:34:56          MAC address of the interface (net0)
#   addresses=203.0.113.11/24      one line per additional address
#   primary_ipv4=203.0.113.12/24   the primary address (also primary_ipv6)
#   gateway_ipv4=203.0.113.1       its gateway (also gateway_ipv6)
#   cloudinit_ipv4=203.0.113.10/24 the address cloud-init configures (also cloudinit_ipv6)
#
# Adds the listed addresses, removes those this script added earlier and that
# are no longer listed (never others). When the primary differs from
# cloud-init's address, adds it, routes the default route through it and
# removes cloud-init's address unless it is still listed. Installs a systemd
# unit that runs it again at every boot. Safe to run any number of times.
set -eu

CONFIG_DIR=/etc/proxmotion
VARS="$CONFIG_DIR/addresses.vars"
WANTED="$CONFIG_DIR/addresses.list"
STATE_DIR=/var/lib/proxmotion
STATE="$STATE_DIR/addresses.applied"
UNIT=/etc/systemd/system/proxmotion-addresses.service
SELF=/usr/local/sbin/proxmotion-addresses

var() {
    sed -n "s/^$1=//p" "$VARS" | head -n 1
}

# ADR 0076: apply each card by MAC, with separate persistent state. No eval.
if [ -z "${PM_CARD:-}" ] && grep -q '^cards=' "$VARS"; then
    sed -n 's/^cards=//p' "$VARS" | while IFS= read -r card_record; do
        PM_CARD="$card_record" sh "$0"
    done
    exit 0
fi

if [ -n "${PM_CARD:-}" ]; then
    IFS='|' read -r card_name card_mac card_primary4 card_gateway4 card_primary6 card_gateway6 card_cloud4 card_cloud6 card_addresses << EOF
$PM_CARD
EOF
    case "$card_name" in net[0-3]) ;; *) exit 2 ;; esac
    case "$card_mac" in '' | *[!0-9a-fA-F:]* ) exit 2 ;; esac
    legacy_state="$STATE_DIR"
    STATE_DIR="$STATE_DIR/cards/$(printf '%s' "$card_mac" | tr -d ':' | tr 'A-F' 'a-f')"
    # Migrate the old net0 state once, so removed addresses are still recognised.
    if [ ! -d "$STATE_DIR" ] && [ "$card_name" = net0 ] && [ "$(sed -n 's/^mac=//p' "$VARS" | head -n 1 | tr 'A-F' 'a-f')" = "$(printf '%s' "$card_mac" | tr 'A-F' 'a-f')" ]; then
        mkdir -p "$STATE_DIR"
        for applied_file in addresses.applied primary-ipv4.applied primary-ipv6.applied; do
            if [ -f "$legacy_state/$applied_file" ]; then
                cp "$legacy_state/$applied_file" "$STATE_DIR/$applied_file"
            fi
        done
    fi
    STATE="$STATE_DIR/addresses.applied"
    WANTED="$CONFIG_DIR/$card_name.list"
    var() {
        case "$1" in
            mac) printf '%s\n' "$card_mac" ;;
            primary_ipv4) printf '%s\n' "$card_primary4" ;;
            gateway_ipv4) printf '%s\n' "$card_gateway4" ;;
            primary_ipv6) printf '%s\n' "$card_primary6" ;;
            gateway_ipv6) printf '%s\n' "$card_gateway6" ;;
            cloudinit_ipv4) printf '%s\n' "$card_cloud4" ;;
            cloudinit_ipv6) printf '%s\n' "$card_cloud6" ;;
        esac
    }
fi

mac=$(var mac | tr 'A-F' 'a-f')
# Returning to one card keeps the state written while the server had several.
if [ -z "${PM_CARD:-}" ]; then
    card_state="$STATE_DIR/cards/$(printf '%s' "$mac" | tr -d ':')"
    if [ -d "$card_state" ]; then
        STATE_DIR="$card_state"
        STATE="$STATE_DIR/addresses.applied"
    fi
fi
iface=""

for dev in /sys/class/net/*; do
    if [ -f "$dev/address" ] && [ "$(cat "$dev/address")" = "$mac" ]; then
        iface=$(basename "$dev")
        break
    fi
done

if [ -z "$mac" ] || [ -z "$iface" ]; then
    echo "No network interface with MAC address $mac." >&2
    exit 2
fi

# Extra adapters have no cloud-init configuration. Keep NetworkManager from
# starting an automatic DHCP connection (and a competing default route).
if [ -n "${PM_CARD:-}" ] && [ "$card_name" != net0 ]; then
    if command -v nmcli > /dev/null 2>&1; then
        mkdir -p /etc/NetworkManager/conf.d
        printf '[device-proxmotion-%s]\nmatch-device=mac:%s\nmanaged=0\n' "$card_name" "$mac" > "/etc/NetworkManager/conf.d/90-proxmotion-$card_name.conf"
        nmcli device set "$iface" managed no 2> /dev/null || true
    fi
    ip link set dev "$iface" up
fi

mkdir -p "$STATE_DIR"
[ -f "$STATE" ] || : > "$STATE"
if [ -n "${PM_CARD:-}" ]; then
    printf '%s\n' "$card_addresses" | tr ',' '\n' > "$WANTED"
else
    sed -n 's/^addresses=//p' "$VARS" > "$WANTED"
fi

# Only addresses (hex digits, dots, colons and a prefix), nothing else reaches `ip`.
valid() {
    case "$1" in
        '' | *[!0-9a-fA-F.:/]*) return 1 ;;
        */*) return 0 ;;
        *) return 1 ;;
    esac
}

# A gateway: an address without a prefix.
valid_gateway() {
    case "$1" in
        '' | *[!0-9a-fA-F.:]*) return 1 ;;
        *) return 0 ;;
    esac
}

primaries="$(var primary_ipv4) $(var primary_ipv6)"

is_primary() {
    case " $primaries " in
        *" $1 "*) return 0 ;;
        *) return 1 ;;
    esac
}

while IFS= read -r address; do
    if valid "$address" && ! grep -qxF "$address" "$WANTED" && ! is_primary "$address"; then
        ip addr del "$address" dev "$iface" 2>/dev/null || true
    fi
done < "$STATE"

while IFS= read -r address; do
    if valid "$address"; then
        ip addr replace "$address" dev "$iface"
    fi
done < "$WANTED"

cp "$WANTED" "$STATE"

# Make an IPv4 address the first one of the interface: the kernel's primary
# address of its subnet, which tools such as `hostname -I` and control panels
# report. The addresses listed before it are removed and added back after it
# (promote_secondaries keeps the others in place meanwhile).
make_first_ipv4() {
    sysctl -qw "net.ipv4.conf.$iface.promote_secondaries=1" || true
    moved=""
    rounds=0

    while [ "$rounds" -lt 64 ]; do
        first=$(ip -4 -o addr show dev "$iface" scope global | while read -r _ _ _ address _; do
            echo "$address"
            break
        done)

        if [ -z "$first" ] || [ "${first%/*}" = "${1%/*}" ]; then
            break
        fi

        ip -4 addr del "$first" dev "$iface"
        moved="$moved $first"
        rounds=$((rounds + 1))
    done

    for address in $moved; do
        if valid "$address"; then
            ip -4 addr replace "$address" dev "$iface"
        fi
    done
}

# The default route with this address as the source. The kernel refuses an IPv6
# address as a source until its duplicate check is over, one or two seconds
# after it was added ("Invalid source address", verified 2026-12-23).
default_route() {
    if [ "$1" = 6 ]; then
        tries=0
        while [ "$tries" -lt 10 ]; do
            state=$(ip -6 -o addr show dev "$iface" | grep -F " $3/" || true)
            case "$state" in
                *dadfailed*) break ;;
                *tentative*) sleep 1 ;;
                *) break ;;
            esac
            tries=$((tries + 1))
        done
        # An address another machine uses is no source, but the route still helps the others.
        ip -6 route replace default via "$2" dev "$iface" onlink src "$3" 2> /dev/null ||
            ip -6 route replace default via "$2" dev "$iface" onlink
        return 0
    fi
    ip -4 route replace default via "$2" dev "$iface" onlink src "$3"
}

# The primary address of one IP version (4 or 6), when it is not the address
# cloud-init configured: cloud-init's settings are never changed on a running
# server, because it would treat the next boot as a new instance (ADR 0011).
apply_primary() {
    family=$1
    primary=$(var "primary_ipv$family")
    gateway=$(var "gateway_ipv$family")
    cloud=$(var "cloudinit_ipv$family")
    applied="$STATE_DIR/primary-ipv$family.applied"
    previous=$(cat "$applied" 2> /dev/null || true)

    if ! valid "$primary"; then
        # The server lost its last address of this version: drop the one applied earlier.
        if valid "$previous" && ! grep -qxF "$previous" "$WANTED"; then
            ip -"$family" addr del "$previous" dev "$iface" 2> /dev/null || true
        fi
        rm -f "$applied"
        return 0
    fi

    # The same address (cloud-init may know it with another prefix).
    if [ "${primary%/*}" = "${cloud%/*}" ]; then
        # cloud-init's address removed by hand: Apply again puts it back
        # with the default route (verified missing 2026-12-08).
        if [ -z "$previous" ] && ! ip -"$family" -o addr show dev "$iface" | grep -qF " ${cloud%/*}/"; then
            ip -"$family" addr replace "$cloud" dev "$iface"
            if [ "$family" = 4 ]; then
                make_first_ipv4 "$cloud"
            fi
            if valid_gateway "$gateway"; then
                default_route "$family" "$gateway" "${primary%/*}"
            fi
        fi
        # Back to cloud-init's own address: restore its default route once.
        if [ -n "$previous" ]; then
            ip -"$family" addr replace "$cloud" dev "$iface"
            if [ "$family" = 4 ]; then
                make_first_ipv4 "$cloud"
            fi
            if valid_gateway "$gateway"; then
                default_route "$family" "$gateway" "${primary%/*}"
            fi
            if [ "${previous%/*}" != "${primary%/*}" ] && valid "$previous" && ! grep -qxF "$previous" "$WANTED"; then
                ip -"$family" addr del "$previous" dev "$iface" 2> /dev/null || true
                # Removing an address can take routes with it.
                if valid_gateway "$gateway"; then
                    default_route "$family" "$gateway" "${primary%/*}"
                fi
            fi
            rm -f "$applied"
        fi
        return 0
    fi

    if [ "$family" = 4 ]; then
        # Removing the first address of a subnet would remove the others with it.
        sysctl -qw "net.ipv4.conf.$iface.promote_secondaries=1" || true
    fi

    ip -"$family" addr replace "$primary" dev "$iface"
    if [ "$family" = 4 ]; then
        make_first_ipv4 "$primary"
    fi
    if valid_gateway "$gateway"; then
        default_route "$family" "$gateway" "${primary%/*}"
    fi

    for old in "$cloud" "$previous"; do
        if [ "${old%/*}" != "${primary%/*}" ] && valid "$old" && ! grep -qxF "$old" "$WANTED"; then
            ip -"$family" addr del "$old" dev "$iface" 2> /dev/null || true
        fi
    done

    # Removing an address can take routes with it.
    if valid_gateway "$gateway"; then
        default_route "$family" "$gateway" "${primary%/*}"
    fi

    echo "$primary" > "$applied"
}

apply_primary 4
apply_primary 6

# The network services drop addresses they did not configure themselves when
# they set the interface up again (`netplan apply` on Ubuntu 24.04, `nmcli
# device reapply` and `nmcli connection up` on AlmaLinux 9, `ifdown`/`ifup` and
# `systemctl restart networking` with ifupdown on Debian 12; verified
# 2026-12-10/11). systemd-networkd gets the addresses in a drop-in next to the
# interface's network file, so they become its own; NetworkManager and ifupdown
# run this script again from a hook. cloud-init's own files stay untouched.
keep_with_networkd() {
    command -v networkctl > /dev/null 2>&1 || return 0
    file=$(networkctl status "$iface" 2> /dev/null | sed -n 's/^ *Network File: //p' | head -n 1)
    case "$file" in
        /*.network) ;;
        *)
            if [ -z "${PM_CARD:-}" ] || [ "$card_name" = net0 ]; then
                return 0
            fi
            mkdir -p /etc/systemd/network
            file="/etc/systemd/network/05-proxmotion-$card_name.network"
            printf '[Match]\nMACAddress=%s\n[Network]\nDHCP=no\nIPv6AcceptRA=no\n' "$mac" > "$file"
            ;;
    esac
    dir="/etc/systemd/network/$(basename "$file").d"
    conf="$dir/proxmotion-addresses.conf"
    wanted=$(
        while IFS= read -r address; do
            if valid "$address"; then
                echo "Address=$address"
            fi
        done < "$WANTED"
        # A primary that is not cloud-init's address (that one is in its file).
        for family in 4 6; do
            primary=$(var "primary_ipv$family")
            cloud=$(var "cloudinit_ipv$family")
            if valid "$primary" && [ "${primary%/*}" != "${cloud%/*}" ] && ! grep -qxF "$primary" "$WANTED"; then
                echo "Address=$primary"
            fi
        done
    )

    if [ -z "$wanted" ]; then
        rm -f "$conf"
        return 0
    fi

    mkdir -p "$dir"
    printf '# Proxmotion: written by %s, changes are overwritten.\n[Network]\n%s\n' "$SELF" "$wanted" > "$conf"
}

keep_with_networkmanager() {
    hooks=/etc/NetworkManager/dispatcher.d
    hook="$hooks/90-proxmotion-addresses"
    [ -d "$hooks" ] || return 0
    [ -f "$hook" ] && return 0
    cat > "$hook" << EOF
#!/bin/sh
# Proxmotion: adds the server's addresses again after NetworkManager set the
# interface up; written by $SELF.
case "\$2" in
    up | reapply) [ -f $SELF ] && exec /bin/sh $SELF > /dev/null 2>&1 ;;
esac
exit 0
EOF
    chmod 0755 "$hook"
    if command -v restorecon > /dev/null 2>&1; then
        restorecon "$hook" 2> /dev/null || true
    fi
}

keep_with_ifupdown() {
    hooks=/etc/network/if-up.d
    # run-parts only runs names of letters, digits, - and _.
    hook="$hooks/proxmotion-addresses"
    [ -d "$hooks" ] || return 0
    [ -f "$hook" ] && return 0
    cat > "$hook" << EOF
#!/bin/sh
# Proxmotion: adds the server's addresses again after ifupdown set an
# interface up; written by $SELF.
case "\$IFACE" in
    lo | --all) exit 0 ;;
esac
[ -f $SELF ] && exec /bin/sh $SELF > /dev/null 2>&1
exit 0
EOF
    chmod 0755 "$hook"
}

keep_with_networkd
keep_with_networkmanager
keep_with_ifupdown

if command -v systemctl > /dev/null 2>&1 && [ ! -f "$UNIT" ]; then
    cat > "$UNIT" << EOF
[Unit]
Description=Proxmotion: additional IP addresses
Wants=network-online.target
After=network-online.target

[Service]
Type=oneshot
ExecStart=/bin/sh $SELF
RemainAfterExit=yes

[Install]
WantedBy=multi-user.target
EOF
    systemctl daemon-reload
    systemctl enable proxmotion-addresses.service > /dev/null 2>&1
fi
