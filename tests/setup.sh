#!/usr/bin/env bash
# One-time setup for the ODR tests in THIS clone: enables the pre-push hook and prepares the private config.
# Run it from the main clone (not from a git worktree).  Repo-local git config only; never global.
set -euo pipefail

TOP="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
# the same file the suite reads: $ODR_TEST_CONFIG, else ~/.config/odr-tests/odr-tests.ini
INI="${ODR_TEST_CONFIG:-$HOME/.config/odr-tests/odr-tests.ini}"
CONF_DIR="$(dirname "$INI")"
problems=0
say() { printf '%s\n' "$*"; }
bad() { printf 'MISSING: %s\n' "$*"; problems=$((problems + 1)); }

gitdir="$(git -C "$TOP" rev-parse --path-format=absolute --git-dir)"
common="$(git -C "$TOP" rev-parse --path-format=absolute --git-common-dir)"
if [ "$gitdir" != "$common" ] && [ "${1:-}" != "--force" ]; then
    echo "This is a git worktree; its config is shared with the main clone, so run ./tests/setup.sh there." >&2
    echo "(Use --force if you really mean to set core.hooksPath for the shared repository config.)" >&2
    exit 1
fi

chmod +x "$TOP/tests/run.sh" "$TOP/.githooks/pre-push"
git -C "$TOP" config core.hooksPath .githooks
say "Pre-push hook enabled for this clone (core.hooksPath=.githooks)."

[ -d "$CONF_DIR" ] || { mkdir -p "$CONF_DIR"; chmod 0700 "$CONF_DIR"; }
if [ -e "$INI" ]; then
    say "Private config exists: $INI"
else
    (umask 077; cp "$TOP/tests/odr-tests.ini.dist" "$INI")
    chmod 0600 "$INI"
    say "Created $INI (mode 0600) from the template: edit [db] parameters and allowed_databases."
fi
if ! grep -Eq '^parameters[[:space:]]*=[[:space:]]*[^[:space:];]' "$INI" \
   || ! grep -Eq '^allowed_databases[[:space:]]*=[[:space:]]*[^[:space:];]' "$INI" \
   || grep -Eq '^(parameters[[:space:]]*=[[:space:]]*/absolute/path|allowed_databases[[:space:]]*=[[:space:]]*your_dev)' "$INI"; then
    bad "[db] parameters and/or allowed_databases are not filled in in $INI"
fi
[ "$(stat -c %a "$INI")" = 600 ] || bad "$INI must have mode 0600 (chmod 600 it)"

command -v php >/dev/null || bad "php is not installed"
[ -e "$TOP/vendor/phpunit/phpunit/phpunit" ] || bad "vendor/phpunit is missing (vendor/ must exist or link to a checkout that has it)"
command -v flock >/dev/null || bad "flock is not installed (util-linux)"

if php -r '$s=@stream_socket_client("tcp://127.0.0.1:6379",$e,$m,2); exit($s?0:1);'; then say "Redis: reachable"; else bad "Redis is not reachable at 127.0.0.1:6379"; fi
if php -r '$s=@stream_socket_client("tcp://127.0.0.1:3306",$e,$m,2); if(!$s)$s=@stream_socket_client("unix:///var/run/mysqld/mysqld.sock",$e,$m,2); exit($s?0:1);'; then
    say "Database: reachable"
else
    bad "the database is not reachable at 127.0.0.1:3306 or /var/run/mysqld/mysqld.sock"
fi

if [ "$problems" -gt 0 ]; then
    say "Setup finished with $problems problem(s) listed above."
    exit 1
fi
say "Setup complete.  Try ./tests/run.sh unit, then ./tests/run.sh all."
