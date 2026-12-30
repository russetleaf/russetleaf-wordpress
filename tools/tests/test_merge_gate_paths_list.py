#!/usr/bin/env python3
# This program is licensed under the terms of the GNU General Public License v3.0.
"""Tests for this repository's merge-gate paths list, `.github/merge-gate-paths.txt`.

The list (merge-gate decision 6, option A) is read through the matcher of
tools/check_merge_gate.py, so these tests check what the gate itself will decide: the image, the
chart, the workflows and the code the gate runs are production; documents, tests and the other
shared tools are not.
"""
import sys
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / 'tools'))
import check_merge_gate as gate  # noqa: E402

PATTERNS = gate.read_patterns((ROOT / '.github' / 'merge-gate-paths.txt').read_text())


def production(path):
    return bool(gate.production_paths([path], PATTERNS))


class PathsListTest(unittest.TestCase):

    def test_image_paths_are_production(self):
        for path in ('Dockerfile', '.dockerignore', 'composer.json', 'composer.lock',
                     'config/php/x.ini', 'wp-content/db.php', 'wp-content/mu-plugins/a.php',
                     'wp-content/themes/russetleaf/theme.json', 'www/health/index.php',
                     'brand/rl-logo.svg', '.vex/x.json', '.trivyignore.yaml'):
            with self.subTest(path=path):
                self.assertTrue(production(path))

    def test_chart_paths_are_production(self):
        for path in ('chart/Chart.yaml', 'chart/values.yaml', 'chart/templates/deployment.yaml'):
            with self.subTest(path=path):
                self.assertTrue(production(path))

    def test_workflows_and_gate_code_are_production(self):
        for path in ('.github/workflows/release.yml', '.github/merge-gate-paths.txt',
                     'tools/check_merge_gate.py', 'tools/claude_guard_hook.py'):
            with self.subTest(path=path):
                self.assertTrue(production(path))

    def test_documents_and_tests_are_not_production(self):
        for path in ('README.md', 'AGENTS.md', 'docs/theme-design.md', 'tests/unit/a.php',
                     'tools/check_doc_style.py', 'tests/chart/values.yaml'):
            with self.subTest(path=path):
                self.assertFalse(production(path))

    def test_anchored_names_elsewhere_are_not_production(self):
        self.assertFalse(production('docs/chart/a.png'))


if __name__ == '__main__':
    unittest.main()
