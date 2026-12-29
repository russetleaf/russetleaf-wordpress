// playwright.config.js
//
// The Playwright project of the front-end quality gates (Phase 1 step 5.11): one Chromium
// project per width (390 CSS pixels, a common phone width, and 1280, a common laptop
// width) and color scheme. Run it only in the pinned Playwright image
// (scripts/test/front-end-test.sh), where the baselines were made: Playwright's
// "Visual comparisons" page asks for the same environment, and the step's decision 1
// chose that image.
//
// The baselines stay in Playwright's default folder next to each test file
// (<test file>-snapshots/<name>-<project>-linux.png); no snapshotPathTemplate.
//
// This program is licensed under the terms of the GNU General Public License v3.0.

import { defineConfig } from '@playwright/test';
import { BASE_URL } from './pages.js';

const phone = { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true };
const laptop = { viewport: { width: 1280, height: 800 } };

export default defineConfig({
  testDir: '.',
  testMatch: '*.spec.js',
  outputDir: 'reports/test-results',
  fullyParallel: true,
  forbidOnly: !!process.env.CI,
  // A flaky test is fixed, not retried into passing (the step's spec)
  retries: 0,
  reporter: [['list'], ['html', { outputFolder: 'reports/playwright', open: 'never' }]],
  expect: {
    toHaveScreenshot: { animations: 'disabled', caret: 'hide', scale: 'css' },
  },
  use: {
    baseURL: BASE_URL,
    browserName: 'chromium',
    deviceScaleFactor: 1,
    locale: 'en-US',
    timezoneId: 'UTC',
  },
  projects: [
    { name: 'chromium-390-light', use: { ...phone, colorScheme: 'light' } },
    { name: 'chromium-390-dark', use: { ...phone, colorScheme: 'dark' } },
    { name: 'chromium-1280-light', use: { ...laptop, colorScheme: 'light' } },
    { name: 'chromium-1280-dark', use: { ...laptop, colorScheme: 'dark' } },
  ],
});
