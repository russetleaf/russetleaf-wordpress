<?php
/**
 * S3 endpoint: points S3-Uploads at an S3-compatible endpoint other than AWS's, for the
 * test stand-ins (Moto in the Compose test and in kind) through S3-Uploads'
 * s3_uploads_s3_client_params filter, with path-style addressing. Unset in production,
 * where the AWS SDK's own endpoint for the region is used.
 *
 * Setting: S3_UPLOADS_ENDPOINT (for example http://moto:5000).
 *
 * This program is licensed under the terms of the GNU General Public License v3.0.
 *
 * @package RussetLeaf
 */

namespace RussetLeaf\S3Endpoint;

defined( 'ABSPATH' ) || exit;

/**
 * Adds the endpoint to the S3 client's parameters.
 *
 * @param array<string, mixed> $params   The client's parameters.
 * @param string               $endpoint The endpoint, or an empty string for AWS's own.
 * @return array<string, mixed>
 */
function client_params( array $params, string $endpoint ): array {
	if ( '' === $endpoint ) {
		return $params;
	}
	$params['endpoint']                = $endpoint;
	$params['use_path_style_endpoint'] = true;
	return $params;
}

/**
 * The s3_uploads_s3_client_params filter.
 *
 * @param array<string, mixed> $params The client's parameters.
 * @return array<string, mixed>
 */
function filter_client_params( array $params ): array {
	$endpoint = getenv( 'S3_UPLOADS_ENDPOINT' );
	return client_params( $params, false === $endpoint ? '' : $endpoint );
}

/**
 * Adds the hooks.
 */
function register(): void {
	add_filter( 's3_uploads_s3_client_params', __NAMESPACE__ . '\filter_client_params' );
}

register();
