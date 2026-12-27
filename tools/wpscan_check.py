#!/usr/bin/env python3
# This program is licensed under the terms of the GNU General Public License v3.0.
"""Check WordPress and its plugins and themes against WPScan's vulnerability API (step 5.1).

Queries WPScan's API (spec decision 4) once for the WordPress version in the Dockerfile's
base image and once for each plugin and theme from WordPress's directory in composer.lock
(the `wpackagist-plugin/*` and `wpackagist-theme/*` packages): about four calls a scan,
within the free plan's 25 a day. S3-Uploads is not in WordPress's directory, so
`composer audit` covers it and the other Composer packages instead.

WPScan's terms forbid caching its data, so nothing it returns is stored: the findings are
printed, and written with --out only as the run's own report (IDs, titles, versions), which
tools/deadline_issues.py turns into issues. The free plan returns no CVSS severity.

Exit codes: 0 no known vulnerability; 1 a vulnerability affects an installed version;
3 the API could not be read (including 429, too many requests), which fails the scan's
job but not the build, and the next scheduled run repeats it.

Usage:
  tools/wpscan_check.py --list                          # what would be queried; no API call
  WPSCAN_API_TOKEN=... tools/wpscan_check.py --out wpscan-findings.json
"""
import argparse
import json
import os
import pathlib
import re
import sys
import urllib.error
import urllib.request

API = 'https://wpscan.com/api/v3'
USER_AGENT = 'russetleaf-wpscan-check'
BASE_IMAGE = re.compile(r'^FROM\s+wordpress:(\d+\.\d+(?:\.\d+)?)-php', re.MULTILINE)
EXIT_FOUND = 1
EXIT_API = 3


def wordpress_version(dockerfile_text):
    """The WordPress version of the Dockerfile's base image."""
    match = BASE_IMAGE.search(dockerfile_text)
    if not match:
        raise ValueError('no "FROM wordpress:<version>-php..." line in the Dockerfile')
    return match.group(1)


def components(lock):
    """The plugins and themes from WordPress's directory in composer.lock, as (kind, slug, version)."""
    found = []
    for package in lock.get('packages', []):
        vendor, _, slug = package['name'].partition('/')
        if vendor in ('wpackagist-plugin', 'wpackagist-theme'):
            found.append((vendor.split('-')[1], slug, package['version'].lstrip('v')))
    return sorted(found)


def version_tuple(version):
    """A version as a tuple of integers, for comparing (non-numeric parts count as 0)."""
    return tuple(int(part) if part.isdigit() else 0 for part in re.split(r'[.\-+]', str(version)))


def affects(vulnerability, installed):
    """Whether a WPScan vulnerability affects the installed version."""
    introduced = vulnerability.get('introduced_in')
    if introduced and version_tuple(installed) < version_tuple(introduced):
        return False
    fixed = vulnerability.get('fixed_in')
    return not fixed or version_tuple(installed) < version_tuple(fixed)


def finding(vulnerability, component, installed):
    """A finding in the shape tools/deadline_issues.py reads."""
    cves = (vulnerability.get('references') or {}).get('cve') or []
    wpscan_id = str(vulnerability.get('id', ''))
    return {
        'id': f'CVE-{cves[0]}' if cves else f'WPScan-{wpscan_id}',
        'source': 'wpscan',
        'component': component,
        'installed': installed,
        'fixed_in': vulnerability.get('fixed_in'),
        'severity': None,
        'published': vulnerability.get('published_date') or vulnerability.get('created_at'),
        'title': vulnerability.get('title', ''),
        'url': f'https://wpscan.com/vulnerability/{wpscan_id}',
        'wordpress': True,
    }


def fetch(path, token):
    """GET an API path and return its JSON body."""
    request = urllib.request.Request(
        f'{API}{path}', headers={'Authorization': f'Token token={token}', 'User-Agent': USER_AGENT}
    )
    with urllib.request.urlopen(request, timeout=60) as response:
        return json.load(response)


def scan(wp_version, plugins_and_themes, get):
    """Every finding for WordPress and the plugins and themes, using get(path) for the API."""
    findings = []
    body = get('/wordpresses/' + wp_version.replace('.', ''))
    core = next(iter(body.values()), {}) if isinstance(body, dict) else {}
    for vulnerability in (core or {}).get('vulnerabilities') or []:
        if affects(vulnerability, wp_version):
            findings.append(finding(vulnerability, 'wordpress', wp_version))
    for kind, slug, installed in plugins_and_themes:
        body = get(f'/{kind}s/{slug}')
        for vulnerability in (body.get(slug) or {}).get('vulnerabilities') or []:
            if affects(vulnerability, installed):
                findings.append(finding(vulnerability, f'{kind}:{slug}', installed))
    return findings


def main(argv=None):
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument('--dockerfile', default='Dockerfile')
    parser.add_argument('--lock', default='composer.lock')
    parser.add_argument('--list', action='store_true', help='print what would be queried, and stop')
    parser.add_argument('--out', help="write the findings as JSON (this run's report only)")
    args = parser.parse_args(argv)

    wp_version = wordpress_version(pathlib.Path(args.dockerfile).read_text(encoding='utf-8'))
    items = components(json.loads(pathlib.Path(args.lock).read_text(encoding='utf-8')))
    print(f'WordPress {wp_version}; ' + (', '.join(f'{k} {s} {v}' for k, s, v in items) or 'no directory plugins or themes'))
    if args.list:
        print(f'{1 + len(items)} API call(s)')
        return 0

    token = os.environ.get('WPSCAN_API_TOKEN', '')
    if not token:
        print('wpscan_check.py: WPSCAN_API_TOKEN is not set', file=sys.stderr)
        return EXIT_API
    try:
        findings = scan(wp_version, items, lambda path: fetch(path, token))
    except urllib.error.HTTPError as error:
        print(f'wpscan_check.py: the API answered {error.code} ({error.reason})', file=sys.stderr)
        return EXIT_API
    except (urllib.error.URLError, TimeoutError, json.JSONDecodeError) as error:
        print(f'wpscan_check.py: the API could not be read: {error}', file=sys.stderr)
        return EXIT_API

    if args.out:
        pathlib.Path(args.out).write_text(json.dumps(findings, indent=2) + '\n', encoding='utf-8')
    for item in findings:
        print(f"VULNERABLE: {item['component']} {item['installed']}: {item['id']} {item['title']} "
              f"(fixed in {item['fixed_in'] or 'no release yet'}) {item['url']}")
    print(f'{len(findings)} vulnerability finding(s)')
    return EXIT_FOUND if findings else 0


if __name__ == '__main__':
    sys.exit(main())
