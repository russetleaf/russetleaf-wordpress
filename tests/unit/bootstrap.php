<?php
/**
 * The unit tests' bootstrap: Composer's autoloader, stubs for the WordPress functions
 * the must-use plugins call when they load or in the functions under test, and the
 * plugins themselves. The stubs record the hooks each plugin adds.
 *
 * This program is licensed under the terms of the GNU General Public License v3.0.
 *
 * @package RussetLeaf
 */

require_once dirname( __DIR__, 2 ) . '/vendor/autoload.php';

define( 'ABSPATH', '/usr/src/wordpress/' );

$GLOBALS['russetleaf_test_hooks'] = array();

/**
 * Records a filter.
 *
 * @param string   $hook     The hook.
 * @param callable $callback The callback.
 * @param int      $priority The priority.
 * @param int      $args     The number of arguments.
 * @return true
 */
function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {
	$GLOBALS['russetleaf_test_hooks'][ $hook ][] = array( $callback, $priority, $args );
	return true;
}

/**
 * Records an action.
 *
 * @param string   $hook     The hook.
 * @param callable $callback The callback.
 * @param int      $priority The priority.
 * @param int      $args     The number of arguments.
 * @return true
 */
function add_action( $hook, $callback, $priority = 10, $args = 1 ) {
	return add_filter( $hook, $callback, $priority, $args );
}

/**
 * WordPress's wp_parse_url(), which wraps parse_url().
 *
 * @param string $url       The URL.
 * @param int    $component The component, or -1 for all.
 * @return mixed
 */
function wp_parse_url( $url, $component = -1 ) {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- this is the stub of the alternative.
	return parse_url( $url, $component );
}

/**
 * Returns the text untranslated.
 *
 * @param string $text   The text.
 * @param string $domain The text domain.
 * @return string
 */
function __( $text, $domain = 'default' ) {
	unset( $domain );
	return $text;
}

require_once dirname( __DIR__, 2 ) . '/wp-content/mu-plugins/harden-users/harden-users.php';
require_once dirname( __DIR__, 2 ) . '/wp-content/mu-plugins/metrics/metrics.php';
require_once dirname( __DIR__, 2 ) . '/wp-content/mu-plugins/s3-endpoint/s3-endpoint.php';
require_once dirname( __DIR__, 2 ) . '/wp-content/mu-plugins/security-headers/security-headers.php';
require_once dirname( __DIR__, 2 ) . '/wp-content/mu-plugins/smtp-ses/smtp-ses.php';
require_once dirname( __DIR__, 2 ) . '/wp-content/mu-plugins/trace-ids/trace-ids.php';
require_once dirname( __DIR__, 2 ) . '/wp-content/mu-plugins/xmlrpc-off/xmlrpc-off.php';
