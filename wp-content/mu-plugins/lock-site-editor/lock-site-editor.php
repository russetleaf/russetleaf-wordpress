<?php
/**
 * Lock the Site Editor: the site's design comes only from the theme in the image, never
 * from the database (Phase 1 step 5.10, ADR 1025).
 *
 * Unless WordPress's environment type is "local" (the design setup, compose.design.yaml),
 * the capability edit_theme_options is denied to every user, administrators included:
 * any capability check that WordPress maps to it, whether edit_theme_options itself or a
 * meta capability such as edit_post on a template, maps to do_not_allow instead.
 * WordPress maps the templates, template parts, global styles, navigation menus and the
 * Font Library's font families and faces (wp_template, wp_template_part,
 * wp_global_styles, wp_navigation, wp_font_family, wp_font_face) to that capability, and
 * the REST templates controller checks it directly for creating and updating, so denying
 * the capability itself refuses those changes in the Site Editor and through the REST
 * API alike. The Font Library's screen is turned off too. An unset environment type is
 * "production", so production and staging are both locked.
 *
 * The cost: the Customizer, widgets and classic menus, which also need
 * edit_theme_options, are unavailable outside local design; the block theme uses none
 * of them.
 *
 * This program is licensed under the terms of the GNU General Public License v3.0.
 *
 * @package RussetLeaf
 */

namespace RussetLeaf\LockSiteEditor;

defined( 'ABSPATH' ) || exit;

const CAPABILITY = 'edit_theme_options';

/**
 * Whether the design is locked in this environment.
 *
 * @param string $environment wp_get_environment_type().
 * @return bool
 */
function locked( string $environment ): bool {
	return 'local' !== $environment;
}

/**
 * The primitive capabilities a check maps to: do_not_allow when locked and the check is
 * for edit_theme_options or maps to it.
 *
 * @param string[] $caps        The primitive capabilities WordPress mapped it to.
 * @param string   $cap         The capability checked.
 * @param string   $environment wp_get_environment_type().
 * @return string[]
 */
function map_caps( array $caps, string $cap, string $environment ): array {
	if ( locked( $environment ) && ( CAPABILITY === $cap || in_array( CAPABILITY, $caps, true ) ) ) {
		return array( 'do_not_allow' );
	}
	return $caps;
}

/**
 * The map_meta_cap filter.
 *
 * @param string[] $caps The primitive capabilities WordPress mapped it to.
 * @param string   $cap  The capability checked.
 * @return string[]
 */
function filter_map_meta_cap( array $caps, string $cap ): array {
	return map_caps( $caps, $cap, wp_get_environment_type() );
}

/**
 * The editor's settings with the Font Library turned off when locked.
 *
 * @param array<string, mixed> $settings    The block editor's settings.
 * @param string               $environment wp_get_environment_type().
 * @return array<string, mixed>
 */
function editor_settings( array $settings, string $environment ): array {
	if ( locked( $environment ) ) {
		$settings['fontLibraryEnabled'] = false;
	}
	return $settings;
}

/**
 * The block_editor_settings_all filter.
 *
 * @param array<string, mixed> $settings The block editor's settings.
 * @return array<string, mixed>
 */
function filter_editor_settings( array $settings ): array {
	return editor_settings( $settings, wp_get_environment_type() );
}

/**
 * Adds the hooks.
 */
function register(): void {
	add_filter( 'map_meta_cap', __NAMESPACE__ . '\filter_map_meta_cap', 10, 2 );
	add_filter( 'block_editor_settings_all', __NAMESPACE__ . '\filter_editor_settings' );
}

register();
