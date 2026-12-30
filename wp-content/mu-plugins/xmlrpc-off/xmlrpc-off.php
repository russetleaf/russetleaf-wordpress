<?php
/**
 * XML-RPC off: WordPress's XML-RPC interface disabled inside WordPress, as well as
 * blocked at the edge (Phase 1 step 5.1). It removes the methods, refuses requests and
 * drops the X-Pingback header that advertises the endpoint.
 *
 * This program is licensed under the terms of the GNU General Public License v3.0.
 *
 * @package RussetLeaf
 */

namespace RussetLeaf\XmlrpcOff;

defined( 'ABSPATH' ) || exit;

/**
 * Removes the X-Pingback header.
 *
 * @param array<string, string> $headers The response headers.
 * @return array<string, string>
 */
function remove_pingback_header( array $headers ): array {
	unset( $headers['X-Pingback'] );
	return $headers;
}

/**
 * Adds the hooks.
 */
function register(): void {
	add_filter( 'xmlrpc_enabled', '__return_false' );
	add_filter( 'xmlrpc_methods', '__return_empty_array' );
	add_filter( 'wp_headers', __NAMESPACE__ . '\remove_pingback_header' );
	add_filter( 'pings_open', '__return_false' );
}

register();
