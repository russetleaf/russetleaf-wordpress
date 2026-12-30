<?php
/**
 * Privacy settings: the Discussion settings that keep commenters' and visitors' data at
 * home, fixed in the image rather than in the database (Phase 1 step 5.12).
 *
 * PENDING: fixing these settings in code with pre_option_* filters is option A of the
 * 5.12 spec's decision 9, which waits on the operator (russetleaf-docs #525); this plugin
 * changes if the operator answers otherwise.
 *
 * Each setting is answered by its pre_option_<name> filter, so the value the code reads
 * is always the one below, whatever the database holds, in every environment (production,
 * staging and the Compose site), and Settings > Discussion cannot change it:
 *
 * - show_avatars 0: no avatar is drawn, so no page asks secure.gravatar.com for a hash of
 *   a commenter's email address.
 * - comment_moderation 1: every comment is held for moderation (decision 3A), returning
 *   commenters included.
 * - comments_notify 0 and moderation_notify 0: WordPress sends no email about comments,
 *   so no commenter's name, email or IP address reaches a mailbox (decision 3A).
 * - show_comments_cookies_opt_in 1: WordPress's three comment_author_* cookies are set
 *   only for a commenter who ticks the form's box (core's default since 4.9.8, kept).
 * - require_name_email 1: a commenter gives a name and an email address (core's default,
 *   kept; the privacy notice says they are required to comment).
 *
 * It also removes WordPress's emoji detection script and its styles: in a browser that
 * cannot draw an emoji, the script loads emoji images from s.w.org, the other request to
 * another host (the spec's Approach: "the emoji script removed (a must-use plugin)"). Here
 * rather than in the theme, so it holds whatever theme is active.
 *
 * The privacy page itself is published by the chart's install Job.
 *
 * This program is licensed under the terms of the GNU General Public License v3.0.
 *
 * @package RussetLeaf
 */

namespace RussetLeaf\PrivacySettings;

defined( 'ABSPATH' ) || exit;

/**
 * The fixed settings, as WordPress stores them (strings).
 *
 * @return array<string, string>
 */
function settings(): array {
	return array(
		'comment_moderation'           => '1',
		'comments_notify'              => '0',
		'moderation_notify'            => '0',
		'require_name_email'           => '1',
		'show_avatars'                 => '0',
		'show_comments_cookies_opt_in' => '1',
	);
}

/**
 * The pre_option_<name> filter: the fixed value of the option named by the current
 * filter.
 *
 * @param mixed  $pre    The value another filter returned, or false.
 * @param string $option The option's name.
 * @return mixed
 */
function fixed_value( $pre, string $option ) {
	$settings = settings();
	return $settings[ $option ] ?? $pre;
}

/**
 * Adds the hooks.
 */
function register(): void {
	foreach ( array_keys( settings() ) as $option ) {
		add_filter( 'pre_option_' . $option, __NAMESPACE__ . '\fixed_value', 10, 2 );
	}
	remove_action( 'wp_head', 'print_emoji_detection_script', 7 );
	remove_action( 'admin_print_scripts', 'print_emoji_detection_script' );
	remove_action( 'wp_enqueue_scripts', 'wp_enqueue_emoji_styles' );
	remove_action( 'admin_enqueue_scripts', 'wp_enqueue_emoji_styles' );
	// Kept by core for backwards compatibility and unhooked by wp_enqueue_emoji_styles(),
	// which is removed above, so it is removed too.
	remove_action( 'wp_print_styles', 'print_emoji_styles' );
	remove_action( 'admin_print_styles', 'print_emoji_styles' );
}

register();
