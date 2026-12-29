// privacy.js
//
// What the privacy check looks for on a page (Phase 1 step 5.12, the spec's "The check"):
// requests to any host but the environment's own, cookies beyond Cloudflare's strictly
// necessary ones, and anything written to local or session storage or IndexedDB. Shared
// by privacy.spec.js's real pages and its deliberate failures.
//
// The environment's hosts: the site's (from BASE_URL) and the media's (MEDIA_URL; the
// Compose site's Moto by default), plus any in ALLOWED_HOSTS (comma-separated host:port
// values). On staging, step 5.6's gate sets MEDIA_URL to staging's media host and
// ALLOW_CF_AUTHORIZATION=true unless strict service-token authentication is confirmed.
//
// This program is licensed under the terms of the GNU General Public License v3.0.

import { BASE_URL } from './pages.js';

export const MEDIA_URL = process.env.MEDIA_URL || 'http://moto:5000';

// Cloudflare's strictly necessary cookies, which it may set on any response.
export const CLOUDFLARE_COOKIES = ['__cf_bm', 'cf_clearance'];

/**
 * The hosts (host:port) a page may request.
 *
 * @returns {Set<string>} The allowed hosts.
 */
export function allowedHosts() {
  const hosts = new Set([new URL(BASE_URL).host, new URL(MEDIA_URL).host]);
  for (const host of (process.env.ALLOWED_HOSTS || '').split(',')) {
    if (host.trim() !== '') {
      hosts.add(host.trim());
    }
  }
  return hosts;
}

/**
 * The cookie names a page may set.
 *
 * @returns {Set<string>} The allowed cookie names.
 */
export function allowedCookies() {
  const names = new Set(CLOUDFLARE_COOKIES);
  if (process.env.ALLOW_CF_AUTHORIZATION === 'true') {
    names.add('CF_Authorization');
  }
  return names;
}

/**
 * Records every request the page makes from now on, before any route answers it.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @returns {string[]} The requested URLs, filled as the page loads.
 */
export function recordRequests(page) {
  const urls = [];
  page.on('request', (request) => urls.push(request.url()));
  return urls;
}

/**
 * The findings on a loaded page: each request to another host, each cookie not allowed,
 * and each browser storage holding anything.
 *
 * @param {import('@playwright/test').Page} page The page, loaded.
 * @param {string[]} urls The URLs recordRequests() recorded.
 * @returns {Promise<string[]>} One line per finding; empty when the page passes.
 */
export async function findings(page, urls) {
  const hosts = allowedHosts();
  const cookieNames = allowedCookies();
  const found = [];

  for (const url of urls) {
    const parsed = new URL(url);
    if (['data:', 'blob:', 'about:'].includes(parsed.protocol)) {
      continue;
    }
    if (!hosts.has(parsed.host)) {
      found.push(`request to another host: ${parsed.host} (${parsed.origin}${parsed.pathname})`);
    }
  }

  for (const cookie of await page.context().cookies()) {
    if (!cookieNames.has(cookie.name)) {
      found.push(`cookie set: ${cookie.name} (${cookie.domain})`);
    }
  }

  const storage = await page.evaluate(async () => ({
    local: window.localStorage.length,
    session: window.sessionStorage.length,
    indexedDB: (await window.indexedDB.databases()).map((db) => db.name),
  }));
  if (storage.local > 0) {
    found.push(`local storage holds ${storage.local} item(s)`);
  }
  if (storage.session > 0) {
    found.push(`session storage holds ${storage.session} item(s)`);
  }
  for (const name of storage.indexedDB) {
    found.push(`IndexedDB database: ${name}`);
  }
  return found;
}
