#!/usr/bin/env python3
"""Copy odr.py into the code block at the end of README.md, so the guide an AI reads and the
script it downloads are the same.  Run it after every change to odr.py:

    python3 build_guide.py            # update README.md
    python3 build_guide.py --check    # exit 1 if README.md is out of date
"""
import os
import re
import sys

here = os.path.dirname(os.path.abspath(__file__))
readme_path = os.path.join(here, 'README.md')
script = open(os.path.join(here, 'odr.py'), encoding='utf-8').read()
readme = open(readme_path, encoding='utf-8').read()

pattern = re.compile(r'(<!-- odr\.py begins[^>]*-->\n).*?(<!-- odr\.py ends -->)', re.S)
if not pattern.search(readme):
    sys.exit('README.md has no "<!-- odr.py begins ... -->" / "<!-- odr.py ends -->" markers')
if '```' in script:
    sys.exit('odr.py contains ``` and would break the code block')
new = pattern.sub(lambda m: m.group(1) + '```python\n' + script.rstrip('\n') + '\n```\n' + m.group(2), readme)

if '--check' in sys.argv:
    if new != readme:
        sys.exit('README.md is out of date: run python3 build_guide.py')
    print('README.md matches odr.py')
else:
    if new != readme:
        with open(readme_path, 'w', encoding='utf-8') as f:
            f.write(new)
    print('README.md updated from odr.py')
