#!/usr/bin/env bash
set -euo pipefail

installer="$(cd "$(dirname "$0")" && pwd)/installer/install.sh"
suite="$(mktemp -d)"
trap 'rm -rf -- "$suite"' EXIT

# Use an isolated prefix. Replace system services, GitHub and Docker so these
# tests never touch a live host.
sed "s|^readonly PREFIX=.*|readonly PREFIX=\"$suite/native\"|" "$installer" > "$suite/install.sh"
# shellcheck source=/dev/null
source "$suite/install.sh"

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

cp "$suite/install.sh" "$suite/proxmotion"
bash "$suite/proxmotion" > "$suite/help"
grep -Fq 'proxmotion upgrade [--check]' "$suite/help" || fail "The host command did not show its usage"
expect_failure 'Use proxmotion upgrade' bash "$suite/proxmotion" --version 0.1.9

if ! command -v flock >/dev/null; then
    # Git Bash does not ship flock. The contention assertion runs on Linux.
    lock_compose() { :; }
fi

chown() { :; }
if [[ "$(uname -s)" == MINGW* ]]; then
    install() {
        # Git Bash on Windows cannot set POSIX directory permissions.
        [ "$1 $2 $3" = '-d -m 0700' ] || fail "Unexpected install arguments"
        mkdir -p "$4"
    }
fi

release_curl() {
    if [ "$1" = --max-time ] && [[ "$3" == */releases/latest ]]; then
        [ "${github_response:-}" != offline ] || return 7
        printf '{"tag_name": "v%s"}\n' "${github_response:-0.1.9}"
        return
    fi
    if [ "$1" = --max-time ]; then shift 2; fi
    [ "$1" = -o ] || fail "Missing download path"
    case "$3" in
        *.sha256) cp "$suite/checksum" "$2" ;;
        *.tar.gz) cp "$suite/release.tar.gz" "$2" ;;
        *) fail "Unexpected release URL $3" ;;
    esac
}

[[ "$(latest_version)" = 0.1.9 ]] || fail "Latest did not resolve"
github_response=0.1.9-rc.1 expect_failure 'valid stable release' latest_version
github_response=offline expect_failure 'Could not query GitHub' latest_version
expect_failure 'needs a release' parse_upgrade_options --version ../0.1.9
expect_failure 'needs a release' parse_upgrade_options --version
is_newer 0.1.9 0.1.9-rc.5 || fail "Stable must follow its prerelease"
is_newer 0.1.9-rc.10 0.1.9-rc.2 || fail "RC numbers must sort numerically"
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
sha256sum "$suite/release.tar.gz" > "$suite/checksum"
version=0.1.10 expect_failure 'archive holds version 0.1.9' fetch_release
( version=0.1.9; fetch_release )
assert_file "$PREFIX/releases/0.1.9/panel/VERSION" 0.1.9
mv "$PREFIX/releases/0.1.9/panel/vendor/autoload.php" "$suite/autoload.php"
version=0.1.9 expect_failure "release at $PREFIX/releases/0.1.9 is incomplete" fetch_release
mv "$suite/autoload.php" "$PREFIX/releases/0.1.9/panel/vendor/autoload.php"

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
    [ "$1" = is-active ] || return 0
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
curl() { printf '%s' "${http_status:-200}"; }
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
            printf '%s\n' "${running:-0.1.2}" ;;
        pull)
            [ "$PROXMOTION_VERSION" = 0.1.9 ] && [ "$*" = 'compose --env-file .env pull web nginx console-proxy' ] \
                || fail "Unexpected images or target"
            [ "${pull_result:-success}" = success ] ;;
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
grep -qx 'PANEL_SETTING=valid' .env || fail "Compose changed another environment setting"
[ ! -e .proxmotion-upgrade.pending ] || fail "Completed Compose update left a pending target"
printf '\nUpgrade security and recovery checks passed.\n'
