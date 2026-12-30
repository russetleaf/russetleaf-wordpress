<?php
/**
 * Comment privacy: the privacy notice's link under the comment form (Phase 1 step 5.12).
 *
 * The 5.12 spec's Approach links the notice "from the comment form
 * (`comment_form_defaults`, in a must-use plugin)", so the link stays whatever theme is
 * active. It is added only when a privacy page is set (get_the_privacy_policy_link()
 * returns an empty string otherwise), so nothing is added until the page is published.
 *
 * This program is licensed under the terms of the GNU General Public License v3.0.
 *
 * @package RussetLeaf
 */

namespace RussetLeaf\CommentPrivacy;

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
	add_filter( 'comment_form_defaults', __NAMESPACE__ . '\filter_comment_form_defaults' );
}

register();
