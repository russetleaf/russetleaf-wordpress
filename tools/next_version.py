#!/usr/bin/env python3
# This program is licensed under the terms of the GNU General Public License v3.0.
"""Print the next release version of the WordPress image and chart (step 5.1, decision 8).

Every push to main, and each weekly rebuild, publishes the next patch version; a pull
request labeled `release:minor` or `release:major` raises that part instead. Versions are
`v<major>.<minor>.<patch>` (the naming standard), the image's tag and the chart's version
and appVersion alike. The first release is v0.1.0.

The tags come from the repository (`git tag --list 'v*'`), the labels from the pull request
that the pushed commit merged; the build workflow passes both.

Usage:
  tools/next_version.py --tags "$(git tag --list 'v*')"                      # next patch
  tools/next_version.py --tags "v0.1.0 v0.1.1" --labels "release:minor"     # v0.2.0
"""
import argparse
import re
import sys

VERSION = re.compile(r'^v(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)$')
FIRST = (0, 1, 0)
MAJOR_LABEL = 'release:major'
MINOR_LABEL = 'release:minor'


def parse(tag):
    """A tag as (major, minor, patch), or None if it is not a release tag."""
    match = VERSION.match(tag.strip())
    return tuple(int(part) for part in match.groups()) if match else None


def next_version(tags, labels):
    """The next version after the highest release tag, raised as the labels ask."""
    versions = [v for v in (parse(t) for t in tags) if v is not None]
    labels = {label.strip() for label in labels if label.strip()}
    if MAJOR_LABEL in labels and MINOR_LABEL in labels:
        raise ValueError(f'a pull request may carry {MAJOR_LABEL} or {MINOR_LABEL}, not both')
    if not versions:
        return 'v{}.{}.{}'.format(*FIRST)
    major, minor, patch = max(versions)
    if MAJOR_LABEL in labels:
        return f'v{major + 1}.0.0'
    if MINOR_LABEL in labels:
        return f'v{major}.{minor + 1}.0'
    return f'v{major}.{minor}.{patch + 1}'


def main(argv=None):
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument('--tags', default='', help='the existing tags, separated by spaces or lines')
    parser.add_argument('--labels', default='', help="the merged pull request's labels, separated by spaces or lines")
    args = parser.parse_args(argv)
    try:
        print(next_version(args.tags.split(), args.labels.split()))
    except ValueError as error:
        print(f'next_version.py: {error}', file=sys.stderr)
        return 1
    return 0


if __name__ == '__main__':
    sys.exit(main())
