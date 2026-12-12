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
# .ssh, or another user's linked authorized_keys, is refused. Another user's
# file is changed with that user's rights only. Safe to run any number of
# times.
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
# The change itself, written to a file the user may read: for root it runs
# as root, for any other user as that user, so nothing in a home directory
# that user owns is ever created, written or moved with root's rights (a
# link swapped in at the right moment could point anywhere). The variables
# come on standard input, so ssh-keys.vars stays readable by root only.
work=$(mktemp -d /tmp/proxmotion-ssh-keys.XXXXXX)
trap 'rm -rf "$work"' EXIT
edit="$work/edit.sh"

cat > "$edit" << 'EDIT'
set -eu
umask 077

dir="$PM_SSH_HOME/.ssh"
file="$dir/authorized_keys"

# A linked .ssh is never followed.
if [ -L "$dir" ]; then
    echo "$dir is a link; Proxmotion does not follow it." >&2
    exit 2
fi

if [ ! -d "$dir" ]; then
    mkdir -m 700 "$dir"
fi

# Root's linked authorized_keys (e.g. kept by configuration management) stays
# a link: its target is the file that changes. Another user's is refused.
if [ -L "$file" ]; then
    if [ "$PM_SSH_ROOT" != 1 ]; then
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
# come before the type, so every field of a line is compared. The variables
# are read from standard input ("-").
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
' - "$source" > "$tmp"

# Nothing to change: the file is left exactly as it is.
if command -v cmp > /dev/null 2>&1 && cmp -s "$tmp" "$file"; then
    exit 0
fi

# Root keeps the owner and group of the file it replaces (a linked file may
# belong to another account); `ls -ln` because GNU and BSD stat take
# different options, and only the numeric owner and group are read. Another
# user's new file is simply theirs. sshd wants it writable by its owner only.
chmod 600 "$tmp"
if [ "$PM_SSH_ROOT" = 1 ] && [ "$source" != /dev/null ]; then
    # shellcheck disable=SC2012
    chown -h "$(ls -ln "$file" | awk '{ print $3 ":" $4 }')" "$tmp"
fi
mv -f "$tmp" "$file"
trap - EXIT

if [ "$PM_SSH_ROOT" = 1 ] && command -v restorecon > /dev/null 2>&1; then
    restorecon "$file" || true
fi
EDIT

chmod 755 "$work"
chmod 644 "$edit"

export PM_SSH_HOME="$home"
# The user may not reach root's working directory.
cd /

if [ "$user" = root ]; then
    PM_SSH_ROOT=1 /bin/sh "$edit" < "$VARS"
else
    export PM_SSH_ROOT=0

    # runuser (util-linux) is meant for root and skips PAM authentication;
    # FreeBSD's su runs the command given after the login name with root's
    # own shell (sh since FreeBSD 14); other su take -s.
    if command -v runuser > /dev/null 2>&1; then
        runuser -u "$user" -- /bin/sh "$edit" < "$VARS"
    elif [ "$(uname -s)" = FreeBSD ]; then
        su -m "$user" -c "exec /bin/sh $edit" < "$VARS"
    else
        su -s /bin/sh -c "exec /bin/sh $edit" "$user" < "$VARS"
    fi

    # Relabelled with root's rights; restorecon acts on a link itself, never
    # on what it points to.
    if command -v restorecon > /dev/null 2>&1; then
        restorecon "$home/.ssh/authorized_keys" 2> /dev/null || true
    fi
fi

