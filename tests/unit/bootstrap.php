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

$GLOBALS['russetleaf_test_hooks']   = array();
$GLOBALS['russetleaf_test_removed'] = array();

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

$GLOBALS['russetleaf_test_json_errors'] = array();

/**
 * Records the error WordPress's wp_send_json_error() would send, then ends the call, as
 * WordPress's ends the request.
 *
 * @param mixed $data The error.
 * @throws RuntimeException Always.
 */
function wp_send_json_error( $data = null ) {
	$GLOBALS['russetleaf_test_json_errors'][] = $data;
	throw new RuntimeException( 'wp_send_json_error' );
}

/**
 * Records a removed action, in $GLOBALS['russetleaf_test_removed'].
 *
 * @param string   $hook     The hook.
 * @param callable $callback The callback.
 * @param int      $priority The priority.
 * @return true
 */
function remove_action( $hook, $callback, $priority = 10 ) {
	$GLOBALS['russetleaf_test_removed'][ $hook ][] = array( $callback, $priority );
	return true;
}

/**
 * WordPress's esc_attr(), reduced to the HTML escaping it does.
 *
 * @param string $text The text.
 * @return string
 */
function esc_attr( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}

/**
 * WordPress's esc_url(), reduced to refusing anything but http and https and escaping
 * the HTML characters.
 *
 * @param string $url The URL.
 * @return string
 */
function esc_url( $url ) {
	if ( 1 !== preg_match( '#^https?://#', (string) $url ) ) {
		return '';
	}
	return htmlspecialchars( (string) $url, ENT_QUOTES, 'UTF-8' );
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

$GLOBALS['russetleaf_test_user'] = array(
	'logged_in'    => false,
	'capabilities' => array(),
);

/**
 * Whether a user is signed in, as the test sets it in $GLOBALS['russetleaf_test_user'].
 *
 * @return bool
 */
function is_user_logged_in() {
	return (bool) $GLOBALS['russetleaf_test_user']['logged_in'];
}

/**
 * Whether the user has a capability, as the test sets it in
 * $GLOBALS['russetleaf_test_user'].
 *
 * @param string $capability The capability.
 * @return bool
 */
function current_user_can( $capability ) {
	return in_array( $capability, $GLOBALS['russetleaf_test_user']['capabilities'], true );
}

/**
 * WordPress's rest_authorization_required_code(): 403 for a signed-in user, else 401.
 *
 * @return int
 */
function rest_authorization_required_code() {
	return is_user_logged_in() ? 403 : 401;
}

/**
 * Whether the request is for an administration screen (never, in the tests).
 *
 * @return bool
 */
function is_admin() {
	return false;
}

/**
 * The parts of WordPress's WP_Error the plugins use.
 */
class WP_Error {
	/**
	 * The error's code, message and data.
	 *
	 * @param string $code    The code.
	 * @param string $message The message.
	 * @param mixed  $data    The data, such as array( 'status' => 401 ).
	 */
	public function __construct( public string $code = '', public string $message = '', public mixed $data = null ) {
	}
}

/**
 * The parts of WordPress's WP_REST_Request the plugins use.
 */
class WP_REST_Request {
	/**
	 * A request for a route.
	 *
	 * @param string $route The route, such as /wp/v2/users/me.
	 */
	public function __construct( private string $route ) {
	}

	/**
	 * The request's route.
	 *
	 * @return string
	 */
	public function get_route() {
		return $this->route;
	}
}

require_once dirname( __DIR__, 2 ) . '/wp-content/mu-plugins/comment-cleanup/comment-cleanup.php';
require_once dirname( __DIR__, 2 ) . '/wp-content/mu-plugins/comment-privacy/comment-privacy.php';
require_once dirname( __DIR__, 2 ) . '/wp-content/mu-plugins/erasure-log/erasure-log.php';
require_once dirname( __DIR__, 2 ) . '/wp-content/mu-plugins/harden-users/harden-users.php';
require_once dirname( __DIR__, 2 ) . '/wp-content/mu-plugins/lock-site-editor/lock-site-editor.php';
require_once dirname( __DIR__, 2 ) . '/wp-content/mu-plugins/metrics/metrics.php';
require_once dirname( __DIR__, 2 ) . '/wp-content/mu-plugins/privacy-exports/privacy-exports.php';
require_once dirname( __DIR__, 2 ) . '/wp-content/mu-plugins/privacy-settings/privacy-settings.php';
require_once dirname( __DIR__, 2 ) . '/wp-content/mu-plugins/s3-endpoint/s3-endpoint.php';
require_once dirname( __DIR__, 2 ) . '/wp-content/mu-plugins/security-headers/security-headers.php';
require_once dirname( __DIR__, 2 ) . '/wp-content/mu-plugins/site-meta/site-meta.php';
require_once dirname( __DIR__, 2 ) . '/wp-content/mu-plugins/smtp-ses/smtp-ses.php';
require_once dirname( __DIR__, 2 ) . '/wp-content/mu-plugins/trace-ids/trace-ids.php';
require_once dirname( __DIR__, 2 ) . '/wp-content/mu-plugins/xmlrpc-off/xmlrpc-off.php';
require_once dirname( __DIR__, 2 ) . '/wp-content/themes/russetleaf/functions.php';
