#!/usr/bin/env python3
"""
odr_login.py - log in to an ODR site once, so scripts and AI agents can use the API for you.

Run it YOURSELF, in your own terminal (not through an AI agent):

    python odr_login.py                    # www.rruff.net
    python odr_login.py --site rruff-dev   # dev.rruff.net
    python odr_login.py --status           # where the login is kept, and until when
    python odr_login.py --logout           # end it now (revoked on the server too)

It asks for your username and password, trades them for tokens and stores only the tokens.
The password is not saved anywhere. The stored login renews itself while you use it and ends
after about a month without use, or at once if you log out, change your password, or your
account is disabled.
"""

import argparse
import getpass
import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from odr_client import OdrClient, OdrError, SITES, DEFAULT_SITE  # noqa: E402


def main():
    ap = argparse.ArgumentParser(description='Log in to an ODR site for API scripts and AI agents.')
    ap.add_argument('--site', default=DEFAULT_SITE,
                    help='%s, or a full https://.../api/v5 URL (default: %s)' % (', '.join(SITES), DEFAULT_SITE))
    ap.add_argument('--username', help='your ODR username (email); asked for if left out')
    g = ap.add_mutually_exclusive_group()
    g.add_argument('--status', action='store_true', help='show the stored login (no token values)')
    g.add_argument('--logout', action='store_true', help='revoke the stored login and delete it')
    args = ap.parse_args()

    odr = OdrClient(args.site)

    if args.status:
        s = odr.status()
        print('Site:        %s (%s)' % (s['site'], s['api']))
        print('Logged in:   %s' % ('yes, as ' + s['username'] if s['logged_in'] else 'no'))
        if s['logged_in']:
            print('Login ends:  %s if unused; it renews itself while in use' % s['login_expires'])
        print('Stored in:   %s' % s['stored_in'])
        return 0

    if args.logout:
        revoked = odr.logout()
        print('Logged out of %s: %s' % (odr.base, 'revoked on the server and deleted here' if revoked
                                         else 'deleted here (the server was not reached or had nothing to revoke)'))
        return 0

    if not sys.stdin.isatty():
        print('Run this yourself in a terminal, so the password is typed by you and not passed '
              'through another program.', file=sys.stderr)
        return 2

    print('Logging in to %s' % odr.base)
    username = args.username or input('Username (email): ').strip()
    password = getpass.getpass('Password (not shown, not saved): ')
    try:
        odr.login(username, password)
    except OdrError as e:
        print('Login failed: %s' % e.message, file=sys.stderr)
        return 1
    finally:
        password = None

    s = odr.status()
    print()
    print('Logged in as %s.' % username)
    print('Your password was not saved. A login token is stored in %s.' % s['stored_in'])
    print('It renews itself while you use it; unused, it ends %s.' % s['login_expires'])
    print('To end it: python odr_login.py --logout%s' % ('' if args.site == DEFAULT_SITE else ' --site ' + args.site))
    return 0


if __name__ == '__main__':
    sys.exit(main())
