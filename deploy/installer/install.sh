#!/usr/bin/env bash
# Proxmotion's native installer for Debian 12/13 and Ubuntu 22.04/24.04 (docs/adr/0055,
# docs/guides/native-install.md). It installs nginx, PHP 8.4 (php-fpm), MariaDB, Redis and
# Node.js 22, the panel under /opt/proxmotion and its systemd units. Run it again with a
# newer version to upgrade; a run with the installed version repairs the configuration.
#
#   sudo bash install.sh --domain panel.example.com --letsencrypt --email you@example.com
#
# Never log its output to a file: the first administrator's generated password is shown
# once (docs/adr/0052 §3).
set -euo pipefail

readonly REPOSITORY="proxmotion-devs/proxmotion"
readonly PREFIX="/opt/proxmotion"
readonly PHP_VERSION="8.4"
readonly NODE_MAJOR="22"
readonly APP_USER="proxmotion"
readonly KEEP_RELEASES=3
readonly UPGRADE_COMMAND="/usr/local/bin/proxmotion"
readonly AGENT_SIGNERS="/usr/local/lib/proxmotion-agent/release-signers"
readonly AGENT_PROGRAM="/usr/local/lib/proxmotion-agent/agent.py"
readonly AGENT_UNIT="/etc/systemd/system/proxmotion-agent.service"
# Use system executables when the installer is run from an arbitrary directory.
export PATH=/usr/sbin:/usr/bin:/sbin:/bin:/usr/local/bin
INSTALLER_SCRIPT="$(readlink -f "${BASH_SOURCE[0]}")"
readonly INSTALLER_SCRIPT

domain=""
download_domain=""
download_domain_removed=0
email=""
letsencrypt=0
version=""
archive=""
admin_name=""
admin_email=""
managed_upgrade=0
with_agent=0
without_agent=0
verify_only=0
verify_images=0
check_only=0
compose_upgrade=0
list_only=0
version_only=0
override_channel=""
channel=""
channel_source=""
assume_yes=0
keep_database=0
rollback_to=""
rerun_command="proxmotion upgrade"
rollback_record=""
restore_archive=""

usage() {
    cat <<'USAGE'
Usage: install.sh [options]
       proxmotion version [--compose]
       proxmotion upgrade [--check] [--version X.Y.Z | --stable | --rc | --beta] [--compose]
       proxmotion upgrade --list [--stable | --rc | --beta] [--compose]
       proxmotion rollback [--to X.Y.Z] [--keep-database] [--yes] [--compose]
       proxmotion restore ARCHIVE.pmxbackup [--yes] [--compose]

  --check              Show the proposed upgrade without applying it
  --with-agent         Opt in to the native host agent (existing installs too)
  --without-agent      Remove the native host agent; the panel then shows the upgrade command
  --list               List published releases, optionally filtered by channel
  --stable             Stable releases only for this run
  --rc                 Include release candidates for this run
  --beta               Include release candidates and betas for this run
  --compose            Run in the Docker Compose project directory
  --to X.Y.Z           rollback: the release to return to (native: the newest older kept one)
  --keep-database      rollback: keep the database (only after an upgrade without migrations)
  --yes                rollback, restore: do not ask for confirmation

Automatic discovery needs python3 and curl. Set PROXMOTION_CHANNEL in the
installation .env to persist a channel. Otherwise follow the installed version.

  --domain NAME        The panel's host name (empty: any name, HTTP only)
  --download-domain N  A second host name that serves only customers' backup downloads
                       (then enter it on Panel settings, Backups); none removes it
  --letsencrypt        Get a Let's Encrypt certificate for --domain and serve HTTPS
                       (accepts the Let's Encrypt Subscriber Agreement)
  --email ADDRESS      Contact address for Let's Encrypt
  --version X.Y.Z      The release to install (fresh installs default to stable)
  --archive FILE       Install from a downloaded proxmotion-X.Y.Z.tar.gz instead
  --admin-name NAME    First administrator, without questions (first install only)
  --admin-email EMAIL  Its email address; a password is generated and shown once
  -h, --help           Show this help

Options are remembered in /opt/proxmotion/shared/installer.conf for later runs.
USAGE
}

log() { printf '\n==> %s\n' "$*"; }
die() { printf '\nError: %s\n' "$*" >&2; exit 1; }

as_app() { runuser -u "$APP_USER" -- "$@"; }
artisan() { local release="$1"; shift; as_app "/usr/bin/php$PHP_VERSION" "$release/panel/artisan" "$@"; }

version_is_valid() {
    [[ "$1" =~ ^(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)(-[0-9A-Za-z-]+(\.[0-9A-Za-z-]+)*)?$ ]] \
        || return 1
    local -a identifiers
    local item
    if [[ "$1" == *-* ]]; then
        IFS=. read -ra identifiers <<< "${1#*-}"
        for item in "${identifiers[@]}"; do
            [[ ! "$item" =~ ^0[0-9]+$ ]] || return 1
        done
    fi
}

is_newer() {
    local target="$1" current="$2" target_base="${1%%-*}" current_base="${2%%-*}"
    if [ "$target_base" != "$current_base" ]; then
        [ "$(printf '%s\n%s\n' "$target_base" "$current_base" | sort -V | tail -n 1)" = "$target_base" ]
        return
    fi
    [ "$target" != "$current" ] || return 1
    [ "$target" != "$target_base" ] || return 0
    [ "$current" != "$current_base" ] || return 1

    local -a target_parts current_parts
    IFS=. read -ra target_parts <<< "${target#*-}"
    IFS=. read -ra current_parts <<< "${current#*-}"
    local LC_ALL=C index left right
    for index in "${!target_parts[@]}"; do
        left="${target_parts[index]}"
        right="${current_parts[index]:-}"
        [ -n "$right" ] || return 0
        [ "$left" != "$right" ] || continue
        if [[ "$left" =~ ^[0-9]+$ ]]; then
            [[ "$right" =~ ^[0-9]+$ ]] || return 1
            [ "$(printf '%s\n%s\n' "$left" "$right" | sort -V | tail -n 1)" = "$left" ]
        elif [[ "$right" =~ ^[0-9]+$ ]]; then
            return 0
        else
            [[ "$left" > "$right" ]]
        fi
        return
    done
    return 1
}

release_curl() {
    curl --disable --fail --silent --show-error --location --proto '=https' \
        --proto-redir '=https' --connect-timeout 15 "$@"
}

# The release archive, which takes too long for a fixed time limit: a connection that stops sending
# (under 1 KB/s for 30 seconds) is ended, and the next attempt goes on where it stopped, or from the
# start when the server does not continue a file. The checksum decides whether the file is whole.
download_archive() {
    local file="$1" url="$2" attempt=1 status have
    while :; do
        have="$(stat -c %s "$file" 2>/dev/null || printf 0)"
        status=0
        release_curl --speed-limit 1024 --speed-time 30 --continue-at - -o "$file" "$url" || status=$?
        [ "$status" != 0 ] || return 0
        # 22: refused (no such release, or nothing left to continue). 23: the disk is full.
        case "$status" in 22|23) return "$status" ;; esac
        [ "$attempt" -lt 10 ] || return "$status"
        [ "$status" != 33 ] || rm -f -- "$file"
        if [ "$(stat -c %s "$file" 2>/dev/null || printf 0)" -gt "$have" ]; then
            printf 'The connection ended. Continuing the download.\n' >&2
        else
            printf 'The connection ended. Trying again.\n' >&2
        fi
        attempt=$((attempt + 1))
        sleep "${DOWNLOAD_RETRY_DELAY:-3}"
    done
}

# ADR 0061. A tag's suffix wins over the historical GitHub Latest label.
release_channel() {
    case "$1" in
        *-*) [[ "$1" =~ ^[0-9]+\.[0-9]+\.[0-9]+-(rc|beta)\.[0-9]+$ ]] || return 1
             printf '%s\n' "${BASH_REMATCH[1]}" ;;
        *) printf 'stable\n' ;;
    esac
}

eligible() {
    case "$1:$2" in
        stable:stable|rc:stable|rc:rc|beta:stable|beta:rc|beta:beta) return 0 ;;
        *) return 1 ;;
    esac
}

resolve_channel() {
    local current="$1" file="$PREFIX/shared/.env" line
    local -a saved=()
    [ "$compose_upgrade" = 0 ] || file=.env
    if [ -n "$override_channel" ]; then
        channel="$override_channel"
        channel_source=flag
        return
    fi
    if [ "$compose_upgrade" = 0 ] && [ -L "$PREFIX/current" ] &&
        { [ ! -x "$PREFIX/shared" ] || { [ -e "$file" ] && [ ! -r "$file" ]; }; }; then
        die "Cannot read $file. Run with sudo."
    fi
    # The panel can write its .env. Never source or evaluate its contents as root.
    if [ -f "$file" ]; then
        while IFS= read -r line || [ -n "$line" ]; do
            if [[ "$line" =~ ^[[:space:]]*(export[[:space:]]+)?PROXMOTION_CHANNEL[[:space:]]*= ]]; then
                [[ "${line#*=}" =~ ^[[:space:]]*(stable|rc|beta)[[:space:]]*(#.*)?$ ]] \
                    || die "Set PROXMOTION_CHANNEL to stable, rc or beta in $file."
                saved+=("${BASH_REMATCH[1]}")
            fi
        done < "$file"
    fi
    [ "${#saved[@]}" -le 1 ] || die "Duplicate PROXMOTION_CHANNEL in $file."
    if [ "${#saved[@]}" = 1 ]; then
        channel="${saved[0]}"
        channel_source="$file"
    else
        channel="$(release_channel "$current")" || die "Unknown release channel for $current. Choose --stable, --rc or --beta."
        channel_source=inferred
    fi
}

# Only return validated tag strings and a continuation marker. Never evaluate
# release text or follow a URL from a response. Keep the installer standalone.
release_page() {
    release_curl --max-time 60 --max-filesize 16777216 \
        "https://api.github.com/repos/$REPOSITORY/releases?per_page=100&page=$1" |
        python3 -I -B -c '
import json, re, sys
sys.stdout.reconfigure(newline="\n")
try:
    data = sys.stdin.buffer.read(16777217)
    if len(data) > 16777216:
        raise ValueError()
    rows = json.loads(data)
    if not isinstance(rows, list) or len(rows) > 100:
        raise ValueError()
    for row in rows:
        if not isinstance(row, dict) or type(row.get("draft")) is not bool:
            raise ValueError()
        if row["draft"] or row["published_at"] is None:
            continue
        if not isinstance(row["published_at"], str) or not row["published_at"]:
            raise ValueError()
        tag = row["tag_name"]
        if type(row["prerelease"]) is not bool or not isinstance(tag, str):
            raise ValueError()
        if re.fullmatch(r"v[0-9]+\.[0-9]+\.[0-9]+(?:-(?:rc|beta)\.[0-9]+)?", tag):
            if not row["prerelease"] or "-" in tag:
                print(tag[1:])
    if len(rows) == 100:
        print("more")
except (ValueError, KeyError, RecursionError):
    sys.exit("Invalid or incomplete GitHub releases response.")
'
}

release_catalog() {
    command -v curl >/dev/null || die "Release discovery needs curl. Install curl and retry."
    command -v python3 >/dev/null || die "Release discovery needs Python 3. Install python3 or give --version."
    local page=1 response candidate kind rank number rows=""
    while :; do
        [ "$page" -le 100 ] || die "Incomplete release catalog. Give --version."
        response="$(release_page "$page")" || die "Could not query GitHub releases page $page. Check connectivity or rate limits, retry or give --version."
        while IFS= read -r candidate; do
            version_is_valid "$candidate" || continue
            kind="$(release_channel "$candidate")" || continue
            case "$kind" in
                stable) rank=3; number=0 ;;
                rc) rank=2; number="${candidate##*.}" ;;
                beta) rank=1; number="${candidate##*.}" ;;
            esac
            rows+="${candidate%%-*}.$rank.$number $candidate $kind"$'\n'
        done <<< "$response"
        [ "${response##*$'\n'}" = more ] || break
        page=$((page + 1))
    done
    # A numeric rank puts stable above RC above beta for the same core.
    printf '%s' "$rows" | LC_ALL=C sort -u -k1,1Vr | cut -d' ' -f2-
}

latest_version() {
    local requested="${1:-stable}" catalog candidate kind
    catalog="$(release_catalog)" || return 1
    while read -r candidate kind; do
        if eligible "$requested" "$kind"; then
            printf '%s\n' "$candidate"
            return
        fi
    done <<< "$catalog"
    die "No published releases for channel $requested. Choose another channel or give --version."
}

list_releases() {
    local catalog candidate kind allowed shown=0
    catalog="$(release_catalog)" || exit 1
    [ -n "$catalog" ] || die "No recognized published releases."
    printf 'Version\tChannel\tEligible\tRelease\n'
    while read -r candidate kind; do
        allowed=no
        if eligible "$channel" "$kind"; then
            allowed=yes
        elif [ -n "$override_channel" ]; then
            continue
        fi
        shown=1
        printf '%s\t%s\t%s\thttps://github.com/%s/releases/tag/v%s\n' "$candidate" "$kind" "$allowed" "$REPOSITORY" "$candidate"
    done <<< "$catalog"
    [ "$shown" = 1 ] || die "No published releases for channel $channel."
}

read_only_command() {
    [ "$check_only" = 1 ] || [ "$list_only" = 1 ] || [ "$version_only" = 1 ]
}

parse_upgrade_options() {
    while [ "$#" -gt 0 ]; do
        case "$1" in
            --verify-release) verify_only=1; shift ;;
            --verify-images) verify_images=1; shift ;;
            --check) check_only=1; shift ;;
            --list) list_only=1; shift ;;
            --stable|--rc|--beta)
                [ -z "$override_channel" ] || die "Choose only one channel."
                override_channel="${1#--}"; shift ;;
            --compose) compose_upgrade=1; shift ;;
            --version)
                [ -z "$version" ] || die "Choose only one version."
                version_is_valid "${2:-}" || die "--version needs a release such as 1.2.3."
                version="$2"
                shift 2 ;;
            -h|--help) usage; exit 0 ;;
            *) die "Unknown upgrade option: $1" ;;
        esac
    done
    [ -z "$version" ] || { [ -z "$override_channel" ] && [ "$list_only" = 0 ]; } \
        || die "Do not combine --version with --list or a channel."
    [ "$list_only" = 0 ] || [ "$check_only" = 0 ] || die "Choose --list or --check."
    [ "$verify_images" = 0 ] || [ "$compose_upgrade" = 1 ] || die "--verify-images needs --compose."
}

select_upgrade_target() {
    local current="$1" pending="$2" installed="${3-$1}" interrupted="" automatic=0
    version_is_valid "$current" || die "The installed version is invalid: $current"
    printf 'Installed: %s\n' "$installed"
    if [ "$compose_upgrade" = 1 ]; then
        printf 'Configured: %s\n' "$current"
    fi
    if [ -f "$pending" ]; then
        interrupted="$(cat "$pending")"
        if ! version_is_valid "$interrupted" || { [ "$interrupted" != "$current" ] && ! is_newer "$interrupted" "$current"; }; then
            die "Invalid pending upgrade in $pending."
        fi
        printf 'Pending:   %s\n' "$interrupted"
    fi
    if [ "$version_only" = 1 ] || [ "$list_only" = 1 ]; then
        resolve_channel "$current"
        printf 'Channel:   %s (%s)\n' "$channel" "$channel_source"
        if [ "$list_only" = 1 ]; then list_releases; fi
        exit 0
    fi
    if [ -n "$interrupted" ]; then
        [ -z "$version" ] || [ "$version" = "$interrupted" ] \
            || die "Finish the pending upgrade to $interrupted before selecting another version."
        if [ -n "$override_channel" ]; then
            eligible "$override_channel" "$(release_channel "$interrupted" || true)" \
                || die "Finish the pending upgrade to $interrupted before changing channel."
        fi
        version="$interrupted"
        printf 'Channel:   %s (pending recovery)\n' "$(release_channel "$version" || echo custom)"
    else
        [ "$compose_upgrade" = 0 ] || [ "$installed" = "$current" ] || die "Running and configured Compose versions differ or web is unavailable. Reconcile them before upgrading."
        if [ -z "$version" ]; then
            resolve_channel "$current"
            printf 'Channel:   %s (%s)\n' "$channel" "$channel_source"
            version="$(latest_version "$channel")" || exit 1
            automatic=1
        else
            printf 'Channel:   %s (explicit version)\n' "$(release_channel "$version" || echo custom)"
        fi
        if ! is_newer "$version" "$current"; then
            if [ "$version" = "$current" ] || [ "$automatic" = 1 ]; then
                printf 'Target:    %s\nNo newer eligible release (selected %s).\n' "$current" "$version"
                exit 0
            fi
            die "Refusing to downgrade from $current to $version."
        fi
    fi
    printf 'Target:    %s\n' "$version"
    if [ "$check_only" = 1 ]; then
        if [ -n "$interrupted" ]; then echo "Resume pending upgrade."; else echo "Upgrade available."; fi
        exit 0
    fi
}

record_target() {
    local pending="$1" temporary
    temporary="$(mktemp "$pending.XXXXXX")"
    printf '%s\n' "$version" > "$temporary"
    mv -T -- "$temporary" "$pending"
}

lock_native() {
    [ "$EUID" -eq 0 ] || die "Run as root (sudo proxmotion upgrade)."
    [ ! -L "$PREFIX" ] || die "$PREFIX must be a real directory."
    [ -d "$PREFIX" ] || install -d -m 0755 "$PREFIX"
    [ -z "$(find "$PREFIX" -maxdepth 0 \( ! -user root -o -perm /022 \) -print)" ] \
        || die "$PREFIX must be owned by root and writable only by root."
    # Lock the root-owned directory itself. Neither command can replace the lock inode.
    if [ -n "${PROXMOTION_INSTALLER_HANDOVER:-}" ]; then
        [ "$PROXMOTION_INSTALLER_HANDOVER/installer/install.sh" = "$INSTALLER_SCRIPT" ] \
            && [ /proc/self/fd/9 -ef "$PREFIX" ] \
            || die "Invalid installer handover or missing native lock. Rerun sudo proxmotion upgrade."
        # exec preserves this open file description and its flock. Reopening fd 9
        # would release the lock (or contend with an inherited copy in a child).
    else
        exec 9<"$PREFIX"
    fi
    flock -n 9 || die "Another native installation or upgrade is running."
}

handover_release_installer() {
    cmp -s "$INSTALLER_SCRIPT" "$release/installer/install.sh" && return 0
    [ -z "${PROXMOTION_INSTALLER_HANDOVER:-}" ] \
        || die "Installer handover loop detected. Rerun sudo proxmotion upgrade."
    log "Continuing with the installer from Proxmotion $version"
    # EXIT traps do not run on exec. Remove only the download workspace here,
    # before any maintenance or backup begins; the verified release stays put.
    if [ -n "${work:-}" ]; then rm -rf -- "$work"; fi
    trap - EXIT
    export PROXMOTION_INSTALLER_HANDOVER="$release"
    exec bash "$release/installer/install.sh" "$@"
}

parse_options() {
    while [ "$#" -gt 0 ]; do
        case "$1" in
            --with-agent) with_agent=1; without_agent=0; shift ;;
            --without-agent) without_agent=1; with_agent=0; shift ;;
            --domain) domain="${2:-}"; shift 2 ;;
            --download-domain) download_domain="${2:-}"; shift 2 ;;
            --email) email="${2:-}"; shift 2 ;;
            --letsencrypt) letsencrypt=1; shift ;;
            --version) version="${2:-}"; shift 2 ;;
            --archive) archive="${2:-}"; shift 2 ;;
            --admin-name) admin_name="${2:-}"; shift 2 ;;
            --admin-email) admin_email="${2:-}"; shift 2 ;;
            -h|--help) usage; exit 0 ;;
            *) usage >&2; die "Unknown option: $1" ;;
        esac
    done
}

# Earlier runs' choices, unless given again.
load_saved_options() {
    local file="$PREFIX/shared/installer.conf" key value

    [ -f "$file" ] || return 0

    while IFS='=' read -r key value; do
        case "$key" in
            domain) [ -n "$domain" ] || domain="$value" ;;
            download_domain) [ -n "$download_domain" ] || download_domain="$value" ;;
            email) [ -n "$email" ] || email="$value" ;;
            letsencrypt) [ "$letsencrypt" = 1 ] || letsencrypt="$value" ;;
        esac
    done < "$file"
}

check_options() {
    # Given over a saved name, so load_saved_options must not see it as empty.
    if [ "$download_domain" = none ]; then
        download_domain=""
        download_domain_removed=1
    fi

    if [ -n "$domain" ] && ! [[ "$domain" =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$ ]]; then
        die "--domain must be a lowercase host name such as panel.example.com."
    fi

    if [ -n "$download_domain" ]; then
        [ -n "$domain" ] || die "--download-domain needs --domain."
        [ "$download_domain" != "$domain" ] || die "--download-domain must differ from --domain."
        [[ "$download_domain" =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$ ]] \
            || die "--download-domain must be a lowercase host name such as mirror.example.com."
    fi

    if [ "$letsencrypt" = 1 ]; then
        [ -n "$domain" ] || die "--letsencrypt needs --domain."
        [[ "$email" =~ ^[^@[:space:]]+@[^@[:space:]]+\.[^@[:space:]]+$ ]] || die "--letsencrypt needs --email with a valid address."
    fi

    if [ -n "$version" ] && ! version_is_valid "$version"; then
        die "--version must look like 1.2.3."
    fi

    if [ -n "$admin_name" ] || [ -n "$admin_email" ]; then
        if [ -z "$admin_name" ] || [ -z "$admin_email" ]; then
            die "Give both --admin-name and --admin-email."
        fi
    elif [ ! -L "$PREFIX/current" ] && [ ! -t 0 ]; then
        # Found out now rather than after every package is installed (e.g. curl … | bash).
        die "Without a terminal to ask in, the first install needs --admin-name and --admin-email."
    fi

    if [ -n "$archive" ]; then
        [ -f "$archive" ] || die "The archive $archive does not exist."
        # main() changes to / next: a relative path would no longer be found.
        archive="$(readlink -f "$archive")"
    fi
}

check_system() {
    [ "$(id -u)" -eq 0 ] || die "Run the installer as root (sudo bash install.sh …)."
    [ -r /etc/os-release ] || die "Unknown operating system: /etc/os-release is missing."

    # shellcheck source=/dev/null
    . /etc/os-release

    case "${ID:-}:${VERSION_ID:-}" in
        debian:12|debian:13|ubuntu:22.04|ubuntu:24.04) ;;
        *) die "Supported are Debian 12 and 13 and Ubuntu 22.04 and 24.04, not ${PRETTY_NAME:-this system}." ;;
    esac

    os_id="$ID"
    os_codename="${VERSION_CODENAME:-}"
    [ -n "$os_codename" ] || die "/etc/os-release has no VERSION_CODENAME."

    case "$(dpkg --print-architecture)" in
        amd64|arm64) ;;
        *) die "Supported are amd64 and arm64." ;;
    esac
}

add_repository() {
    local name="$1" key_url="$2" line="$3"
    local keyring="/etc/apt/keyrings/$name.gpg" list="/etc/apt/sources.list.d/$name.list"

    # Moved into place only when complete.
    if [ ! -f "$keyring" ]; then
        curl -fsSL "$key_url" | gpg --dearmor --yes -o "$keyring.new"
        chmod 0644 "$keyring.new"
        mv -f "$keyring.new" "$keyring"
    fi

    printf 'deb [signed-by=%s] %s\n' "$keyring" "$line" > "$list"
}

# Installers before 1.1.0 left an empty key behind when its download failed. apt then refuses
# every update, so such a repository is taken away and added again.
drop_keyless_repositories() {
    local name
    for name in sury-php mariadb nodesource; do
        if [ -f "/etc/apt/keyrings/$name.gpg" ] && [ ! -s "/etc/apt/keyrings/$name.gpg" ]; then
            rm -f "/etc/apt/keyrings/$name.gpg" "/etc/apt/sources.list.d/$name.list"
        fi
    done
}

install_packages() {
    log "Installing packages"
    export DEBIAN_FRONTEND=noninteractive

    drop_keyless_repositories
    apt-get update -q
    apt-get install -y -q --no-install-recommends ca-certificates curl gnupg python3 libseccomp2
    install -d -m 0755 /etc/apt/keyrings

    # PHP 8.4: Ondřej Surý's packages, the same builds on Debian and Ubuntu.
    if [ "$os_id" = debian ]; then
        add_repository sury-php https://packages.sury.org/php/apt.gpg "https://packages.sury.org/php/ $os_codename main"
    elif [ ! -f "/etc/apt/sources.list.d/ondrej-ubuntu-php-$os_codename.list" ] && [ ! -f "/etc/apt/sources.list.d/ondrej-ubuntu-php-$os_codename.sources" ]; then
        apt-get install -y -q --no-install-recommends software-properties-common
        add-apt-repository -y ppa:ondrej/php
    fi

    # Ubuntu 22.04 has MariaDB 10.6; the panel needs 10.11 or newer (MariaDB's 11.4 LTS).
    if [ "$os_id:$os_codename" = ubuntu:jammy ]; then
        add_repository mariadb https://supplychain.mariadb.com/mariadb-keyring-2019.gpg "https://dlm.mariadb.com/repo/mariadb-server/11.4/repo/ubuntu jammy main"
    fi

    # Node.js for the console proxy; the distributions' own are older than it needs.
    add_repository nodesource https://deb.nodesource.com/gpgkey/nodesource-repo.gpg.key "https://deb.nodesource.com/node_$NODE_MAJOR.x nodistro main"

    local packages=(
        nginx mariadb-server redis-server nodejs
        "php$PHP_VERSION-fpm" "php$PHP_VERSION-cli" "php$PHP_VERSION-mysql" "php$PHP_VERSION-redis"
        "php$PHP_VERSION-intl" "php$PHP_VERSION-zip" "php$PHP_VERSION-bcmath" "php$PHP_VERSION-mbstring"
        "php$PHP_VERSION-xml" "php$PHP_VERSION-curl" "php$PHP_VERSION-sqlite3"
        "php$PHP_VERSION-smbclient"
    )
    [ "$letsencrypt" = 1 ] && packages+=(certbot)

    apt-get update -q
    apt-get install -y -q --no-install-recommends "${packages[@]}"
    systemctl enable --now mariadb redis-server nginx "php$PHP_VERSION-fpm"
}

# Extensions that earlier installs lack; upgrades install no packages otherwise: SQLite for
# test restores of panel backups (docs/adr/0068 §6), smbclient for copies to Windows and NAS
# shares (docs/adr/0084).
install_php_extensions() {
    local loaded extension missing=()
    loaded="$("/usr/bin/php$PHP_VERSION" -m)"
    for extension in sqlite3 smbclient; do
        grep -qx "$extension" <<< "$loaded" || missing+=("php$PHP_VERSION-$extension")
    done
    [ "${#missing[@]}" -gt 0 ] || return 0
    # They bring the other PHP packages to their own version, and an upgrade from the panel has no
    # terminal to ask about a configuration file the operator changed: theirs stays.
    { apt-get update -q && DEBIAN_FRONTEND=noninteractive apt-get install -y -q --no-install-recommends \
        -o Dpkg::Options::=--force-confdef -o Dpkg::Options::=--force-confold "${missing[@]}"; } \
        || log "PHP extensions could not be installed. Test restores of panel backups and copies to Windows or NAS shares need them: run apt-get install ${missing[*]}."
}

create_user() {
    if ! id "$APP_USER" > /dev/null 2>&1; then
        log "Creating the system user $APP_USER"
        useradd --system --home-dir "$PREFIX" --no-create-home --shell /usr/sbin/nologin "$APP_USER"
    fi

    install -d -m 0755 "$PREFIX" "$PREFIX/releases"
    install -d -m 0750 -o root -g "$APP_USER" "$PREFIX/shared"
}

require_release_files() {
    local tree="$1"
    [ -d "$tree" ] && [ ! -L "$tree" ] && [ ! -L "$tree/panel" ] \
        && [ -f "$tree/panel/VERSION" ] && [ ! -L "$tree/panel/VERSION" ] \
        && [ "$(tr -d '[:space:]' < "$tree/panel/VERSION")" = "$version" ] \
        && [ -f "$tree/panel/vendor/autoload.php" ] && [ -f "$tree/installer/install.sh" ] \
        || die "The release at $tree is incomplete. Inspect it before retrying."
}

# The release to install: --archive, --version, or the latest one on GitHub.
fetch_release() {
    # What a killed run left behind; the installer's lock keeps other runs out.
    rm -rf -- "${PREFIX:?}/releases/".download.*
    # Keep the unpacked tree on the release filesystem for an atomic move.
    work="$(mktemp -d "$PREFIX/releases/.download.XXXXXX")"
    trap 'rm -rf "$work"' EXIT

    if [ -z "$archive" ]; then
        if [ -z "$version" ]; then
            version="$(latest_version)"
        fi

        local base="https://github.com/$REPOSITORY/releases/download/v$version/proxmotion-$version.tar.gz"
        log "Downloading Proxmotion $version"
        download_archive "$work/proxmotion-$version.tar.gz" "$base" \
            || die "Could not download Proxmotion $version."
        release_curl --max-time 60 -o "$work/proxmotion-$version.tar.gz.sha256" "$base.sha256" \
            || die "Could not download the checksum for Proxmotion $version."
        local expected actual
        read -r expected _ < "$work/proxmotion-$version.tar.gz.sha256" || die "Invalid release checksum."
        [[ "$expected" =~ ^[0-9a-fA-F]{64}$ ]] || die "Invalid release checksum."
        actual="$(sha256sum < "$work/proxmotion-$version.tar.gz")"
        [ "${actual%% *}" = "${expected,,}" ] || die "The download does not match its checksum."
        archive="$work/proxmotion-$version.tar.gz"
    fi

    if [ "$managed_upgrade" = 1 ]; then
        # An operator who trusts no key still upgrades by hand, on the checksum alone. The host
        # agent never gets here then: it verifies the release first, which needs a key.
        local signers
        signers="$(release_signers)"
        if [ -L "$signers" ] || signers_hold_a_key "$signers"; then
            verify_release_signature "$archive"
        else
            log "No release signing key is trusted on this host: only the checksum was checked."
        fi
    fi
    tar --extract --gzip --no-same-owner --no-same-permissions --file="$archive" --directory="$work"
    local unpacked
    unpacked="$(find "$work" -mindepth 1 -maxdepth 1 -type d -name 'proxmotion-*' | head -n 1)"
    if [ -z "$unpacked" ] || [ -L "$unpacked/panel" ] || [ -L "$unpacked/panel/VERSION" ] \
        || [ ! -f "$unpacked/panel/VERSION" ]; then
        die "$archive is not a Proxmotion release archive."
    fi

    local archived
    archived="$(tr -d '[:space:]' < "$unpacked/panel/VERSION")"
    version_is_valid "$archived" || die "The archive holds an invalid version."
    [ -z "$version" ] || [ "$version" = "$archived" ] || die "The archive holds version $archived, not $version."
    version="$archived"

    release="$PREFIX/releases/$version"
    require_release_files "$unpacked"

    if [ -e "$release" ] || [ -L "$release" ]; then
        require_release_files "$release"
        log "Proxmotion $version is unpacked already"
    else
        log "Unpacking Proxmotion $version"
        # Build metadata, not part of the panel (0.1.0's archive carried it).
        rm -f "$unpacked/provenance.json" "$unpacked/sbom.spdx.json"
        # Root owns the code; the panel's user must read all of it. 0.1.0's archive had
        # its top directory at 0700, which left the panel unable to start.
        chown -R root:root "$unpacked"
        chmod -R u=rwX,go=rX "$unpacked"
        mv -T "$unpacked" "$release"
    fi

    # Also repairs a release unpacked from such an archive by an earlier run.
    chmod 0755 "$release"
}

# What every release shares: .env and storage/. The panel may write storage/ and its
# release's bootstrap/cache/, nothing else; .env is readable only.
link_shared() {
    local shared="$PREFIX/shared"

    # Given to the panel's user only once, when it is created: later runs never
    # follow, as root, links the panel's user could have placed inside it.
    if [ ! -d "$shared/storage" ]; then
        cp -a "$release/panel/storage" "$shared/storage"
        chown -R "$APP_USER:$APP_USER" "$shared/storage"
    fi
    as_app install -d "$shared/storage/app/private" "$shared/storage/framework/cache/data" \
        "$shared/storage/framework/sessions" "$shared/storage/framework/views" "$shared/storage/logs"
    chown -R "$APP_USER:$APP_USER" "$release/panel/bootstrap/cache"

    rm -rf "$release/panel/storage"
    ln -sfn "$shared/storage" "$release/panel/storage"
    ln -sfn "$shared/.env" "$release/panel/.env"
}

random() { head -c "$1" /dev/urandom | od -An -tx1 | tr -d ' \n'; }

# The host part of APP_URL without --domain: the first IPv4 address, else the first IPv6
# one in brackets, else localhost (hostname -I may list IPv6 first, or nothing).
server_address() {
    local address

    for address in $(hostname -I 2> /dev/null); do
        [[ "$address" == *.* ]] && { printf '%s' "$address"; return; }
    done

    for address in $(hostname -I 2> /dev/null); do
        [[ "$address" == *:* ]] && { printf '[%s]' "$address"; return; }
    done

    printf 'localhost'
}

# The local Redis of a first install: loopback only and a password, in a drop-in that
# redis.conf includes once. Upgrades never call it, so a Redis set up by hand stays as it is.
configure_redis_auth() {
    local password="$1" conf=/etc/redis/redis.conf dropin=/etc/redis/proxmotion.conf bind='127.0.0.1 ::1'

    [ -f "$conf" ] || { log "Not configuring Redis: $conf does not exist"; return 0; }

    # Redis 6.2 and later skip an address that cannot be bound (IPv6 turned off) with "-".
    if grep -Eq 'v=([7-9]|[1-9][0-9]+)\.|v=6\.([2-9]|[1-9][0-9])\.' <<< "$(redis-server --version 2> /dev/null)"; then
        bind='127.0.0.1 -::1'
    fi

    # This stack never imports serialized keys; disable both restore commands (CVE-2026-156562).
    ( umask 077; printf 'bind %s\nrequirepass %s\nrename-command RESTORE ""\nrename-command RESTORE-ASKING ""\n' "$bind" "$password" > "$dropin" )
    chown root:redis "$dropin"
    chmod 0640 "$dropin"

    grep -qxF "include $dropin" "$conf" || printf '\n# Proxmotion (install.sh)\ninclude %s\n' "$dropin" >> "$conf"
    systemctl restart redis-server
}

# On the first run only: the database, its user and .env. Later runs never touch .env.
write_environment() {
    local env="$PREFIX/shared/.env"

    if [ -f "$env" ]; then
        # --letsencrypt added on a later run: the panel's address and cookies follow it.
        if [ "$letsencrypt" = 1 ]; then
            sed -i -e "s|^APP_URL=.*|APP_URL=https://$domain|" \
                -e "s|^SESSION_SECURE_COOKIE=.*|SESSION_SECURE_COOKIE=true|" "$env"
        fi
        return
    fi

    log "Creating the database and $env"
    local db_password redis_password url
    db_password="$(random 24)"
    redis_password="$(random 32)"
    configure_redis_auth "$redis_password"

    mariadb <<SQL
CREATE DATABASE IF NOT EXISTS proxmotion CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS 'proxmotion'@'localhost' IDENTIFIED BY '$db_password';
ALTER USER 'proxmotion'@'localhost' IDENTIFIED BY '$db_password';
CREATE USER IF NOT EXISTS 'proxmotion'@'127.0.0.1' IDENTIFIED BY '$db_password';
ALTER USER 'proxmotion'@'127.0.0.1' IDENTIFIED BY '$db_password';
SQL

    if [ "$letsencrypt" = 1 ]; then
        url="https://$domain"
    elif [ -n "$domain" ]; then
        url="http://$domain"
    else
        url="http://$(server_address)"
    fi

    umask 027
    cat > "$env" <<ENV
# Proxmotion (docs/guides/native-install.md), written by install.sh on the first install and
# never changed by it again. Only what the panel needs to start: everything else is set in the panel.
APP_NAME=Proxmotion
APP_ENV=production
APP_KEY=base64:$(head -c 32 /dev/urandom | base64)
# Encrypts panel backups (docs/adr/0068): keep a copy with APP_KEY outside this server.
PROXMOTION_BACKUP_KEY=base64:$(head -c 32 /dev/urandom | base64)
APP_DEBUG=false
APP_URL=$url
APP_LOCALE=en
APP_FALLBACK_LOCALE=en
# install.sh puts the panel into maintenance mode during upgrades through this file driver.
APP_MAINTENANCE_DRIVER=file

LOG_CHANNEL=daily
LOG_LEVEL=info

DB_CONNECTION=mariadb
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=proxmotion
DB_USERNAME=proxmotion
DB_PASSWORD=$db_password

SESSION_DRIVER=redis
SESSION_ENCRYPT=true
SESSION_SECURE_COOKIE=$([ "$letsencrypt" = 1 ] && echo true || echo false)
CACHE_STORE=redis
QUEUE_CONNECTION=redis
REDIS_CLIENT=phpredis
REDIS_HOST=127.0.0.1
REDIS_PASSWORD=$redis_password
REDIS_PORT=6379

# A TLS proxy in front of nginx: its addresses (docs/adr/0054). Empty when nginx faces the internet.
TRUSTED_PROXIES=

BROADCAST_CONNECTION=reverb
REVERB_APP_ID=$(random 4)
REVERB_APP_KEY=$(random 10)
REVERB_APP_SECRET=$(random 20)
REVERB_HOST=127.0.0.1
REVERB_PORT=8080
REVERB_SCHEME=http
REVERB_PUBLIC_HOST=
REVERB_PUBLIC_PORT=
REVERB_PUBLIC_SCHEME=

CONSOLE_PROXY_SECRET=$(random 32)
# Browser console origins (comma-separated). Defaults to APP_URL.
# CONSOLE_PROXY_ALLOWED_ORIGINS=

PROXMOTION_REQUIRE_ADMIN_2FA=true
ENV
    umask 022
    chown "root:$APP_USER" "$env"
    chmod 0640 "$env"
}

# What the panel's database user may do: read and write rows, and change the schema for
# migrations. Nothing else, so an injected query could not add triggers, events, routines
# or views, or read files. Applied on every run, so older installs lose the rest too.
readonly DB_PRIVILEGES="SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, DROP, INDEX, REFERENCES"

db_user_exists() {
    [ "$(mariadb -N -B -e "SELECT COUNT(*) FROM mysql.user WHERE User = 'proxmotion' AND Host = '$1'")" = 1 ]
}

grant_database_privileges() {
    # Only the user this installer created; a panel moved to another database keeps its grants.
    db_user_exists localhost || return 0

    # The panel connects to 127.0.0.1 (DB_HOST), which matches 'localhost' only while
    # MariaDB resolves names: with skip-name-resolve it needs a user of its own. Older
    # installs get it here, with the password the panel uses.
    if ! db_user_exists 127.0.0.1; then
        local password
        password="$(sed -n 's/^DB_PASSWORD=//p' "$PREFIX/shared/.env" | tail -n 1)"

        case "$password" in
            '' | *[!A-Za-z0-9]*)
                log "Not adding the database user proxmotion@127.0.0.1: DB_PASSWORD in $PREFIX/shared/.env is not one install.sh can use"
                ;;
            *)
                # On standard input, so the password never shows in the process list.
                mariadb <<SQL
CREATE USER 'proxmotion'@'127.0.0.1' IDENTIFIED BY '$password';
SQL
                ;;
        esac
    fi

    local host
    for host in localhost 127.0.0.1; do
        db_user_exists "$host" || continue

        mariadb <<SQL
REVOKE ALL PRIVILEGES, GRANT OPTION FROM 'proxmotion'@'$host';
GRANT $DB_PRIVILEGES ON proxmotion.* TO 'proxmotion'@'$host';
SQL
    done
}

save_options() {
    printf 'domain=%s\ndownload_domain=%s\nemail=%s\nletsencrypt=%s\n' "$domain" "$download_domain" "$email" "$letsencrypt" > "$PREFIX/shared/installer.conf"
}

render() {
    # Without IPv6 in the kernel, nginx refuses to start on a [::] listen line.
    local ipv6=()
    [ -f /proc/net/if_inet6 ] || ipv6=(-e '/^[[:space:]]*listen \[::\]/d')
    sed -e "s|@PREFIX@|$PREFIX|g" -e "s|@PHP_VERSION@|$PHP_VERSION|g" \
        -e "s|@DOMAIN@|$domain|g" -e "s|@SERVER_NAME@|${domain:-_}${download_domain:+ $download_domain}|g" "${ipv6[@]}" "$1" > "$2"
}

configure_services() {
    local templates="$release/installer"

    log "Configuring php-fpm, nginx and the systemd units"
    render "$templates/php-fpm.conf" "/etc/php/$PHP_VERSION/fpm/pool.d/proxmotion.conf"

    # Give the console proxy its secret and the public browser origins, not the rest of .env.
    local secret allowed_origins
    secret="$(sed -n 's/^CONSOLE_PROXY_SECRET=//p' "$PREFIX/shared/.env" | tail -n 1)"
    allowed_origins="$(sed -n 's/^CONSOLE_PROXY_ALLOWED_ORIGINS=//p' "$PREFIX/shared/.env" | tail -n 1)"
    allowed_origins="${allowed_origins%$'\r'}"
    case "$allowed_origins" in
        ''|'""'|"''") allowed_origins="$(sed -n 's/^APP_URL=//p' "$PREFIX/shared/.env" | tail -n 1)" ;;
    esac
    secret="${secret%$'\r'}"
    case "$secret" in
        \"*\") secret="${secret#\"}"; secret="${secret%\"}" ;;
        \'*\') secret="${secret#\'}"; secret="${secret%\'}" ;;
    esac
    allowed_origins="${allowed_origins%$'\r'}"
    case "$allowed_origins" in
        \"*\") allowed_origins="${allowed_origins#\"}"; allowed_origins="${allowed_origins%\"}" ;;
        \'*\') allowed_origins="${allowed_origins#\'}"; allowed_origins="${allowed_origins%\'}" ;;
    esac
    if [ -z "${allowed_origins//[[:space:],]/}" ]; then
        printf '\nWarning: console proxy ALLOWED_ORIGINS is empty; the console proxy will refuse to start in production. Set CONSOLE_PROXY_ALLOWED_ORIGINS or APP_URL in %s/shared/.env, then rerun this installer.\n' "$PREFIX" >&2
    fi
    install -m 0640 -o root -g "$APP_USER" /dev/null "$PREFIX/shared/console-proxy.env"
    printf 'CONSOLE_PROXY_SECRET=%s\nALLOWED_ORIGINS=%s\n' "$secret" "$allowed_origins" > "$PREFIX/shared/console-proxy.env"

    install -d /var/www/letsencrypt
    render "$templates/nginx/panel.conf" /etc/nginx/snippets/proxmotion-panel.conf
    render "$templates/nginx/internal.conf" /etc/nginx/sites-available/proxmotion-internal
    if [ "$letsencrypt" = 1 ] && [ -f "/etc/letsencrypt/live/$domain/fullchain.pem" ]; then
        render "$templates/nginx/site-https.conf" /etc/nginx/sites-available/proxmotion
    else
        render "$templates/nginx/site-http.conf" /etc/nginx/sites-available/proxmotion
    fi
    ln -sfn /etc/nginx/sites-available/proxmotion /etc/nginx/sites-enabled/proxmotion
    ln -sfn /etc/nginx/sites-available/proxmotion-internal /etc/nginx/sites-enabled/proxmotion-internal
    # The panel is the host's default site.
    rm -f /etc/nginx/sites-enabled/default

    local unit
    for unit in "$templates"/systemd/*.service; do
        # Releases before 1.0.8 keep the agent's unit here. The agent is opt-in: install_agent.
        [ "$(basename "$unit")" != proxmotion-agent.service ] || continue
        render "$unit" "/etc/systemd/system/$(basename "$unit")"
    done

    nginx -t -q || die "nginx refused the configuration (nginx -t says why)."
    systemctl daemon-reload
    systemctl reload "php$PHP_VERSION-fpm" nginx
}

# No name needs no certificate.
certificate_covers() {
    [ -z "$1" ] && return 0
    [ -f "/etc/letsencrypt/live/$domain/fullchain.pem" ] \
        && [[ "$(openssl x509 -in "/etc/letsencrypt/live/$domain/fullchain.pem" -noout -checkhost "$1")" == *"does match"* ]]
}

obtain_certificate() {
    [ "$letsencrypt" = 1 ] || return 0
    # A removed name must leave the certificate, or its renewal fails once DNS drops it.
    [ "$download_domain_removed" = 0 ] && certificate_covers "$domain" && certificate_covers "$download_domain" && return 0

    log "Getting a Let's Encrypt certificate for $domain${download_domain:+ and $download_domain}"
    certbot certonly --webroot -w /var/www/letsencrypt --cert-name "$domain" --renew-with-new-domains \
        -d "$domain" ${download_domain:+-d "$download_domain"} -m "$email" \
        --agree-tos --non-interactive --deploy-hook "systemctl reload nginx" \
        || certificate_covers "$domain" \
        || die "certbot could not get a certificate: $domain${download_domain:+ and $download_domain} must point to this server and port 80 be reachable."
    # The panel works without the second name: an upgrade must not stop for it.
    certificate_covers "$download_domain" \
        || printf '\nWarning: no certificate for %s yet. It must point to this server and port 80 be reachable; then run this installer again.\n' "$download_domain" >&2

    render "$release/installer/nginx/site-https.conf" /etc/nginx/sites-available/proxmotion
    nginx -t -q || die "nginx refused the HTTPS configuration (nginx -t says why)."
    systemctl reload nginx
}

switch_to_release() {
    ln -sfn "$release" "$PREFIX/current.new"
    mv -T "$PREFIX/current.new" "$PREFIX/current"
    # The pool drops its opcache and realpath cache of the previous release.
    systemctl reload "php$PHP_VERSION-fpm"
}

start_units() {
    systemctl enable --quiet proxmotion-worker proxmotion-scheduler proxmotion-reverb proxmotion-console-proxy
    # Started on the current release; a running worker ends after its job (queue:restart).
    systemctl restart proxmotion-scheduler proxmotion-console-proxy
    systemctl start proxmotion-worker proxmotion-reverb
}

install_upgrade_command() {
    local temporary
    temporary="$(mktemp "$UPGRADE_COMMAND.XXXXXX")"
    install -m 0755 "$release/installer/install.sh" "$temporary"
    mv -T "$temporary" "$UPGRADE_COMMAND"
}

# The host agent's keys, which an operator may change; without the agent, those the installed
# release came with.
release_signers() {
    if [ -e "$AGENT_SIGNERS" ] || [ -L "$AGENT_SIGNERS" ]; then
        printf '%s\n' "$AGENT_SIGNERS"
    else
        printf '%s\n' "$PREFIX/current/installer/release-signers"
    fi
}

signers_hold_a_key() {
    [ -f "$1" ] && grep -qE '^[[:space:]]*[^#[:space:]]' "$1"
}

verify_release_signature() {
    local artifact="$1" asset="${2:-proxmotion-$version.tar.gz}" signature="$1.sig" signers
    signers="$(release_signers)"
    signers_hold_a_key "$signers" && [ ! -L "$signers" ] \
        && [ -z "$(find "$signers" -maxdepth 0 \( ! -user root -o -perm /022 \) -print)" ] \
        || die "No trusted release signing keys in $signers, or others may change that file."
    command -v ssh-keygen >/dev/null || die "Verifying the signature needs ssh-keygen. Run apt-get install openssh-client and retry."
    release_curl --max-time 60 --max-filesize 16384 -o "$signature" \
        "https://github.com/$REPOSITORY/releases/download/v$version/$asset.sig" \
        || die "The release is unsigned."
    ssh-keygen -Y verify -f "$signers" -I proxmotion-release -n proxmotion-release -s "$signature" \
        < "$artifact" >/dev/null 2>&1 || die "Release signature verification failed."
}

verify_remote_release() {
    if [ -z "$version" ] || ! version_is_valid "$version"; then die "A release version is required."; fi
    work="$(mktemp -d)"
    trap 'rm -rf -- "$work"' EXIT
    # Only the signed checksum file: the upgrade itself verifies the archive's own signature.
    release_curl --max-time 60 --max-filesize 4096 -o "$work/release.sha256" \
        "https://github.com/$REPOSITORY/releases/download/v$version/proxmotion-$version.tar.gz.sha256" \
        || die "Release download failed."
    verify_release_signature "$work/release.sha256" "proxmotion-$version.tar.gz.sha256"
    rm -rf -- "$work"
    trap - EXIT
}

# The release's signed list of its images (docs/adr/0072), as "name digest" lines in $work/images.
fetch_image_digests() {
    if [ -z "$version" ] || ! version_is_valid "$version"; then die "A release version is required."; fi
    release_curl --max-time 60 --max-filesize 65536 -o "$work/images.json" \
        "https://github.com/$REPOSITORY/releases/download/v$version/images.json" \
        || die "The release has no signed list of its images."
    verify_release_signature "$work/images.json" images.json
    python3 -I -B -c '
import json, re, sys
data = json.load(sys.stdin)
assert data["format"] == 1 and data["version"] == sys.argv[1]
for name, digest in data["images"].items():
    assert re.fullmatch(r"[a-z0-9-]+", name) and re.fullmatch(r"sha256:[0-9a-f]{64}", digest)
    print(name, digest)
' "$version" < "$work/images.json" > "$work/images" 2> /dev/null \
        || die "The list of images of $version is not valid."
}

# Every image of the panel that this project would run is the one the release was signed with.
check_image_digests() {
    local reference name digest checked=0
    while IFS= read -r reference; do
        name="${reference##*/}"
        name="${name%%:*}"
        case "$name" in proxmotion|proxmotion-*) ;; *) continue ;; esac
        digest="$(sed -n "s/^$name //p" "$work/images")"
        [ -n "$digest" ] || die "The release does not list the image $name."
        docker image inspect --format '{{range .RepoDigests}}{{println .}}{{end}}' "$reference" \
            | grep "@$digest\$" > /dev/null || die "The image $reference is not the one of the release."
        checked=$((checked + 1))
    done < <(compose_for_version "$version" config --images | sort -u)
    [ "$checked" -ge 3 ] || die "The images of this project could not be checked."
}

# An operator's trust configuration is never overwritten on upgrade, also not one emptied
# on purpose. Only the untouched placeholder of 1.0.8-beta.2, which shipped without a key,
# gives way to the project's key.
release_signers_replaceable() {
    local signers="$1"
    if [ ! -e "$signers" ] && [ ! -L "$signers" ]; then return 0; fi
    [ -f "$signers" ] && [ ! -L "$signers" ] \
        && grep -q '^# No trusted keys are shipped yet\.' "$signers" \
        && ! signers_hold_a_key "$signers"
}

remove_agent() {
    # Also without its unit file: systemd keeps running a service whose file was deleted.
    systemctl stop proxmotion-agent 2>/dev/null || true
    if [ -f "$AGENT_UNIT" ]; then
        systemctl disable --quiet proxmotion-agent || true
        rm -f -- "$AGENT_UNIT"
        systemctl daemon-reload
    fi
    rm -f -- "$AGENT_PROGRAM"
    # Keys the administrator changed stay: they also decide what `proxmotion upgrade` accepts.
    # The shipped ones go, so that later upgrades follow the keys of the installed release.
    if cmp -s "$release/installer/release-signers" "$AGENT_SIGNERS"; then rm -f -- "$AGENT_SIGNERS"; fi
}

# The agent runs as root, so it is installed only when asked for. Its program says that it was;
# the unit alone does not, since the host commands of 1.0.7 and older wrote every unit they found.
install_agent() {
    if [ "$without_agent" = 1 ] || { [ "$with_agent" = 0 ] && [ ! -f "$AGENT_PROGRAM" ]; }; then
        remove_agent
        return 0
    fi
    [ "$with_agent" = 1 ] \
        || log "The host agent stays installed. To remove it, run install.sh of this release with --without-agent."
    # Minimal images and containers lack it; the agent verifies signatures with it. A failure must
    # not end an upgrade here: the panel is still closed, and only updates from the panel need it.
    if ! command -v ssh-keygen >/dev/null \
        && ! { apt-get update -q && DEBIAN_FRONTEND=noninteractive apt-get install -y -q --no-install-recommends openssh-client; }; then
        log "openssh-client could not be installed. Updates from the panel need it: run apt-get install openssh-client."
    fi
    install -d -m 0755 -o root -g root /usr/local/lib/proxmotion-agent
    install -d -m 0700 -o root -g root /var/lib/proxmotion-agent
    local temporary
    temporary="$(mktemp "$AGENT_PROGRAM.XXXXXX")"
    install -m 0755 -o root -g root "$release/installer/agent.py" "$temporary"
    mv -T "$temporary" "$AGENT_PROGRAM"
    if release_signers_replaceable "$AGENT_SIGNERS"; then
        install -m 0644 -o root -g root "$release/installer/release-signers" "$AGENT_SIGNERS"
    fi
    local unit="$release/installer/agent/proxmotion-agent.service"
    # Releases before 1.0.8 keep it with the other units.
    [ -f "$unit" ] || unit="$release/installer/systemd/proxmotion-agent.service"
    install -m 0644 -o root -g root "$unit" "$AGENT_UNIT"
    systemctl daemon-reload
    systemctl enable --quiet proxmotion-agent
    systemctl restart proxmotion-agent
}

backup_native_database() {
    local current="$1" backup
    # Inspect resolved configuration as the panel user. Never print its credentials
    # or evaluate the panel's environment file as shell code.
    # shellcheck disable=SC2016 # The dollar signs are PHP variables.
    as_app "/usr/bin/php$PHP_VERSION" -r '
        require $argv[1]."/vendor/autoload.php";
        $app = require $argv[1]."/bootstrap/app.php";
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        $name = config("database.default");
        $db = config("database.connections.".$name, []);
        exit(in_array($name, ["mariadb", "mysql"], true)
            && ($db["host"] ?? null) === "127.0.0.1" && (string) ($db["port"] ?? "") === "3306"
            && ($db["database"] ?? null) === "proxmotion" && empty($db["url"])
            && empty($db["unix_socket"]) && empty($db["read"]) && empty($db["write"]) ? 0 : 1);
    ' "$PREFIX/current/panel" \
        || die "This database is outside the native backup configuration. Back it up and use install.sh --version $version."

    install -d -m 0700 "$PREFIX/backups"
    backup="$(mktemp "$PREFIX/backups/before-$current-to-$version.XXXXXX.sql.partial")"
    if ! mariadb-dump --protocol=socket --single-transaction --quick --databases proxmotion > "$backup"; then
        rm -f -- "$backup"
        die "The database backup failed. Resolve the error before retrying."
    fi
    mv -T "$backup" "${backup%.partial}"
    log "Database backup saved to ${backup%.partial}"
}

# Whether a unit is active, giving one that is still starting (restarted a moment
# ago by the upgrade) up to 15 seconds.
wait_unit_active() {
    local unit="$1" waited=0
    while [ "$(systemctl is-active "$unit" 2>/dev/null)" = activating ] && [ "$waited" -lt 15 ]; do
        sleep 1
        waited=$((waited + 1))
    done
    systemctl is-active --quiet "$unit"
}

# Through nginx and PHP. PHP-FPM was reloaded a moment ago and drops connections for a
# second or two while it starts again, so up to 15 attempts are made.
native_panel_up() {
    local attempt=1
    until [ "$(curl --disable --noproxy '*' --silent --show-error --max-time 15 --output /dev/null \
        --write-out '%{http_code}' http://127.0.0.1:8081/up || true)" = 200 ]; do
        [ "$attempt" -lt 15 ] || return 1
        sleep 1
        attempt=$((attempt + 1))
    done
}

finish_native_upgrade() {
    local framework="$PREFIX/shared/storage/framework"
    wait_unit_active "php$PHP_VERSION-fpm" || die "PHP-FPM is not active. Check systemctl status."
    local unit
    for unit in nginx proxmotion-worker proxmotion-scheduler proxmotion-reverb proxmotion-console-proxy; do
        wait_unit_active "$unit" || die "$unit is not active. Check systemctl status."
    done
    if [ -f "$framework/down" ] && [ ! -f "$framework/proxmotion-upgrade.down" ]; then
        log "The administrator's maintenance mode is still active."
        return
    fi

    artisan "$release" up || die "Could not leave maintenance mode. Check the panel logs, then rerun $rerun_command."
    if ! native_panel_up; then
        artisan "$release" down --retry=60 || die "The HTTP health check failed and maintenance mode could not be restored."
        # Opening the panel removed the marker; it says that this maintenance mode is ours.
        date +%s | as_app tee "$framework/proxmotion-upgrade.down" > /dev/null
        # Newer than the maintenance mode, the record of a rollback still belongs to it.
        [ -z "$rollback_record" ] || touch "$rollback_record"
        die "The HTTP health check failed. Check nginx and panel logs, then rerun $rerun_command."
    fi
    as_app rm -f -- "$framework/proxmotion-upgrade.down"
}

first_install() {
    log "Installing Proxmotion $version"
    local options=(--no-interaction)

    if [ -n "$admin_name" ] || [ -n "$admin_email" ]; then
        options+=("--admin-name=$admin_name" "--admin-email=$admin_email")
    elif [ -t 0 ]; then
        options=()
    fi

    artisan "$release" proxmotion:install "${options[@]}" || die "php artisan proxmotion:install failed (see above). Fix the cause and run the installer again."
    switch_to_release
}

enter_upgrade_maintenance() {
    local active="$1" framework="$PREFIX/shared/storage/framework"
    [ ! -f "$framework/down" ] || return 0
    # This path is writable by the panel user. Create the marker as that user too.
    date +%s | as_app tee "$framework/proxmotion-upgrade.down" > /dev/null
    if ! artisan "$active" down --retry=60; then
        as_app rm -f -- "$framework/proxmotion-upgrade.down"
        die "The panel could not go into maintenance mode."
    fi
}

# The panel closes before the dump, so nothing is written after it that the upgrade
# would leave out of the backup. A failed dump opens it again, unless it was closed
# already (an administrator's maintenance mode stays).
backup_before_upgrade() {
    local current="$1"
    if [ -f "$PREFIX/shared/storage/framework/down" ]; then
        backup_native_database "$current"
        return
    fi

    enter_upgrade_maintenance "$PREFIX/current"
    # die exits the script: the trap reopens the panel (and keeps fetch_release's cleanup).
    trap 'reopen_after_failed_backup; rm -rf "${work:-}"' EXIT
    backup_native_database "$current"
    trap 'rm -rf "${work:-}"' EXIT
}

reopen_after_failed_backup() {
    if artisan "$PREFIX/current" up > /dev/null 2>&1; then
        as_app rm -f -- "$PREFIX/shared/storage/framework/proxmotion-upgrade.down"
        log "The panel is open again; nothing was upgraded."
    else
        log "The panel stays in maintenance mode. Run php artisan up once the backup works."
    fi
}

# Maintenance mode through the shared storage/ before the switch, so neither release
# serves the other's database; proxmotion:upgrade then keeps it (docs/adr/0052 §4).
upgrade() {
    local previous
    previous="$(readlink -f "$PREFIX/current")"
    local closed=0
    # Marks the maintenance mode as the upgrade's own (proxmotion:upgrade reads it too), so a
    # run after a failed one reopens the panel; an administrator's own stays.
    local marker="$PREFIX/shared/storage/framework/proxmotion-upgrade.down"

    if [ "$previous" = "$release" ]; then
        log "Running the upgrade steps of Proxmotion $version again"
    else
        log "Upgrading from $(basename "$previous") to Proxmotion $version"
    fi

    enter_upgrade_maintenance "$previous"
    [ ! -f "$marker" ] || closed=1

    switch_to_release

    # Named, because a rollback without --to takes the newest older release kept, which may be another.
    local options=(--no-interaction) retry="run the installer again" earlier="<the earlier version>"
    [ "$previous" = "$release" ] || earlier="$(basename "$previous")"
    if [ "$managed_upgrade" = 1 ]; then
        options+=(--keep-down)
        retry="rerun sudo proxmotion upgrade --version $version"
    fi
    if ! artisan "$release" proxmotion:upgrade "${options[@]}"; then
        die "The panel stays in maintenance mode. Fix the migration error and $retry, or go back to the previous release and its database with sudo proxmotion rollback --to $earlier."
    fi
    # Again, now that the release's caches are written.
    systemctl reload "php$PHP_VERSION-fpm"

    if [ "$managed_upgrade" = 0 ] && [ "$closed" = 1 ]; then
        artisan "$release" up
        as_app rm -f -- "$marker"
    fi
}

prune_releases() {
    local current old index
    local -a newest=()
    current="$(readlink -f "$PREFIX/current")"

    # Keep the same SemVer ordering as upgrades, including explicitly installed prereleases.
    while IFS= read -r old; do
        version_is_valid "$old" || continue
        for ((index=0; index<${#newest[@]}; index++)); do
            if is_newer "$old" "${newest[index]}"; then
                break
            fi
        done
        newest=("${newest[@]:0:index}" "$old" "${newest[@]:index}")
    done < <(find "$PREFIX/releases" -mindepth 1 -maxdepth 1 -type d -name '[0-9]*' -printf '%f\n')

    for old in "${newest[@]:KEEP_RELEASES}"; do
        [ "$PREFIX/releases/$old" = "$current" ] || rm -rf "${PREFIX:?}/releases/$old"
    done
}

compose_for_version() {
    local target="$1"
    shift
    PROXMOTION_VERSION="$target" docker compose --env-file .env "$@"
}

# Every image of a version that `up` would start, before anything changes.
pull_compose_images() {
    log "Pulling Proxmotion $1 images"
    compose_for_version "$1" pull web nginx console-proxy || die "$2"
    # Only where .env turns the updater on. Releases before 1.0.8-beta.6 have none.
    if compose_for_version "$1" config --services | grep -x updater > /dev/null; then
        compose_for_version "$1" pull updater \
            || die "$2 If $1 has no updater yet, remove COMPOSE_PROFILES=updater from .env, run docker compose --profile updater rm -sf updater, and run this again."
    fi
}

write_compose_version() {
    local temporary
    temporary="$(mktemp .env.proxmotion.XXXXXX)"
    if ! sed -E "s/^[[:space:]]*PROXMOTION_VERSION[[:space:]]*=.*/PROXMOTION_VERSION=$version/" .env > "$temporary" \
        || ! chmod --reference=.env "$temporary" || { [ "$EUID" -eq 0 ] && ! chown --reference=.env "$temporary"; } \
        || ! mv -T -- "$temporary" .env; then
        rm -f -- "$temporary"
        die "Could not replace the Compose .env file."
    fi
}

lock_compose() {
    # Use the directory as the stable lock even when .env is atomically replaced.
    exec 9<.
    flock -n 9 || die "Another upgrade of this Compose project is running."
}

# Through nginx and PHP, as browsers reach it: the containers can be up while the panel fails.
# The web container runs optimize before PHP-FPM starts, so a few seconds of 502 are waited out.
compose_panel_up() {
    local attempt=1
    until compose_for_version "$version" exec -T nginx wget -q -T 15 -O /dev/null http://127.0.0.1/up; do
        [ "$attempt" -lt 15 ] || return 1
        sleep 1
        attempt=$((attempt + 1))
    done
}

upgrade_compose() {
    [ -f .env ] && [ ! -L .env ] || die "Run from the Compose project directory with a regular .env file."
    if ! read_only_command; then lock_compose; fi

    local current installed pending=".proxmotion-upgrade.pending"
    local -a pins
    mapfile -t pins < <(sed -nE 's/^[[:space:]]*PROXMOTION_VERSION[[:space:]]*=[[:space:]]*(.*)$/\1/p' .env)
    [ "${#pins[@]}" -eq 1 ] || die "Set exactly one PROXMOTION_VERSION in .env."
    current="$(sed -E 's/[[:space:]]+#.*$//; s/[[:space:]]+$//' <<< "${pins[0]}")"
    version_is_valid "$current" || die "Set exactly one unquoted PROXMOTION_VERSION in .env."
    installed="$(compose_for_version "$current" exec -T web cat /var/www/panel/VERSION 2>/dev/null)" \
        || installed="unavailable (configured $current)"
    [ -n "$installed" ] || installed="unavailable (configured $current)"
    select_upgrade_target "$current" "$pending" "$installed"

    local signers
    signers="$(release_signers)"
    if [ "$verify_images" = 1 ] || signers_hold_a_key "$signers"; then
        verify_images=1
        work="$(mktemp -d)"
        trap 'rm -rf -- "$work"' EXIT
        fetch_image_digests
    fi
    pull_compose_images "$version" "Could not pull every target image. The Compose version was not changed by this run."
    [ "$verify_images" = 0 ] || check_image_digests
    [ -f "$pending" ] || record_target "$pending"
    # Releases up to 1.0.8-beta.4 record which version runs only in this daily check; the backup the
    # new version takes is filed under it, for a rollback. Their failure changes nothing here.
    compose_for_version "$current" exec -T web php artisan updates:check > /dev/null 2>&1 || true
    write_compose_version
    compose_for_version "$version" up -d --wait \
        || die "Compose could not apply the upgrade. Check docker compose logs migrate, then rerun the upgrade, or go back with proxmotion rollback --compose --to <the earlier version>."
    [ "$(compose_for_version "$version" exec -T web cat /var/www/panel/VERSION)" = "$version" ] \
        || die "The running panel does not report $version. Check the Compose services, then rerun the upgrade."
    compose_panel_up || die "The panel does not answer /up. Check docker compose logs web nginx, then rerun the upgrade."
    rm -f -- "$pending" .proxmotion-rollback.pending
    log "Proxmotion $version is running."
}

# Recovery (docs/adr/0070, docs/guides/panel-recovery.md): back to an earlier release with
# the data it last saw, or a panel backup restored from the host while the panel is down.

parse_recovery_options() {
    local command="$1"
    shift
    while [ "$#" -gt 0 ]; do
        case "$1" in
            --compose) compose_upgrade=1; shift ;;
            --yes) assume_yes=1; shift ;;
            --to)
                [ "$command" = rollback ] || die "Unknown restore option: $1"
                version_is_valid "${2:-}" || die "--to needs a release such as 1.2.3."
                rollback_to="$2"
                shift 2 ;;
            --keep-database)
                [ "$command" = rollback ] || die "Unknown restore option: $1"
                keep_database=1; shift ;;
            -h|--help) usage; exit 0 ;;
            -*) die "Unknown $command option: $1" ;;
            *)
                if [ "$command" != restore ] || [ -n "$restore_archive" ]; then
                    die "Unexpected argument: $1"
                fi
                restore_archive="$1"; shift ;;
        esac
    done
    if [ "$command" = restore ]; then
        [ -n "$restore_archive" ] || die "Use proxmotion restore <archive.pmxbackup> [--compose] [--yes]."
        if [ ! -f "$restore_archive" ] || [ -L "$restore_archive" ]; then
            die "The archive $restore_archive is not a regular file."
        fi
        restore_archive="$(readlink -f "$restore_archive")"
    fi
}

confirm_recovery() {
    printf '\n%s\n' "$1"
    [ "$assume_yes" = 0 ] || return 0
    [ -t 0 ] || die "Run it in a terminal to confirm, or give --yes. Nothing was changed."
    local answer
    read -r -p "Type yes to continue: " answer
    [ "$answer" = yes ] || die "Nothing was changed."
}

# Kept releases older than the installed one, newest first.
older_releases() {
    local current="$1" item index
    local -a found=()
    while IFS= read -r item; do
        version_is_valid "$item" || continue
        is_newer "$current" "$item" || continue
        [ -f "$PREFIX/releases/$item/panel/VERSION" ] || continue
        for ((index=0; index<${#found[@]}; index++)); do
            if is_newer "$item" "${found[index]}"; then
                break
            fi
        done
        found=("${found[@]:0:index}" "$item" "${found[@]:index}")
    done < <(find "$PREFIX/releases" -mindepth 1 -maxdepth 1 -type d -name '[0-9]*' -printf '%f\n')
    [ "${#found[@]}" = 0 ] || printf '%s\n' "${found[@]}"
}

# Whether a release's code has a panel backup restore (1.1.0 and later).
release_restores_backups() {
    [ -f "$1/panel/app/Console/Commands/PanelBackups/RestorePanelBackup.php" ]
}

# Restores a panel backup with the code of the release it is given, for php -r <code> <panel
# directory> <backup>. Releases up to 1.0.8-beta.4 rebuild the schema with db:wipe, which Laravel
# refuses in production without an error: they put the old rows into the newer schema, and the next
# upgrade found no migrations to run and took no backup. The prohibition is lifted for this run.
# shellcheck disable=SC2016 # PHP variables
RESTORE_BACKUP_PHP='
require $argv[1]."/vendor/autoload.php";
$app = require $argv[1]."/bootstrap/app.php";
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();
Illuminate\Support\Facades\DB::prohibitDestructiveCommands(false);
exit($kernel->call("panel-backups:restore", ["backup" => $argv[2], "--force" => true],
    new Symfony\Component\Console\Output\ConsoleOutput));'

restore_release_backup() {
    as_app "/usr/bin/php$PHP_VERSION" -r "$RESTORE_BACKUP_PHP" "$1/panel" "$2"
}

# The mariadb-dump the native upgrade to the next version took of this one.
native_dump_of() {
    find "$PREFIX/backups" -maxdepth 1 -type f -name "before-$1-to-*.sql" -printf '%T@ %p\n' 2>/dev/null \
        | sort -rn | head -n 1 | cut -d' ' -f2-
}

# A rollback that stopped after it switched the version has nothing older to return to: the
# installed version is its target by then. Its record ("<from> <target> <source>", the source a
# panel backup, a .sql dump or "keep") lets the same command finish it, unless the panel was opened
# in the meantime: restoring that backup would then delete what was changed since.
read_pending_rollback() {
    local pending="$1" installed="$2" panel_closed="$3" from="" target="" source=""
    pending_from=""
    pending_source=""
    [ -f "$pending" ] || return 0
    read -r from target source < "$pending" || true
    [ "$target" = "$installed" ] || return 0
    [ -z "$rollback_to" ] || [ "$rollback_to" = "$target" ] || return 0
    if ! version_is_valid "$from" || [ -z "$source" ]; then
        die "The unfinished rollback in $pending cannot be read. Nothing was changed."
    fi
    if ! "$panel_closed" "$pending"; then
        rm -f -- "$pending"
        log "The rollback from $from to $target stopped, but the panel was opened since: it is not resumed."
        return 0
    fi
    pending_from="$from"
    pending_source="$source"
    log "Finishing the rollback from $from to $target"
}

native_panel_closed() {
    local down="$PREFIX/shared/storage/framework/down"
    [ -f "$down" ] && [ ! "$down" -nt "$1" ]
}

compose_panel_closed() {
    ! compose_for_version "$(compose_configured_version)" exec -T nginx wget -q -T 15 -O /dev/null http://127.0.0.1/up 2> /dev/null
}

valid_backup_name() {
    [[ "$1" =~ ^[A-Za-z0-9._-]+\.pmxbackup$ ]] && [[ "$1" != *..* ]]
}

# A native SQL dump created by the root installer under $PREFIX/backups: never a symlink,
# never writable or owned by another user, and never outside $PREFIX/backups.
valid_native_dump() {
    local candidate="$1" backups_root resolved
    [[ "$candidate" == *.sql ]] && [[ "$candidate" != *..* ]] || return 1
    [ -f "$candidate" ] && [ ! -L "$candidate" ] || return 1
    [ -d "$PREFIX/backups" ] && [ ! -L "$PREFIX/backups" ] || return 1
    backups_root="$(realpath -e "$PREFIX/backups" 2>/dev/null)" || return 1
    resolved="$(realpath -e "$candidate" 2>/dev/null)" || return 1
    [ "$(dirname "$resolved")" = "$backups_root" ] || return 1
    find "$backups_root" "$resolved" -maxdepth 0 \( ! -user root -o -perm /022 \) -exec false {} +
}

rollback_native() {
    lock_native
    [ -L "$PREFIX/current" ] || die "A native Proxmotion installation was not found."
    cd /

    local current target backup="" dump="" pending="$PREFIX/rollback.pending" pending_from pending_source
    current="$(tr -d '[:space:]' < "$PREFIX/current/panel/VERSION")"
    version_is_valid "$current" || die "The installed version is invalid: $current"
    target="$rollback_to"
    read_pending_rollback "$pending" "$current" native_panel_closed
    if [ -n "$pending_from" ]; then
        target="$current"
        current="$pending_from"
        # Given now, --keep-database counts more than the source of the first run.
        [ "$keep_database" = 0 ] || pending_source=keep
        case "$pending_source" in
            keep) keep_database=1 ;;
            backup:*)
                backup="${pending_source#backup:}"
                valid_backup_name "$backup" || die "The pending rollback backup name is invalid."
                ;;
            dump:*)
                dump="${pending_source#dump:}"
                valid_native_dump "$dump" || die "The pending rollback database dump is invalid or untrusted."
                ;;
            *.sql)
                dump="$pending_source"
                valid_native_dump "$dump" || die "The pending rollback database dump is invalid or untrusted."
                ;;
            *)
                backup="$pending_source"
                valid_backup_name "$backup" || die "The pending rollback backup name is invalid."
                ;;
        esac
    elif [ -z "$target" ]; then
        target="$(older_releases "$current" | head -n 1)"
        [ -n "$target" ] || die "No release older than $current is kept under $PREFIX/releases. Nothing was changed."
    fi
    is_newer "$current" "$target" || die "$target is not older than the installed $current. Nothing was changed."
    release="$PREFIX/releases/$target"
    [ -d "$release" ] || die "Release $target is not kept under $PREFIX/releases. Install it with install.sh --version $target, then use proxmotion restore. Nothing was changed."
    version="$target"
    require_release_files "$release"

    if [ "$keep_database" = 0 ] && [ -z "$pending_from" ]; then
        if release_restores_backups "$release"; then
            backup="$(artisan "$PREFIX/current" panel-backups:find --kind=pre_update --schema-version="$target" 2> /dev/null)" || backup=""
            if [ -n "$backup" ] && ! valid_backup_name "$backup"; then
                die "The backup name returned by panel-backups:find is invalid."
            fi
        fi
        [ -n "$backup" ] || dump="$(native_dump_of "$target")"
        if [ -n "$dump" ] && ! valid_native_dump "$dump"; then
            die "The database dump $dump is invalid or untrusted."
        fi
        [ -n "$backup" ] || [ -n "$dump" ] \
            || die "No backup of the $target database was found. Nothing was changed. Give --keep-database only if the upgrade to $current ran no migrations."
    fi

    # Older MariaDB clients do not know --sandbox. Check before maintenance, switching versions or dropping data.
    if [ "$keep_database" = 0 ] && [ -n "$dump" ]; then
        local client_help
        if ! client_help="$(mariadb --no-defaults --help 2>/dev/null)" \
            || ! grep -Eq '^[[:space:]]+--sandbox([[:space:]]|$)' <<< "$client_help"; then
            die "The MariaDB client does not support sandbox restores. Update the client before rollback. Nothing was changed."
        fi
    fi

    if [ "$keep_database" = 1 ]; then
        confirm_recovery "Proxmotion goes back from $current to $target and keeps the database as it is. This only works if the upgrade to $current ran no migrations."
    else
        confirm_recovery "Proxmotion goes back from $current to $target with the database of ${backup:-$dump}. Every change made in the panel since that backup is lost. Nothing changes on Proxmox."
    fi

    local source="keep"
    if [ "$keep_database" = 0 ]; then
        if [ -n "$backup" ]; then
            source="backup:$backup"
        else
            source="dump:$dump"
        fi
    fi
    rerun_command="proxmotion rollback --to $target"
    local retry="Fix the cause and rerun sudo $rerun_command."

    enter_upgrade_maintenance "$PREFIX/current"
    printf '%s %s %s\n' "$current" "$target" "$source" > "$pending"
    rollback_record="$pending"
    switch_to_release
    load_saved_options
    configure_services

    if [ -n "$backup" ]; then
        log "Restoring the panel backup $backup"
        restore_release_backup "$release" "$backup" \
            || die "The restore failed: the panel stays in maintenance mode on $target. $retry"
    elif [ -n "$dump" ]; then
        valid_native_dump "$dump" || die "Refusing to restore an untrusted database dump: $dump"
        log "Restoring the database dump $dump"
        if ! mariadb --protocol=socket -e 'DROP DATABASE IF EXISTS proxmotion' \
            || ! mariadb --sandbox --protocol=socket < "$dump"; then
            die "The database could not be restored: the panel stays in maintenance mode on $target. $retry"
        fi
        grant_database_privileges
    fi
    artisan "$release" proxmotion:upgrade --no-interaction --keep-down \
        || die "The panel stays in maintenance mode on $target. $retry"
    systemctl reload "php$PHP_VERSION-fpm"
    start_units
    finish_native_upgrade
    rm -f -- "$PREFIX/upgrade.pending" "$pending"

    log "Proxmotion is back on $target."
    [ "$keep_database" = 1 ] || printf 'Restored: %s\nChanges made since that backup are gone.\n' "${backup:-$dump}"
}

# The PROXMOTION_VERSION of the Compose project's .env.
compose_configured_version() {
    local -a pins
    local current
    mapfile -t pins < <(sed -nE 's/^[[:space:]]*PROXMOTION_VERSION[[:space:]]*=[[:space:]]*(.*)$/\1/p' .env)
    [ "${#pins[@]}" -eq 1 ] || die "Set exactly one PROXMOTION_VERSION in .env."
    current="$(sed -E 's/[[:space:]]+#.*$//; s/[[:space:]]+$//' <<< "${pins[0]}")"
    version_is_valid "$current" || die "Set exactly one unquoted PROXMOTION_VERSION in .env."
    printf '%s\n' "$current"
}

# Recovery runs in the Compose project directory, next to a regular .env file.
require_compose_project() {
    if [ ! -f .env ] || [ -L .env ]; then
        die "Run from the Compose project directory with a regular .env file."
    fi
}

rollback_compose() {
    require_compose_project
    lock_compose

    local current target backup="" pending=".proxmotion-rollback.pending" pending_from pending_source
    current="$(compose_configured_version)"
    target="$rollback_to"
    read_pending_rollback "$pending" "$current" compose_panel_closed
    if [ -n "$pending_from" ]; then
        target="$current"
        current="$pending_from"
        [ "$keep_database" = 0 ] || pending_source=keep
        if [ "$pending_source" = keep ]; then keep_database=1; else backup="$pending_source"; fi
    fi
    [ -n "$target" ] || die "Compose keeps no older releases: give --to X.Y.Z. Nothing was changed."
    is_newer "$current" "$target" || die "$target is not older than the configured $current. Nothing was changed."

    if [ "$keep_database" = 0 ]; then
        [ -n "$backup" ] || backup="$(compose_for_version "$current" run --rm -T migrate php artisan panel-backups:find \
            --kind=pre_update --schema-version="$target" 2> /dev/null | tr -d '\r' | tail -n 1)" || backup=""
        [ -n "$backup" ] \
            || die "No pre-update panel backup of $target was found. Nothing was changed. Give --keep-database only if the upgrade to $current ran no migrations."
        confirm_recovery "Proxmotion goes back from $current to $target with the panel backup $backup. Every change made in the panel since that backup is lost. Nothing changes on Proxmox."
    else
        confirm_recovery "Proxmotion goes back from $current to $target and keeps the database as it is. This only works if the upgrade to $current ran no migrations."
    fi

    pull_compose_images "$target" "Could not pull every $target image. Nothing was changed."
    # Stopped, the panel is closed: nothing writes while the database is replaced.
    compose_for_version "$current" stop nginx web worker scheduler reverb console-proxy \
        || die "Could not stop the panel's containers."
    version="$target"
    printf '%s %s %s\n' "$current" "$target" "${backup:-keep}" > "$pending"
    write_compose_version
    local retry="then rerun proxmotion rollback --compose --to $target."
    if [ -n "$backup" ]; then
        log "Restoring the panel backup $backup"
        compose_for_version "$target" run --rm -T migrate php -r "$RESTORE_BACKUP_PHP" /var/www/panel "$backup" \
            || die "The restore failed. The panel is stopped and .env names $target. Fix the cause, $retry"
    fi
    compose_for_version "$target" up -d --wait \
        || die "Compose could not start $target. Check docker compose logs migrate, $retry"
    compose_panel_up || die "The panel does not answer /up. Check docker compose logs web nginx, $retry"
    rm -f -- .proxmotion-upgrade.pending "$pending"
    log "Proxmotion is back on $target."
    [ -z "$backup" ] || printf 'Restored: %s\nChanges made since that backup are gone.\n' "$backup"
}

restore_native() {
    lock_native
    [ -L "$PREFIX/current" ] || die "A native Proxmotion installation was not found."
    release_restores_backups "$PREFIX/current" || die "This version cannot restore panel backups. Install 1.1.0 or later first."
    cd /

    local directory="$PREFIX/shared/storage/app/private/panel-backups" copy
    install -d -o "$APP_USER" -g "$APP_USER" -m 0700 "$directory"
    copy="$directory/$(basename "$restore_archive")"
    if [ "$restore_archive" != "$copy" ]; then
        [ ! -e "$copy" ] || die "$copy exists already: restore that one, or move it away first."
        install -o "$APP_USER" -g "$APP_USER" -m 0600 "$restore_archive" "$copy"
    fi
    confirm_recovery "Every record of the panel, its branding and theme packages are replaced with $(basename "$copy"). Changes made since it was taken are lost. Nothing changes on Proxmox."
    artisan "$PREFIX/current" panel-backups:restore "$copy" --force \
        || die "The restore failed (see above). The archive stays at $copy."
    log "The panel was restored from $(basename "$copy")."
}

restore_compose() {
    require_compose_project
    lock_compose

    local current work
    current="$(compose_configured_version)"
    confirm_recovery "Every record of the panel, its branding and theme packages are replaced with $(basename "$restore_archive"). Changes made since it was taken are lost. Nothing changes on Proxmox."
    # A copy the container's user can read; the archive itself is encrypted.
    work="$(mktemp -d)"
    install -m 0644 "$restore_archive" "$work/restore.pmxbackup"
    if ! compose_for_version "$current" run --rm -T -v "$work/restore.pmxbackup:/tmp/restore.pmxbackup:ro" \
        migrate php artisan panel-backups:restore /tmp/restore.pmxbackup --force; then
        rm -rf -- "$work"
        die "The restore failed (see above)."
    fi
    rm -rf -- "$work"
    log "The panel was restored from $(basename "$restore_archive")."
}

recover() {
    local command="$1"
    shift
    parse_recovery_options "$command" "$@"
    case "$command:$compose_upgrade" in
        rollback:0) rollback_native ;;
        rollback:1) rollback_compose ;;
        restore:0) restore_native ;;
        restore:1) restore_compose ;;
    esac
}

main() {
    local -a invocation=("$@")
    if [ "${0##*/}" = proxmotion ]; then
        case "${1:-}" in
            upgrade|version|rollback|restore) ;;
            ''|-h|--help) usage; return ;;
            *) die "Use proxmotion upgrade, rollback, restore, version or --help." ;;
        esac
    fi

    if [ "${1:-}" = rollback ] || [ "${1:-}" = restore ]; then
        recover "$@"
        return
    fi

    if [ "${1:-}" = upgrade ] || [ "${1:-}" = version ]; then
        if [ "$1" = version ]; then version_only=1; fi
        shift
        managed_upgrade=1
        if [ "$version_only" = 1 ]; then
            if [ "$#" = 1 ] && [ "$1" = --compose ]; then
                compose_upgrade=1
            elif [ "$#" != 0 ]; then
                die "Use proxmotion version [--compose]."
            fi
        else
            parse_upgrade_options "$@"
        fi
        if [ "$verify_only" = 1 ]; then
            [ "$EUID" -eq 0 ] || die "Run the verification as root."
            if [ "$compose_upgrade" = 1 ]; then
                work="$(mktemp -d)"
                trap 'rm -rf -- "$work"' EXIT
                fetch_image_digests
            else
                verify_remote_release
            fi
            return
        fi
        if [ "$compose_upgrade" = 1 ]; then
            upgrade_compose
            return
        fi
        [ -L "$PREFIX/current" ] || die "A native Proxmotion installation was not found."
    else
        parse_options "$@"
    fi

    if ! read_only_command; then lock_native; fi
    local pending="$PREFIX/upgrade.pending" current
    if [ "$managed_upgrade" = 1 ]; then
        current="$(cat "$PREFIX/current/panel/VERSION")"
        if [ -n "${PROXMOTION_INSTALLER_HANDOVER:-}" ]; then
            # Pin automatic discovery to the release already verified by the
            # previous process, without recording a pending upgrade before backup.
            version="${PROXMOTION_INSTALLER_HANDOVER##*/}"
            version_is_valid "$version" \
                && [ "$PROXMOTION_INSTALLER_HANDOVER" = "$PREFIX/releases/$version" ] \
                || die "Invalid installer handover target."
        fi
        select_upgrade_target "$current" "$pending"
    elif [ -f "$pending" ]; then
        die "A managed upgrade is pending. Rerun sudo proxmotion upgrade to finish it."
    fi
    load_saved_options
    check_options
    # The panel's user cannot read most working directories, e.g. root's home.
    cd /
    check_system
    if [ "$managed_upgrade" = 1 ]; then
        release="$PREFIX/releases/$version"
        if { [ -f "$pending" ] || [ -n "${PROXMOTION_INSTALLER_HANDOVER:-}" ]; } && [ -d "$release" ]; then
            require_release_files "$release"
        else
            fetch_release
        fi
        handover_release_installer "${invocation[@]}"
        install_php_extensions
        if [ ! -f "$pending" ]; then
            backup_before_upgrade "$current"
            record_target "$pending"
        fi
        enter_upgrade_maintenance "$PREFIX/current"
    else
        if [ -L "$PREFIX/current" ] && [ -z "$version" ] && [ -z "$archive" ]; then
            current="$(cat "$PREFIX/current/panel/VERSION")"
            version_is_valid "$current" || die "The installed version is invalid: $current"
            resolve_channel "$current"
            version="$(latest_version "$channel")"
            [ "$version" = "$current" ] || is_newer "$version" "$current" \
                || die "Latest ($version) is older than $current. Give --version to select a release for repair."
        fi
        install_packages
        create_user
        fetch_release
    fi
    link_shared
    write_environment
    grant_database_privileges
    save_options
    configure_services

    if [ -L "$PREFIX/current" ]; then
        upgrade
    else
        first_install
    fi

    start_units
    obtain_certificate
    install_upgrade_command
    install_agent
    if [ "$managed_upgrade" = 1 ]; then
        finish_native_upgrade
        rm -f -- "$pending"
    fi
    rm -f -- "$PREFIX/rollback.pending"
    prune_releases

    log "Proxmotion $version is ready at $(sed -n 's/^APP_URL=//p' "$PREFIX/shared/.env" | tail -n 1)"
    cat <<DONE
Set up the mail server for password resets and notifications in the panel: Panel settings > Notifications.
The settings the panel starts with are in $PREFIX/shared/.env. After changing them,
run this installer again: it rebuilds the cached configuration and restarts the services.
Logs: $PREFIX/shared/storage/logs and journalctl -u 'proxmotion-*'.
DONE
}

if [ "${BASH_SOURCE[0]}" = "$0" ]; then
    main "$@"
fi
