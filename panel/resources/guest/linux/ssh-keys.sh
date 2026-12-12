#!/bin/sh
# Proxmotion: the SSH keys the panel manages on the server, Linux and FreeBSD
# (docs/adr/0010, 0048 and 0049 in the Proxmotion repository; POSIX sh and awk
# only, so both can run it). Installed and run by Proxmotion through
# the QEMU guest agent; changes to this file are overwritten.
#
# /etc/proxmotion/ssh-keys.vars (written by Proxmotion):
#   username=root
#   ssh_keys=ssh-ed25519 AAAA... user@host          one line per key the user should have
#   removed_ssh_keys=ssh-ed25519 AAAA... old@host   one line per key to take away
#
# Removes every line of the user's authorized_keys that contains the key of a
# removed_ssh_keys line (also lines with options), then appends each key of
# ssh_keys that is not there yet. Lines Proxmotion does not know stay; root's
# linked file stays a link and keeps its owner and group, while a linked
# .ssh, or another user's linked authorized_keys, is refused. Safe to run any
# number of times.
set -eu

VARS=/etc/proxmotion/ssh-keys.vars

user=$(sed -n 's/^username=//p' "$VARS" | head -n 1)

# Only user name characters reach the commands below.
case "$user" in
    '' | -* | *[!a-zA-Z0-9._-]*)
        echo "Invalid user name: $user" >&2
        exit 2
        ;;
esac

home=$(awk -F: -v user="$user" '$1 == user { print $6; exit }' /etc/passwd)

if [ -z "$home" ] || [ ! -d "$home" ]; then
    echo "The user $user has no home directory." >&2
    exit 2
fi

dir="$home/.ssh"
file="$dir/authorized_keys"

# The script runs as root, while another user owns their home directory and
# could put a link there to a file only root may write (docs/adr/0049): a
# linked .ssh is never followed, for any user.
if [ -L "$dir" ]; then
    echo "$dir is a link; Proxmotion does not follow it." >&2
    exit 2
fi

if [ ! -d "$dir" ]; then
    mkdir -m 700 "$dir"
    chown -h "$user" "$dir"
fi

# A linked authorized_keys (e.g. kept by configuration management) stays a
# link: its target is the file that changes. Only root's: another user's
# link could point anywhere, so it is refused.
if [ -L "$file" ]; then
    if [ "$user" != root ]; then
        echo "$file is a link; Proxmotion follows links only for root." >&2
        exit 2
    fi

    target=$(readlink -f "$file" || true)

    if [ -z "$target" ]; then
        echo "The link $file cannot be followed." >&2
        exit 2
    fi

    file=$target
fi

# A missing file is never created by hand: the new one below takes its place.
source=$file
if [ ! -f "$file" ]; then
    source=/dev/null
fi

tmp=$(mktemp "$(dirname "$file")/.authorized_keys.XXXXXX")
trap 'rm -f "$tmp"' EXIT

# A key is told by its base64 blob, the field after its type; options may
# come before the type, so every field of a line is compared.
awk '
    FNR == NR {
        if (sub(/^ssh_keys=/, "") && split($0, f, " ") >= 2 && !(f[2] in wanted)) {
            wanted[f[2]] = 1
            order[++n] = $0
        } else if (sub(/^removed_ssh_keys=/, "") && split($0, f, " ") >= 2) {
            removed[f[2]] = 1
        }
        next
    }
    {
        for (i = 1; i <= NF; i++) {
            if (($i in removed) && !($i in wanted)) {
                next
            }
        }
        for (i = 1; i <= NF; i++) {
            if ($i in wanted) {
                present[$i] = 1
            }
        }
        print
    }
    END {
        for (i = 1; i <= n; i++) {
            split(order[i], f, " ")
            if (!(f[2] in present)) {
                print order[i]
            }
        }
    }
' "$VARS" "$source" > "$tmp"

# Nothing to change: the file is left exactly as it is.
if command -v cmp > /dev/null 2>&1 && cmp -s "$tmp" "$file"; then
    exit 0
fi

# The new file takes the old one's place in one step, with its owner and
# group; sshd wants it writable by its owner only. `ls -ln` because GNU and
# BSD stat take different options (FreeBSD runs this script too); only the
# numeric owner and group are read, never the file name. A new file is the
# user's. `chown -h` so a link put in place of the temporary file is never
# followed.
owner=$user
if [ "$source" != /dev/null ]; then
    # shellcheck disable=SC2012
    owner=$(ls -ln "$file" | awk '{ print $3 ":" $4 }')
fi
chmod 600 "$tmp"
chown -h "$owner" "$tmp"
mv -f "$tmp" "$file"
trap - EXIT

if command -v restorecon > /dev/null 2>&1; then
    restorecon "$file" || true
fi
