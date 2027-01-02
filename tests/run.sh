#!/usr/bin/env bash
# ODR test runner.  See tests/README.md.
#
#   ./tests/run.sh unit          unit suite
#   ./tests/run.sh functional    functional suite (kernel, dev database, Redis)
#   ./tests/run.sh all           unit, then functional
#   ./tests/run.sh e2e           RRUFF WordPress flows (on demand only)
#   ./tests/run.sh prepush       what the pre-push hook runs (reads git's pre-push lines on stdin)
#   ./tests/run.sh janitor       removes leftover throwaway test data (tests/bin/janitor.php)
#
# Extra arguments after unit/functional/all/e2e go to PHPUnit (e.g. --filter Foo).
#
# Bypasses for the pre-push hook (every message that blocks a push repeats them):
#   git push --no-verify          skip the hook entirely
#   ODR_PREPUSH=skip git push     skip, with a banner; logged to $ODR_TESTS_CACHE/bypass.log
#   ODR_PREPUSH=unit git push     unit suite only (use when the database or Redis is down); also logged
#
# Environment (all optional):
#   ODR_TESTS_CACHE         state folder, default ~/.cache/odr-tests (lock, passed-tree cache, persistent worktree, logs)
#   ODR_TESTS_LOCK_TIMEOUT  seconds to wait for another run, default 1800; then the run fails
#   ODR_PREPUSH_DB_SOCKET   database socket, default /var/run/mysqld/mysqld.sock
#   ODR_PREPUSH_DB_HOST / ODR_PREPUSH_DB_PORT        database TCP address, default 127.0.0.1:3306
#   ODR_PREPUSH_REDIS_HOST / ODR_PREPUSH_REDIS_PORT  default 127.0.0.1:6379
#   ODR_PREPUSH_PHPUNIT_ARGS  extra PHPUnit arguments for the hook's runs (such a run is not remembered as a pass)
set -Eeuo pipefail

# git exports GIT_DIR, GIT_WORK_TREE, GIT_INDEX_FILE ... to hooks; left set they would make every git command below
# act on the PUSHING repository instead of the one named with -C.
# shellcheck disable=SC2046
unset $(git rev-parse --local-env-vars) 2>/dev/null || true

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
TOP="$(cd "$SCRIPT_DIR/.." && pwd)"
CACHE="$(realpath -m "${ODR_TESTS_CACHE:-$HOME/.cache/odr-tests}")"
LOCK_TIMEOUT="${ODR_TESTS_LOCK_TIMEOUT:-1800}"
PHPUNIT=(php vendor/phpunit/phpunit/phpunit -c phpunit.xml.dist)

# Paths whose change makes the hook remind you to run the e2e (RRUFF WordPress) tests.  Extended regex, matched
# against the file names in the pushed range, case-insensitively.
WP_PATHS='^app/config/security\.yml\.dist$|^app/config/(config|routing|parameters)\.yml\.dist$|^app/AppKernel\.php$|^web/app\.php$|^src/ODR/AdminBundle/Component/Security/|^src/ODR/AdminBundle/Component/Event/WPAutoLoginSubscriber\.php$|^src/ODR/OpenRepository/UserBundle/|^tests/E2E/|^setup_api_refresh_tokens\.sh$|(^|/)GateMemberPassSubscriber\.php$|(^|/)ODRUserController\.php$|(^|/)wordpress'

BYPASS_HINT='To bypass: git push --no-verify | ODR_PREPUSH=skip git push | ODR_PREPUSH=unit git push (unit only, when the database is down)'
ZERO='0000000000000000000000000000000000000000'
WT=""

block() { { echo "pre-push: $*"; echo "$BYPASS_HINT"; } >&2; exit 1; }

raise_stack() {
    # large generated PHP files segfault with the default 8 MB stack
    ulimit -s unlimited 2>/dev/null || ulimit -s "$(ulimit -H -s)" 2>/dev/null || true
}

# ---- preflight: database and Redis -----------------------------------------------------------------------
tcp_ok() { php -r '$s=@stream_socket_client("tcp://".$argv[1].":".$argv[2],$e,$m,2); exit($s?0:1);' "$1" "$2"; }
sock_ok() { php -r '$s=@stream_socket_client("unix://".$argv[1],$e,$m,2); exit($s?0:1);' "$1"; }

preflight() {
    local problems=""
    local rh="${ODR_PREPUSH_REDIS_HOST:-127.0.0.1}" rp="${ODR_PREPUSH_REDIS_PORT:-6379}"
    local dh="${ODR_PREPUSH_DB_HOST:-127.0.0.1}" dp="${ODR_PREPUSH_DB_PORT:-3306}"
    local ds="${ODR_PREPUSH_DB_SOCKET:-/var/run/mysqld/mysqld.sock}"
    tcp_ok "$rh" "$rp" || problems="${problems}  - Redis is not reachable at ${rh}:${rp}"$'\n'
    if ! tcp_ok "$dh" "$dp" && ! { [ -S "$ds" ] && sock_ok "$ds"; }; then
        problems="${problems}  - the database is not reachable at ${dh}:${dp} or ${ds}"$'\n'
    fi
    if [ -n "$problems" ]; then
        {
            echo "ODR tests cannot run: a required service is down."
            printf '%s' "$problems"
            echo "$BYPASS_HINT"
        } >&2
        return 1
    fi
}

# ---- lock: one database-backed run at a time (fd 9; test processes get it closed) -------------------------
take_lock() {
    mkdir -p "$CACHE"
    exec 9>"$CACHE/run.lock"
    if ! flock -n 9; then
        echo "Another ODR test run holds the lock ($CACHE/run.lock); waiting up to ${LOCK_TIMEOUT}s..." >&2
        if ! flock -w "$LOCK_TIMEOUT" 9; then
            echo "Gave up waiting for the lock after ${LOCK_TIMEOUT}s (ODR_TESTS_LOCK_TIMEOUT). The test run did not happen." >&2
            return 1
        fi
        echo "Lock acquired." >&2
    fi
}

# ---- run one suite in a checkout ------------------------------------------------------------------------
# run_suite <dir> <suite> <stream|quiet> [phpunit args...]
# stream: output appears as it is produced (manual runs).  quiet: output is kept in a log and shown only on failure.
run_suite() {
    local dir="$1" suite="$2" how="$3"; shift 3
    local start=$SECONDS rc=0 took
    if [ "$how" = stream ]; then
        echo "== $suite: running..."
        (cd "$dir" && "${PHPUNIT[@]}" --testsuite "$suite" "$@" 9>&-) || rc=$?
        took=$((SECONDS - start))
        if [ "$rc" -ne 0 ]; then echo "== $suite: FAILED (exit $rc, ${took}s)" >&2; return "$rc"; fi
        echo "== $suite: passed (${took}s)"
        return 0
    fi
    local log="$CACHE/last-$suite.log"
    mkdir -p "$CACHE"
    echo "== $suite: running..."
    (cd "$dir" && "${PHPUNIT[@]}" --testsuite "$suite" --colors=never --fail-on-empty-test-suite "$@" 9>&-) >"$log" 2>&1 || rc=$?
    took=$((SECONDS - start))
    if [ "$rc" -ne 0 ]; then
        cat "$log" >&2
        echo "== $suite: FAILED (exit $rc, ${took}s).  Full output above; also in $log" >&2
        return "$rc"
    fi
    echo "== $suite: passed (${took}s)  $(grep -E '^(OK|Tests:)' "$log" | tail -1)"
}

# ---- plain subcommands (current checkout) ---------------------------------------------------------------
cmd_unit() { raise_stack; run_suite "$TOP" unit stream "$@"; }
cmd_functional() { raise_stack; preflight || exit 1; take_lock || exit 1; run_suite "$TOP" functional stream "$@"; }
cmd_all() { cmd_unit "$@"; cmd_functional "$@"; }
cmd_e2e() { raise_stack; preflight || exit 1; take_lock || exit 1; run_suite "$TOP" e2e stream "$@"; }

cmd_janitor() {
    if [ -f "$TOP/tests/bin/janitor.php" ]; then
        raise_stack
        (cd "$TOP" && exec php tests/bin/janitor.php "$@")
    else
        echo "The janitor is not built yet (tests/bin/janitor.php does not exist)."
    fi
}

# ---- pre-push: the persistent worktree --------------------------------------------------------------------
# A valid pre-push worktree: a linked worktree of THIS repository, under $CACHE/prepush/.
worktree_ok() { # path
    local wt="$1" common gd
    [ -e "$wt/.git" ] || return 1
    common="$(git -C "$TOP" rev-parse --path-format=absolute --git-common-dir)" || return 1
    [ "$(git -C "$wt" rev-parse --show-toplevel 2>/dev/null)" = "$wt" ] || return 1
    gd="$(git -C "$wt" rev-parse --path-format=absolute --git-dir 2>/dev/null)" || return 1
    case "$gd" in "$common"/worktrees/*) return 0 ;; *) return 1 ;; esac
}

ensure_worktree() { # sets WT
    local id common
    common="$(git -C "$TOP" rev-parse --path-format=absolute --git-common-dir)"
    id="$(printf '%s' "$common" | sha1sum | cut -c1-12)"
    WT="$CACHE/prepush/$id"
    if ! worktree_ok "$WT"; then
        echo "pre-push: creating the persistent test worktree $WT"
        mkdir -p "$CACHE/prepush"
        git -C "$TOP" worktree unlock "$WT" 2>/dev/null || true
        [ ! -e "$WT" ] || rm -rf -- "${CACHE:?}/prepush/$id"
        git -C "$TOP" worktree prune
        git -C "$TOP" worktree add --detach --force "$WT" HEAD >&2
        git -C "$TOP" worktree lock --reason "ODR pre-push tests" "$WT" 2>/dev/null || true
    fi
    worktree_ok "$WT" || block "the persistent test worktree $WT is not a valid worktree of this repository; refusing to touch it."
}

prepare_worktree() { # sha
    worktree_ok "$WT" || block "the persistent test worktree $WT is not a valid worktree of this repository; refusing to touch it."
    git -C "$WT" checkout -q -f --detach "$1"
    git -C "$WT" clean -q -fd        # keeps ignored files (var/cache/test: the warm cache)
    ln -sfn "$TOP/vendor" "$WT/vendor"
    [ -e "$WT/vendor/phpunit/phpunit/phpunit" ] || block "no usable vendor/ found (looked for $TOP/vendor/phpunit/phpunit/phpunit). Run composer install there, or link vendor/ to a checkout that has it (ln -s <main checkout>/vendor $TOP/vendor)."
}

# ---- pre-push: the pass cache -----------------------------------------------------------------------------
# A pass is remembered per tree, PHP version and vendor fingerprint; runs with extra PHPUnit arguments are not remembered.
fingerprint() {
    { php -r 'echo PHP_VERSION;'; echo; sha1sum "$TOP/vendor/composer/installed.json" 2>/dev/null || echo none; } | sha1sum | cut -c1-12
}
cache_hit() { # tree mode
    [ -z "${ODR_PREPUSH_PHPUNIT_ARGS:-}" ] || return 1
    [ -f "$CACHE/passed/$1.$FP.all" ] && return 0
    [ "$2" = unit ] && [ -f "$CACHE/passed/$1.$FP.unit" ]
}
cache_store() { # tree mode
    [ -z "${ODR_PREPUSH_PHPUNIT_ARGS:-}" ] || return 0
    touch "$CACHE/passed/$1.$FP.$2"
}

prepush_suites() { # mode
    local mode="$1" extra=()
    if [ -n "${ODR_PREPUSH_PHPUNIT_ARGS:-}" ]; then read -r -a extra <<<"$ODR_PREPUSH_PHPUNIT_ARGS"; fi
    run_suite "$WT" unit quiet "${extra[@]}" || return 1
    [ "$mode" = all ] || return 0
    run_suite "$WT" functional quiet "${extra[@]}" || return 1
}

cmd_prepush() {
    local mode="${ODR_PREPUSH:-all}"
    local remote="${1:-origin}" input=""
    mkdir -p "$CACHE/passed"
    trap 'echo "pre-push: the hook hit an error (line $LINENO); the push was blocked." >&2; echo "$BYPASS_HINT" >&2' ERR

    # git's lines: <local ref> <local sha> <remote ref> <remote sha>
    if [ ! -t 0 ]; then input="$(cat)"; fi

    if [ "$mode" = skip ]; then
        {
            echo "################################################################"
            echo "# ODR_PREPUSH=skip: the pre-push tests were NOT run for this push."
            echo "################################################################"
        } >&2
        printf '%s %s skipped pre-push tests in %s (remote %s): %s\n' "$(date -Is)" "${USER:-?}" "$TOP" "$remote" \
            "$(printf '%s' "$input" | awk 'NF{printf "%s %s; ", $1, substr($2,1,10)}')" >>"$CACHE/bypass.log"
        return 0
    fi
    case "$mode" in all|unit) ;; *) block "unknown ODR_PREPUSH value '$mode' (use skip, unit, or leave it unset)." ;; esac

    local shas=() files="" lref lsha rref rsha commit
    while read -r lref lsha rref rsha; do
        [ -n "${lsha:-}" ] || continue
        if [ "$lsha" = "$ZERO" ]; then echo "pre-push: $rref is a branch deletion; nothing to test." >&2; continue; fi
        commit="$(git -C "$TOP" rev-parse -q --verify "${lsha}^{commit}" 2>/dev/null)" || { echo "pre-push: $lref is not a commit; skipped." >&2; continue; }
        shas+=("$commit")
        if [ "$rsha" != "$ZERO" ] && git -C "$TOP" cat-file -e "${rsha}^{commit}" 2>/dev/null; then
            files+="$(git -C "$TOP" log --name-only --format= "$rsha..$commit")"$'\n'
        elif git -C "$TOP" remote | grep -Fxq -- "$remote"; then
            files+="$(git -C "$TOP" log --name-only --format= "$commit" --not --remotes="$remote")"$'\n'
        else   # pushing to a URL: compare with everything already fetched
            files+="$(git -C "$TOP" log --name-only --format= "$commit" --not --remotes)"$'\n'
        fi
    done <<<"$input"

    if [ "${#shas[@]}" -eq 0 ]; then return 0; fi

    if grep -Eiq "$WP_PATHS" <<<"$files"; then
        echo "pre-push: REMINDER: this push touches WordPress/login-related files. The RRUFF WordPress checks (e2e) are not part of the hook; run ./tests/run.sh e2e when you can." >&2
    fi

    FP="$(fingerprint)"
    local todo=() sha tree
    local -A seen=()
    for sha in "${shas[@]}"; do
        [ -z "${seen[$sha]:-}" ] || continue
        seen[$sha]=1
        tree="$(git -C "$TOP" rev-parse "${sha}^{tree}")"
        if cache_hit "$tree" "$mode"; then
            echo "pre-push: ${sha:0:10} (tree ${tree:0:10}) already passed; skipping."
        elif ! git -C "$TOP" cat-file -e "$sha:phpunit.xml.dist" 2>/dev/null; then
            echo "pre-push: ${sha:0:10} has no phpunit.xml.dist (older than the test suite); skipped."
        else
            todo+=("$sha")
        fi
    done
    [ "${#todo[@]}" -gt 0 ] || return 0

    if [ "$mode" = unit ]; then
        printf '%s %s ODR_PREPUSH=unit (unit tests only) in %s (remote %s): %s\n' "$(date -Is)" "${USER:-?}" "$TOP" "$remote" \
            "$(printf '%s' "$input" | awk 'NF{printf "%s %s; ", $1, substr($2,1,10)}')" >>"$CACHE/bypass.log"
    fi

    raise_stack
    [ "$mode" != all ] || preflight || exit 1
    take_lock || block "could not get the test-run lock."

    for sha in "${todo[@]}"; do
        tree="$(git -C "$TOP" rev-parse "${sha}^{tree}")"
        if cache_hit "$tree" "$mode"; then   # another run passed it while we waited
            echo "pre-push: ${sha:0:10} passed in another run; skipping."
            continue
        fi
        ensure_worktree
        echo "pre-push: testing ${sha:0:10} (tree ${tree:0:10}) in $WT"
        prepare_worktree "$sha"
        local start=$SECONDS
        if ! prepush_suites "$mode"; then
            block "TESTS FAILED for ${sha:0:10}; the push was blocked."
        fi
        cache_store "$tree" "$mode"
        echo "pre-push: ${sha:0:10} passed in $((SECONDS - start))s."
    done
}

usage() {
    cat >&2 <<'USAGE'
ODR test runner.  See tests/README.md.

  ./tests/run.sh unit          unit suite
  ./tests/run.sh functional    functional suite (kernel, dev database, Redis)
  ./tests/run.sh all           unit, then functional
  ./tests/run.sh e2e           RRUFF WordPress flows (on demand only)
  ./tests/run.sh prepush       what the pre-push hook runs (git's pre-push lines on stdin)
  ./tests/run.sh janitor       remove leftover throwaway test data
Extra arguments after unit/functional/all/e2e go to PHPUnit.
USAGE
}

# ---- dispatch -----------------------------------------------------------------------------------------------
sub="${1:-}"
[ $# -eq 0 ] || shift
case "$sub" in
    unit)        cmd_unit "$@" ;;
    functional)  cmd_functional "$@" ;;
    all)         cmd_all "$@" ;;
    e2e)         cmd_e2e "$@" ;;
    prepush)     cmd_prepush "$@" ;;
    janitor)     cmd_janitor "$@" ;;
    *)
        usage
        [ -z "$sub" ] || echo "Unknown subcommand: $sub" >&2
        exit 64
        ;;
esac
