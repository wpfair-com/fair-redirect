"""Compares wpfair Redirect with the exported rules in Apache and Nginx (tests/server/check.sh).

An entry of urls.json is a URL, or [URL, formats] with the formats that leave its redirect out, where the
web server must not redirect; [URL, formats, "sub"] leaves it out only for a site in a folder. Locations are compared decoded: wpfair Redirect encodes a captured "ü", Apache and
Nginx send it as UTF-8; browsers read both as the same URL.
"""
import http.client
import json
import sys
from urllib.parse import unquote

base, expected_file, work = sys.argv[1], sys.argv[2], sys.argv[3]
urls = json.load(open('tests/server/urls.json'))
expected = json.load(open(expected_file)) if expected_file else None


def get(port, path):
    conn = http.client.HTTPConnection('localhost', port, timeout=10)
    conn.request('GET', path, headers={'User-Agent': 'Mozilla/5.0 (Macintosh) Safari'})
    res = conn.getresponse()
    res.read()
    location = (res.getheader('Location') or '').encode('latin-1').decode('utf-8', 'replace')
    return res.status, location, res.getheader('X-Redirect-By') or ''


def fair(path):
    """What wpfair Redirect answers: (code, decoded Location), or None when it does not redirect."""
    if expected is not None:
        hit = expected.get(path)
        return None if hit is None else (hit[0], unquote(hit[1]))
    status, location, by = get(8480, path)
    if by == 'wpfair Redirect' or status in (410, 451):
        return status, unquote(location)
    return None


failures = 0
for entry in urls:
    path, left_out = (entry, []) if isinstance(entry, str) else entry[:2]
    if not isinstance(entry, str) and len(entry) > 2 and entry[2] == 'sub' and not base:
        left_out = []
    want = fair(path)
    row = []
    for name, port in (('apache', 8491), ('nginx', 8492)):
        status, location, _ = get(port, base + path)
        got = None if status == 404 else (status, unquote(location))
        ok = got == (None if name in left_out else want)
        failures += 0 if ok else 1
        row.append(('  ' if ok else '! ') + name + ' ' + (f'{got[0]} {got[1]}' if got else '-'))
    print(f"{path:32} fair {(str(want[0]) + ' ' + want[1]) if want else '-':58} {' | '.join(row)}")
print(f"\n{len(urls)} URLs, {failures} differences")
sys.exit(1 if failures else 0)
