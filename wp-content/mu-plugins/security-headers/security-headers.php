<?php
/**
 * Security headers: the HTTP headers the edge does not set (Phase 1 step 5.1).
 *
 * HSTS is set at Cloudflare; this plugin adds the Content-Security-Policy in report-only
 * mode (enforced once its reports are clean), X-Content-Type-Options, X-Frame-Options,
 * Referrer-Policy and Permissions-Policy, on every page WordPress serves: the site, the
 * admin screens, the sign-in page and the REST API.
 *
 * The policy allows images from the site and from its media hostname (S3_UPLOADS_BUCKET_URL,
 * https://media.russetleaf.dev on premises), and workers from blob: URLs for WordPress
 * 7.1's in-browser image processing.
 *
 * This program is licensed under the terms of the GNU General Public License v3.0.
 *
 * @package RussetLeaf
 */

namespace RussetLeaf\SecurityHeaders;

defined( 'ABSPATH' ) || exit;

/**
 * The origin (scheme, host and port) of a URL, or an empty string.
 *
 * @param string $url The URL.
 * @return string
 */
function origin( string $url ): string {
	$parts = wp_parse_url( $url );
	if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
		return '';
	}
	$scheme = strtolower( $parts['scheme'] );
	if ( 'https' !== $scheme && 'http' !== $scheme ) {
		return '';
	}
	$port = isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '';
	return $scheme . '://' . strtolower( $parts['host'] ) . $port;
}

/**
 * The Content-Security-Policy.
 *
 * @param string $media_origin The media hostname's origin, or an empty string.
 * @return string
 */
function content_security_policy( string $media_origin ): string {
	$media      = '' === $media_origin ? '' : ' ' . $media_origin;
	$directives = array(
		"default-src 'self'",
		"base-uri 'self'",
		"connect-src 'self'",
		"font-src 'self' data:",
		"form-action 'self'",
		"frame-ancestors 'self'",
		"img-src 'self' data: blob:" . $media,
		"media-src 'self'" . $media,
		"object-src 'none'",
		"script-src 'self'",
		"style-src 'self' 'unsafe-inline'",
		"worker-src 'self' blob:",
	);
	return implode( '; ', $directives );
}

/**
 * The headers, by name.
 *
 * @param string $media_url The media URL (S3_UPLOADS_BUCKET_URL), or an empty string.
 * @return array<string, string>
 */
function headers( string $media_url ): array {
	return array(
		'Content-Security-Policy-Report-Only' => content_security_policy( origin( $media_url ) ),
		'Permissions-Policy'                  => 'camera=(), geolocation=(), microphone=(), payment=(), usb=()',
		'Referrer-Policy'                     => 'strict-origin-when-cross-origin',
		'X-Content-Type-Options'              => 'nosniff',
		'X-Frame-Options'                     => 'SAMEORIGIN',
	);
}

/**
 * Sends the headers, once per request.
 */
function send(): void {
	static $sent = false;
	if ( $sent || headers_sent() ) {
		return;
	}
	$sent = true;
	foreach ( headers( defined( 'S3_UPLOADS_BUCKET_URL' ) ? (string) S3_UPLOADS_BUCKET_URL : '' ) as $name => $value ) {
		header( $name . ': ' . $value );
	}
}

/**
 * Adds the hooks. init runs on every request that loads WordPress (the site, the
 * admin screens, wp-login.php, the REST API); the command line sends no headers.
 */
function register(): void {
	if ( 'cli' === PHP_SAPI ) {
		return;
	}
	add_action( 'init', __NAMESPACE__ . '\send', 0 );
}

register();
