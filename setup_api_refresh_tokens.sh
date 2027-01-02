#!/bin/bash
# setup_api_refresh_tokens.sh - add the API login settings to an instance's live config: the
# refresh tokens (gesdinet/jwt-refresh-token-bundle) and the public access rule for the AI agent
# guide (/api/v5/ai-guide), and, for sites that run ODR inside WordPress (RRUFF), the WordPress
# authenticator and the access rules that also match the /odr prefix.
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

php -- "$CONF" "$(cd "$(dirname "$0")" && pwd)" <<'PHP'
<?php
$conf = $argv[1];
// This checkout's Symfony YAML parser checks each file before it is saved: a file that wouldn't
//  parse is left as it was (a broken security.yml or config.yml stops the whole site)
$autoload = $argv[2] . '/vendor/autoload.php';
if (is_file($autoload))
    require $autoload;
else
    echo "(no $autoload: files are saved without checking that they still parse)\n";
function yaml_problem(string $text): ?string {
    if (!class_exists('Symfony\\Component\\Yaml\\Yaml'))
        return null;    // no parser to hand: save as before
    try {
        Symfony\Component\Yaml\Yaml::parse($text, Symfony\Component\Yaml\Yaml::PARSE_CUSTOM_TAGS);
        return null;
    }
    catch (Throwable $e) {
        return $e->getMessage();
    }
}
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
        if (!copy($file, "$file.bak.$stamp")) {
            fwrite(STDERR, "$name: couldn't back it up, so it was left alone and the run stopped\n");
            exit(1);
        }
        $backed_up[$name] = true;
    }
    $result = substr($text, 0, $at) . $block . substr($text, $at);
    if (($problem = yaml_problem($result)) !== null) {
        echo "$name: adding $what would break the file ($problem); left alone, add it by hand from $name.dist\n";
        $failed = true;
        continue;
    }
    file_put_contents($file, $result);
    echo "$name: added $what (backup: $name.bak.$stamp)\n";
}

// ---- Sites that run ODR inside WordPress (RRUFF) mount the web routes under /odr, so the
//  access_control rules (^/admin, ^/edit, ...) never matched there.  Two changes to security.yml:
//  (1) the WordPress authenticator in the main firewall, which logs the WordPress user in before
//      the rules are checked;
//  (2) every web rule also matching the /odr prefix: ^/admin/user/list -> '^/(odr/)?admin/user/list'.
//  API, token and ai-guide rules are not touched.  Both are harmless on sites that aren't
//  WordPress-integrated (the authenticator then never supports a request, and nothing is
//  served under /odr).
$name = 'security.yml';
$file = "$conf/$name";
$text = file_get_contents($file);
$new = $text;

$auth_block = <<<'YML'
            # Sites that run ODR inside WordPress (RRUFF): logs in the WordPress user's ODR account
            # (matched by email) here, before access_control is checked.  Does nothing on other sites.
            custom_authenticators:
                - ODR\AdminBundle\Component\Security\WordPressAuthenticator
            entry_point: form_login

YML;
$have_auth = preg_match('/^[ \t]+- *ODR\\\\AdminBundle\\\\Component\\\\Security\\\\WordPressAuthenticator\b/m', $new) === 1;
if ($have_auth) {
    echo "$name: already has the WordPress authenticator, left alone\n";
}
else {
    $anchor = '/^        main:\n            pattern: \^\/\n/m';
    if (preg_match_all($anchor, $new, $m, PREG_OFFSET_CAPTURE) !== 1) {
        echo "$name: can't find the main firewall to put the WordPress authenticator in; add it by hand from $name.dist\n";
        $failed = true;
    }
    elseif (preg_match('/^        main:\n(?:            .*\n|\s*\n)*?            (custom_authenticators|entry_point):/m', $new)) {
        echo "$name: the main firewall already has custom_authenticators or entry_point; add the WordPress authenticator to it by hand from $name.dist\n";
        $failed = true;
    }
    else {
        $at = $m[0][0][1] + strlen($m[0][0][0]);
        $new = substr($new, 0, $at) . $auth_block . substr($new, $at);
        $have_auth = true;
        echo "$name: added the WordPress authenticator to the main firewall\n";
    }
}

$web = 'admin|edit|design|login|register|resetting|save_fragment|search|view|session|beanstalk|csvexport|csvimport|jobs|redirect|profile_edit|profile_save';
// Without the authenticator the /odr rules would send every WordPress user on a WordPress site
//  to an ODR login they have no password for, so they only go in together
if ($have_auth) {
    $new = preg_replace('/^([ \t]*- \{ *path: *)\^\/(' . $web . ')([^,\s\'"]*)( *,)/m', "$1'^/(odr/)?$2$3'$4", $new, -1, $count);
    echo $count ? "$name: $count access rules now also match the /odr prefix\n" : "$name: no access rules left to change for the /odr prefix\n";
    // Rules the pattern above didn't rewrite (a quoted one, for instance).  A rule with a comma
    //  inside its regex would be cut at the comma: the YAML check before saving catches that.
    if (preg_match_all('/^[ \t]*- \{ *path: *[\'"]?\^\/(' . $web . ')/m', $new, $left))
    {
        echo "$name: " . count($left[0]) . " access rule(s) still don't match the /odr prefix; change them by hand as in $name.dist\n";
        $failed = true;
    }
}
else {
    echo "$name: the access rules were NOT changed for the /odr prefix, because the WordPress authenticator isn't in place (WordPress users would be locked out of /odr pages)\n";
}

if ($new !== $text && ($problem = yaml_problem($new)) !== null) {
    echo "$name: the WordPress changes would break the file ($problem); left alone, make them by hand from $name.dist\n";
    $failed = true;
}
elseif ($new !== $text) {
    if (!isset($backed_up[$name])) {
        if (!copy($file, "$file.bak.$stamp")) {
            fwrite(STDERR, "$name: couldn't back it up, so it was left alone and the run stopped\n");
            exit(1);
        }
        $backed_up[$name] = true;
    }
    file_put_contents($file, $new);
    echo "$name: saved (backup: $name.bak.$stamp)\n";
}

exit($failed ? 1 : 0);
PHP

echo
echo "Next, in $DIR:"
echo "  php app/console doctrine:migrations:migrate      # creates the refresh_tokens and api_device_logins tables"
echo "  then clear the cache"
