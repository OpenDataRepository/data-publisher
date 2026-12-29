"""
odr_client.py - a small client for the ODR API (v5), for scripts and AI agents.

    from odr_client import OdrClient
    odr = OdrClient('rruff')                       # or 'rruff-dev', or a full .../api/v5 URL
    page = odr.list_records(REFERENCES, limit=20, offset=0)
    record = odr.get_record(page[0]['unique_id'])

Logging in is done once, by the person, with odr_login.py in their own terminal. This module
never sees a password. It reads the stored refresh token, trades it for a short-lived access
token when needed, and keeps both out of its output, exceptions and logs.

Where the tokens are kept (odr_login.py --status shows which):
  - the operating system's credential store, through the `keyring` package
    (macOS Keychain, Windows Credential Manager, Linux Secret Service), service "odr-api"
  - otherwise a file only the user can read:
      Linux    ~/.config/odr-api/<site>.json
      macOS    ~/Library/Application Support/odr-api/<site>.json
      Windows  %APPDATA%\\odr-api\\<site>.json

Requests are spaced at least one second apart (MIN_INTERVAL): please keep it that way.

Python 3.8+, standard library only; `pip install keyring` to use the credential store.
"""

import base64
import json
import os
import re
import stat
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
import uuid

__version__ = '1.0'

SITES = {
    'rruff': 'https://www.rruff.net/odr_rruff/api/v5',
    'rruff-dev': 'https://dev.rruff.net/odr_rruff/api/v5',
}
DEFAULT_SITE = os.environ.get('ODR_SITE', 'rruff')
MIN_INTERVAL = 1.0          # seconds between requests: the API's limit is one request per second
ACCESS_MARGIN = 300         # refresh an access token that has less than this many seconds left
SERVICE = 'odr-api'         # keyring service name
USER_AGENT = 'odr-api-client/' + __version__


class OdrError(Exception):
    """An API call failed.  .status is the HTTP status (0 for a network error)."""

    def __init__(self, status, message, url=''):
        super().__init__('HTTP %s: %s%s' % (status, message, (' (' + url + ')') if url else ''))
        self.status = status
        self.message = message
        self.url = url


class NotLoggedIn(OdrError):
    """No usable login is stored for this site: the person has to run odr_login.py."""

    def __init__(self, site, why):
        super().__init__(401, '%s. The person using this computer has to log in, in their own '
                              'terminal: python odr_login.py --site %s' % (why, site))
        self.site = site


# ------------------------------------------------------------------------------------------
# Sites and token storage

def resolve_site(site=None):
    """('rruff' | 'rruff-dev' | 'https://.../api/v5') -> (short name, base URL)"""
    site = site or DEFAULT_SITE
    if site in SITES:
        return site, SITES[site]
    # https only; plain http just for a test server on this machine
    if re.match(r'^(https://[^/\s]+|http://(localhost|127\.0\.0\.1)(:\d+)?)/\S*api/v5$', site.rstrip('/')):
        base = site.rstrip('/')
        name = re.sub(r'[^A-Za-z0-9.-]+', '_', base.split('://', 1)[1]).strip('_')
        return name, base
    raise ValueError('Unknown site %r: use %s, or a full https://.../api/v5 URL'
                     % (site, ' or '.join(SITES)))


def config_dir():
    if sys.platform == 'win32':
        root = os.environ.get('APPDATA') or os.path.expanduser('~')
    elif sys.platform == 'darwin':
        root = os.path.expanduser('~/Library/Application Support')
    else:
        root = os.environ.get('XDG_CONFIG_HOME') or os.path.expanduser('~/.config')
    return os.path.join(root, 'odr-api')


def _keyring():
    """The keyring module, if it has a real credential store behind it; else None."""
    if os.environ.get('ODR_TOKEN_STORE') == 'file':
        return None
    try:
        import keyring
        from keyring.backends import fail
    except Exception:
        return None
    try:
        backend = keyring.get_keyring()
        if isinstance(backend, fail.Keyring) or getattr(backend, 'priority', 1) < 1:
            return None
        if hasattr(backend, 'backends') and not backend.backends:   # a chainer with nothing behind it
            return None
    except Exception:
        return None
    return keyring


class TokenStore:
    """Keeps one site's refresh token, its expiry, the account name and the current access
    token, in the credential store or in a private file."""

    def __init__(self, site_name, base_url):
        self.site = site_name
        self.base = base_url
        self.kr = _keyring()
        self.path = os.path.join(config_dir(), site_name + '.json')

    def where(self):
        if self.kr is not None:
            return ('the system credential store (%s), service "%s", entries "%s#refresh" and '
                    '"%s#access"' % (type(self.kr.get_keyring()).__name__, SERVICE, self.base, self.base))
        return 'the file %s (readable only by you)' % self.path

    # The credential store holds two small entries (Windows limits each to 2,560 bytes):
    #   <base>#refresh  {"refresh_token", "refresh_expires", "username"}
    #   <base>#access   the access token (JWT)
    def load(self):
        if self.kr is not None:
            try:
                return self._load_keyring()
            except Exception:
                self.kr = None          # locked or unreachable credential store: use the file
        try:
            with open(self.path, encoding='utf-8') as f:
                return json.load(f)
        except FileNotFoundError:
            return {}

    def _load_keyring(self):
        data = {}
        raw = self.kr.get_password(SERVICE, self.base + '#refresh')
        if raw:
            data.update(json.loads(raw))
        access = self.kr.get_password(SERVICE, self.base + '#access')
        if access:
            data['access_token'] = access
        return data

    def save(self, data):
        if self.kr is not None:
            try:
                refresh = {k: data[k] for k in ('refresh_token', 'refresh_expires', 'username') if k in data}
                self.kr.set_password(SERVICE, self.base + '#refresh', json.dumps(refresh))
                if data.get('access_token'):
                    self.kr.set_password(SERVICE, self.base + '#access', data['access_token'])
                return
            except Exception:
                self.kr = None          # locked or unreachable credential store: use the file
        os.makedirs(os.path.dirname(self.path), exist_ok=True)
        if sys.platform != 'win32':
            os.chmod(os.path.dirname(self.path), stat.S_IRWXU)
        tmp = self.path + '.tmp'
        fd = os.open(tmp, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600)
        with os.fdopen(fd, 'w', encoding='utf-8') as f:
            json.dump(data, f)
        os.replace(tmp, self.path)

    def clear(self):
        if self.kr is not None:
            for entry in ('#refresh', '#access'):
                try:
                    self.kr.delete_password(SERVICE, self.base + entry)
                except Exception:
                    pass
        try:
            os.remove(self.path)
        except FileNotFoundError:
            pass

    # Refresh tokens are single use, so two processes refreshing at once would knock each other
    # out: a lock file makes the second one wait and then use what the first one stored
    def lock(self):
        return _FileLock(os.path.join(config_dir(), self.site + '.lock'))


class _FileLock:
    def __init__(self, path, timeout=60, stale=120):
        self.path, self.timeout, self.stale = path, timeout, stale

    def __enter__(self):
        os.makedirs(os.path.dirname(self.path), exist_ok=True)
        deadline = time.time() + self.timeout
        while True:
            try:
                os.close(os.open(self.path, os.O_CREAT | os.O_EXCL | os.O_WRONLY, 0o600))
                return self
            except FileExistsError:
                try:
                    if time.time() - os.path.getmtime(self.path) > self.stale:
                        os.remove(self.path)      # left behind by a process that died
                        continue
                except FileNotFoundError:
                    continue
                if time.time() > deadline:
                    raise OdrError(0, 'timed out waiting for the token lock ' + self.path)
                time.sleep(0.2)

    def __exit__(self, *exc):
        try:
            os.remove(self.path)
        except FileNotFoundError:
            pass


def jwt_expiry(token):
    """The exp claim of a JWT (seconds since the epoch), read without verifying it."""
    try:
        payload = token.split('.')[1]
        payload += '=' * (-len(payload) % 4)
        return int(json.loads(base64.urlsafe_b64decode(payload))['exp'])
    except Exception:
        return 0


# ------------------------------------------------------------------------------------------
# HTTP

# The token is added with add_unredirected_header, so urllib never passes it on to a redirect
_opener = urllib.request.build_opener()
_last_request = [0.0]


def _throttle():
    wait = _last_request[0] + MIN_INTERVAL - time.monotonic()
    if wait > 0:
        time.sleep(wait)
    _last_request[0] = time.monotonic()


def _error_message(body):
    try:
        d = json.loads(body)
        if isinstance(d, dict):
            e = d.get('error', d)
            if isinstance(e, dict):
                return str(e.get('message') or e)
            return str(e)
    except Exception:
        pass
    text = body[:300].decode('utf-8', 'replace') if isinstance(body, bytes) else str(body)[:300]
    return re.sub(r'\s+', ' ', re.sub(r'<[^>]+>', ' ', text)).strip() or 'no details'


def http(method, url, json_body=None, data=None, headers=None, token=None, stream_to=None, timeout=300):
    """One request, throttled.  Returns parsed JSON (or None), or the number of bytes written
    when stream_to is a path.  Raises OdrError on a non-2xx status."""
    _throttle()
    hdrs = {'User-Agent': USER_AGENT, 'Accept': 'application/json'}
    if json_body is not None:
        data = json.dumps(json_body).encode('utf-8')
        hdrs['Content-Type'] = 'application/json'
    hdrs.update(headers or {})
    req = urllib.request.Request(url, data=data, method=method, headers=hdrs)
    if token:
        req.add_unredirected_header('Authorization', 'Bearer ' + token)
    try:
        with _opener.open(req, timeout=timeout) as resp:
            if stream_to:
                part = stream_to + '.part'
                written = 0
                with open(part, 'wb') as f:
                    while True:
                        chunk = resp.read(1 << 20)
                        if not chunk:
                            break
                        f.write(chunk)
                        written += len(chunk)
                os.replace(part, stream_to)
                return written
            body = resp.read()
            return json.loads(body) if body.strip() else None
    except urllib.error.HTTPError as e:
        raise OdrError(e.code, _error_message(e.read()), url) from None
    except urllib.error.URLError as e:
        raise OdrError(0, 'network error: %s' % e.reason, url) from None


# ------------------------------------------------------------------------------------------
# The client

class OdrClient:
    def __init__(self, site=None):
        self.site, self.base = resolve_site(site)
        self.store = TokenStore(self.site, self.base)
        # what to pass to odr_login.py --site: the short name, or the full URL
        self.site_arg = self.site if self.site in SITES else self.base

    # --- login (used by odr_login.py; agents never call these with a password) ------------

    def login(self, username, password):
        """Trade a username and password for tokens and store them.  Only odr_login.py calls
        this, with what the person typed: the password is not kept."""
        d = http('POST', self.base + '/token', json_body={'username': username, 'password': password})
        if not d or 'token' not in d:
            raise OdrError(500, 'the login response had no token')
        if 'refresh_token' not in d:
            raise OdrError(501, 'this server does not hand out refresh tokens yet, so a login '
                                'would only last until its access token expires')
        self.store.save({'username': username, 'access_token': d['token'],
                         'refresh_token': d['refresh_token'],
                         'refresh_expires': d.get('refresh_token_expiration', 0)})

    def logout(self):
        """Revoke the refresh token on the server and forget the stored tokens."""
        data = self.store.load()
        revoked = False
        if data.get('refresh_token'):
            try:
                http('POST', self.base + '/token/revoke', json_body={'refresh_token': data['refresh_token']})
                revoked = True
            except OdrError:
                pass
        self.store.clear()
        return revoked

    def status(self):
        """What is stored, without any token values."""
        d = self.store.load()
        now = time.time()
        return {
            'site': self.site, 'api': self.base, 'stored_in': self.store.where(),
            'logged_in': bool(d.get('refresh_token')) and d.get('refresh_expires', 0) > now,
            'username': d.get('username'),
            'login_expires': time.strftime('%Y-%m-%d %H:%M', time.localtime(d['refresh_expires']))
                             if d.get('refresh_expires') else None,
            'access_token_expires': time.strftime('%Y-%m-%d %H:%M', time.localtime(jwt_expiry(d['access_token'])))
                                    if d.get('access_token') else None,
        }

    # --- tokens --------------------------------------------------------------------------

    def _access_token(self, force_refresh=False):
        d = self.store.load()
        if not force_refresh and d.get('access_token') and jwt_expiry(d['access_token']) > time.time() + ACCESS_MARGIN:
            return d['access_token']
        with self.store.lock():
            d = self.store.load()      # another process may have refreshed while we waited
            if not force_refresh and d.get('access_token') and jwt_expiry(d['access_token']) > time.time() + ACCESS_MARGIN:
                return d['access_token']
            if not d.get('refresh_token'):
                raise NotLoggedIn(self.site_arg, 'Not logged in to ' + self.base)
            if d.get('refresh_expires') and d['refresh_expires'] < time.time():
                self.store.clear()
                raise NotLoggedIn(self.site_arg, 'The stored login has expired (30 days unused)')
            try:
                r = http('POST', self.base + '/token/refresh', json_body={'refresh_token': d['refresh_token']})
            except OdrError as e:
                if e.status in (400, 401, 403):
                    self.store.clear()
                    raise NotLoggedIn(self.site_arg, 'The stored login was refused (revoked, replaced or '
                                                 'the password changed)') from None
                raise
            d.update(access_token=r['token'], refresh_token=r['refresh_token'],
                     refresh_expires=r.get('refresh_token_expiration', d.get('refresh_expires', 0)))
            self.store.save(d)
            return d['access_token']

    def request(self, method, path, **kw):
        """An authenticated call: path is relative to the API base, e.g. '/dataset/record/<uuid>'.
        A rejected access token is refreshed once and the call retried."""
        if path.startswith(('https://', 'http://')):
            # A full URL (a file's href, say) only gets the token if it is on the API's own host
            if urllib.parse.urlsplit(path).netloc != urllib.parse.urlsplit(self.base).netloc:
                raise ValueError('refusing to send the token to another host: ' + path)
            url = path
        else:
            url = self.base + path
        try:
            return http(method, url, token=self._access_token(), **kw)
        except OdrError as e:
            if e.status != 401 or isinstance(e, NotLoggedIn):
                raise
        return http(method, url, token=self._access_token(force_refresh=True), **kw)

    # --- reading -------------------------------------------------------------------------

    def list_databases(self):
        """Top-level databases this account can see."""
        d = self.request('GET', '/search/databases.json')
        return d.get('databases', d) if isinstance(d, dict) else d

    def list_records(self, database_uuid, limit=20, offset=0):
        """One page of a database's records: [{internal_id, unique_id, external_id, record_name}]
        in the database's sort order.  A page shorter than `limit` is the last one."""
        d = self.request('GET', '/search/database/%s/records/%d/%d.json' % (database_uuid, limit, offset))
        return (d or {}).get('records', [])

    def iter_records(self, database_uuid, page_size=20, start=0, max_pages=None):
        """Every record, page by page (one request per page)."""
        offset, pages = start, 0
        while max_pages is None or pages < max_pages:
            page = self.list_records(database_uuid, page_size, offset)
            for rec in page:
                yield rec
            pages += 1
            if len(page) < page_size:
                return
            offset += page_size

    def get_record(self, record_uuid):
        """A record as JSON: its fields (with values and files) and child/linked records."""
        return self.request('GET', '/dataset/record/' + record_uuid)

    def download_file(self, file_uuid, path):
        """Save a file or image to path (written to path.part first).  Returns the byte count."""
        return self.request('GET', '/file/' + file_uuid, stream_to=path, headers={'Accept': '*/*'})

    # --- writing: only when the person has asked for the change --------------------------

    def set_field_value(self, record_uuid, field_uuid, value):
        """Set a text, number, date or boolean field.  field_uuid is the field's own uuid
        (field_uuid in the record JSON), not the template_field_uuid."""
        return self.request('POST', '/record/%s/%s/value' % (record_uuid, field_uuid), json_body={'value': value})

    def set_option(self, record_uuid, field_uuid, option_uuid, selected=True):
        """Select or unselect a radio option or tag."""
        return self.request('PUT', '/record/%s/%s/%s/%s' % (record_uuid, field_uuid, option_uuid,
                                                            'selected' if selected else 'unselected'))

    def update_record(self, record_json):
        """Send a whole record (as get_record returns it, edited).  Only fields present are
        changed."""
        return self.request('POST', '/dataset/record', json_body=record_json)

    def create_record(self, database_uuid):
        """Create an empty record in a database; returns it (with its new record_uuid)."""
        body, ctype = _multipart({}, None)
        return self.request('POST', '/dataset/%s/record' % database_uuid, data=body,
                            headers={'Content-Type': ctype})

    def upload_file(self, database_uuid, record_uuid, field_uuid, path, public_date=None):
        """Add a file to a record's file field (or replace it, for a single-file field)."""
        fields = {'dataset_uuid': database_uuid, 'record_uuid': record_uuid, 'field_uuid': field_uuid}
        if public_date:
            fields['public_date'] = public_date
        body, ctype = _multipart(fields, path)
        return self.request('POST', '/file', data=body, headers={'Content-Type': ctype})


def _multipart(fields, file_path):
    boundary = 'odr-' + uuid.uuid4().hex
    out = []
    for k, v in fields.items():
        out.append(('--%s\r\nContent-Disposition: form-data; name="%s"\r\n\r\n%s\r\n' % (boundary, k, v)).encode('utf-8'))
    if file_path:
        name = os.path.basename(file_path).replace('"', '')
        out.append(('--%s\r\nContent-Disposition: form-data; name="file"; filename="%s"\r\n'
                    'Content-Type: application/octet-stream\r\n\r\n' % (boundary, name)).encode('utf-8'))
        with open(file_path, 'rb') as f:
            out.append(f.read())
        out.append(b'\r\n')
    out.append(('--%s--\r\n' % boundary).encode('utf-8'))
    return b''.join(out), 'multipart/form-data; boundary=' + boundary


# ------------------------------------------------------------------------------------------
# Record JSON helpers

def iter_fields(record):
    """Yield every field dict of a record (fields_<template uuid> lists of {key: field})."""
    for key, items in record.items():
        if key.startswith('fields') and isinstance(items, list):
            for item in items:
                if isinstance(item, dict):
                    for field in item.values():
                        if isinstance(field, dict) and 'field_uuid' in field:
                            yield field


def iter_child_records(record):
    """Yield the record's child and linked records (records_<template uuid> lists), recursively."""
    for key, items in record.items():
        if key.startswith('records') and isinstance(items, list):
            for child in items:
                if isinstance(child, dict):
                    yield child
                    yield from iter_child_records(child)


def field_value(record, name=None, template_field_uuid=None, field_uuid=None):
    """The value of the first field matching by name, template_field_uuid or field_uuid."""
    for f in iter_fields(record):
        if ((name and f.get('field_name') == name) or
                (template_field_uuid and f.get('template_field_uuid') == template_field_uuid) or
                (field_uuid and f.get('field_uuid') == field_uuid)):
            return f.get('value')
    return None


def is_public(meta):
    """True if a _record_metadata / _file_metadata block has a public date in the past."""
    date = (meta or {}).get('_public_date', '')
    return bool(date) and not date.startswith('2200') and date <= time.strftime('%Y-%m-%d %H:%M:%S')
