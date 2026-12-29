// accessibility.spec.js
//
// Accessibility (Phase 1 step 5.11): axe-core's WCAG 2.0 and 2.1 A and AA rules on each
// page, in each project (width and color scheme). A violation whose impact is
// "serious" or "critical" fails the test; "moderate" and "minor" ones are listed in
// reports/axe-summary.md, which CI adds to the job summary, without failing. Automated
// checks find only some problems, so a manual review stays a release check (README.md).
//
// This program is licensed under the terms of the GNU General Public License v3.0.

import { appendFileSync, mkdirSync } from 'node:fs';
import { test, expect } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { PAGES } from './pages.js';

const WCAG_TAGS = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'];
const FAILING_IMPACTS = new Set(['serious', 'critical']);
const SUMMARY_DIR = 'reports';
const SUMMARY_FILE = `${SUMMARY_DIR}/axe-summary.md`;

/**
 * One line per violation: its impact, rule, help text and number of elements.
 *
 * @param {import('axe-core').Result[]} violations The violations to describe.
 * @returns {string} The lines, joined.
 */
function describe(violations) {
  return violations
    .map((v) => `- ${v.impact}: \`${v.id}\`, ${v.help} (${v.nodes.length} element(s))`)
    .join('\n');
}

for (const { name, path } of PAGES) {
  test(`${name} has no serious or critical accessibility violations`, async ({ page }, testInfo) => {
    const response = await page.goto(path, { waitUntil: 'networkidle' });
    expect(response?.status(), `${path} answers 200`).toBe(200);

    const results = await new AxeBuilder({ page }).withTags(WCAG_TAGS).analyze();
    const failing = results.violations.filter((v) => FAILING_IMPACTS.has(v.impact));
    const listed = results.violations.filter((v) => !FAILING_IMPACTS.has(v.impact));

    await testInfo.attach('axe-results.json', {
      body: JSON.stringify(results.violations, null, 2),
      contentType: 'application/json',
    });
    if (listed.length > 0) {
      mkdirSync(SUMMARY_DIR, { recursive: true });
      appendFileSync(
        SUMMARY_FILE,
        `### ${name}, ${testInfo.project.name}\n\n${describe(listed)}\n\n`,
      );
    }

    expect(failing.map((v) => v.id), `serious or critical violations on ${path}:\n${describe(failing)}`).toEqual([]);
  });
}
