<?php
/**
 * The image's health check (Docker's HEALTHCHECK and the Compose test): requests
 * /healthz from Apache on port 8080 with PHP itself, since the image has no curl.
 * Exits 0 when Apache answers 200 with "ok".
 *
 * This program is licensed under the terms of the GNU General Public License v3.0.
 *
 * @package RussetLeaf
 */

$russetleaf_context = stream_context_create(
	array(
		'http' => array(
			'timeout'       => 3,
			'ignore_errors' => true,
		),
	)
);
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.PHP.NoSilencedErrors.Discouraged -- WordPress is not loaded here; a refused connection is a failed check.
$russetleaf_body = @file_get_contents( 'http://127.0.0.1:8080/healthz', false, $russetleaf_context );
$russetleaf_ok   = false !== $russetleaf_body && 'ok' === trim( $russetleaf_body )
	&& isset( $http_response_header[0] ) && 1 === preg_match( '#^HTTP/\S+ 200#', $http_response_header[0] );
exit( $russetleaf_ok ? 0 : 1 );
