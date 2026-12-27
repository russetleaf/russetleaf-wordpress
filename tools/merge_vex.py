#!/usr/bin/env python3
# This program is licensed under the terms of the GNU General Public License v3.0.
"""Check the OpenVEX statements in .vex/ and merge them into one document (step 5.1).

Each accepted vulnerability is an OpenVEX document in .vex/<ID>.json (its statements name
the vulnerability, the products, a status and, for `not_affected`, a justification), with
a review date at the start of each statement's `status_notes`: "review by YYYY-MM-DD: <reason>".
This tool fails when a statement lacks any of these, or when its review date has passed, so
an acceptance is never left unreviewed. It then writes one merged document, which Trivy
reads (`--vex`, one file per flag) and which the release attaches to the image as a signed
attestation (`cosign attest --type openvex`). With no statements, the merged document has
an empty list, which still verifies.

Usage:
  tools/merge_vex.py --check                                  # check only
  tools/merge_vex.py --out .vex/merged.openvex.json --id v1.4.0
"""
import argparse
import datetime as dt
import json
import pathlib
import re
import sys

CONTEXT = 'https://openvex.dev/ns/v0.2.0'
AUTHOR = 'RussetLeaf (russetleaf-wordpress release workflow)'
ID_BASE = 'https://github.com/russetleaf/russetleaf-wordpress/releases/tag/'
STATUSES = {'not_affected', 'affected', 'fixed', 'under_investigation'}
JUSTIFICATIONS = {
    'component_not_present',
    'vulnerable_code_not_present',
    'vulnerable_code_not_in_execute_path',
    'vulnerable_code_cannot_be_controlled_by_adversary',
    'inline_mitigations_already_exist',
}
REVIEW = re.compile(r'^review by (\d{4}-\d{2}-\d{2}): \S')


def check_statement(statement, source, today):
    """The problems with one statement, as strings."""
    problems = []
    name = (statement.get('vulnerability') or {}).get('name')
    where = f'{source}: {name or "a statement"}'
    if not name:
        problems.append(f'{where}: no vulnerability.name')
    if not statement.get('products'):
        problems.append(f'{where}: no products')
    status = statement.get('status')
    if status not in STATUSES:
        problems.append(f'{where}: status must be one of {", ".join(sorted(STATUSES))}')
    if status == 'not_affected' and statement.get('justification') not in JUSTIFICATIONS:
        problems.append(f'{where}: not_affected needs a justification from the OpenVEX list')
    match = REVIEW.match(statement.get('status_notes', ''))
    if not match:
        problems.append(f'{where}: status_notes must start "review by YYYY-MM-DD: <reason>"')
    else:
        try:
            review = dt.date.fromisoformat(match.group(1))
        except ValueError:
            problems.append(f'{where}: the review date {match.group(1)} is not a date')
        else:
            if review < today:
                problems.append(f'{where}: its review date {review} has passed; review it and set a new date')
    return problems


def load(directory, today):
    """Every statement in the folder's documents, and the problems found."""
    statements, problems = [], []
    for path in sorted(pathlib.Path(directory).glob('*.json')):
        if path.name.startswith('merged'):
            continue
        try:
            document = json.loads(path.read_text(encoding='utf-8'))
        except json.JSONDecodeError as error:
            problems.append(f'{path.name}: not JSON ({error})')
            continue
        if document.get('@context') != CONTEXT:
            problems.append(f'{path.name}: @context must be {CONTEXT}')
        for statement in document.get('statements', []):
            problems.extend(check_statement(statement, path.name, today))
            statements.append(statement)
    return statements, problems


def merged(statements, version, now):
    """One OpenVEX document holding every statement."""
    return {
        '@context': CONTEXT,
        '@id': ID_BASE + version,
        'author': AUTHOR,
        'timestamp': now.strftime('%Y-%m-%dT%H:%M:%SZ'),
        'version': 1,
        'statements': statements,
    }


def main(argv=None):
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument('--dir', default='.vex', help='the folder of OpenVEX documents (default .vex)')
    parser.add_argument('--check', action='store_true', help='check only, write nothing')
    parser.add_argument('--out', help='where to write the merged document')
    parser.add_argument('--id', default='unreleased', help="the release it belongs to, for the document's @id")
    args = parser.parse_args(argv)
    now = dt.datetime.now(dt.timezone.utc)
    statements, problems = load(args.dir, now.date())
    for problem in problems:
        print(f'merge_vex.py: {problem}', file=sys.stderr)
    if problems:
        return 1
    if not args.check:
        if not args.out:
            parser.error('--out is required unless --check is given')
        pathlib.Path(args.out).write_text(json.dumps(merged(statements, args.id, now), indent=2) + '\n', encoding='utf-8')
    print(f'{len(statements)} statement(s) checked')
    return 0


if __name__ == '__main__':
    sys.exit(main())
