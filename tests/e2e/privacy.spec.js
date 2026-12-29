// privacy.spec.js
//
// The privacy check (Phase 1 step 5.12): anonymous views of the home page and of a post
// with an approved comment set no cookie beyond Cloudflare's strictly necessary ones,
// write nothing to local or session storage or IndexedDB, and request nothing outside
// the environment's own hosts (privacy.js). Deliberate failures prove the check catches
// a script that sets a cookie, writes storage or loads from another host.
//
// The check reads no pixels, so it runs in one project only (1280 pixels wide, light).
//
// This program is licensed under the terms of the GNU General Public License v3.0.

import { test, expect } from '@playwright/test';
import { findings, recordRequests } from './privacy.js';

// The pages: the home page, and the post the seed content gives an approved comment.
const PRIVACY_PAGES = [
  { name: 'home', path: '/' },
  { name: 'commented post', path: '/?name=rl-e2e-first-post' },
];

const ONLY_PROJECT = 'chromium-1280-light';
// A host that never resolves (RFC 2606's .invalid), answered by a route in the tests.
const OTHER_HOST = 'https://third-party.invalid';

test.beforeEach(({}, testInfo) => {
  test.skip(testInfo.project.name !== ONLY_PROJECT, `the privacy check runs in ${ONLY_PROJECT} only`);
});

for (const { name, path } of PRIVACY_PAGES) {
  test(`${name} keeps visitors' data at home`, async ({ page }) => {
    const urls = recordRequests(page);
    const response = await page.goto(path, { waitUntil: 'networkidle' });
    expect(response?.status(), `${path} answers 200`).toBe(200);
    if (path !== '/') {
      await expect(page.getByText('A comment from the seed content.'), 'the approved comment is shown').toBeVisible();
    }

    expect(await findings(page, urls), `privacy findings on ${path}`).toEqual([]);
  });
}

test.describe('the check fails', () => {
  test.beforeEach(async ({ page }) => {
    await page.route(`${OTHER_HOST}/**`, (route) =>
      route.fulfill({ status: 200, contentType: 'text/javascript', body: '' }),
    );
  });

  test('on a script that sets a cookie', async ({ page }) => {
    const urls = recordRequests(page);
    await page.addInitScript(() => {
      document.cookie = 'rl_e2e_tracker=1; path=/';
    });
    await page.goto('/', { waitUntil: 'networkidle' });
    expect(await findings(page, urls)).toContainEqual(expect.stringMatching(/^cookie set: rl_e2e_tracker /));
  });

  test('on a script that writes browser storage', async ({ page }) => {
    const urls = recordRequests(page);
    await page.addInitScript(() => {
      window.localStorage.setItem('rl_e2e', '1');
      window.sessionStorage.setItem('rl_e2e', '1');
      window.indexedDB.open('rl-e2e');
    });
    await page.goto('/', { waitUntil: 'networkidle' });
    const found = await findings(page, urls);
    expect(found).toContain('local storage holds 1 item(s)');
    expect(found).toContain('session storage holds 1 item(s)');
    expect(found).toContain('IndexedDB database: rl-e2e');
  });

  test('on a script loaded from another host', async ({ page }) => {
    const urls = recordRequests(page);
    await page.addInitScript((src) => {
      document.addEventListener('DOMContentLoaded', () => {
        const script = document.createElement('script');
        script.src = src;
        document.head.append(script);
      });
    }, `${OTHER_HOST}/tracker.js`);
    await page.goto('/', { waitUntil: 'networkidle' });
    expect(await findings(page, urls)).toContain(
      'request to another host: third-party.invalid (https://third-party.invalid/tracker.js)',
    );
  });
});
