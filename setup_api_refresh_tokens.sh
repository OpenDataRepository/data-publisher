#!/bin/bash
# setup_api_refresh_tokens.sh - add the API login settings to an instance's live config: the
# refresh tokens (gesdinet/jwt-refresh-token-bundle) and the public access rule for the AI agent
# guide (/api/v5/ai-guide).
#
#   sudo ./setup_api_refresh_tokens.sh [INSTANCE_DIR]     (default: this checkout)
#
# config.yml, security.yml and routing.yml are not in git (only their .dist copies are), so a
# deploy has to add these settings to each instance by hand.  This does it: each file is backed
# up once (.bak.<time>) and each block inserted where the .dist copies have it.  A block that is
# already there is left alone, so it is safe to run again, and running it again after an update
# adds only the blocks that are new.
#
# Run it BEFORE clearing the cache: once AppKernel registers the bundle, a container built
# without these settings breaks every API login.
#
# Then:  php app/console doctrine:migrations:migrate   (creates the refresh_tokens table)
#        clear the cache
set -euo pipefail

DIR="${1:-$(cd "$(dirname "$0")" && pwd)}"
CONF="$DIR/app/config"
[ -f "$CONF/config.yml" ] && [ -f "$CONF/security.yml" ] && [ -f "$CONF/routing.yml" ] \
  || { echo "No config.yml, security.yml and routing.yml in $CONF" >&2; exit 1; }

php -- "$CONF" <<'PHP'
<?php
$conf = $argv[1];
$stamp = date('Ymd-His');

$config_block = <<<'YML'

# Refresh tokens (gesdinet/jwt-refresh-token-bundle): an API client trades one at
# POST /api/v5/token/refresh for a new JWT, so people and AI agents don't send the password again.
# Each login response now also carries "refresh_token" (and its expiry); older clients ignore it.
gesdinet_jwt_refresh_token:
    refresh_token_class: ODR\OpenRepository\UserBundle\Entity\RefreshToken
    ttl: 2592000                 # 30 days...
    single_use: true             # ...each refresh hands back a new refresh token and drops the old one
    single_use_ttl_update: true  # ...and the new one starts a fresh 30 days, so steady use never expires
    max_tokens_per_user: 10      # signed-in devices per user; the least recently used is dropped
    hash_tokens:
        enabled: true            # store only a hash: a copy of the table can't be used to refresh
        accept_stored_in_the_clear: false
    return_expiration: true      # login/refresh responses include refresh_token_expiration

YML;

$security_block = <<<'YML'
        # Refresh tokens: POST /api/v5/token/refresh {"refresh_token": "..."} returns a new JWT
        # (and a new refresh token: they're single use).  POST /api/v5/token/revoke with the same
        # body deletes the refresh token ("log out" for API clients).  This firewall has to come
        # before login_v5, whose unanchored pattern would also match these paths.  The prefixed
        # mounts (/odr, /odr_rruff, /odr_data) reach it too, as they do login_v5.
        token_refresh_v5:
            pattern: /api/v5/token/(refresh|revoke)$
            stateless: true
            provider: fos_userbundle
            refresh_jwt:
                check_path: api_token_refresh_v5
                invalidate_token_on_logout: true
            logout:
                path: api_token_revoke_v5


YML;

$guide_rule_block = <<<'YML'
        # The AI agent guide and its script (DeviceLoginController), readable without a login
        - { path: '^/api/v5/ai-guide(/odr\.py)?$', role: PUBLIC_ACCESS }

YML;

$routing_block = <<<'YML'
# Refresh tokens (gesdinet/jwt-refresh-token-bundle).  No controller: the token_refresh_v5
# firewall in security.yml answers both before routing reaches one.
api_token_refresh_v5:
    path: /api/v5/token/refresh
    methods: [POST]

api_token_revoke_v5:
    path: /api/v5/token/revoke
    methods: [POST]


YML;

// [file, what it adds, marker that means "already done", anchor line, insert before or after the
//  anchor, block]
$jobs = [
    ['config.yml',   'the refresh-token settings', 'gesdinet_jwt_refresh_token:', '/^lexik_jwt_authentication:\n(?:[ \t]+.*\n)*/m', 'after',  $config_block],
    ['security.yml', 'the refresh-token firewall', 'token_refresh_v5:',           '/^[ \t]+login_v5:\n/m',                           'before', $security_block],
    ['security.yml', 'the AI guide access rule',   'ai-guide',                    '/^[ \t]*- \{ *path: *\^\/api *, *role: *IS_AUTHENTICATED_FULLY *\}.*\n/m', 'before', $guide_rule_block],
    ['routing.yml',  'the refresh-token routes',   'api_token_refresh_v5:',       '/^api_login_check_v5:\n/m',                       'before', $routing_block],
];
$backed_up = [];

$failed = false;
foreach ($jobs as [$name, $what, $marker, $anchor, $where, $block]) {
    $file = "$conf/$name";
    $text = file_get_contents($file);
    if (strpos($text, $marker) !== false) {
        echo "$name: already has $what, left alone\n";
        continue;
    }
    if (preg_match_all($anchor, $text, $m, PREG_OFFSET_CAPTURE) !== 1) {
        echo "$name: can't find where to put $what (looked for $anchor); add it by hand from $name.dist\n";
        $failed = true;
        continue;
    }
    [$found, $offset] = $m[0][0];
    $at = $where === 'after' ? $offset + strlen($found) : $offset;
    if (!isset($backed_up[$name])) {     // the file as it was before this run, not between jobs
        copy($file, "$file.bak.$stamp") or die("$name: couldn't back it up\n");
        $backed_up[$name] = true;
    }
    file_put_contents($file, substr($text, 0, $at) . $block . substr($text, $at));
    echo "$name: added $what (backup: $name.bak.$stamp)\n";
}
exit($failed ? 1 : 0);
PHP

echo
echo "Next, in $DIR:"
echo "  php app/console doctrine:migrations:migrate      # creates the refresh_tokens and api_device_logins tables"
echo "  then clear the cache"
