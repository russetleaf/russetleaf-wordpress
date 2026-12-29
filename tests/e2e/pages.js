// pages.js
//
// The pages the front-end quality gates check (Phase 1 step 5.11, the plan's "home, a
// post, an archive"), shared by the visual and accessibility tests and Lighthouse CI.
// The paths use WordPress's query variables, which work with the Compose site's plain
// permalinks and with pretty permalinks alike; the slugs are the seed content's
// (seed/seed.php).
//
// This program is licensed under the terms of the GNU General Public License v3.0.

export const PAGES = [
  { name: 'home', path: '/' },
  { name: 'post', path: '/?name=rl-e2e-newest-post' },
  { name: 'archive', path: '/?category_name=rl-e2e-notes' },
];

// The site under test: the Compose site by its service name by default (with
// compose.e2e.yaml's addresses), staging in step 5.6's gate.
export const BASE_URL = process.env.BASE_URL || 'http://wordpress:8080';
