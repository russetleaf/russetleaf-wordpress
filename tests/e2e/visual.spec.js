// visual.spec.js
//
// Visual regression (Phase 1 step 5.11): a full-page screenshot of each page in each
// project (width and color scheme), compared with the approved baseline in
// visual.spec.js-snapshots/. A change to the look fails here until the new baseline is
// committed in the same pull request (README.md, "Updating the baselines").
//
// This program is licensed under the terms of the GNU General Public License v3.0.

import { test, expect } from '@playwright/test';
import { PAGES } from './pages.js';

/**
 * Loads every image now, including those marked loading="lazy" below the fold, which a
 * full-page screenshot would otherwise catch half-loaded.
 *
 * @param {import('@playwright/test').Page} page The page under test.
 */
async function loadAllImages(page) {
  await page.evaluate(async () => {
    for (const image of document.querySelectorAll('img[loading="lazy"]')) {
      image.loading = 'eager';
    }
    await Promise.all(
      [...document.images].map((image) =>
        image.complete
          ? null
          : new Promise((resolve) => {
              image.addEventListener('load', resolve, { once: true });
              image.addEventListener('error', resolve, { once: true });
            }),
      ),
    );
  });
}

for (const { name, path } of PAGES) {
  test(`${name} looks as approved`, async ({ page }) => {
    const response = await page.goto(path, { waitUntil: 'networkidle' });
    expect(response?.status(), `${path} answers 200`).toBe(200);
    await loadAllImages(page);
    await expect(page).toHaveScreenshot(`${name}.png`, { fullPage: true });
  });
}
