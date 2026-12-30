# This program is licensed under the terms of the GNU General Public License v3.0.
"""Tests for the image's release and vulnerability tools (step 5.1): next_version.py,
merge_vex.py, wpscan_check.py, deadline_issues.py and ghcr_cleanup.py. Nothing here reaches
the network: the API calls are replaced with fakes.

Run with: python3 -m unittest discover -s tools/tests
"""
import datetime as dt
import json
import pathlib
import sys
import tempfile
import unittest

sys.path.insert(0, str(pathlib.Path(__file__).resolve().parents[1]))

import deadline_issues  # noqa: E402
import ghcr_cleanup  # noqa: E402
import merge_vex  # noqa: E402
import next_version  # noqa: E402
import wpscan_check  # noqa: E402

NOW = dt.datetime(2027, 3, 1, 12, 0, tzinfo=dt.timezone.utc)


class NextVersionTest(unittest.TestCase):
    def test_first_release(self):
        self.assertEqual(next_version.next_version([], []), 'v0.1.0')

    def test_patch_by_default_from_the_highest_tag(self):
        self.assertEqual(next_version.next_version(['v0.1.0', 'v0.1.10', 'v0.1.9', 'other'], []), 'v0.1.11')

    def test_labels_raise_minor_or_major(self):
        self.assertEqual(next_version.next_version(['v1.4.2'], ['release:minor']), 'v1.5.0')
        self.assertEqual(next_version.next_version(['v1.4.2'], ['release:major', 'dependencies']), 'v2.0.0')

    def test_both_labels_are_refused(self):
        with self.assertRaises(ValueError):
            next_version.next_version(['v1.0.0'], ['release:minor', 'release:major'])

    def test_tags_that_are_not_releases_are_ignored(self):
        self.assertEqual(next_version.next_version(['v1.0', '1.2.3', 'v01.0.0', 'sha-abc1234'], []), 'v0.1.0')


def statement(**changes):
    base = {
        'vulnerability': {'name': 'CVE-2026-0001'},
        'products': [{'@id': 'pkg:oci/russetleaf-wordpress'}],
        'status': 'not_affected',
        'justification': 'vulnerable_code_not_in_execute_path',
        'status_notes': 'review by 2027-06-01: the library is loaded but the function is never called',
    }
    base.update(changes)
    return base


class MergeVexTest(unittest.TestCase):
    def test_a_complete_statement_passes(self):
        self.assertEqual(merge_vex.check_statement(statement(), 'a.json', NOW.date()), [])

    def test_missing_parts_are_reported(self):
        problems = merge_vex.check_statement(statement(justification=None, status_notes='because'), 'a.json', NOW.date())
        self.assertEqual(len(problems), 2)

    def test_a_passed_review_date_fails(self):
        problems = merge_vex.check_statement(statement(status_notes='review by 2027-01-01: x'), 'a.json', NOW.date())
        self.assertIn('has passed', problems[0])

    def test_merge_writes_one_document(self):
        with tempfile.TemporaryDirectory() as folder:
            doc = {'@context': merge_vex.CONTEXT, 'statements': [statement()]}
            pathlib.Path(folder, 'CVE-2026-0001.json').write_text(json.dumps(doc))
            statements, problems = merge_vex.load(folder, NOW.date())
            self.assertEqual(problems, [])
            merged = merge_vex.merged(statements, 'v1.0.0', NOW)
            self.assertEqual(merged['@context'], merge_vex.CONTEXT)
            self.assertTrue(merged['@id'].endswith('/v1.0.0'))
            self.assertEqual(len(merged['statements']), 1)

    def test_an_empty_folder_merges_to_no_statements(self):
        with tempfile.TemporaryDirectory() as folder:
            self.assertEqual(merge_vex.load(folder, NOW.date()), ([], []))


class WpscanCheckTest(unittest.TestCase):
    LOCK = {'packages': [
        {'name': 'wpackagist-plugin/redis-cache', 'version': '3.1.2'},
        {'name': 'humanmade/s3-uploads', 'version': '3.0.14'},
        {'name': 'wpackagist-theme/russet', 'version': 'v1.0'},
    ]}

    def test_the_version_comes_from_the_base_image(self):
        self.assertEqual(wpscan_check.wordpress_version('FROM composer AS c\nFROM wordpress:7.2.0-php8.5-apache@sha256:x AS base\n'), '7.2.0')

    def test_only_directory_plugins_and_themes_are_queried(self):
        self.assertEqual(wpscan_check.components(self.LOCK), [('plugin', 'redis-cache', '3.1.2'), ('theme', 'russet', '1.0')])

    def test_affects_compares_versions(self):
        self.assertTrue(wpscan_check.affects({'fixed_in': '3.1.10'}, '3.1.2'))
        self.assertFalse(wpscan_check.affects({'fixed_in': '3.1.2'}, '3.1.2'))
        self.assertTrue(wpscan_check.affects({'fixed_in': None}, '3.1.2'))
        self.assertFalse(wpscan_check.affects({'fixed_in': None, 'introduced_in': '4.0'}, '3.1.2'))

    def test_scan_reports_affecting_vulnerabilities(self):
        responses = {
            '/wordpresses/720': {'7.2.0': {'vulnerabilities': [{'id': 'a1', 'title': 'Core XSS', 'fixed_in': '7.2.1',
                                                               'references': {'cve': ['2026-1111']},
                                                               'published_date': '2027-02-27T00:00:00.000Z'}]}},
            '/plugins/redis-cache': {'redis-cache': {'vulnerabilities': [{'id': 'b2', 'title': 'Old', 'fixed_in': '2.0'}]}},
        }
        findings = wpscan_check.scan('7.2.0', [('plugin', 'redis-cache', '3.1.2')], responses.__getitem__)
        self.assertEqual([f['id'] for f in findings], ['CVE-2026-1111'])
        self.assertEqual(findings[0]['component'], 'wordpress')
        self.assertTrue(findings[0]['wordpress'])


class DeadlineIssuesTest(unittest.TestCase):
    def test_wordpress_findings_are_due_in_48_hours(self):
        item = {'id': 'CVE-2026-1111', 'wordpress': True, 'severity': None, 'published': '2027-02-27T00:00:00Z'}
        label, due = deadline_issues.deadline(item, set(), NOW)
        self.assertEqual((label, due.date()), ('unrated', dt.date(2027, 3, 1)))

    def test_severity_windows_and_kev(self):
        def due(severity, kev=False):
            item = {'id': 'CVE-1', 'wordpress': False, 'severity': severity, 'published': '2027-01-01T00:00:00Z'}
            result = deadline_issues.deadline(item, {'CVE-1'} if kev else set(), NOW)
            return result and (result[0], result[1].date())
        self.assertEqual(due('critical'), ('critical', dt.date(2027, 1, 8)))
        self.assertEqual(due('high'), ('high', dt.date(2027, 1, 31)))
        self.assertEqual(due('medium'), ('medium', dt.date(2027, 4, 1)))
        self.assertEqual(due('high', kev=True), ('kev', dt.date(2027, 1, 8)))
        self.assertIsNone(due('low'))

    def test_trivy_findings_become_issues_once_per_id(self):
        report = {'Results': [{'Vulnerabilities': [
            {'VulnerabilityID': 'CVE-2026-6653', 'PkgName': 'libxml2', 'InstalledVersion': '2.9.14', 'Severity': 'CRITICAL',
             'PublishedDate': '2026-12-01T10:00:00Z', 'Title': 'libxml2 DoS', 'PrimaryURL': 'https://avd.aquasec.com/x'},
            {'VulnerabilityID': 'CVE-2026-6653', 'PkgName': 'libxml2-utils', 'Severity': 'CRITICAL',
             'PublishedDate': '2026-12-01T10:00:00Z'},
            {'VulnerabilityID': 'CVE-2026-0002', 'PkgName': 'x', 'Severity': 'LOW'},
        ]}]}
        planned = deadline_issues.issues(deadline_issues.from_trivy(report), set(), NOW)
        self.assertEqual([i['title'] for i in planned], ['[critical, due 2026-12-08] CVE-2026-6653'])
        self.assertIn('`libxml2` 2.9.14', planned[0]['body'])
        self.assertEqual(planned[0]['label'], 'deadline:critical')
        self.assertIn('Actual severity on review', planned[0]['body'])
        self.assertIn('add a note to the risk register now', planned[0]['body'])

    def test_unrated_wordpress_finding_is_labeled_for_counting(self):
        item = {'id': 'WPVDB-1', 'source': 'wpscan', 'component': 'x', 'installed': '1', 'fixed_in': '2',
                'severity': None, 'published': '2026-12-01T10:00:00Z', 'title': 't', 'url': 'u', 'wordpress': True}
        planned = deadline_issues.issues([item], set(), NOW)
        self.assertEqual(planned[0]['label'], 'deadline:unrated')
        self.assertTrue(planned[0]['title'].startswith('[unrated, due 2026-12-03]'))

    def test_existing_ids_are_read_from_titles(self):
        class Done:
            stdout = json.dumps([{'title': '[high, due 2027-01-31] CVE-1'}])
        self.assertEqual(deadline_issues.existing_ids(run=lambda *a, **k: Done()), {'CVE-1'})


def version(vid, digest, days_old, tags=()):
    return {'id': vid, 'name': digest, 'created_at': (NOW - dt.timedelta(days=days_old)).strftime('%Y-%m-%dT%H:%M:%SZ'),
            'metadata': {'container': {'tags': list(tags)}}}


def digest(n):
    return 'sha256:' + format(n, '064x')


class GhcrCleanupTest(unittest.TestCase):
    def test_only_old_unreferenced_untagged_versions_are_deleted(self):
        versions = [
            version(1, digest(1), 200, ['v0.1.0']),      # a release: kept
            version(2, digest(2), 200),                  # old, untagged, unused: deleted
            version(3, digest(3), 200),                  # referenced in russetleaf-gitops: kept
            version(4, digest(4), 10),                   # untagged but recent: kept
            version(5, digest(5), 200),                  # a signature of the release: kept
            version(6, digest(6), 200),                  # a platform manifest of the release's index: kept
            version(7, digest(7), 200),                  # a signature of a deleted image: deleted
        ]
        manifests = {
            digest(1): {'manifests': [{'digest': digest(6)}]},
            digest(5): {'subject': {'digest': digest(1)}},
            digest(7): {'subject': {'digest': digest(2)}},
        }
        deleted = ghcr_cleanup.plan(versions, {digest(3)}, manifests.get, NOW)
        self.assertEqual(sorted(v['id'] for v in deleted), [2, 7])

    def test_the_last_ten_releases_are_kept(self):
        versions = [version(n, digest(n), 300 + n, [f'v0.1.{n}']) for n in range(12)]
        self.assertEqual(ghcr_cleanup.plan(versions, set(), lambda d: None, NOW), [])


if __name__ == '__main__':
    unittest.main()
