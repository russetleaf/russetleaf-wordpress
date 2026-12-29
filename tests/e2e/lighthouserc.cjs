// lighthouserc.cjs
//
// Lighthouse CI's budgets (Phase 1 step 5.11): three runs per page with mobile
// emulation (Lighthouse's default), the median run asserted at error level:
//   largest-contentful-paint   2500 ms: web.dev's "A good LCP value is 2.5 seconds or less"
//                              (maxNumericValue passes the value itself)
//   total-blocking-time        199 ms: web.dev's "less than 200 milliseconds"
//   resource-summary:total:size  the page weight: the first value measured in the pinned
//                              image, plus a margin (PAGE_WEIGHT_BYTES below)
// The browser is Playwright's Chromium in the same image, given as chromePath (the path
// Playwright's chromium.executablePath() returns), unless CHROME_PATH is set. Reports stay
// on the file system, kept as a workflow artifact, never sent to Lighthouse's temporary
// public storage.
//
// This program is licensed under the terms of the GNU General Public License v3.0.

const { chromium } = require('playwright-core');

const BASE_URL = process.env.BASE_URL || 'http://wordpress:8080';
// The same paths as pages.js (an ES module, which this CommonJS file cannot require)
const PATHS = ['/', '/?name=rl-e2e-newest-post', '/?category_name=rl-e2e-notes'];

// The largest of the three pages' first measured transfer sizes, plus about 25 per cent,
// rounded up to 10 kB: 124,556 bytes (the newest post, Twenty Twenty-Five with the seed
// content, measured 2026-12-29 in the pinned image) x 1.25 = 155,695, so 160,000, as
// recorded in the plan's decision log (2026-12-29). Measured again, and the new figure
// recorded there, when step 5.10's theme replaces Twenty Twenty-Five.
const PAGE_WEIGHT_BYTES = 160000;

module.exports = {
  ci: {
    collect: {
      url: PATHS.map((path) => new URL(path, BASE_URL).href),
      numberOfRuns: 3,
      chromePath: process.env.CHROME_PATH || chromium.executablePath(),
      // The container runs Chromium without its sandbox, as Playwright does by default
      settings: { chromeFlags: '--no-sandbox' },
    },
    assert: {
      aggregationMethod: 'median-run',
      assertions: {
        'largest-contentful-paint': ['error', { maxNumericValue: 2500 }],
        'total-blocking-time': ['error', { maxNumericValue: 199 }],
        'resource-summary:total:size': ['error', { maxNumericValue: PAGE_WEIGHT_BYTES }],
      },
    },
    upload: {
      target: 'filesystem',
      outputDir: './reports/lighthouse',
    },
  },
};
