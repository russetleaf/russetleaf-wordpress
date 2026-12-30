#!/usr/bin/env python3
# This program is licensed under the terms of the GNU General Public License v3.0.
"""Open an issue with its deadline for each vulnerability not fixed at once (step 5.1).

Reads the findings of WPScan (tools/wpscan_check.py --out) and of Trivy (its JSON report),
checks each against CISA's Known Exploited Vulnerabilities catalog, and gives it the
deadline ADR 1011 sets, counted from the date the advisory was published:
  - WordPress core, plugins and themes (WPScan): 48 hours;
  - in the KEV catalog, or critical: 7 days;
  - high: 30 days; medium: 90 days;
  - low or unrated: no deadline (the next routine update), so no issue.
Each issue is titled "[<severity>, due <YYYY-MM-DD>] <ID>" (WPScan's free plan gives no
severity, so its findings are "unrated", or "kev" when in the catalog), which
russetleaf-docs' tools/progress_report.py reads for the weekly review, and labeled
"deadline:<severity>" (step 5.1 question 7A: an unrated WordPress finding is treated as
critical, 48 hours, and its "deadline:unrated" label lets the weekly review count them, with
the "Actual severity on review" line filled in when each is closed). An ID that already has
an issue, open or closed, gets no second one.

Without --apply, it prints the issues it would open and changes nothing.

Usage:
  tools/deadline_issues.py --wpscan wpscan-findings.json --trivy trivy.json
  GH_TOKEN=... tools/deadline_issues.py --trivy trivy.json --apply
"""
import argparse
import datetime as dt
import json
import pathlib
import subprocess
import sys
import urllib.request

KEV_URL = 'https://www.cisa.gov/sites/default/files/feeds/known_exploited_vulnerabilities.json'
USER_AGENT = 'russetleaf-deadline-issues'
WINDOWS = {'critical': dt.timedelta(days=7), 'high': dt.timedelta(days=30), 'medium': dt.timedelta(days=90)}
WORDPRESS_WINDOW = dt.timedelta(hours=48)
KEV_WINDOW = dt.timedelta(days=7)


def parse_published(value, fallback):
    """A publication time as an aware datetime (the run's time when unknown)."""
    if not value:
        return fallback
    parsed = dt.datetime.fromisoformat(str(value).replace('Z', '+00:00'))
    return parsed if parsed.tzinfo else parsed.replace(tzinfo=dt.timezone.utc)


def from_trivy(report):
    """Trivy's JSON report as findings."""
    findings = []
    for result in report.get('Results') or []:
        for vulnerability in result.get('Vulnerabilities') or []:
            findings.append({
                'id': vulnerability['VulnerabilityID'],
                'source': 'trivy',
                'component': vulnerability.get('PkgName', ''),
                'installed': vulnerability.get('InstalledVersion', ''),
                'fixed_in': vulnerability.get('FixedVersion') or None,
                'severity': (vulnerability.get('Severity') or 'unknown').lower(),
                'published': vulnerability.get('PublishedDate'),
                'title': vulnerability.get('Title', ''),
                'url': vulnerability.get('PrimaryURL', ''),
                'wordpress': False,
            })
    return findings


def deadline(item, kev_ids, now):
    """(label, due datetime) for a finding, or None when it has no deadline."""
    published = parse_published(item.get('published'), now)
    in_kev = item['id'] in kev_ids
    severity = item.get('severity')
    if item.get('wordpress'):
        return ('kev' if in_kev else (severity or 'unrated'), published + WORDPRESS_WINDOW)
    if in_kev:
        return ('kev' if severity != 'critical' else 'critical', published + KEV_WINDOW)
    if severity in WINDOWS:
        return (severity, published + WINDOWS[severity])
    return None


def issues(findings, kev_ids, now):
    """The issues to open, as dicts with id, title and body, one per ID."""
    seen, planned = set(), []
    for item in findings:
        if item['id'] in seen:
            continue
        due = deadline(item, kev_ids, now)
        if due is None:
            continue
        seen.add(item['id'])
        label, when = due
        planned.append({
            'id': item['id'],
            'label': f'deadline:{label}',
            'title': f"[{label}, due {when:%Y-%m-%d}] {item['id']}",
            'body': '\n'.join([
                f"{item['title']}".strip() or item['id'],
                '',
                f"- **Found by:** {item['source']}",
                f"- **Component:** `{item['component']}` {item['installed']}",
                f"- **Fixed in:** {item['fixed_in'] or 'no fixed release yet'}",
                f"- **Published:** {parse_published(item.get('published'), now):%Y-%m-%d}",
                f"- **In CISA's KEV catalog:** {'yes' if item['id'] in kev_ids else 'no'}",
                f"- **Deadline:** {when:%Y-%m-%d %H:%M} UTC (ADR 1011)",
                f"- **Advisory:** {item['url']}",
                '- **Actual severity on review:** <critical|high|medium|low> (filled in when '
                'the issue is closed)',
                '',
                'Fix by the deadline; where no fix exists by then, reduce the risk another way and '
                'record it in the risk register, or accept it in `.vex/` with a review date.',
            ] + ([] if item['fixed_in'] else [
                '',
                'No fixed release exists yet, so the release gate (`--ignore-unfixed`) let it '
                'through: add a note to the risk register now, and the weekly rebuild picks up '
                'the fix when it lands.',
            ])),
        })
    return planned


def kev_catalog():
    """The IDs in CISA's KEV catalog."""
    request = urllib.request.Request(KEV_URL, headers={'User-Agent': USER_AGENT})
    with urllib.request.urlopen(request, timeout=60) as response:
        return {entry['cveID'] for entry in json.load(response).get('vulnerabilities', [])}


def existing_ids(run=subprocess.run):
    """The IDs that already have an issue, from the titles of every issue (gh)."""
    out = run(['gh', 'issue', 'list', '--state', 'all', '--limit', '1000', '--search', 'due in:title',
               '--json', 'title'], capture_output=True, text=True, check=True).stdout
    return {entry['title'].rsplit(' ', 1)[-1] for entry in json.loads(out)}


def main(argv=None):
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument('--wpscan', help="tools/wpscan_check.py's findings")
    parser.add_argument('--trivy', help="Trivy's JSON report")
    parser.add_argument('--kev', help='a saved copy of the KEV catalog (default: download it)')
    parser.add_argument('--apply', action='store_true', help='open the issues (default: print them)')
    args = parser.parse_args(argv)

    findings = []
    if args.wpscan:
        findings += json.loads(pathlib.Path(args.wpscan).read_text(encoding='utf-8'))
    if args.trivy:
        findings += from_trivy(json.loads(pathlib.Path(args.trivy).read_text(encoding='utf-8')))
    if args.kev:
        kev = json.loads(pathlib.Path(args.kev).read_text(encoding='utf-8'))
        kev_ids = {entry['cveID'] for entry in kev.get('vulnerabilities', [])}
    else:
        kev_ids = kev_catalog()

    planned = issues(findings, kev_ids, dt.datetime.now(dt.timezone.utc))
    known = existing_ids() if args.apply else set()
    for issue in planned:
        if issue['id'] in known:
            print(f"exists: {issue['id']}")
            continue
        if args.apply:
            subprocess.run(['gh', 'label', 'create', issue['label'], '--force',
                            '--description', 'A vulnerability deadline (ADR 1011)'], check=True)
            subprocess.run(['gh', 'issue', 'create', '--title', issue['title'], '--body', issue['body'],
                            '--label', issue['label']], check=True)
        print(f"{'opened' if args.apply else 'would open'}: {issue['title']}")
    print(f'{len(planned)} finding(s) with a deadline')
    return 0


if __name__ == '__main__':
    sys.exit(main())
