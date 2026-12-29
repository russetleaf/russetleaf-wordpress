<?php
/**
 * The russetleaf theme's functions (Phase 1 step 5.10). Everything else is in
 * theme.json, the templates and the patterns.
 *
 * - Navigation: the header's links are fixed in the template part, so WordPress never
 *   creates a fallback wp_navigation post in the database.
 * - The comment form: the privacy notice's link, once step 5.12 publishes the page, is
 *   added under the form; nothing is added until then.
 *
 * WordPress's emoji script, which loads images from s.w.org, is removed by the
 * privacy-settings must-use plugin (step 5.12), so it stays removed whatever theme is
 * active.
 *
 * This program is licensed under the terms of the GNU General Public License v3.0.
 *
 * @package RussetLeaf
 */

namespace RussetLeaf\Theme;

defined( 'ABSPATH' ) || exit;

/**
 * Adds the privacy notice's link under the comment form, when a privacy page is set.
 *
 * @param array<string, mixed> $defaults The comment form's defaults.
 * @param string               $link     The privacy link's HTML, or an empty string.
 * @return array<string, mixed>
 */
function comment_form_privacy( array $defaults, string $link ): array {
	if ( '' === $link ) {
		return $defaults;
	}
	$after                           = isset( $defaults['comment_notes_after'] ) ? (string) $defaults['comment_notes_after'] : '';
	$defaults['comment_notes_after'] = $after . '<p class="rl-comment-privacy">' . $link . '</p>';
	return $defaults;
}

/**
 * The comment_form_defaults filter.
 *
 * @param array<string, mixed> $defaults The comment form's defaults.
 * @return array<string, mixed>
 */
function filter_comment_form_defaults( array $defaults ): array {
	return comment_form_privacy( $defaults, get_the_privacy_policy_link() );
}

/**
 * Adds the hooks.
 */
function register(): void {
	add_filter( 'wp_navigation_should_create_fallback', '__return_false' );
	add_filter( 'comment_form_defaults', __NAMESPACE__ . '\filter_comment_form_defaults' );
}

register();
