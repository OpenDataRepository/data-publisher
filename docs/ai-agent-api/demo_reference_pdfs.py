#!/usr/bin/env python3
"""
demo_reference_pdfs.py - page through the RRUFF References database 20 records at a time, find
each reference's PDF and download it.  It shows the pattern an AI agent follows: list a page,
read each record, pick out what it needs, act on it, move to the next page.

    python odr_login.py                                  # once, yourself, in your own terminal
    python demo_reference_pdfs.py --list-only            # first page: show the PDFs, download nothing
    python demo_reference_pdfs.py --pages 2              # first two pages: download their PDFs
    python demo_reference_pdfs.py --start 200 --pages 1  # the page starting at record 200

Each page is 1 request for the list, 1 per record and 1 per download, one second apart: about
40 seconds for a page of 20 references.  Files go to ./reference_pdfs/ as
<Reference ID>_<file uuid>.pdf, with manifest.jsonl describing each one; a file already there
at the right size is not downloaded again.
"""

import argparse
import json
import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from odr_client import (OdrClient, OdrError, NotLoggedIn, DEFAULT_SITE, SITES,  # noqa: E402
                        iter_fields, field_value, is_public)

REFERENCES = 'e7e7e1706e6163550eb03129883a'   # RRUFF "References" database
# Template field uuids: the same on every site that uses the References template
TF_REFERENCE_ID = '72a950a4705a83547020834a1ce8'
TF_TITLE = 'dbf1b342812f12c1b750b036b201'
TF_FILE = '24f66484dac4d59f6b6048b0ced2'
PAGE_SIZE = 20


def pdfs_in(record):
    """The PDF files attached to a reference record."""
    out = []
    for f in iter_fields(record):
        for file in f.get('files') or []:
            if (file.get('original_name') or '').lower().endswith('.pdf'):
                out.append((f, file))
    # The "File" field first, should a record ever have PDFs in another file field too
    out.sort(key=lambda pair: pair[0].get('template_field_uuid') != TF_FILE)
    return out


def main():
    ap = argparse.ArgumentParser(description='List and download RRUFF reference PDFs, 20 references per page.')
    ap.add_argument('--site', default=DEFAULT_SITE, help='%s (default: %s)' % (', '.join(SITES), DEFAULT_SITE))
    ap.add_argument('--start', type=int, default=0, help='offset of the first reference (default 0)')
    ap.add_argument('--pages', type=int, default=1, help='how many pages of %d to read (default 1)' % PAGE_SIZE)
    ap.add_argument('--list-only', action='store_true', help='find the PDFs but download nothing')
    ap.add_argument('--out', default='reference_pdfs', help='download folder (default ./reference_pdfs)')
    args = ap.parse_args()

    odr = OdrClient(args.site)
    if not args.list_only:
        os.makedirs(args.out, exist_ok=True)
    manifest = None if args.list_only else open(os.path.join(args.out, 'manifest.jsonl'), 'a', encoding='utf-8')

    seen = with_pdf = downloaded = skipped = failed = 0
    try:
        for page_no in range(args.pages):
            offset = args.start + page_no * PAGE_SIZE
            page = odr.list_records(REFERENCES, limit=PAGE_SIZE, offset=offset)
            print('Page %d: references %d-%d (%d records)' % (page_no + 1, offset, offset + len(page) - 1, len(page)))

            for item in page:
                seen += 1
                record = odr.get_record(item['unique_id'])
                ref_id = field_value(record, template_field_uuid=TF_REFERENCE_ID) or item.get('external_id')
                title = (field_value(record, template_field_uuid=TF_TITLE) or '').strip()
                pdfs = pdfs_in(record)
                if not pdfs:
                    print('  %-6s no PDF       %s' % (ref_id, title[:70]))
                    continue
                with_pdf += 1

                for field, file in pdfs:
                    public = is_public(record.get('_record_metadata')) and is_public(file.get('_file_metadata'))
                    size = int(file.get('file_size') or 0)
                    print('  %-6s %-11s %s  [%s, %.1f MB]' % (ref_id, 'public' if public else 'NOT public',
                                                             title[:60], file.get('original_name'), size / 1e6))
                    if args.list_only:
                        continue

                    target = os.path.join(args.out, '%s_%s.pdf' % (ref_id, file['file_uuid']))
                    if os.path.exists(target) and os.path.getsize(target) == size:
                        skipped += 1
                        continue
                    try:
                        got = odr.download_file(file['file_uuid'], target)
                    except OdrError as e:
                        if isinstance(e, NotLoggedIn):
                            raise
                        failed += 1
                        print('         download failed: %s' % e.message)
                        continue
                    # Check what arrived: the server can answer 200 with an empty or cut-short
                    #  body (a file missing from its storage), and that is not a PDF
                    with open(target, 'rb') as f:
                        starts_like_pdf = f.read(5) == b'%PDF-'
                    if got != size or not starts_like_pdf:
                        os.remove(target)
                        failed += 1
                        print('         download failed: got %d bytes of %d%s' % (
                            got, size, '' if starts_like_pdf else ', not a PDF'))
                        continue
                    downloaded += 1
                    manifest.write(json.dumps({
                        'reference_id': ref_id, 'record_uuid': record['record_uuid'], 'title': title,
                        'file_uuid': file['file_uuid'], 'original_name': file.get('original_name'),
                        'file_size': size, 'bytes': got, 'public': public, 'saved_as': target,
                    }) + '\n')

            if len(page) < PAGE_SIZE:
                print('That was the last page.')
                break
    except NotLoggedIn as e:
        print('\n' + e.message, file=sys.stderr)
        return 2
    finally:
        if manifest:
            manifest.close()

    print('\n%d references read, %d with a PDF' % (seen, with_pdf), end='')
    if args.list_only:
        print('.')
    else:
        print('; %d downloaded, %d already there, %d failed. Files in %s' % (downloaded, skipped, failed,
                                                                             os.path.abspath(args.out)))
    return 1 if failed else 0


if __name__ == '__main__':
    sys.exit(main())
