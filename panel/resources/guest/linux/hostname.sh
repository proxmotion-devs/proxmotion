#!/bin/sh
# Proxmotion: the server's hostname (docs/adr/0010 and 0012 in the Proxmotion
# repository). Installed and run by Proxmotion through the QEMU guest agent;
# changes to this file are overwritten.
#
# /etc/proxmotion/hostname.vars (written by Proxmotion):
#   hostname=web1.example.com        the new hostname
#   previous_hostname=web.example.com
#
# Sets the hostname, tells cloud-init to keep it (it would set the one from
# Proxmox's settings again at every boot), and points the 127.0.1.1 line of
# /etc/hosts at it. cloud-init rewrites /etc/hosts at every boot, so a systemd
# unit runs this again after cloud-init. Safe to run any number of times.
set -eu

VARS=/etc/proxmotion/hostname.vars
UNIT=/etc/systemd/system/proxmotion-hostname.service
SELF=/usr/local/sbin/proxmotion-hostname

name=$(sed -n 's/^hostname=//p' "$VARS" | head -n 1)

# Only hostname characters reach the commands and files below.
case "$name" in
    '' | -* | *[!a-zA-Z0-9.-]*)
        echo "Invalid hostname: $name" >&2
        exit 2
        ;;
esac

short=${name%%.*}

if [ "$(cat /proc/sys/kernel/hostname 2> /dev/null || hostname)" != "$name" ]; then
    if command -v hostnamectl > /dev/null 2>&1; then
        hostnamectl set-hostname "$name"
    else
        echo "$name" > /etc/hostname
        hostname "$name"
    fi
fi

if [ -d /etc/cloud/cloud.cfg.d ]; then
    printf 'preserve_hostname: true\n' > /etc/cloud/cloud.cfg.d/99-proxmotion-hostname.cfg
fi

line="127.0.1.1 $name $short"
if grep -q '^127\.0\.1\.1[[:space:]]' /etc/hosts; then
    if ! grep -Fqx "$line" /etc/hosts; then
        sed -i "s/^127\.0\.1\.1[[:space:]].*/$line/" /etc/hosts
    fi
else
    echo "$line" >> /etc/hosts
fi

# cloud-init's RHEL and SUSE templates put the name on their own 127.0.0.1 and ::1
# lines instead: point those at the new name too, or the old one stays the
# server's own (seen on AlmaLinux 9, 2026-12-10). Lines with localhost are kept.
sed -i -e "/^127\.0\.0\.1[[:space:]]/{/localhost/!s/^127\.0\.0\.1[[:space:]].*/127.0.0.1 $name $short/}" \
    -e "/^::1[[:space:]]/{/localhost/!s/^::1[[:space:]].*/::1 $name $short/}" /etc/hosts

# Installers add the name to the localhost lines too (CyberPanel's
# "127.0.0.1 localhost web", seen on Ubuntu 22.04, 2026-12-10): the previous
# name and its short form are removed from those lines.
previous=$(sed -n 's/^previous_hostname=//p' "$VARS" | head -n 1)
case "$previous" in
    -* | *[!a-zA-Z0-9.-]*) previous= ;;
esac
for old in "$previous" "${previous%%.*}"; do
    if [ -z "$old" ] || [ "$old" = "$name" ] || [ "$old" = "$short" ]; then
        continue
    fi
    # A system that was called localhost keeps its localhost lines.
    case "$old" in
        localhost | localhost.*) continue ;;
    esac
    pattern=$(printf '%s' "$old" | sed 's/\./\\./g')
    sed -i -e "/^127\.0\.0\.1[[:space:]]/{s/[[:space:]]${pattern}[[:space:]]/ /g;s/[[:space:]]$pattern\$//;}" \
        -e "/^::1[[:space:]]/{s/[[:space:]]${pattern}[[:space:]]/ /g;s/[[:space:]]$pattern\$//;}" /etc/hosts
done

if command -v systemctl > /dev/null 2>&1 && [ ! -f "$UNIT" ]; then
    cat > "$UNIT" << EOF
[Unit]
Description=Proxmotion: hostname in /etc/hosts
After=cloud-init.service cloud-config.service

[Service]
Type=oneshot
ExecStart=/bin/sh $SELF
RemainAfterExit=yes

[Install]
WantedBy=multi-user.target
EOF
    systemctl daemon-reload
    systemctl enable proxmotion-hostname.service > /dev/null 2>&1
fi
