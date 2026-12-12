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
# Use system executables when the installer is run from an arbitrary directory.
export PATH=/usr/sbin:/usr/bin:/sbin:/bin:/usr/local/bin

domain=""
email=""
letsencrypt=0
version=""
archive=""
admin_name=""
admin_email=""
managed_upgrade=0
check_only=0
compose_upgrade=0

usage() {
    cat <<'USAGE'
Usage: install.sh [options]
       proxmotion upgrade [--check] [--version X.Y.Z] [--compose]

  --domain NAME        The panel's host name (empty: any name, HTTP only)
  --letsencrypt        Get a Let's Encrypt certificate for --domain and serve HTTPS
                       (accepts the Let's Encrypt Subscriber Agreement)
  --email ADDRESS      Contact address for Let's Encrypt
  --version X.Y.Z      The release to install (default: the latest release)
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

latest_version() {
    local response target
    response="$(release_curl --max-time 60 "https://api.github.com/repos/$REPOSITORY/releases/latest")" \
        || die "Could not query GitHub for the latest release. Retry or give --version."
    target="$(sed -n 's/.*"tag_name":[[:space:]]*"v\([^"]*\)".*/\1/p' <<< "$response")"
    version_is_valid "$target" && [[ "$target" != *-* ]] \
        || die "GitHub did not return a valid stable release. Give --version."
    printf '%s\n' "$target"
}

parse_upgrade_options() {
    while [ "$#" -gt 0 ]; do
        case "$1" in
            --check) check_only=1; shift ;;
            --compose) compose_upgrade=1; shift ;;
            --version)
                version_is_valid "${2:-}" || die "--version needs a release such as 1.2.3."
                version="$2"
                shift 2 ;;
            -h|--help) usage; exit 0 ;;
            *) die "Unknown upgrade option: $1" ;;
        esac
    done
}

select_upgrade_target() {
    local current="$1" pending="$2" installed="${3:-$1}"
    version_is_valid "$current" || die "The installed version is invalid: $current"
    if [ -f "$pending" ]; then
        local interrupted
        interrupted="$(cat "$pending")"
        if ! version_is_valid "$interrupted" || { [ "$interrupted" != "$current" ] && ! is_newer "$interrupted" "$current"; }; then
            die "Invalid pending upgrade in $pending."
        fi
        [ -z "$version" ] || [ "$version" = "$interrupted" ] \
            || die "Finish the pending upgrade to $interrupted before selecting another version."
        version="$interrupted"
    elif [ -z "$version" ]; then
        version="$(latest_version)"
    fi

    printf 'Installed: %s\nTarget:    %s\n' "$installed" "$version"
    [ "$check_only" = 0 ] || exit 0
    if [ ! -f "$pending" ]; then
        if [ "$version" = "$current" ]; then
            log "Proxmotion is already on $current."
            exit 0
        fi
        is_newer "$version" "$current" || die "Refusing to downgrade from $current to $version."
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
    exec 9<"$PREFIX"
    flock -n 9 || die "Another native installation or upgrade is running."
}

parse_options() {
    while [ "$#" -gt 0 ]; do
        case "$1" in
            --domain) domain="${2:-}"; shift 2 ;;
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
            email) [ -n "$email" ] || email="$value" ;;
            letsencrypt) [ "$letsencrypt" = 1 ] || letsencrypt="$value" ;;
        esac
    done < "$file"
}

check_options() {
    if [ -n "$domain" ] && ! [[ "$domain" =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$ ]]; then
        die "--domain must be a lowercase host name such as panel.example.com."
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

    if [ ! -f "$keyring" ]; then
        curl -fsSL "$key_url" | gpg --dearmor --yes -o "$keyring"
        chmod 0644 "$keyring"
    fi

    printf 'deb [signed-by=%s] %s\n' "$keyring" "$line" > "$list"
}

install_packages() {
    log "Installing packages"
    export DEBIAN_FRONTEND=noninteractive

    apt-get update -q
    apt-get install -y -q --no-install-recommends ca-certificates curl gnupg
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
        "php$PHP_VERSION-xml" "php$PHP_VERSION-curl"
    )
    [ "$letsencrypt" = 1 ] && packages+=(certbot)

    apt-get update -q
    apt-get install -y -q --no-install-recommends "${packages[@]}"
    systemctl enable --now mariadb redis-server nginx "php$PHP_VERSION-fpm"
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
    # Keep the unpacked tree on the release filesystem for an atomic move.
    work="$(mktemp -d "$PREFIX/releases/.download.XXXXXX")"
    trap 'rm -rf "$work"' EXIT

    if [ -z "$archive" ]; then
        if [ -z "$version" ]; then
            version="$(latest_version)"
        fi

        local base="https://github.com/$REPOSITORY/releases/download/v$version/proxmotion-$version.tar.gz"
        log "Downloading Proxmotion $version"
        release_curl -o "$work/proxmotion-$version.tar.gz" "$base" || die "Could not download Proxmotion $version."
        release_curl --max-time 60 -o "$work/proxmotion-$version.tar.gz.sha256" "$base.sha256" \
            || die "Could not download the checksum for Proxmotion $version."
        local expected actual
        read -r expected _ < "$work/proxmotion-$version.tar.gz.sha256" || die "Invalid release checksum."
        [[ "$expected" =~ ^[0-9a-fA-F]{64}$ ]] || die "Invalid release checksum."
        actual="$(sha256sum < "$work/proxmotion-$version.tar.gz")"
        [ "${actual%% *}" = "${expected,,}" ] || die "The download does not match its checksum."
        archive="$work/proxmotion-$version.tar.gz"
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
    local db_password url
    db_password="$(random 24)"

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
# never changed by it again. All variables: panel/.env.example of the release.
APP_NAME=Proxmotion
APP_ENV=production
APP_KEY=base64:$(head -c 32 /dev/urandom | base64)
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
SESSION_LIFETIME=120
SESSION_SECURE_COOKIE=$([ "$letsencrypt" = 1 ] && echo true || echo false)
CACHE_STORE=redis
QUEUE_CONNECTION=redis
REDIS_CLIENT=phpredis
REDIS_HOST=127.0.0.1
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

# Set your SMTP server for password resets and notifications (docs/adr/0044).
MAIL_MAILER=log
MAIL_HOST=
MAIL_PORT=587
MAIL_USERNAME=
MAIL_PASSWORD=
MAIL_FROM_ADDRESS=
MAIL_FROM_NAME=Proxmotion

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
                mariadb -e "CREATE USER 'proxmotion'@'127.0.0.1' IDENTIFIED BY '$password'"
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
    printf 'domain=%s\nemail=%s\nletsencrypt=%s\n' "$domain" "$email" "$letsencrypt" > "$PREFIX/shared/installer.conf"
}

render() {
    # Without IPv6 in the kernel, nginx refuses to start on a [::] listen line.
    local ipv6=()
    [ -f /proc/net/if_inet6 ] || ipv6=(-e '/^[[:space:]]*listen \[::\]/d')
    sed -e "s|@PREFIX@|$PREFIX|g" -e "s|@PHP_VERSION@|$PHP_VERSION|g" \
        -e "s|@DOMAIN@|$domain|g" -e "s|@SERVER_NAME@|${domain:-_}|g" "${ipv6[@]}" "$1" > "$2"
}

configure_services() {
    local templates="$release/installer"

    log "Configuring php-fpm, nginx and the systemd units"
    render "$templates/php-fpm.conf" "/etc/php/$PHP_VERSION/fpm/pool.d/proxmotion.conf"

    # The console proxy needs only its secret from .env.
    local secret
    secret="$(sed -n 's/^CONSOLE_PROXY_SECRET=//p' "$PREFIX/shared/.env" | tail -n 1)"
    install -m 0640 -o root -g "$APP_USER" /dev/null "$PREFIX/shared/console-proxy.env"
    printf 'CONSOLE_PROXY_SECRET=%s\n' "$secret" > "$PREFIX/shared/console-proxy.env"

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
        render "$unit" "/etc/systemd/system/$(basename "$unit")"
    done

    nginx -t -q || die "nginx refused the configuration (nginx -t says why)."
    systemctl daemon-reload
    systemctl reload "php$PHP_VERSION-fpm" nginx
}

obtain_certificate() {
    [ "$letsencrypt" = 1 ] || return 0
    [ -f "/etc/letsencrypt/live/$domain/fullchain.pem" ] && return 0

    log "Getting a Let's Encrypt certificate for $domain"
    certbot certonly --webroot -w /var/www/letsencrypt -d "$domain" -m "$email" \
        --agree-tos --non-interactive --deploy-hook "systemctl reload nginx" \
        || die "certbot could not get a certificate: $domain must point to this server and port 80 be reachable."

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

    artisan "$release" up || die "Could not leave maintenance mode. Check the panel logs, then rerun proxmotion upgrade."
    if [ "$(curl --disable --noproxy '*' --silent --show-error --max-time 15 --output /dev/null \
        --write-out '%{http_code}' http://127.0.0.1:8081/up)" != 200 ]; then
        # The upgrade marker still identifies this as our own maintenance window.
        artisan "$release" down --retry=60 || die "The HTTP health check failed and maintenance mode could not be restored."
        die "The HTTP health check failed. Check nginx and panel logs, then rerun proxmotion upgrade."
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

    local options=(--no-interaction) retry="run the installer again"
    if [ "$managed_upgrade" = 1 ]; then
        options+=(--keep-down)
        retry="rerun sudo proxmotion upgrade --version $version"
    fi
    if ! artisan "$release" proxmotion:upgrade "${options[@]}"; then
        die "The panel stays in maintenance mode. Fix the migration error and $retry. The previous release is $previous; restoring it alone may leave an incompatible database."
    fi
    # Again, now that the release's caches are written.
    systemctl reload "php$PHP_VERSION-fpm"

    if [ "$managed_upgrade" = 0 ] && [ "$closed" = 1 ]; then
        artisan "$release" up
        as_app rm -f -- "$marker"
    fi
}

prune_releases() {
    local current old
    current="$(readlink -f "$PREFIX/current")"

    # Newest first by version; the current one always stays.
    find "$PREFIX/releases" -mindepth 1 -maxdepth 1 -type d -name '[0-9]*' -printf '%f\n' | sort -rV | tail -n "+$((KEEP_RELEASES + 1))" |
        while read -r old; do
            [ "$PREFIX/releases/$old" = "$current" ] || rm -rf "${PREFIX:?}/releases/$old"
        done
}

compose_for_version() {
    local target="$1"
    shift
    PROXMOTION_VERSION="$target" docker compose --env-file .env "$@"
}

write_compose_version() {
    local temporary
    temporary="$(mktemp .env.proxmotion.XXXXXX)"
    if ! sed -E "s/^[[:space:]]*PROXMOTION_VERSION[[:space:]]*=.*/PROXMOTION_VERSION=$version/" .env > "$temporary" \
        || ! chmod --reference=.env "$temporary" || ! chown --reference=.env "$temporary" \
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
    [ "$check_only" = 1 ] || lock_compose

    local current installed pending=".proxmotion-upgrade.pending"
    local -a pins
    mapfile -t pins < <(sed -nE 's/^[[:space:]]*PROXMOTION_VERSION[[:space:]]*=[[:space:]]*(.*)$/\1/p' .env)
    [ "${#pins[@]}" -eq 1 ] || die "Set exactly one PROXMOTION_VERSION in .env."
    current="$(sed -E 's/[[:space:]]+#.*$//; s/[[:space:]]+$//' <<< "${pins[0]}")"
    version_is_valid "$current" || die "Set exactly one unquoted PROXMOTION_VERSION in .env."
    installed="$(compose_for_version "$current" exec -T web cat /var/www/panel/VERSION 2>/dev/null)" \
        || installed="unavailable (configured $current)"
    select_upgrade_target "$current" "$pending" "$installed"

    log "Pulling Proxmotion $version images"
    compose_for_version "$version" pull web nginx console-proxy \
        || die "Could not pull every target image. The Compose version was not changed by this run."
    [ -f "$pending" ] || record_target "$pending"
    write_compose_version
    compose_for_version "$version" up -d --wait \
        || die "Compose could not apply the upgrade. Check docker compose logs migrate, then rerun the upgrade."
    [ "$(compose_for_version "$version" exec -T web cat /var/www/panel/VERSION)" = "$version" ] \
        || die "The running panel does not report $version. Check the Compose services, then rerun the upgrade."
    compose_panel_up || die "The panel does not answer /up. Check docker compose logs web nginx, then rerun the upgrade."
    rm -f -- "$pending"
    log "Proxmotion $version is running."
}

main() {
    if [ "${0##*/}" = proxmotion ]; then
        case "${1:-}" in
            upgrade) ;;
            ''|-h|--help) usage; return ;;
            *) die "Use proxmotion upgrade or proxmotion --help." ;;
        esac
    fi

    if [ "${1:-}" = upgrade ]; then
        shift
        managed_upgrade=1
        parse_upgrade_options "$@"
        if [ "$compose_upgrade" = 1 ]; then
            upgrade_compose
            return
        fi
        [ -L "$PREFIX/current" ] || die "A native Proxmotion installation was not found."
    else
        parse_options "$@"
    fi

    lock_native
    local pending="$PREFIX/upgrade.pending" current
    if [ "$managed_upgrade" = 1 ]; then
        current="$(cat "$PREFIX/current/panel/VERSION")"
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
        if [ -f "$pending" ] && [ -d "$release" ]; then
            require_release_files "$release"
        else
            fetch_release
        fi
        if [ ! -f "$pending" ]; then
            backup_before_upgrade "$current"
            record_target "$pending"
        fi
        enter_upgrade_maintenance "$PREFIX/current"
    else
        if [ -L "$PREFIX/current" ] && [ -z "$version" ] && [ -z "$archive" ]; then
            current="$(cat "$PREFIX/current/panel/VERSION")"
            version="$(latest_version)"
            version_is_valid "$current" || die "The installed version is invalid: $current"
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
    if [ "$managed_upgrade" = 1 ]; then
        finish_native_upgrade
        rm -f -- "$pending"
    fi
    prune_releases

    log "Proxmotion $version is ready at $(sed -n 's/^APP_URL=//p' "$PREFIX/shared/.env" | tail -n 1)"
    cat <<DONE
Settings: $PREFIX/shared/.env. Set MAIL_* there for password resets and notifications, then
run this installer again: it rebuilds the cached configuration and restarts the services.
Logs: $PREFIX/shared/storage/logs and journalctl -u 'proxmotion-*'.
DONE
}

if [ "${BASH_SOURCE[0]}" = "$0" ]; then
    main "$@"
fi
