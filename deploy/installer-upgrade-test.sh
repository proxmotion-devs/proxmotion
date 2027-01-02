#!/usr/bin/env bash
set -euo pipefail

installer="$(cd "$(dirname "$0")" && pwd)/installer/install.sh"
suite="$(mktemp -d)"
trap 'rm -rf -- "$suite"' EXIT

# Use an isolated prefix. Replace system services, GitHub and Docker so these
# tests never touch a live host.
sed -e "s|^readonly PREFIX=.*|readonly PREFIX=\"$suite/native\"|" \
    -e "s|^readonly AGENT_SIGNERS=.*|readonly AGENT_SIGNERS=\"$suite/agent-signers\"|" \
    -e "s|^readonly AGENT_PROGRAM=.*|readonly AGENT_PROGRAM=\"$suite/agent/agent.py\"|" \
    -e "s|^readonly AGENT_UNIT=.*|readonly AGENT_UNIT=\"$suite/agent.service\"|" \
    -e "s|/usr/local/lib/proxmotion-agent\$|$suite/agent|" -e "s|/var/lib/proxmotion-agent\$|$suite/agent-state|" \
    -e "s|/etc/redis/|$suite/etc-redis/|g" \
    -e "s|/etc/apt/|$suite/etc-apt/|g" "$installer" > "$suite/install.sh"
# shellcheck source=/dev/null
source "$suite/install.sh"

# Without ssh-keygen the message names the missing package, not a bad signature.
if [ "$(declare -f verify_release_signature | grep -c 'openssh-client')" != 1 ]; then
    echo 'A missing ssh-keygen is not explained' >&2; exit 1
fi

# Whose keys count: the agent's file when there is one, else those of the installed release.
# Runs in a subshell with a key of its own; ownership is checked on real hosts only.
# shellcheck disable=SC2329
(
    fail() { printf 'FAIL: %s\n' "$*" >&2; exit 1; }
    find() { :; }
    mkdir -p "$PREFIX/current/installer"
    ssh-keygen -q -t ed25519 -N '' -f "$suite/key"
    printf 'data' > "$suite/artifact"
    ssh-keygen -q -Y sign -f "$suite/key" -n proxmotion-release "$suite/artifact" 2>/dev/null
    mv "$suite/artifact.sig" "$suite/published.sig"
    release_curl() { cp "$suite/published.sig" "$suite/artifact.sig"; }
    accepted() { (verify_release_signature "$suite/artifact") >/dev/null 2>&1; }
    trusted="proxmotion-release namespaces=\"proxmotion-release\" $(cut -d' ' -f1,2 "$suite/key.pub")"

    if accepted; then fail "Accepted a release without any trusted key"; fi
    printf '%s\n' "$trusted" > "$PREFIX/current/installer/release-signers"
    accepted || fail "The installed release's keys were not used without the host agent"
    printf 'changed' > "$suite/artifact"
    if accepted; then fail "Accepted a changed release"; fi
    printf 'data' > "$suite/artifact"
    printf '# no key\n' > "$AGENT_SIGNERS"
    if accepted; then fail "A key the operator removed was still trusted"; fi
    if signers_hold_a_key "$(release_signers)"; then fail "A comment counted as a key"; fi
    rm -rf -- "$PREFIX" "$AGENT_SIGNERS"
)

# The key of a package repository is taken whole or not at all: after a failed download the next run gets it.
# shellcheck disable=SC2329
(
    fail() { printf 'FAIL: %s\n' "$*" >&2; exit 1; }
    mkdir -p "$suite/etc-apt/keyrings" "$suite/etc-apt/sources.list.d"
    keyring="$suite/etc-apt/keyrings/nodesource.gpg"
    gpg() { cat > "${*: -1}"; }
    add() { (set -e; add_repository nodesource https://example.com/key 'https://example.com stable main'); }
    curl() { return 60; }
    set +e; add; status=$?; set -e
    [ "$status" != 0 ] || fail "A failed key download was not noticed"
    if [ -e "$keyring" ]; then fail "A failed download left a key"; fi
    # As installers before 1.1.0 left it: gone before apt reads the list. One with its key stays.
    list="$suite/etc-apt/sources.list.d"
    : > "$keyring"; : > "$list/nodesource.list"; printf 'key' > "$suite/etc-apt/keyrings/sury-php.gpg"; : > "$list/sury-php.list"
    drop_keyless_repositories
    if [ -e "$keyring" ] || [ -e "$list/nodesource.list" ]; then fail "A repository without its key stayed"; fi
    [ -s "$suite/etc-apt/keyrings/sury-php.gpg" ] && [ -e "$list/sury-php.list" ] || fail "A good repository was removed"
    curl() { printf 'key'; }
    add
    [ "$(cat "$keyring")" = key ] || fail "The key was not fetched again"
    curl() { return 60; }
    add || fail "A key that is there was downloaded again"
)

# A connection that stops is ended and the download goes on where it was; a refused one is not repeated.
# shellcheck disable=SC2034,SC2329
(
    fail() { printf 'FAIL: %s\n' "$*" >&2; exit 1; }
    DOWNLOAD_RETRY_DELAY=0
    archive_file="$suite/archive" archive_calls="$suite/archive-calls"
    reset() { rm -f -- "$archive_file"; : > "$archive_calls"; }
    calls() { wc -l < "$archive_calls" | tr -d ' '; }
    release_curl() {
        printf '%s\n' "$*" >> "$archive_calls"
        answer "$(calls)"
    }

    reset
    answer() { printf 'part%s' "$1" >> "$archive_file"; [ "$1" = 3 ] || return 28; }
    download_archive "$archive_file" https://example.com/a 2>/dev/null || fail "A stalled download was given up"
    [ "$(cat "$archive_file")" = part1part2part3 ] || fail "A stalled download was not continued"
    grep -q -- '--speed-time 30 --continue-at -' "$archive_calls" || fail "A stalled download is not noticed"

    reset
    answer() { [ "$1" = 1 ] && { printf old > "$archive_file"; return 18; }; [ ! -e "$archive_file" ] || return 33; printf whole > "$archive_file"; }
    download_archive "$archive_file" https://example.com/a 2>/dev/null || fail "A server without ranges ended the download"
    [ "$(cat "$archive_file")" = whole ] || fail "A server without ranges left the old part"

    reset
    answer() { return 22; }
    if download_archive "$archive_file" https://example.com/a 2>/dev/null; then fail "A missing release was accepted"; fi
    [ "$(calls)" = 1 ] || fail "A missing release was asked for again"

    reset
    answer() { return 7; }
    if download_archive "$archive_file" https://example.com/a 2>/dev/null; then fail "An unreachable server was accepted"; fi
    [ "$(calls)" = 10 ] || fail "An unreachable server was not given up after ten attempts"
)

# Existing archive/handover fixtures exercise checksum and lock handling.
# Agent signature policy is exercised separately and never trusts fixture keys.
verify_release_signature() { :; }
parse_options --with-agent
[ "$with_agent" = 1 ] || { echo 'Agent opt-in flag not parsed' >&2; exit 1; }
with_agent=0

fail() { printf 'FAIL: %s\n' "$*" >&2; exit 1; }
assert_file() { [ "$(cat "$1")" = "$2" ] || fail "Unexpected contents of $1"; }

expect_failure() {
    local message="$1"
    shift
    # Keep errexit active in the tested operation.
    set +e
    ( set -e; "$@" ) > "$suite/result" 2>&1
    local status=$?
    set -e
    if [ "$status" -eq 0 ] || ! grep -Fq -- "$message" "$suite/result"; then
        cat "$suite/result" >&2
        fail "Expected failure: $message"
    fi
}

# The agent runs as root: nobody gets it without asking, not even with its unit already there.
# shellcheck disable=SC2034,SC2329
(
    log() { :; }
    systemctl() { printf '%s\n' "$*" >> "$suite/agent-calls"; }
    install() { local args=("$@"); if [ "$1" = -d ]; then mkdir -p "${args[-1]}"; else cp "${args[-2]}" "${args[-1]}"; fi; }
    release="$suite/agent-release"
    mkdir -p "$release/installer/agent"
    cp "$(dirname "$installer")/agent.py" "$(dirname "$installer")/release-signers" "$release/installer/"
    cp "$(dirname "$installer")/agent/proxmotion-agent.service" "$release/installer/agent/"
    [ ! -e "$(dirname "$installer")/systemd/proxmotion-agent.service" ] \
        || fail "Host commands of 1.0.7 would install the agent's unit"
    install_agent
    [ ! -e "$AGENT_PROGRAM" ] || fail "The agent was installed without asking"
    touch "$AGENT_UNIT"
    install_agent
    if [ -e "$AGENT_PROGRAM" ] || [ -e "$AGENT_UNIT" ]; then fail "A leftover unit counted as a request for the agent"; fi
    with_agent=1; install_agent; with_agent=0
    if [ ! -f "$AGENT_PROGRAM" ] || [ ! -f "$AGENT_UNIT" ]; then fail "--with-agent did not install the agent"; fi
    rm -- "$AGENT_UNIT"; install_agent
    [ -f "$AGENT_UNIT" ] || fail "An upgrade did not keep the agent"
    grep -q '^enable --quiet proxmotion-agent' "$suite/agent-calls" || fail "The agent was not enabled"
    # A release before 1.0.8, installed again with this script.
    mkdir "$release/installer/systemd"; mv "$release/installer/agent/"* "$release/installer/systemd/"
    rm -- "$AGENT_UNIT"; install_agent
    [ -f "$AGENT_UNIT" ] || fail "The unit of an older release was not found"
    without_agent=1; install_agent
    if [ -e "$AGENT_PROGRAM" ] || [ -e "$AGENT_UNIT" ]; then fail "--without-agent left the agent"; fi
    [ ! -e "$AGENT_SIGNERS" ] || fail "--without-agent left the shipped keys"
    : > "$suite/agent-calls"
    printf 'my own key\n' > "$AGENT_SIGNERS"; install_agent
    grep -q '^stop proxmotion-agent' "$suite/agent-calls" || fail "An agent without its unit file kept running"
    assert_file "$AGENT_SIGNERS" 'my own key'
    rm -rf -- "$AGENT_SIGNERS" "$release" "$suite/agent"
)

# The agent's trusted keys: a missing file and the keyless placeholder of 1.0.8-beta.2 are
# replaced, anything an operator changed is kept.
signers="$suite/release-signers"
release_signers_replaceable "$signers" || fail "A missing signers file was not replaceable"
printf '# No trusted keys are shipped yet. Managed upgrades fail closed.\n# Add: a key\n' > "$signers"
release_signers_replaceable "$signers" || fail "The keyless placeholder was not replaceable"
printf 'operator namespaces="proxmotion-release" ssh-ed25519 AAAA\n' >> "$signers"
if release_signers_replaceable "$signers"; then fail "An operator's key would be overwritten"; fi
: > "$signers"
if release_signers_replaceable "$signers"; then fail "A file emptied on purpose would be overwritten"; fi
if release_signers_replaceable "$(dirname "$installer")/release-signers"; then fail "The shipped key would be overwritten"; fi
ssh-keygen -l -f <(sed -n 's/^proxmotion-release namespaces="proxmotion-release" //p' "$(dirname "$installer")/release-signers") >/dev/null \
    || fail "The shipped release key is not a valid public key"

cp "$suite/install.sh" "$suite/proxmotion"
bash "$suite/proxmotion" > "$suite/help"
grep -Fq 'proxmotion upgrade [--check]' "$suite/help" || fail "The host command did not show its usage"
expect_failure 'Use proxmotion upgrade' bash "$suite/proxmotion" --version 0.1.9

if ! command -v flock >/dev/null; then
    # Git Bash does not ship flock. The contention assertion runs on Linux.
    lock_compose() { :; }
fi

# Every chown is logged for the Redis checks below.
chown() {
    printf '%s\n' "$*" >> "$suite/chown"
    [ "$1" != --reference=.env ] || [ "$EUID" -eq 0 ] || fail "Non-root chown"
}
if [[ "$(uname -s)" == MINGW* ]]; then
    install() {
        # Git Bash on Windows cannot set POSIX directory permissions.
        [ "$1 $2 $3" = '-d -m 0700' ] || fail "Unexpected install arguments"
        mkdir -p "$4"
    }
fi

# No network calls, even when Git Bash's restricted system PATH lacks curl.
curl() { printf '%s' "${http_status:-200}"; }
release_curl() {
    if [[ "${!#}" == *'/releases?per_page=100&page='* ]]; then
        local page="${!#}" index
        case "${github_response:-normal}" in
            offline) return 7 ;;
            rate-limit) return 22 ;;
            malformed) printf 'not JSON'; return ;;
            empty) printf '[]'; return ;;
        esac
        if [[ "$page" == *'&page=2' ]]; then
            [ "${github_response:-}" != partial ] || return 7
            printf '[{"tag_name":"v0.1.10-beta.1","draft":false,"prerelease":true,"published_at":"today"}]'
            return
        fi
        [[ "$page" == *'&page=1' ]] || fail "Unexpected page $page"
        printf '['
        if [ "${github_response:-}" = history ] || [ "${github_response:-}" = partial ]; then
            # The Latest label pointed to an RC marked as a regular release.
            release_row 0.1.9-rc.5 false
            release_row 0.1.8 false
            release_row 0.1.9-rc.6 true
            for ((index=3; index<99; index++)); do printf '{"draft":true},'; done
        else
            release_row 0.1.9 false
            release_row 0.1.10-rc.9 true
            release_row 0.1.10-beta.11 true
            release_row 0.1.10-rc.10 true
            release_row 0.1.9 false
            release_row 0.1.11-beta.2 true
            release_row 9.0.0 true
            release_row 2.0.0-alpha.1 true
            release_row 9.9.9-rc.01 true
            printf '{"draft":false,"published_at":null,"tag_name":"v8.0.0"},'
        fi
        printf '{"draft":true}]'
        return
    fi
    while [ "$1" != -o ] && [ "$#" -gt 3 ]; do shift; done
    [ "$1" = -o ] || fail "Missing download path"
    case "$3" in
        *.sha256) [ "${missing_checksum:-0}" = 0 ] || return 22; cp "$suite/checksum" "$2" ;;
        *.tar.gz) cp "$suite/release.tar.gz" "$2" ;;
        *) fail "Unexpected release URL $3" ;;
    esac
}

release_row() {
    printf '{"tag_name":"v%s","draft":false,"prerelease":%s,"published_at":"today"},' "$1" "$2"
}

[[ "$(latest_version)" = 0.1.9 ]] || fail "Stable did not resolve"
[[ "$(latest_version rc)" = 0.1.10-rc.10 ]] || fail "RC ordering"
[[ "$(latest_version beta)" = 0.1.11-beta.2 ]] || fail "Beta ordering"
github_response=empty expect_failure 'No published releases' latest_version
for scenario in offline rate-limit malformed partial; do
    github_response="$scenario" expect_failure 'Could not query GitHub' latest_version
done

preview() (
    local installed="$1"
    shift
    github_response=history
    parse_upgrade_options --check "$@"
    select_upgrade_target "$installed" "$suite/no-pending"
    fail "Check did not exit"
)
preview 1.0.5 --version 1.0.9 > "$suite/result"
grep -Fq 'Target:    1.0.9' "$suite/result" || fail "Explicit upgrade across several releases"
preview 0.1.9-rc.5 > "$suite/result"
grep -Fq 'Target:    0.1.9-rc.6' "$suite/result" || fail "Inferred RC"
preview 0.1.9-rc.5 --beta > "$suite/result"
grep -Fq 'Target:    0.1.10-beta.1' "$suite/result" || fail "Missing second page"
preview 0.1.9-rc.5 --stable > "$suite/result"
grep -Fq 'No newer eligible release' "$suite/result" || fail "Automatic downgrade"
expect_failure 'Choose only one channel' parse_upgrade_options --beta --rc
expect_failure 'Do not combine' parse_upgrade_options --stable --version 1.2.3
expect_failure 'Choose --list or --check' parse_upgrade_options --list --check
expect_failure 'Do not combine' parse_upgrade_options --version 1.2.3 --list
expect_failure 'Unknown release channel' resolve_channel 0.1.9-preview.1
mkdir -p "$PREFIX/shared"
(
    mkdir -p "$PREFIX/releases/"0.1.9{,-rc.6,-beta.9,-preview.1} "$PREFIX/releases/0.1.8"
    ln -s "$PREFIX/releases/0.1.8" "$PREFIX/current"
    if [ "$EUID" -ne 0 ] && [[ "$(uname -s)" == Linux ]]; then
        chmod 600 "$PREFIX/shared"
        expect_failure 'Run with sudo' resolve_channel 0.1.8
        chmod 750 "$PREFIX/shared"
        touch "$PREFIX/shared/.env"
        chmod 000 "$PREFIX/shared/.env"
        expect_failure 'Run with sudo' resolve_channel 0.1.8
        chmod 600 "$PREFIX/shared/.env"
    fi
    mkdir "$PREFIX/releases/0.1.10" "$PREFIX/releases/0.1.11"
    prune_releases
    [ -d "$PREFIX/releases/0.1.9" ] && [ -d "$PREFIX/releases/0.1.8" ] &&
        [ ! -d "$PREFIX/releases/0.1.9-rc.6" ] || fail "Release precedence or current release"
    rm "$PREFIX/current"
    rmdir "$PREFIX/releases/"*
)
(
    mkdir "$PREFIX/releases/"0.1.10{,-rc.1,-rc.2,-zeta.1}
    ln -s "$PREFIX/releases/0.1.10" "$PREFIX/current"
    prune_releases
    [ -d "$PREFIX/releases/0.1.10-zeta.1" ] &&
        [ ! -d "$PREFIX/releases/0.1.10-rc.1" ] || fail "Custom prerelease precedence"
    rm "$PREFIX/current"
    rmdir "$PREFIX/releases/"*
)
printf 'PROXMOTION_CHANNEL=beta # persistent\n' > "$PREFIX/shared/.env"
preview 0.1.8 > "$suite/result"
grep -Fq 'Target:    0.1.10-beta.1' "$suite/result" || fail "Saved channel was ignored"
preview 0.1.8 --rc > "$suite/result"
grep -Fq 'Target:    0.1.9-rc.6' "$suite/result" || fail "Flag must override configuration"
assert_file "$PREFIX/shared/.env" 'PROXMOTION_CHANNEL=beta # persistent'
printf 'PROXMOTION_CHANNEL=rc\nPROXMOTION_CHANNEL=beta\n' > "$PREFIX/shared/.env"
expect_failure 'Duplicate PROXMOTION_CHANNEL' resolve_channel 0.1.8
printf 'PROXMOTION_CHANNEL=%s\n' "\$(false)" > "$PREFIX/shared/.env"
expect_failure 'Set PROXMOTION_CHANNEL' resolve_channel 0.1.8
printf '0.1.10-beta.1\n' > "$suite/interrupted"
( github_response=offline; select_upgrade_target 0.1.8 "$suite/interrupted"
  [ "$version" = 0.1.10-beta.1 ] || fail "Pending version not resumed" )
override_channel=rc expect_failure 'Finish the pending upgrade' select_upgrade_target 0.1.8 "$suite/interrupted"
: > "$PREFIX/shared/.env"
( export version_only=1; github_response=offline; select_upgrade_target 0.1.9-rc.1 "$suite/no-pending" ) > "$suite/result"
grep -Fq 'rc (inferred)' "$suite/result" || fail "Offline version"
( parse_upgrade_options --list; select_upgrade_target 0.1.8 "$suite/no-pending" ) > "$suite/result"
[ "$(grep -c '^0.1.9[[:space:]]' "$suite/result")" = 1 ] || fail "Duplicate release"
grep -Fq $'0.1.11-beta.2\tbeta\tno' "$suite/result" || fail "Channel eligibility"
expect_failure 'needs a release' parse_upgrade_options --version ../0.1.9
expect_failure 'needs a release' parse_upgrade_options --version
is_newer 0.1.9 0.1.9-rc.5 || fail "Stable must follow its prerelease"
is_newer 0.1.9-rc.10 0.1.9-rc.2 || fail "RC numbers must sort numerically"
( version=0.1.9; github_response=offline; select_upgrade_target 0.1.8 "$suite/no-pending" )
version=0.1.7 expect_failure 'Refusing to downgrade' select_upgrade_target 0.1.9 "$suite/no-pending"
( version=0.1.9; select_upgrade_target 0.1.9 "$suite/no-pending"; fail "Same version should exit" )
( version=0.1.9; export check_only=1; select_upgrade_target 0.1.7 "$suite/no-pending"; fail "Check should exit" )

mkdir -p "$PREFIX/releases/0.1.2/panel" "$suite/payload/proxmotion-0.1.9/"{panel/vendor,installer}
printf '0.1.2\n' > "$PREFIX/releases/0.1.2/panel/VERSION"
printf '0.1.9\n' > "$suite/payload/proxmotion-0.1.9/panel/VERSION"
touch "$suite/payload/proxmotion-0.1.9/"{panel/vendor/autoload.php,installer/install.sh}
tar -czf "$suite/release.tar.gz" -C "$suite/payload" proxmotion-0.1.9
printf '%064d  proxmotion-0.1.9.tar.gz\n' 0 > "$suite/checksum"
version=0.1.9 expect_failure 'download does not match' fetch_release
[ ! -e "$PREFIX/releases/0.1.9" ] || fail "Checksum failure wrote a release"
assert_file "$PREFIX/releases/0.1.2/panel/VERSION" 0.1.2
version=0.1.9 missing_checksum=1 expect_failure 'checksum' fetch_release
sha256sum "$suite/release.tar.gz" > "$suite/checksum"
version=0.1.10 expect_failure 'archive holds version 0.1.9' fetch_release
( version=0.1.9; fetch_release )
assert_file "$PREFIX/releases/0.1.9/panel/VERSION" 0.1.9
mv "$PREFIX/releases/0.1.9/panel/vendor/autoload.php" "$suite/autoload.php"
version=0.1.9 expect_failure "release at $PREFIX/releases/0.1.9 is incomplete" fetch_release
mv "$suite/autoload.php" "$PREFIX/releases/0.1.9/panel/vendor/autoload.php"

# An upgrade adds the PHP extensions earlier installs lack, once, and goes on when the packages
# cannot be had.
(
    modules=pdo_mysql apt=0
    # shellcheck disable=SC2329 # called by install_php_extensions
    /usr/bin/php8.4() { printf 'PDO\n%s\n' "$modules"; }
    # shellcheck disable=SC2329
    apt-get() { echo "$1 $(tr ' ' '\n' <<< "$*" | grep '^php' | tr '\n' ' ')" >> "$suite/apt"; return "$apt"; }
    : > "$suite/apt"
    install_php_extensions
    assert_file "$suite/apt" "$(printf 'update \ninstall php8.4-sqlite3 php8.4-smbclient ')"
    modules=sqlite3; : > "$suite/apt"
    install_php_extensions
    assert_file "$suite/apt" "$(printf 'update \ninstall php8.4-smbclient ')"
    modules=$'sqlite3\nsmbclient'; : > "$suite/apt"
    install_php_extensions
    [ ! -s "$suite/apt" ] || fail "Present extensions were installed again"
    modules=pdo_mysql apt=100
    install_php_extensions > "$suite/result"
    grep -q 'could not be installed' "$suite/result" || fail "A failed package was not reported"
)

# Exercise a real exec into a different release installer. Only the host effects
# are stubbed; main, target selection, pending state and (on Linux) fd 9 are real.
(
    export HANDOVER_STUBS="$suite/handover-stubs.sh" HANDOVER_LOG="$suite/handover-log"
    release="$PREFIX/releases/0.1.9"
    cat > "$HANDOVER_STUBS" <<'STUBS'
load_saved_options() { :; }
check_options() { :; }
check_system() { :; }
latest_version() { echo 0.1.9; }
resolve_channel() { channel=stable; channel_source=test; }
fetch_release() { echo fetch >> "$HANDOVER_LOG"; require_release_files "$release"; }
backup_before_upgrade() {
    echo backup >> "$HANDOVER_LOG"
    [ "${HANDOVER_FAILURE:-}" != backup ] || die 'test backup failed'
}
enter_upgrade_maintenance() { :; }
install_php_extensions() { echo sqlite >> "$HANDOVER_LOG"; }
link_shared() { :; }
write_environment() { :; }
grant_database_privileges() { :; }
save_options() { :; }
configure_services() {
    [ "${PROXMOTION_INSTALLER_HANDOVER:-}/installer/install.sh" = "$INSTALLER_SCRIPT" ] \
        || die 'old installer steps ran'
    if command -v flock >/dev/null && [ "$EUID" -eq 0 ]; then
        (
            exec 9<&-
            exec 8<"$PREFIX"
            if flock -n 8; then die 'native lock was lost across exec'; fi
        )
    fi
    echo target-services >> "$HANDOVER_LOG"
}
upgrade() { [ "${HANDOVER_FAILURE:-}" != migration ] || die 'test migration failed'; }
start_units() { :; }
obtain_certificate() { :; }
install_upgrade_command() { :; }
finish_native_upgrade() { :; }
prune_releases() {
    [ ! -f "$PREFIX/upgrade.pending" ] || die 'pending target was not cleared'
    exit 0
}
if ! command -v flock >/dev/null || [ "$EUID" -ne 0 ]; then
    lock_native() { :; }
fi
STUBS
    # Inject stubs before main in both processes; the target has different bytes.
    # Keep variables literal for expansion in the generated script.
    # shellcheck disable=SC2016
    sed '/^    main "\$@"/i\    source "$HANDOVER_STUBS"' "$suite/install.sh" > "$suite/old.sh"
    cp "$suite/old.sh" "$release/installer/install.sh"
    printf '\n# Target release installer\n' >> "$release/installer/install.sh"
    ln -s "$PREFIX/releases/0.1.2" "$PREFIX/current"
    # An automatic selection is pinned across exec, with no second fetch or backup.
    bash "$suite/old.sh" upgrade > "$suite/result"
    assert_file "$HANDOVER_LOG" "$(printf 'fetch\nsqlite\nbackup\ntarget-services')"
    : > "$HANDOVER_LOG"
    HANDOVER_FAILURE=backup expect_failure 'test backup failed' bash "$suite/old.sh" upgrade --version 0.1.9
    [ ! -f "$PREFIX/upgrade.pending" ] || fail "Backup failure recorded a pending upgrade"
    : > "$HANDOVER_LOG"
    HANDOVER_FAILURE=migration expect_failure 'test migration failed' bash "$suite/old.sh" upgrade --version 0.1.9
    assert_file "$PREFIX/upgrade.pending" 0.1.9
    assert_file "$HANDOVER_LOG" "$(printf 'fetch\nsqlite\nbackup\ntarget-services')"
    : > "$HANDOVER_LOG"
    bash "$suite/old.sh" upgrade --version 0.1.9 > "$suite/result"
    assert_file "$HANDOVER_LOG" "$(printf 'sqlite\ntarget-services')"
    # Identical installers continue in place; an unexpected second handover fails.
    release="$suite"
    mkdir -p "$release/installer"
    cp "$suite/install.sh" "$release/installer/install.sh"
    handover_release_installer upgrade --version 0.1.9
    printf '\n# Different again\n' >> "$release/installer/install.sh"
    PROXMOTION_INSTALLER_HANDOVER="$release" expect_failure 'handover loop' handover_release_installer upgrade
    rm "$PREFIX/current"
)

# Read fake values without opening any settings file. Stop before host writes.
console_origin_diagnostic() (
    local origin="$1" url="$2" release=unused
    # Called indirectly by configure_services from the sourced installer.
    # shellcheck disable=SC2329
    render() { :; }
    # Called indirectly by configure_services from the sourced installer.
    # shellcheck disable=SC2329
    sed() {
        case "$2" in
            *CONSOLE_PROXY_SECRET*) printf 'test-secret\n' ;;
            *CONSOLE_PROXY_ALLOWED_ORIGINS*) printf '%s\n' "$origin" ;;
            *APP_URL*) printf '%s\n' "$url" ;;
            *) fail 'Unexpected settings read' ;;
        esac
    }
    # Called indirectly by configure_services from the sourced installer.
    # shellcheck disable=SC2329
    install() { exit 0; }
    configure_services
)
console_origin_diagnostic '' '' > "$suite/result" 2>&1
grep -Fq 'Warning: console proxy ALLOWED_ORIGINS is empty' "$suite/result" || fail 'Missing console origin warning'
grep -Fq 'Set CONSOLE_PROXY_ALLOWED_ORIGINS or APP_URL' "$suite/result" || fail 'Missing console repair instructions'
console_origin_diagnostic '""' 'https://panel.example.com' > "$suite/result" 2>&1
if grep -Fq 'Warning:' "$suite/result"; then fail 'Valid APP_URL fallback warned'; fi

framework="$PREFIX/shared/storage/framework"
mkdir -p "$framework" "$PREFIX/current"
release="$PREFIX/releases/0.1.9"
version=0.1.9
export managed_upgrade=1
as_app() {
    # Only the resolved database configuration check is stubbed here.
    if [[ "$1" == */php8.4 ]]; then return; fi
    "$@"
}
# Units are active, unless a test says one is still starting (the number of checks
# in $suite/starts, a file since wait_unit_active reads the state in a subshell) or
# stays down ($failed_unit).
printf '0\n' > "$suite/starts"
systemctl() {
    [ "$1" = is-active ] || { printf '%s\n' "$*" >> "$suite/systemctl"; return 0; }
    local starts name="${!#}" state=active
    starts="$(cat "$suite/starts")"
    if [ "$starts" -gt 0 ]; then
        printf '%s\n' "$((starts - 1))" > "$suite/starts"
        state=activating
    elif [ "$name" = "${failed_unit:-}" ]; then
        state=failed
    fi
    [ "$2" = --quiet ] || printf '%s\n' "$state"
    [ "$state" = active ]
}
sleep() { :; }
artisan() {
    [ "$1" = "$PREFIX/current" ] || [ "$1" = "$release" ] || fail "Unexpected Artisan path"
    case "$2" in
        down) touch "$framework/down" ;;
        up) rm -f "$framework/down" ;;
        proxmotion:upgrade)
            [ "$4" = --keep-down ] || fail "Missing --keep-down"
            [ "${migration_result:-success}" = success ] ;;
        *) fail "Unexpected Artisan call: $2" ;;
    esac
}
switch_to_release() { printf '%s\n' "$version" > "$suite/switched"; }
mariadb-dump() {
    [ "$*" = '--protocol=socket --single-transaction --quick --databases proxmotion' ] \
        || fail "Unexpected dump arguments"
    [ "${expect_closed:-0}" = 0 ] || [ -f "$framework/down" ] || fail "The database was dumped while the panel was open"
    printf 'test backup\n'
    [ "${backup_result:-success}" = success ]
}
backup_result=failure expect_failure 'database backup failed' backup_native_database 0.1.2
[ -z "$(ls -A "$PREFIX/backups")" ] || fail "Partial SQL dump survived"
( umask 000; backup_native_database 0.1.2 )
backup=("$PREFIX/backups/"*.sql)
assert_file "${backup[0]}" 'test backup'
if [ "$(uname -s)" = Linux ]; then
    [ "$(stat -c %a "${backup[0]}")" = 600 ] || fail "Backup is readable by other users"
fi
# The panel closes before the dump; a failed dump opens it again.
mkdir -p "$framework"
expect_closed=1 backup_result=failure expect_failure 'database backup failed' backup_before_upgrade 0.1.2
[ ! -e "$framework/down" ] && [ ! -e "$framework/proxmotion-upgrade.down" ] || fail "A failed backup left the panel closed"
# An administrator's maintenance mode stays through a failed dump.
touch "$framework/down"
backup_result=failure expect_failure 'database backup failed' backup_before_upgrade 0.1.2
[ -f "$framework/down" ] && [ ! -e "$framework/proxmotion-upgrade.down" ] || fail "The administrator's maintenance mode was changed"
rm -f "$framework/down"
expect_closed=1 backup_before_upgrade 0.1.2
[ -f "$framework/down" ] && [ -f "$framework/proxmotion-upgrade.down" ] || fail "The panel did not stay closed for the upgrade"
artisan "$PREFIX/current" up
rm -f "$framework/proxmotion-upgrade.down" "$PREFIX/backups/"*.sql

pending="$PREFIX/upgrade.pending"
record_target "$pending"
assert_file "$pending" 0.1.9
version=0.1.10 expect_failure 'Finish the pending upgrade to 0.1.9' select_upgrade_target 0.1.2 "$pending"
migration_result=failure expect_failure 'panel stays in maintenance mode' upgrade
[ -f "$framework/down" ] && [ -f "$framework/proxmotion-upgrade.down" ] || fail "Missing maintenance state"
assert_file "$suite/switched" 0.1.9
upgrade
http_status=503 expect_failure 'HTTP health check failed' finish_native_upgrade
[ -f "$framework/down" ] || fail "Health failure left the panel open"
finish_native_upgrade
[ ! -e "$framework/down" ] && [ ! -e "$framework/proxmotion-upgrade.down" ] || fail "Panel did not reopen"
touch "$framework/down"
finish_native_upgrade
[ -f "$framework/down" ] || fail "Administrator maintenance mode should remain active"

# A unit still starting is waited for; one that stays down fails the upgrade.
printf '2\n' > "$suite/starts"
wait_unit_active proxmotion-worker || fail "A unit that finished starting was refused"
assert_file "$suite/starts" 0
failed_unit=proxmotion-worker expect_failure 'proxmotion-worker is not active' finish_native_upgrade

# PHP-FPM drops connections right after its reload: the health check is tried again.
printf '0\n' > "$suite/up_attempts"
# The installer's functions read these variables and call these stubs.
# shellcheck disable=SC2034,SC2317,SC2329
(
    curl() {
        local attempts
        attempts="$(cat "$suite/up_attempts")"
        printf '%s\n' "$((attempts + 1))" > "$suite/up_attempts"
        [ "$attempts" -ge 2 ] || { printf 502; return 0; }
        [ "$attempts" -ge 3 ] || { printf 000; return 7; }
        printf 200
    }
    native_panel_up
) || fail "A panel that answers after PHP-FPM's reload was refused"
assert_file "$suite/up_attempts" 4

# A rollback that stopped after the switch is finished by the same command, with the same source.
# The installer's functions read these variables and call these stubs.
# shellcheck disable=SC2034,SC2317,SC2329
(
    rm -rf -- "${PREFIX:?}/current" "$PREFIX/releases" "$PREFIX/rollback.pending"
    rm -f -- "$framework/down"
    for item in 0.1.8 0.1.9; do
        mkdir -p "$PREFIX/releases/$item/panel/app/Console/Commands/PanelBackups"
        printf '%s\n' "$item" > "$PREFIX/releases/$item/panel/VERSION"
        touch "$PREFIX/releases/$item/panel/app/Console/Commands/PanelBackups/RestorePanelBackup.php"
    done
    ln -s "$PREFIX/releases/0.1.9" "$PREFIX/current"
    assume_yes=1
    keep_database=0
    rollback_to=""
    lock_native() { :; }
    require_release_files() { :; }
    load_saved_options() { :; }
    configure_services() { :; }
    enter_upgrade_maintenance() { touch "$framework/down" "$framework/proxmotion-upgrade.down"; }
    switch_to_release() { ln -sfn "$release" "$PREFIX/current"; }
    start_units() { :; }
    artisan() {
        printf '%s\n' "$2 ${3:-}" >> "$suite/rollback"
        case "$2" in
            panel-backups:find) printf 'backup-uuid.pmxbackup\n' ;;
            up) rm -f "$framework/down" ;;
            down) touch "$framework/down" ;;
        esac
    }
    restore_release_backup() {
        printf 'panel-backups:restore %s %s\n' "${1##*/}" "$2" >> "$suite/rollback"
        [ "${restore_result:-success}" = success ]
    }
    # An older MariaDB client must be detected before a SQL restore can drop the database.
    (
        release_restores_backups() { return 1; }
        native_dump_of() { printf '%s\n' "$suite/native.sql"; }
        valid_native_dump() { :; }
        mariadb() {
            printf '%s\n' "$*" >> "$suite/rollback-client"
            printf "  --version  Show version\\n"
        }
        expect_failure 'MariaDB client does not support sandbox restores' rollback_native
        assert_file "$suite/rollback-client" '--no-defaults --help'
        [ "$(readlink "$PREFIX/current")" = "$PREFIX/releases/0.1.9" ] || fail "Unsupported client switched release"
        [ ! -e "$framework/down" ] || fail "Unsupported client entered maintenance"
    )
    restore_result=failure expect_failure 'rerun sudo proxmotion rollback --to 0.1.8' rollback_native
    assert_file "$PREFIX/rollback.pending" '0.1.9 0.1.8 backup:backup-uuid.pmxbackup'
    # The record of another version is left alone.
    printf '0.1.9 0.1.7 backup:backup-uuid.pmxbackup\n' > "$PREFIX/rollback.pending"
    rollback_to=0.1.8 expect_failure '0.1.8 is not older than the installed 0.1.8' rollback_native
    printf '0.1.9 0.1.8 backup:backup-uuid.pmxbackup\n' > "$PREFIX/rollback.pending"
    rm -f "$suite/rollback"
    rollback_to=0.1.8
    rollback_native > "$suite/result"
    grep -Fq 'Finishing the rollback from 0.1.9 to 0.1.8' "$suite/result" || fail "The rollback was not resumed"
    grep -qx 'panel-backups:restore 0.1.8 backup-uuid.pmxbackup' "$suite/rollback" || fail "The resumed rollback restored another backup"
    if grep -q 'panel-backups:find' "$suite/rollback"; then fail "The resumed rollback looked for another backup"; fi
    [ ! -e "$PREFIX/rollback.pending" ] || fail "A finished rollback stayed pending"

    # --keep-database is remembered too.
    ln -sfn "$PREFIX/releases/0.1.9" "$PREFIX/current"
    rm -f "$suite/rollback"
    ( keep_database=1; http_status=503 expect_failure 'rerun proxmotion rollback --to 0.1.8' rollback_native )
    assert_file "$PREFIX/rollback.pending" '0.1.9 0.1.8 keep'
    rollback_native > "$suite/result"
    if grep -q 'panel-backups:' "$suite/rollback"; then fail "A rollback that keeps the database touched it"; fi
    [ ! -e "$PREFIX/rollback.pending" ] || fail "A finished rollback stayed pending"

    # Given on the second run, it counts more than the backup of the first.
    keep_database=0
    ln -sfn "$PREFIX/releases/0.1.9" "$PREFIX/current"
    ( restore_result=failure expect_failure 'rerun sudo proxmotion rollback --to 0.1.8' rollback_native )
    rm -f "$suite/rollback"
    ( keep_database=1; rollback_native ) > "$suite/result"
    if grep -q 'panel-backups:' "$suite/rollback"; then fail "The resumed rollback ignored --keep-database"; fi

    # A panel opened since then has new changes: the old backup is not restored over them, also
    # not in a maintenance mode an administrator started later.
    for opened in open closed-later; do
        ln -sfn "$PREFIX/releases/0.1.9" "$PREFIX/current"
        ( restore_result=failure expect_failure 'rerun sudo proxmotion rollback --to 0.1.8' rollback_native )
        rm -f "$suite/rollback" "$framework/down"
        if [ "$opened" = closed-later ]; then
            touch -d '1 minute ago' "$PREFIX/rollback.pending"
            touch "$framework/down"
        fi
        expect_failure '0.1.8 is not older than the installed 0.1.8' rollback_native
        [ ! -e "$suite/rollback" ] || fail "A rollback the administrator ended was resumed ($opened)"
        [ ! -e "$PREFIX/rollback.pending" ] || fail "The record of an ended rollback stayed ($opened)"
    done
    rm -f "$framework/down" "$framework/proxmotion-upgrade.down"
)

parse_upgrade_options --compose
mkdir "$suite/compose"
cd "$suite/compose"
docker() {
    [ "$1 $2 $3" = 'compose --env-file .env' ] || fail "Unexpected Compose arguments"
    case "$4" in
        exec)
            if [ "$*" = 'compose --env-file .env exec -T nginx wget -q -T 15 -O /dev/null http://127.0.0.1/up' ]; then
                # Count the attempts; the panel answers once $suite/up_after of them have failed.
                local attempts
                attempts="$(cat "$suite/up_attempts")"
                printf '%s\n' "$((attempts + 1))" > "$suite/up_attempts"
                [ "${panel_up:-yes}" = yes ] && [ "$attempts" -ge "${up_after:-0}" ]
                return
            fi
            printf '%s\n' "${running-0.1.2}" ;;
        pull)
            [ "$PROXMOTION_VERSION" = 0.1.9 ] && [ "$*" = 'compose --env-file .env pull web nginx console-proxy' ] \
                || fail "Unexpected images or target"
            [ "${pull_result:-success}" = success ] ;;
        config) echo web ;;
        up)
            [ "$PROXMOTION_VERSION" = 0.1.9 ] && [ "$*" = 'compose --env-file .env up -d --wait' ] \
                || fail "Unexpected Compose apply arguments"
            [ "${apply_result:-success}" = success ] ;;
        *) fail "Unexpected Compose operation" ;;
    esac
}
printf 'PROXMOTION_VERSION=0.1.2\nPROXMOTION_VERSION=\n' > .env
expect_failure 'Set exactly one PROXMOTION_VERSION' upgrade_compose
printf 'PROXMOTION_VERSION=0.1.2\nPANEL_SETTING=valid\n' > .env
( version=""; parse_upgrade_options --compose --check --beta; upgrade_compose ) > "$suite/result"
grep -Fq 'Target:    0.1.11-beta.2' "$suite/result" || fail "Compose channel"
running=0.1.3 expect_failure 'Running and configured Compose versions differ' upgrade_compose
running='' expect_failure 'web is unavailable' upgrade_compose
( github_response=offline; main version --compose ) > "$suite/result"
grep -Fq 'stable (inferred)' "$suite/result" || fail "Compose version must work offline"
printf 'PROXMOTION_CHANNEL=rc\n' >> .env
( version=""; main upgrade --compose --check ) > "$suite/result"
grep -Fq 'Target:    0.1.10-rc.10' "$suite/result" || fail "Compose preference"
grep -qx 'PROXMOTION_VERSION=0.1.2' .env || fail "Read-only command changed pin"
if command -v flock >/dev/null; then
    (
        exec 8<.
        flock -n 8
        expect_failure 'Another upgrade of this Compose project is running' upgrade_compose
    )
fi
pull_result=failure expect_failure 'Could not pull every target image' upgrade_compose
grep -qx 'PROXMOTION_VERSION=0.1.2' .env || fail "Failed pull rewrote .env"
[ ! -e .proxmotion-upgrade.pending ] || fail "Failed pull marked an upgrade in progress"
apply_result=failure expect_failure 'Check docker compose logs migrate' upgrade_compose
assert_file .proxmotion-upgrade.pending 0.1.9
# Containers up and the version right, but the panel answers no /up: the upgrade stays pending.
printf '0\n' > "$suite/up_attempts"
running=0.1.9 panel_up=no expect_failure 'The panel does not answer /up' upgrade_compose
assert_file "$suite/up_attempts" 15
assert_file .proxmotion-upgrade.pending 0.1.9
# PHP-FPM still starting: the check is tried again until the panel answers.
printf '0\n' > "$suite/up_attempts"
running=0.1.9 up_after=3 upgrade_compose
assert_file "$suite/up_attempts" 4
grep -qx 'PROXMOTION_VERSION=0.1.9' .env || fail "Compose did not write the target version"
grep -qx 'PROXMOTION_CHANNEL=rc' .env || fail "Compose changed the saved channel"
grep -qx 'PANEL_SETTING=valid' .env || fail "Compose changed another environment setting"
[ ! -e .proxmotion-upgrade.pending ] || fail "Completed Compose update left a pending target"

# The updater container also compares the images it pulled with the signed list, before it changes anything.
(
    digest="sha256:$(printf '%064d' 1)"
    list="$(printf '{"format":1,"version":"0.1.9","images":{"proxmotion":"%s","proxmotion-nginx":"%s","proxmotion-updater":"%s","proxmotion-console-proxy":"%s"}}' "$digest" "$digest" "$digest" "$digest")"
    # shellcheck disable=SC2329
    release_curl() {
        [ "${*: -1}" = https://github.com/proxmotion-devs/proxmotion/releases/download/v0.1.9/images.json ] || return 1
        while [ "$1" != -o ]; do shift; done
        printf '%s' "$list" > "$2"
    }
    # shellcheck disable=SC2329
    docker() {
        case "$*" in
            'compose --env-file .env config --services') printf 'web\nmariadb\nupdater\n' ;;
            'compose --env-file .env config --images')
                printf '%s\n' mariadb:11.8 localhost:5005/x/proxmotion:0.1.9 ghcr.io/x/proxmotion-nginx:0.1.9 \
                    ghcr.io/x/proxmotion-console-proxy:0.1.9 ghcr.io/x/proxmotion-updater:0.1.9 ;;
            'image inspect '*) printf '%s\n\n' "${*: -1}@${pulled:-$digest}" ;;
            'compose --env-file .env pull web nginx console-proxy') ;;
            'compose --env-file .env pull updater') echo pull >> "$suite/images-log" ;;
            'compose --env-file .env up -d --wait') echo up >> "$suite/images-log" ;;
            *' wget '*) ;;
            'compose --env-file .env exec '*) cat "$suite/runs" ;;
            *) fail "Unexpected docker arguments: $*" ;;
        esac
    }
    # The runs above still hold the lock of this directory.
    # shellcheck disable=SC2329
    lock_compose() { :; }
    printf 'PROXMOTION_VERSION=0.1.2\n' > .env
    echo 0.1.2 > "$suite/runs"
    version=""
    parse_upgrade_options --compose --verify-images --version 0.1.9
    pulled="sha256:$(printf '%064d' 2)" expect_failure 'is not the one of the release' upgrade_compose
    list='{"format":1,"version":"0.1.8","images":{}}' expect_failure 'list of images of 0.1.9 is not valid' upgrade_compose
    list="${list/proxmotion-nginx/proxmotion-other}" expect_failure 'does not list the image proxmotion-nginx' upgrade_compose
    assert_file .env PROXMOTION_VERSION=0.1.2
    assert_file "$suite/images-log" "$(printf 'pull\npull')"
    ! grep -q up "$suite/images-log" || fail "Unverified images were started"
    : > "$suite/images-log"
    echo 0.1.9 > "$suite/runs"
    printf '0.1.9\n' > .proxmotion-upgrade.pending
    printf 'PROXMOTION_VERSION=0.1.9\n' > .env
    upgrade_compose > "$suite/result"
    assert_file "$suite/images-log" "$(printf 'pull\nup')"
    verify_images=0 compose_upgrade=0 expect_failure 'needs --compose' parse_upgrade_options --verify-images
    # Asked for by the agent before it offers the release.
    if [ "$EUID" -eq 0 ]; then ( version=""; main upgrade --compose --verify-release --version 0.1.9 ) || fail "The signed list was refused"; fi
)

# The same for a Compose rollback, whose target is the configured version once .env is written.
# The installer's functions read these variables and call these stubs.
# shellcheck disable=SC2034,SC2317,SC2329
(
    assume_yes=1
    keep_database=0
    rollback_to=0.1.8
    require_compose_project() { :; }
    # This script still holds the lock of the upgrade above.
    lock_compose() { :; }
    docker() {
        shift 3
        printf '%s %s\n' "$PROXMOTION_VERSION" "$*" >> "$suite/rollback"
        case "$*" in
            *panel-backups:find*) printf 'backup-uuid\n' ;;
            *panel-backups:restore*) [ "${restore_result:-success}" = success ] ;;
            'config --services') printf 'web\n%s\n' "${updater:-}" ;;
            'pull updater') return 1 ;;
            stop*) rm -f "$suite/open" ;;
            up*) touch "$suite/open" ;;
            *127.0.0.1/up) [ -e "$suite/open" ] ;;
        esac
    }
    rm -f "$suite/rollback"
    updater=updater expect_failure 'remove COMPOSE_PROFILES=updater from .env' rollback_compose
    if grep -qE ' (stop|up -d|run .*restore)' "$suite/rollback" || ! grep -qx 'PROXMOTION_VERSION=0.1.9' .env; then
        fail "A rollback without the updater's image changed something"
    fi
    rm -f "$suite/rollback"
    restore_result=failure expect_failure 'rerun proxmotion rollback --compose --to 0.1.8' rollback_compose
    grep -qx 'PROXMOTION_VERSION=0.1.8' .env || fail "The rollback did not write its version"
    assert_file .proxmotion-rollback.pending '0.1.9 0.1.8 backup-uuid'
    rm -f "$suite/rollback"
    printf '0.1.9\n' > .proxmotion-upgrade.pending
    rollback_compose > "$suite/result"
    grep -q '0.1.8 run --rm -T migrate php -r .*panel-backups:restore.* /var/www/panel backup-uuid' <<< "$(tr '\n' ' ' < "$suite/rollback")" \
        || fail "The resumed Compose rollback did not restore the backup"
    if grep -q 'panel-backups:find' "$suite/rollback"; then fail "The resumed Compose rollback looked for another backup"; fi
    if [ -e .proxmotion-rollback.pending ] || [ -e .proxmotion-upgrade.pending ]; then
        fail "A finished Compose rollback left something pending"
    fi
    # Started by hand since then: not resumed.
    printf '0.1.9 0.1.8 backup-uuid\n' > .proxmotion-rollback.pending
    rm -f "$suite/rollback"
    expect_failure '0.1.8 is not older than the configured 0.1.8' rollback_compose
    if grep -q 'panel-backups:' "$suite/rollback"; then fail "A Compose rollback the administrator ended was resumed"; fi
    [ ! -e .proxmotion-rollback.pending ] || fail "The record of an ended Compose rollback stayed"
)

# A first install gives the local Redis a password and loopback addresses through one
# include, and restarts it once per run.
redis_etc="$suite/etc-redis"
mkdir -p "$redis_etc"
printf 'bind 0.0.0.0\n' > "$redis_etc/redis.conf"
redis_version=7.0.15
redis-server() { printf 'Redis server v=%s sha=00000000:0 malloc=jemalloc bits=64\n' "$redis_version"; }
rm -f "$suite/chown" "$suite/systemctl"
configure_redis_auth 'redis-secret-1'
configure_redis_auth 'redis-secret-2'
assert_file "$redis_etc/proxmotion.conf" "$(printf 'bind 127.0.0.1 -::1\nrequirepass redis-secret-2\nrename-command RESTORE ""\nrename-command RESTORE-ASKING ""')"
[ "$(grep -cxF "include $redis_etc/proxmotion.conf" "$redis_etc/redis.conf")" = 1 ] || fail "Redis drop-in included more than once"
grep -qx 'bind 0.0.0.0' "$redis_etc/redis.conf" || fail "redis.conf lost its own settings"
if grep -q 'redis-secret' "$redis_etc/redis.conf"; then fail "The Redis password was written into redis.conf"; fi
assert_file "$suite/chown" "$(printf 'root:redis %s\nroot:redis %s' "$redis_etc/proxmotion.conf" "$redis_etc/proxmotion.conf")"
assert_file "$suite/systemctl" "$(printf 'restart redis-server\nrestart redis-server')"
if [ "$(uname -s)" = Linux ]; then
    [ "$(stat -c %a "$redis_etc/proxmotion.conf")" = 640 ] || fail "Redis drop-in is readable by other users"
fi
# Redis before 6.2 has no optional "-" address.
redis_version=6.0.16
configure_redis_auth 'redis-secret-3'
grep -qx 'bind 127.0.0.1 ::1' "$redis_etc/proxmotion.conf" || fail "Redis 6.0 got an address it cannot read"
# No redis.conf (Redis elsewhere): nothing is written or restarted.
rm -f "$redis_etc/redis.conf" "$redis_etc/proxmotion.conf" "$suite/systemctl"
configure_redis_auth 'redis-secret-4' > /dev/null
if [ -e "$redis_etc/proxmotion.conf" ] || [ -e "$suite/systemctl" ]; then fail "Redis was configured without its redis.conf"; fi

printf '\nUpgrade security and recovery checks passed.\n'
