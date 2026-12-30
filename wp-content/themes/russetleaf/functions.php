<?php
/**
 * The russetleaf theme's functions (Phase 1 step 5.10). Everything else is in
 * theme.json, the templates and the patterns.
 *
 * - Navigation: the header's links are fixed in the template part, so WordPress never
 *   creates a fallback wp_navigation post in the database.
 *
 * The privacy notice's link under the comment form is added by the comment-privacy
 * must-use plugin, and WordPress's emoji script, which loads images from s.w.org, is
 * removed by the privacy-settings must-use plugin (both step 5.12), so both hold
 * whatever theme is active.
 *
 * This program is licensed under the terms of the GNU General Public License v3.0.
 *
 * @package RussetLeaf
 */

namespace RussetLeaf\Theme;

defined( 'ABSPATH' ) || exit;

/**
 * Adds the hooks.
 */
function register(): void {
	add_filter( 'wp_navigation_should_create_fallback', '__return_false' );
}

register();
