#!/usr/bin/env python3
# This program is licensed under the terms of the GNU General Public License v3.0.
"""Delete old untagged versions of a GHCR package, keeping everything still in use (step 5.1).

The monthly cleanup (ADR 1035's GHCR settings) deletes the package's untagged versions
older than 90 days, but never:
  - a tagged version (the releases v<major>.<minor>.<patch> and their sha-<commit> tags);
  - one of the last 10 releases;
  - a digest referenced in russetleaf-gitops in the last 90 days (the workflow passes the
    text of that history with --referenced, and every sha256 digest in it is kept);
  - a manifest that belongs to a kept one: an image index's platform manifests, and the
    signatures, SBOM and VEX attestations and provenance stored as OCI referrers (their
    `subject` is a kept digest), so signatures and attestations stay with their images.

Without --apply it prints what it would delete (the dry run), and deletes nothing.

Usage:
  GH_TOKEN=... tools/ghcr_cleanup.py --org russetleaf --package russetleaf-wordpress \\
      --referenced gitops-history.txt
  GH_TOKEN=... tools/ghcr_cleanup.py --org russetleaf --package charts/russetleaf-wordpress \\
      --referenced gitops-history.txt --apply
"""
import argparse
import base64
import datetime as dt
import json
import os
import pathlib
import re
import sys
import urllib.error
import urllib.parse
import urllib.request

API = 'https://api.github.com'
REGISTRY = 'https://ghcr.io'
USER_AGENT = 'russetleaf-ghcr-cleanup'
DIGEST = re.compile(r'sha256:[0-9a-f]{64}')
RELEASE_TAG = re.compile(r'^v\d+\.\d+\.\d+$')
MANIFEST_TYPES = ', '.join([
    'application/vnd.oci.image.index.v1+json',
    'application/vnd.oci.image.manifest.v1+json',
    'application/vnd.docker.distribution.manifest.list.v2+json',
    'application/vnd.docker.distribution.manifest.v2+json',
])
RETENTION = dt.timedelta(days=90)
KEEP_RELEASES = 10


def tags_of(version):
    """A package version's tags."""
    return ((version.get('metadata') or {}).get('container') or {}).get('tags') or []


def created(version):
    """A package version's creation time."""
    return dt.datetime.fromisoformat(version['created_at'].replace('Z', '+00:00'))


def plan(versions, referenced, manifest_of, now):
    """The versions to delete, given the package's versions, the digests referenced in
    russetleaf-gitops, and manifest_of(digest), which returns a manifest's JSON."""
    releases = sorted((v for v in versions if any(RELEASE_TAG.match(t) for t in tags_of(v))), key=created, reverse=True)
    kept = {v['name'] for v in versions if tags_of(v)} | set(referenced) | {v['name'] for v in releases[:KEEP_RELEASES]}
    candidates = [v for v in versions if not tags_of(v) and v['name'] not in kept and now - created(v) > RETENTION]
    others = [v for v in versions if v not in candidates]

    # Everything that is not a candidate is kept; so are an index's platform manifests.
    kept |= {v['name'] for v in others}
    for digest in list(kept):
        manifest = manifest_of(digest) or {}
        kept |= {child.get('digest') for child in manifest.get('manifests') or []}

    deletions = []
    for version in candidates:
        if version['name'] in kept:
            continue
        subject = ((manifest_of(version['name']) or {}).get('subject') or {}).get('digest')
        if subject in kept:
            continue
        deletions.append(version)
    return deletions


def github(method, path, token):
    """A GitHub REST API call; the JSON body, or None for an empty one."""
    request = urllib.request.Request(f'{API}{path}', method=method, headers={
        'Authorization': f'Bearer {token}',
        'Accept': 'application/vnd.github+json',
        'User-Agent': USER_AGENT,
    })
    with urllib.request.urlopen(request, timeout=60) as response:
        body = response.read()
        return json.loads(body) if body else None


def package_versions(org, package, token):
    """Every version of an organization's container package."""
    name = urllib.parse.quote(package, safe='')
    versions, page = [], 1
    while True:
        batch = github('GET', f'/orgs/{org}/packages/container/{name}/versions?per_page=100&page={page}', token)
        versions += batch
        if len(batch) < 100:
            return versions
        page += 1


def registry_manifests(org, package, token):
    """A function returning a manifest from GHCR by digest (None when it cannot be read)."""
    repository = f'{org}/{package}'
    basic = base64.b64encode(f'token:{token}'.encode()).decode()
    request = urllib.request.Request(f'{REGISTRY}/token?scope=repository:{repository}:pull',
                                     headers={'Authorization': f'Basic {basic}', 'User-Agent': USER_AGENT})
    with urllib.request.urlopen(request, timeout=60) as response:
        registry_token = json.load(response)['token']
    cache = {}

    def manifest_of(digest):
        if digest not in cache:
            request = urllib.request.Request(f'{REGISTRY}/v2/{repository}/manifests/{digest}', headers={
                'Authorization': f'Bearer {registry_token}', 'Accept': MANIFEST_TYPES, 'User-Agent': USER_AGENT,
            })
            try:
                with urllib.request.urlopen(request, timeout=60) as response:
                    cache[digest] = json.load(response)
            except urllib.error.HTTPError:
                cache[digest] = None
        return cache[digest]

    return manifest_of


def main(argv=None):
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument('--org', required=True)
    parser.add_argument('--package', required=True, help='the package name, such as charts/russetleaf-wordpress')
    parser.add_argument('--referenced', required=True, help="a text file of russetleaf-gitops' history; its digests are kept")
    parser.add_argument('--apply', action='store_true', help='delete (default: the dry run, which only prints)')
    args = parser.parse_args(argv)

    token = os.environ.get('GH_TOKEN', '')
    if not token:
        print('ghcr_cleanup.py: GH_TOKEN is not set', file=sys.stderr)
        return 1
    referenced = set(DIGEST.findall(pathlib.Path(args.referenced).read_text(encoding='utf-8')))
    versions = package_versions(args.org, args.package, token)
    deletions = plan(versions, referenced, registry_manifests(args.org, args.package, token),
                     dt.datetime.now(dt.timezone.utc))
    name = urllib.parse.quote(args.package, safe='')
    for version in deletions:
        if args.apply:
            github('DELETE', f"/orgs/{args.org}/packages/container/{name}/versions/{version['id']}", token)
        print(f"{'deleted' if args.apply else 'would delete'}: {version['name']} (created {version['created_at']})")
    print(f'{args.package}: {len(versions)} version(s), {len(deletions)} '
          f"{'deleted' if args.apply else 'to delete (dry run)'}")
    return 0


if __name__ == '__main__':
    sys.exit(main())
