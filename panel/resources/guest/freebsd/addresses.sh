#!/bin/sh
# Proxmotion: the additional IP addresses of a FreeBSD server and a primary
# address that differs from cloud-init's (docs/adr/0009, 0010, 0011 and 0048
# in the Proxmotion repository). Installed and run by Proxmotion through the
# QEMU guest agent; changes to this file are overwritten.
#
# /etc/proxmotion/addresses.vars (written by Proxmotion):
#   mac=52:54:00:12:34:56          MAC address of the interface (net0)
#   addresses=203.0.113.11/24      one line per additional address
#   primary_ipv4=203.0.113.12/24   the primary address (also primary_ipv6)
#   gateway_ipv4=203.0.113.1       its gateway (also gateway_ipv6)
#   cloudinit_ipv4=203.0.113.10/24 the address cloud-init configures (also cloudinit_ipv6)
#
# Adds the listed addresses as aliases, removes those this script added
# earlier and that are no longer listed (never others). When the primary
# differs from cloud-init's address, adds it, routes the default route
# through it (-ifa: the source address of IPv4 connections the server opens)
# and removes cloud-init's address unless it is still listed. Installs an
# rc.d script that runs it again at every boot. Safe to run any number of
# times.
set -eu

CONFIG_DIR=/etc/proxmotion
VARS="$CONFIG_DIR/addresses.vars"
WANTED="$CONFIG_DIR/addresses.list"
STATE_DIR=/var/lib/proxmotion
STATE="$STATE_DIR/addresses.applied"
RC=/usr/local/etc/rc.d/proxmotion_addresses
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

if [ -n "$mac" ]; then
    for dev in $(ifconfig -l); do
        if [ "$(ifconfig "$dev" | awk '$1 == "ether" { print $2; exit }')" = "$mac" ]; then
            iface=$dev
            break
        fi
    done
fi

if [ -z "$mac" ] || [ -z "$iface" ]; then
    echo "No network interface with MAC address $mac." >&2
    exit 2
fi

if [ -n "${PM_CARD:-}" ] && [ "$card_name" != net0 ]; then
    ifconfig "$iface" up
fi

mkdir -p "$STATE_DIR"
[ -f "$STATE" ] || : > "$STATE"
if [ -n "${PM_CARD:-}" ]; then
    printf '%s\n' "$card_addresses" | tr ',' '\n' > "$WANTED"
else
    sed -n 's/^addresses=//p' "$VARS" > "$WANTED"
fi

# Only addresses (hex digits, dots, colons and a prefix), nothing else reaches `ifconfig`.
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

family() {
    case "$1" in
        *:*) echo inet6 ;;
        *) echo inet ;;
    esac
}

add_address() {
    ifconfig "$iface" "$(family "$1")" "$1" alias
}

remove_address() {
    ifconfig "$iface" "$(family "$1")" "${1%/*}" -alias 2> /dev/null || true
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
        remove_address "$address"
    fi
done < "$STATE"

while IFS= read -r address; do
    if valid "$address"; then
        add_address "$address"
    fi
done < "$WANTED"

cp "$WANTED" "$STATE"

# The default route of one IP version (4 or 6) through $2, leaving from
# address $3. A routed /32 has its gateway outside its prefix, so the gateway
# is reached on the link first; a link-local IPv6 gateway needs the interface.
# (sh has no local variables: these names are used nowhere else.)
default_route() {
    route_via=$2
    route_from=${3%/*}

    if ! valid_gateway "$route_via"; then
        return 0
    fi

    if [ "$1" = 4 ]; then
        route_family=-inet
        case "$3" in
            */32) route -n -q add -inet -host "$route_via" -interface "$iface" 2> /dev/null || true ;;
        esac
    else
        route_family=-inet6
        case "$route_via" in
            [fF][eE]80:*) route_via="$route_via%$iface" ;;
        esac
    fi

    if ! route -n -q change "$route_family" default "$route_via" -ifa "$route_from" 2> /dev/null; then
        route -n -q delete "$route_family" default 2> /dev/null || true
        route -n -q add "$route_family" default "$route_via" -ifa "$route_from"
    fi
}

# The primary address of one IP version (4 or 6), when it is not the address
# cloud-init configured: cloud-init's settings are never changed on a running
# server, because it would treat the next boot as a new instance (ADR 0011).
apply_primary() {
    version=$1
    primary=$(var "primary_ipv$version")
    gateway=$(var "gateway_ipv$version")
    cloud=$(var "cloudinit_ipv$version")
    applied="$STATE_DIR/primary-ipv$version.applied"
    previous=$(cat "$applied" 2> /dev/null || true)

    if ! valid "$primary"; then
        # The server lost its last address of this version: drop the one applied earlier.
        if valid "$previous" && ! grep -qxF "$previous" "$WANTED"; then
            remove_address "$previous"
        fi
        rm -f "$applied"
        return 0
    fi

    # The same address (cloud-init may know it with another prefix).
    if [ "${primary%/*}" = "${cloud%/*}" ]; then
        # Back to cloud-init's own address: restore its default route once.
        if [ -n "$previous" ]; then
            add_address "$cloud"
            default_route "$version" "$gateway" "$cloud"
            if [ "${previous%/*}" != "${primary%/*}" ] && valid "$previous" && ! grep -qxF "$previous" "$WANTED"; then
                remove_address "$previous"
            fi
            default_route "$version" "$gateway" "$cloud"
            rm -f "$applied"
        fi
        return 0
    fi

    add_address "$primary"
    default_route "$version" "$gateway" "$primary"

    for old in "$cloud" "$previous"; do
        if [ "${old%/*}" != "${primary%/*}" ] && valid "$old" && ! grep -qxF "$old" "$WANTED"; then
            remove_address "$old"
        fi
    done

    # Removing an address can take routes with it.
    default_route "$version" "$gateway" "$primary"

    echo "$primary" > "$applied"
}

apply_primary 4
apply_primary 6

if [ ! -f "$RC" ]; then
    mkdir -p "$(dirname "$RC")"
    cat > "$RC" << EOF
#!/bin/sh
#
# PROVIDE: proxmotion_addresses
# REQUIRE: NETWORKING
# KEYWORD: nojail
#
# Proxmotion: additional IP addresses.

. /etc/rc.subr

name=proxmotion_addresses
rcvar=proxmotion_addresses_enable
start_cmd="/bin/sh $SELF"
stop_cmd=":"

load_rc_config \$name
: "\${proxmotion_addresses_enable:=NO}"
run_rc_command "\$1"
EOF
    chmod 0555 "$RC"
fi

sysrc proxmotion_addresses_enable=YES > /dev/null
