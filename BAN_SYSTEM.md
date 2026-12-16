# Ban System and Gate

Protects the sites on an ODR server from automated traffic in two layers:

- **The gate** (Apache). Every visitor must pass a check (Google reCAPTCHA or Cloudflare
  Turnstile, whichever is switched on) before any page is served.
  Exceptions: API routes, approved search crawlers, logged-in users, and the server itself. One
  setup serves every site on the server, and each site shows its own branded gate page.
- **Bans** (fail2ban and nftables). Clients that misbehave are dropped at the kernel firewall,
  so their requests never reach Apache at all.

- [How it works](#how-it-works)
- [What happens to a request](#what-happens-to-a-request)
- [What gets banned](#what-gets-banned)
- [Log values](#log-values)
- [Installation](#installation)
- [Day-to-day operation](#day-to-day-operation)
- [Changing the rules](#changing-the-rules)
- [Troubleshooting](#troubleshooting)
- [Removing it](#removing-it)
- [Files](#files)

---

## How it works

```
 request ──► nftables firewall: banned address? ──yes──► dropped (no TLS, no Apache)
                  │ no
                  ▼
 Apache, the site's "Use OdrGate" line (checked in this order):
   1. localhost / this server                  ──► straight through        gate=trusted
   2. banned bot (user agent), any site        ──► 410                     gate=banned-bot
      the site's own rule set (rruff: the Bustamite flood, junk urls) ──► 410 / 404
   3. /api/v<n>, /<word>/api/v<n>              ──► straight through        gate=api
      approved crawler (Google, Bing, DDG)     ──► straight through        gate=crawler
   4. valid pass cookie for this site          ──► straight through        gate=passed
      valid member pass (logged in), any address ──► straight through      gate=member
   5. a stylesheet, script or font that exists ──► straight through        gate=asset
      one that doesn't                         ──► plain 404               gate=asset_404
      an image (.png, .svg, .ico …)            ──► plain 404               gate=image_404
      anything else                            ──► the site's gate page    gate=challenge
                  │
                  ▼
 WordPress / ODR  (refuse any remaining junk urls themselves: gate=minimal_404)
                  │
                  ▼
 odr-ban-monitor.log: one line per gate event, from every site (sites' own logs unchanged)
                  │
                  ▼
 fail2ban: reads each new line, counts per address, bans ──► nftables
```

**One gate, many sites.**
- **`odr-gate.conf`** is enabled once for the whole server. It defines the gate as an Apache
  **macro**.
- **Each site's vhost** switches the gate on with one line, naming the site's ODR instance and
  its rule set:
  ```apache
  Use OdrGate /home/rruff/data-publisher rruff
  ```
- **Shared by every site:** which check is used and its keys, the pass length and the secret, all in one
  `gate.ini`; the free-pass and crawler lists; and the bans.
- **Per site:** the gate page's look, in that instance's `app/config/gate_branding.ini`, and the
  rule set.

**The gate page.** A visitor without a valid pass cookie is handed, by internal rewrite, to
`challenge.php`, a small standalone PHP script that doesn't load WordPress or ODR. It shows the
check in the site's branding. When the visitor passes it:

1. The script asks Google or Cloudflare to confirm the answer.
2. It sets the `odr_pass` cookie.
3. It sends the visitor back to the page they asked for.

**Which check.** There are two, and either can be switched on at any time:
- **`recaptcha`**: Google reCAPTCHA v2. A box to tick, then sometimes picture puzzles.
- **`turnstile`**: Cloudflare Turnstile. No puzzles: at most a box to tick, and usually nothing at
  all. The page sends itself once the check passes. Sites don't have to be on Cloudflare.

Switch with `odr-gate provider turnstile` or `odr-gate provider recaptcha`. It applies from the next
page view, for every site, or for one with `--instance`. The pass cookie is the same whichever check
was passed, so switching asks nobody again.

**The fallback.** When the check in use doesn't work for a visitor, the page swaps in the other one:
if its script can't be loaded (or hasn't after 8 seconds), if the widget reports an error that
trying again won't fix, or a second error of any kind, if an answer isn't accepted, or if the visitor
clicks "Having trouble? Use a different check". This is `fallback` in `gate.ini`: `recaptcha` by
default, or `none`. Keep it on with Turnstile, because Cloudflare supports Turnstile in mainland
China only for Enterprise customers. An answer to either check is accepted, so the gate is as strong
as the weaker of the two.

reCAPTCHA is loaded and checked through **`www.recaptcha.net`**, not `www.google.com`. It's the
same service, at the address Google provides for places where google.com is blocked. From
google.com, visitors in mainland China (where we have researchers) never see the box, and every
press of Continue sends an empty answer. ODR's and WordPress's own search challenges use it too.
(Those two are always reCAPTCHA; they're only seen on sites without this gate.)

**Images aren't challenged.** A visitor without a pass who asks for an image gets a plain 404
(`gate=image_404`, never counted). Browsers ask for some on their own: the site icon they remember
from an earlier visit, Safari's `apple-touch-icon*.png`, the rest of a page after the address
changed. As challenges (or, for the root touch icons, as junk urls) these counted towards banning
real visitors. A 404 gives nothing away.

**Stylesheets, scripts and fonts aren't challenged either.** If the file exists (under the site's
document root, or under the ODR instance's `web` directory for the Alias prefixes in
`ODR_GATE_ODR_PATHS`, such as `/odr_rruff/js/…`) it's
served without a pass (`gate=asset`); if not, a plain 404 (`gate=asset_404`, never counted). A page
asks for a hundred of them at once, so a page drawing them from a site where the visitor has no
pass (a static page saved for another site, say) used up fail2ban's 40 in one load. They're static
files, cheap to serve, and give a scraper nothing. Only existing files skip the gate, since a
missing `.js` url could be a WordPress or ODR route.

**A form the gate stops.** If a visitor's pass stops working between loading a form and
submitting it (their address changed, e.g. iCloud Private Relay), the gate stops the POST. What
the form contained (a password, say) is never kept, passed on, or written into the gate page. The
gate page says the form wasn't sent. Once the visitor passes the check, it sends them back to
the page the form was on, taken from the browser's `Referer` header and only if that's on the same
site, so they can send it again. Without a usable `Referer` they go to the url the form posted to,
as for any other request. For ODR's login that's `/login_check`, which then redirects to the login
form with a message saying the login was interrupted.

The cookie contains its expiry and a signature made from the expiry, the visitor's address, the
site's hostname and a server secret. Apache checks the signature on every request. That means:

- a pass only works on the site that issued it, from the address that solved it;
- except under a **shared domain** (`*.odr.io`): there the cookie is `odr_shared_pass`, signed
  with the domain instead of the hostname and set for the whole domain, so one solved reCAPTCHA
  covers every `odr.io` site, on this server or any other with the same secret;
- it can't be forged or extended without the secret;
- it expires after `pass_hours` (96 hours by default).

**The member pass (logged-in users).** Because the pass above is tied to the address, anyone
whose address keeps changing (iCloud Private Relay, a phone moving between networks) gets the
reCAPTCHA again and again. Apache can't check WordPress's or ODR's own login cookies (that needs
their databases), so while someone is logged in, WordPress or ODR also sets a cookie Apache *can*
check: `odr_member` (`odr_shared_member` under a shared domain).

- It is signed like the pass, but with the word `member` where the address would be, so it works
  from **any address**. It's still tied to the site (or shared domain) and the secret.
- Logging in sets it. Any page a logged-in user loads renews it once less than half its life is
  left, so an active user is never asked. Logging out deletes it.
- It lasts `member_pass_hours` (336 hours, two weeks, by default). If it lapses, the user passes the
  check once, and the next page they load renews it.
- The signing code is `docs/server/bot-bans/gate/member_pass.php`. WordPress loads it from the
  theme (`odr_gate_member.php`), ODR from `GateMemberPassSubscriber`. Both find it, and the
  settings, through what Apache passes to the request (`odr_gate_dir`, `odr_gate_config`), so a
  site without the gate never gets one.
- Because it isn't tied to an address, a copied cookie works anywhere until it expires. Only a
  logged-in session gets one; to cancel every member pass at once, change the secret.

**Logos.** Everything on a site is behind its gate, so a logo at `/wp-content/uploads/…` would
show as broken on the gate page. The gate therefore serves each site's logo itself, at
`/odr-gate/challenge.php?logo`, which isn't gated:
- **`logo_url`** — any url, including one on the site itself. `odr-gate refresh-logos`
  downloads it into that instance's `var/gate/`. It runs at install, at add-site and daily from
  cron, and connects through 127.0.0.1 for the server's own hostnames. The gate page only ever
  *reads* that copy, and never downloads anything while a visitor waits.
- **`logo_file`** — an image you copied into `app/config/gate/`.

**Approved crawlers** are recognised by address, from the ranges Google, Bing and DuckDuckGo
publish, plus the addresses of our Site24x7 uptime monitor, **never by user agent**. ODR downloads those ranges, and a root script turns them into
Apache config.

**The bans.** fail2ban is a background service that follows **`/var/log/apache2/odr-ban-monitor.log`**,
a shared log the gate writes its events to from every site. Each site keeps its own access log,
in whatever format and name it already uses; fail2ban doesn't read those.

1. It reads each new line and tests it against its **filters**, which are regular expressions
   matching the `gate=…` value at the end of the line.
2. For each **jail** (a filter plus its limits), it counts the recent matches per address.
3. When an address reaches the jail's limit, fail2ban adds it to a firewall set. The kernel then
   drops its packets to ports 80 and 443 until the ban expires.

Bans are **server-wide**: an address banned on one site is blocked from all of them. They're
saved in fail2ban's database and survive restarts. Banned traffic never reaches Apache, so it
isn't in the access logs. Bans are recorded in `/var/log/fail2ban.log`.

**Banned bots' published addresses.** The ODR command `odr:banned_bot_ips:update` downloads them
(currently Amazonbot's), and a root script hands them to fail2ban.

## What happens to a request

| Who | Result |
| --- | --- |
| This server or localhost (the static render daemon, WordPress cron and loopback) | Everything allowed. No rule applies. |
| A visitor who solved this site's reCAPTCHA recently, from the same address | Allowed. Junk urls still get a 404, and banned bots a 410. |
| A logged-in WordPress or ODR user | Allowed, from any address, by the member pass. The first visit before logging in still gets the check. |
| Approved crawler (Google, Bing, DuckDuckGo, and the Site24x7 monitor) | Allowed, with no reCAPTCHA. Junk urls get the 404 / 410, logged `approved_404` / `approved_410`, and are **never banned** for it. |
| API route (`/api/v1/…`, `/odr_rruff/api/v4/…`) | Allowed. Queries need an API token anyway. |
| Anyone else | The site's gate page (403), for every url, until they solve it. |

The WordPress theme's and ODR's own search gates accept the Apache gate's decision, so nobody
solves two reCAPTCHAs.

## What gets banned

| Jail | Trigger | Ban |
| --- | --- | --- |
| `odr-410` | any 410: banned bots by user agent, the `Bustamite?sample_child_id=` flood | immediately, 48 hours |
| `odr-minimal404` | 10 × `gate=minimal_404` within 24 hours | 48 hours |
| `odr-challenge` | 40 × `gate=challenge`, `challenge-failed`, `challenge-empty` or `challenge-form` within 24 hours: forty requests without passing the check | 48 hours |
| `odr-bots` | on a banned bot's published address list (Amazonbot) | 3 days, re-applied every 6 hours |

- Bans cover ports 80 and 443 only, so a mistaken ban can't lock anyone out of ssh.
- Addresses in fail2ban's `odr_ignoreip` (the server, the office) are never banned.
- `approved_404`, `approved_410`, `challenge-unreachable`, `gate-logo`, `image_404`, `asset_404` and ordinary 404s
  (a missing image on a real page) are never counted.

## Log values

Each line of `odr-ban-monitor.log` ends in `gate=<value> site=<site> check=<check>`. `check` is the
check the visitor was shown, or the one they answered (`recaptcha`, `turnstile`, or `-` when it doesn't
apply). With Turnstile on, `solved … check=recaptcha` is someone who needed the fallback. The monitor log holds the
values marked **●**; the others are only sent as the `X-ODR-Gate` response header, so a site can
add them to its own log with `%{X-ODR-Gate}o` if wanted.

| Value | Meaning |
| --- | --- |
| `trusted` | from this server or localhost: allowed without checks |
| `api` | an API route: allowed |
| `crawler` | an approved crawler: allowed |
| `passed` | a visitor with a valid pass cookie: allowed |
| `passed_shared` | the same, with a shared-domain pass (`*.odr.io`) |
| `member` / `member_shared` | a logged-in user's member pass (site / shared domain): allowed |
| `challenge` ● | shown the gate page (403). **Counted by fail2ban** (40 in 24 h bans). |
| `challenge-failed` ● | their answer wasn't accepted; shown it again. **Counted** with `challenge`. |
| `challenge-empty` ● | pressed Continue with no answer: didn't tick the box, or the box never loaded. **Counted** with `challenge`. |
| `challenge-form` ● | one of the site's own forms (a login, say), stopped by the gate; shown the gate page. **Counted** with `challenge`. |
| `solved` ● | solved it: pass cookie set, sent back to their page (303) |
| `challenge-unreachable` ● | Google or Cloudflare couldn't be asked, or didn't accept our secret key, so the challenge was shown again. Apache's error log says which (`odr-gate:`). Not counted. |
| `gate-logo` ● | the gate page's logo: a browser drew the page. Not counted. |
| `image_404` ● | an image asked for without a pass: a plain 404 instead of the challenge. Not counted. |
| `asset` | a stylesheet, script or font that exists: served without a pass |
| `asset_404` ● | a stylesheet, script or font that doesn't exist, asked for without a pass: a plain 404. Not counted. |
| `gate-misconfigured` ● | the gate couldn't read its settings (503). See Troubleshooting. |
| `minimal_404` ● | a url no real page can match (404). **Counted by fail2ban** (10 in 24 h bans). |
| `approved_404` ● | the same, for an approved crawler. Not counted. |
| `attack` / `banned-bot` ● | the Bustamite flood / a banned bot's user agent (410). **Banned at once.** |
| `approved_410` ● | the same, for an approved crawler. Not counted. |
| `-` | none of the above: answered before the gate (e.g. a 301 to https), or untagged |

WordPress adds its own values on the RRUFF search routes (`logged-in`, `passed-earlier` and so on),
described in the theme's `odr_search_gate.php`.

---

## Installation

Everything is done by one tool, **`odr-gate`**, in the ODR repository at
`./docs/server/bot-bans/bin/odr-gate`. Run it **as root**, from the ODR checkout the other
instances are linked to. Its commands:

| Command | What it does |
| --- | --- |
| `odr-gate verify` | Checks every part of the setup and lists what's wrong, with the fix for each. **Changes nothing.** Run it any time. |
| `odr-gate install` | Sets up, or repairs, everything server-wide. Safe to re-run. |
| `odr-gate add-site …` | Turns the gate on for one site. |
| `odr-gate provider …` | Shows or switches the check visitors get: reCAPTCHA or Turnstile. |
| `odr-gate refresh-logos` | Downloads each site's `logo_url` for its gate page. Also runs daily from cron. |

`install` and `add-site` back up every file they change to `/var/backups/odr-gate/<date-time>/`.
`--dry-run` shows what they would do without doing it.

### Before you start

- **The ODR code** is up to date in the main instance (`git pull`, as its user).
- **WordPress sites** run theme **odr-astra-child-theme 1.2.21 or later**.
- **On a new server, you have three secrets to hand.** On a server that already has the gate,
  `install` shows the current ones and asks whether to keep them, so you only need these if you
  want to change them:
  - **the reCAPTCHA site key and secret key**, a v2 "I'm not a robot" pair with every hostname of
    every site registered on it;
  - **the cookie secret** that signs visitors' passes. To keep everyone signed in, use the current
    one: `grep ODR_GATE_SECRET /etc/apache2/odr-gate-local.conf`. For a new server, or to sign
    everyone out, make one with `openssl rand -hex 32`.
- **To use Turnstile, a widget's site key and secret key.** `install` doesn't ask for these;
  `odr-gate provider turnstile` does. See [Switching the check](#switching-the-check).

### 1. Install

```bash
cd /home/odr/data-publisher
./docs/server/bot-bans/bin/odr-gate install
```

It asks **all its questions first**:
1. the three secrets. If this server's install already has them, it shows them (the two secret
   ones masked) and asks whether to keep them; otherwise you type them, and the secret ones aren't
   shown as you type;
2. this server's public address(es) and the office / VPN addresses that must never be banned,
   suggesting what it detects or already has (press Enter to accept);
3. whether to install fail2ban, if it isn't installed.

Then it shows a summary, with the secrets masked, and **changes nothing until you answer `yes`**.

To run it without questions, pass the answers instead:
`--yes --recaptcha-site-key … --recaptcha-secret … --pass-secret … --office-ips "216.220.243.246"`.

**What it does**, in order. Each step is skipped if it's already right:
1. enables the Apache modules (`macro rewrite headers setenvif alias env`);
2. installs and enables `odr-gate.conf` and the RRUFF rule set;
3. writes `/etc/apache2/odr-gate-local.conf` (secret, free pass), converting the old format if
   it finds it;
4. writes the shared `app/config/gate.ini` (keys, secret, pass length), keeping this server's other
   settings in it, such as the check in use;
5. downloads the crawler and banned-bot lists, and installs the two root scripts;
6. installs fail2ban if needed, writes its filters and jails, and restarts it;
7. loads the lists into Apache and fail2ban;
8. writes the schedule, `/etc/cron.d/odr-gate`, and removes the old jobs from root's and the
   ODR user's own crontabs;
9. checks Apache's configuration, then reloads Apache;
10. downloads each site's `logo_url` (`refresh-logos`).

### 2. Add each site

```bash
./docs/server/bot-bans/bin/odr-gate add-site www.rruff.net --instance /home/rruff/data-publisher --rules rruff
./docs/server/bot-bans/bin/odr-gate add-site odr.io --instance /home/odr/data-publisher --rules none --site-name "Open Data Repository"
```

- **The hostname** is any `ServerName` or `ServerAlias` of the site. Every vhost that has it,
  :443 and :80, gets the gate.
- **`--instance`** is the site's ODR instance. Its branding is read from there.
- **`--rules`**: `rruff` for the RRUFF site, `none` for every other site.

In each of those vhosts it:
- adds `Use OdrGate …`, replacing any old `Include …/odr-gate.conf` lines and removing the
  hand-added Bustamite rules from earlier instructions;
- leaves the site's own `CustomLog` alone;
- warns about anything it can't safely judge, such as an `ErrorDocument 404` that might point
  into WordPress.

If Apache's configuration check fails, it puts the vhost files back. It also creates the site's
branding file, if there isn't one yet.

#### A site that isn't ODR or WordPress

The gate works for any site on the server's Apache, because it doesn't use ODR or WordPress. The
instance directory is only where the site's gate page branding and downloaded logo are kept. A
site without one gets a small placeholder directory instead (med.rruff.net uses this):

```bash
mkdir -p /etc/odr-gate/med/app/config /etc/odr-gate/med/var
./docs/server/bot-bans/bin/odr-gate add-site med.rruff.net --instance /etc/odr-gate/med --rules none --site-name "<name for the gate page>"
```

`add-site` needs `app/config` to exist, and writes `gate_branding.ini` there. `var/` is where
`refresh-logos` puts the logo. Use `--rules none`: the `rruff` rule set is for the WordPress
site's urls. Before adding the site, check that:
- PHP runs for the vhost. If PHP-FPM is set up per vhost and this one has none,
  `/odr-gate/challenge.php` isn't run.
- A vhost that proxies everything (`ProxyPass /`) has `ProxyPass /odr-gate/ !` before it.
  Otherwise the gate page's url goes to the backend.

How it differs from an ODR or WordPress site:
- Every visitor answers the check: there are no logins, so no member pass.
- A pass from another site isn't good here unless both are under a shared domain (see
  `odr_pass_scope` in `odr-gate.conf`; only `odr.io` is set up). A pass from www.rruff.net
  doesn't cover med.rruff.net.
- Scripts and downloads (`curl`, `wget`) get the challenge, and are banned after 40 in a day,
  from every site on the server. If people fetch files this way, give those urls an exception
  ([Changing the rules](#changing-the-rules)).

### 3. Brand each site

Edit `<instance>/app/config/gate_branding.ini`. Every setting is optional, and changes show up
immediately:

| Setting | |
| --- | --- |
| `site_name` | page title, and the heading when there's no logo |
| `logo_url` | the logo, by url, even one on this site (`https://www.rruff.net/wp-content/uploads/…/logo.png`). After changing it, run `odr-gate refresh-logos` to download it now; otherwise the daily cron job does. Until then the page shows the site name. |
| `logo_file` | or: an image copied into `<instance>/app/config/gate/` (e.g. `logo.svg`). Wins over `logo_url`. |
| `logo_alt`, `logo_height` | the logo's alt text and height in pixels |
| `accent_color`, `background_color`, `text_color` | `#rgb` or `#rrggbb` |
| `message` | the text under "Confirm you are human" |
| `footer`, `footer_link` | a line at the bottom, optionally a link |
| `provider` | this site's check, if it isn't the one every other site uses (set it with `odr-gate provider … --instance …`) |

### 4. Verify

```bash
./docs/server/bot-bans/bin/odr-gate verify
```

It ends with `OK` or `NOT READY` and lists every problem with its fix. Usually the fix is to
re-run `install` or `add-site`. Warnings (`!`) are things to look at, not blockers.

Then open each site from a phone on cellular, not the office network. You should see its
branded gate page, and after solving it you should be able to browse normally.

### Upgrading

Pull the new code and run `odr-gate install` again, then `odr-gate verify`. That's all. The
installer converts anything from an earlier version it recognises: the single-site settings
file, old filters and jails, crontab entries, and old `Include` lines (via `add-site`). Have the
reCAPTCHA keys ready; it asks for them. When the pass format changes, as it did for the multi-site gate, everyone
passes the check once more.

---

## Day-to-day operation

| Task | Command |
| --- | --- |
| Gate events, all sites | `grep -o 'gate=[a-z0-9_-]*' /var/log/apache2/odr-ban-monitor.log \| sort \| uniq -c \| sort -rn` |
| Gate events, one site | `grep 'site=www.rruff.net' /var/log/apache2/odr-ban-monitor.log \| tail -20` |
| Ban overview | `fail2ban-client status` |
| One jail: counts and banned addresses | `fail2ban-client status odr-challenge` |
| Is an address banned, and by which jail? | `fail2ban-client banned 1.2.3.4` |
| Unban an address | `fail2ban-client unban 1.2.3.4` |
| Ban an address by hand (48 h) | `fail2ban-client set odr-410 banip 1.2.3.4` |
| Recent bans | `grep -E ' (Ban\|Unban) ' /var/log/fail2ban.log \| tail -20` |

**Sign everyone out of every site.** Run `odr-gate install` and give it a new cookie secret
(`openssl rand -hex 32`). It writes the secret to both places it's needed and reloads Apache.

**Turn the gate off for one site in an emergency.** Comment out its `Use OdrGate` line(s), then
run `apachectl configtest && systemctl reload apache2`. That site goes back to how it was before
the gate. Its rule set (the RRUFF 404 and 410 rules) goes too.

### Switching the check

**Before the first switch to Turnstile**, make a widget in the Cloudflare dashboard (Turnstile → Add
widget):
- mode **Managed**;
- hostnames: each site's domain, e.g. `odr.io` and `rruff.net`. A domain covers its subdomains. The
  free plan allows 10.

Then, as root:

```bash
./docs/server/bot-bans/bin/odr-gate provider                  # which check each site uses now
./docs/server/bot-bans/bin/odr-gate provider turnstile --instance /home/odr/data-publisher   # one instance's sites, to try it
./docs/server/bot-bans/bin/odr-gate provider turnstile        # every site
./docs/server/bot-bans/bin/odr-gate provider recaptcha        # and back
```

- The first switch asks for the widget's two keys, checks the secret one with Cloudflare, and saves
  them in `gate.ini`.
- Nothing is reloaded, and nobody who has already passed is asked again.
- `--instance` covers every site that uses that ODR instance. `provider default --instance …` undoes it.
- Afterwards, open a site in a private window. Only that shows whether the site key works and the
  hostname is on the widget.

**Comparing the two**, from the monitor log:

```bash
grep -oE 'gate=(challenge[a-z-]*|solved) site=[^ ]+ check=[a-z]+' /var/log/apache2/odr-ban-monitor.log | sort | uniq -c | sort -rn
```

## Changing the rules

| Change | Where | Then |
| --- | --- | --- |
| A site's gate page | `app/config/gate_branding.ini` in its instance | immediately |
| Which check visitors get | `odr-gate provider` (see [Switching the check](#switching-the-check)) | immediately |
| The fallback check | `fallback` in the main instance's `app/config/gate.ini`: `recaptcha`, `turnstile` or `"none"` | immediately |
| How long a pass lasts | `pass_hours` in the main instance's `app/config/gate.ini` (default 96, minimum 1) | passes solved from then on |
| How long a logged-in user's member pass lasts | `member_pass_hours` in the same `gate.ini` (default 336, minimum 1) | member passes set or renewed from then on |
| Free-pass addresses | `/etc/apache2/odr-gate-local.conf` | `systemctl reload apache2` |
| Shared domains (one pass for every site under it) | the `odr_pass_scope` lines in `/etc/apache2/conf-available/odr-gate.conf` | `systemctl reload apache2` |
| Never-ban addresses | `odr_ignoreip` in `/etc/fail2ban/jail.d/odr.local` | `fail2ban-client reload` |
| Ban limits (`maxretry`, `findtime`, `bantime`) | `/etc/fail2ban/jail.d/odr.local`. `odr-gate install` keeps them; `odr-gate install --reset-limits` puts back the repository's | `fail2ban-client reload` |
| Url prefixes aliased to an ODR web directory, whose stylesheets and scripts skip the gate | `ODR_GATE_ODR_PATHS` in `/etc/apache2/conf-available/odr-gate.conf` (default `odr_[A-Za-z0-9_]+`: `/odr_rruff`, `/odr_data`), or a `Define ODR_GATE_ODR_PATHS …` line in `/etc/apache2/odr-gate-local.conf` | `systemctl reload apache2` |
| Ban a bot by user agent, on every site | the `(Amazonbot)` list in `/etc/apache2/conf-available/odr-gate.conf`, e.g. `(Amazonbot\|Bytespider)` | `systemctl reload apache2` |
| Ban a bot by its published addresses | `SOURCES` in `src/ODR/AdminBundle/Command/UpdateBannedBotIpsCommand.php` | next cron run |
| A new rule set for a site | a new `/etc/apache2/conf-available/odr-gate-rules-<name>.conf`, then `Use OdrGate <instance> <name>` | `systemctl reload apache2` |

Copy changes to the Apache and fail2ban files back into `docs/server/bot-bans/` in the repo, so
the next server gets them too. `odr-gate install` replaces the installed copies with the repo's,
keeping only the never-ban addresses and the ban limits (it shows the limits it's keeping, and
the repo's where they differ). Any other change made only on the server is lost on the next
install; the old file is in `/var/backups/odr-gate/<time>/`.

A bot's published-address source must publish `"ipv4Prefix"` / `"ipv6Prefix"` entries. The
command deliberately never takes "any address-looking text" from a page: Amazon's page also
contains the *visitor's* address, which would ban the server that ran the update.

## Troubleshooting

**Every page shows the gate page again, even after solving it.** The pass cookie isn't being
accepted. Check:
- Do the secrets match? Compare `ODR_GATE_SECRET` in `/etc/apache2/odr-gate-local.conf` with
  `pass_secret` in the main instance's `app/config/gate.ini`.
- Is the browser keeping the cookie? Look for `odr_pass` in its cookies for the site
  (`odr_shared_pass`, for the parent domain, on an `odr.io` site).
- Asked again on a second `odr.io` site? That site's server needs the same secret and the same
  shared-domain line in `odr-gate.conf`.
- Did the visitor's address change? Phones moving between networks do, and so does iCloud
  Private Relay, and the pass is per address. Logging in fixes this (the member pass).

**A logged-in user still gets the gate page.** Their member pass isn't being set or accepted.
Check:
- Is there an `odr_member` cookie (`odr_shared_member` on an `odr.io` site)? If not, the site's
  vhost needs the current `odr-gate.conf` (it passes `odr_gate_dir` and `odr_gate_now` to
  WordPress and ODR). On a WordPress site, the theme needs `odr_gate_member.php`.
- Is the web server allowed to read `gate.ini`? WordPress and ODR need the secret from it to sign
  the cookie.
- Was it set before the last secret change? It's replaced on the next page they load after
  passing the check once.

**"Temporarily unavailable" (503, `gate=gate-misconfigured`).** The gate can't read the shared
`gate.ini`, or a value is missing. Check `ODR_GATE_CONFIG` in `/etc/apache2/odr-gate-local.conf`
points at it, that it's group `www-data` and mode 640, and look in Apache's error log for
`odr-gate:`.

**The gate page shows no logo.**
- `logo_file`: the file must be in the instance's `app/config/gate/`.
- `logo_url`: run `odr-gate refresh-logos`. It downloads the logo, or says why it can't (an
  address that doesn't answer, not an image, over 1 MB).

**The reCAPTCHA box says "Invalid domain for site key".** Register the hostname on the key in the
reCAPTCHA admin console.

**Turnstile is on, but visitors get reCAPTCHA.** The fallback is being used. Check:
- Does the gate page switch to reCAPTCHA as soon as it loads? Look in the browser's console. Error
  `110200` means the hostname isn't on the widget in the Cloudflare dashboard; `110100` or `110110`,
  that the site key is wrong.
- Is it after an answer? Look for `challenge-unreachable` in the monitor log and `odr-gate:` in
  Apache's error log. `invalid-input-secret` means the secret key is wrong.
- Are there keys at all? `odr-gate verify` says if not.
- Only some visitors? Their network or an ad blocker may be blocking `challenges.cloudflare.com`.

**Nobody is ever banned.** Start with `odr-gate verify`, which checks all of this. By hand:
1. Is the gate writing the monitor log? `tail /var/log/apache2/odr-ban-monitor.log` should show
   recent `gate=challenge` lines. If it's empty, check that the sites have their `Use OdrGate`
   line and that `odr-gate.conf` is enabled.
2. Is fail2ban reading it? `fail2ban-client status odr-challenge` should list
   `/var/log/apache2/odr-ban-monitor.log` under **File list**.

**Google is being challenged** (Googlebot requests logged `gate=challenge`). The crawler ranges
aren't loaded. Run `odr-gate verify`, then `odr-gate install --refresh`, which downloads the ranges
again and reloads them.

**The static render daemon or WordPress cron stopped working.** Their requests are being
challenged: look for `gate=challenge` from the server's own address. Run
`odr-gate install --server-ips "<all of this server's addresses>"`.

**API calls get the gate page.** The route must look like `/api/v<n>…` or `/<prefix>/api/v<n>…`,
where the prefix is letters, digits, `-` or `_`.

**A real person or the office got banned.**
1. `fail2ban-client banned <address>` shows which jail banned it.
2. `fail2ban-client unban <address>` lifts the ban.
3. Add the address to `odr_ignoreip`, then run `fail2ban-client reload`.

**`apachectl configtest` fails.** It names the file and line. If the problem is
`odr-gate-crawlers.conf`, re-run `odr-gate-update-crawlers`. It restores the previous file
whenever the new one fails the check.

## Removing it

1. Delete every `Use OdrGate` line from the vhosts.
2. Then:

```bash
a2disconf odr-gate
apachectl configtest && systemctl reload apache2
systemctl disable --now fail2ban
rm /etc/fail2ban/jail.d/odr.local /etc/fail2ban/fail2ban.d/odr.local /etc/fail2ban/filter.d/odr-*.conf
rm /etc/apache2/odr-gate-local.conf /etc/apache2/odr-gate-crawlers.conf
rm /etc/apache2/conf-available/odr-gate.conf /etc/apache2/conf-available/odr-gate-rules-*.conf
rm /usr/local/sbin/odr-ban-bot-ips /usr/local/sbin/odr-gate-update-crawlers
rm /etc/cron.d/odr-gate
```

The `gate.ini` and `gate_branding.ini` files in the instances can stay or go.

---

## Files

| In the repo | Installed to | Purpose |
| --- | --- | --- |
| `docs/server/bot-bans/bin/odr-gate` | (run from the repo, as root) | `verify`, `install`, `add-site`, `provider`: everything below is put in place by it |
| `docs/server/bot-bans/apache/odr-gate.conf` | `/etc/apache2/conf-available/`, `a2enconf` | the gate, as the `OdrGate` macro, plus the server-wide lists |
| `docs/server/bot-bans/apache/odr-gate-rules-rruff.conf` | `/etc/apache2/conf-available/` (not enabled) | the RRUFF site's extra rules: the Bustamite flood, junk-url 404s |
| `docs/server/bot-bans/apache/odr-gate-local.conf.example` | `/etc/apache2/odr-gate-local.conf` (root, 600) | the secret, the main instance, the free-pass addresses |
| `docs/server/bot-bans/gate/challenge.php` | (served from the shared code) | the gate page and logo; sets the pass cookie |
| `docs/server/bot-bans/gate/member_pass.php` | (loaded from the shared code, never served) | signs the member pass for WordPress and ODR |
| `src/ODR/AdminBundle/Component/Event/GateMemberPassSubscriber.php` | (ODR code) | sets, renews and clears the member pass for logged-in ODR users |
| theme `odr-astra-child-theme/odr_gate_member.php` | (WordPress theme) | the same, for logged-in WordPress users |
| `app/config/gate.ini.dist` | the main instance's `app/config/gate.ini` (640, group www-data) | which check, its keys, secret, pass lengths, for every site |
| `app/config/gate_branding.ini.dist` | each site's instance `app/config/gate_branding.ini` | that site's gate page |
| `docs/server/bot-bans/bin/odr-gate-update-crawlers` | `/usr/local/sbin/` | crawler list → `/etc/apache2/odr-gate-crawlers.conf` |
| `docs/server/bot-bans/bin/odr-ban-bot-ips` | `/usr/local/sbin/` | banned-bot list → fail2ban `odr-bots` |
| `docs/server/bot-bans/fail2ban/filter.d/odr-*.conf` | `/etc/fail2ban/filter.d/` | what each jail counts |
| `docs/server/bot-bans/fail2ban/jail.d/odr.local` | `/etc/fail2ban/jail.d/` | the jails and their limits |
| `docs/server/bot-bans/fail2ban/fail2ban.d/odr.local` | `/etc/fail2ban/fail2ban.d/` | keeps ban records long enough to survive restarts |
| `src/ODR/AdminBundle/Command/UpdateCrawlerIpsCommand.php` | (ODR code) | `odr:crawler_ips:update` → `var/crawler_ips.json`, read by ODR, the theme and the gate |
| `src/ODR/AdminBundle/Command/UpdateBannedBotIpsCommand.php` | (ODR code) | `odr:banned_bot_ips:update` → `var/banned_bot_ips.txt` |
