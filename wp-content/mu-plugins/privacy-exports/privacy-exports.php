<?php
/**
 * Privacy exports: keeps personal-data export files out of the media bucket's uploads/
 * prefix, the only prefix the media distribution may read (Phase 1 step 5.2, finding 12c,
 * decision 8, answered A by the operator on 2026-12-29).
 *
 * WordPress writes each export zip to wp_privacy_exports_dir(), by default
 * "<upload basedir>/wp-personal-data-exports/", which with S3-Uploads is
 * s3://<bucket>/uploads/wp-personal-data-exports/, readable through
 * https://media.<site>/uploads/... and cached by CloudFront.
 *
 * Whenever S3-Uploads is on, this plugin moves the exports to
 * s3://<bucket>/wp-personal-data-exports/, at the bucket's root, through WordPress's own
 * filters (wp_privacy_exports_dir and wp_privacy_exports_url), so the distribution
 * answers 403 for them. WordPress's Download links and emailed links then answer 403 too,
 * and the runbook downloads exports with WP-CLI. There is no setting: decision 8A leaves
 * no other location. Nothing changes when S3-Uploads is off (local Compose).
 *
 * This program is licensed under the terms of the GNU General Public License v3.0.
 *
 * @package RussetLeaf
 */

namespace RussetLeaf\PrivacyExports;

defined( 'ABSPATH' ) || exit;

const FOLDER = 'wp-personal-data-exports/';

/**
 * The export folder at the bucket's root, or WordPress's own when S3-Uploads is off.
 *
 * @param string $dir    WordPress's folder.
 * @param string $bucket S3-Uploads' bucket, or an empty string when it is off.
 * @return string
 */
function exports_dir( string $dir, string $bucket ): string {
	if ( '' === $bucket ) {
		return $dir;
	}
	return 's3://' . $bucket . '/' . FOLDER;
}

/**
 * The export URL at the bucket's root, or WordPress's own when S3-Uploads is off.
 *
 * @param string $url        WordPress's URL.
 * @param string $bucket_url S3-Uploads' media URL, or an empty string when it is off.
 * @return string
 */
function exports_url( string $url, string $bucket_url ): string {
	if ( '' === $bucket_url ) {
		return $url;
	}
	return rtrim( $bucket_url, '/' ) . '/' . FOLDER;
}

/**
 * S3-Uploads' bucket, or an empty string when it is off.
 *
 * @return string
 */
function bucket(): string {
	return defined( 'S3_UPLOADS_BUCKET' ) ? (string) constant( 'S3_UPLOADS_BUCKET' ) : '';
}

/**
 * The wp_privacy_exports_dir filter.
 *
 * @param string $dir WordPress's folder.
 * @return string
 */
function filter_dir( string $dir ): string {
	return exports_dir( $dir, bucket() );
}

/**
 * The wp_privacy_exports_url filter.
 *
 * @param string $url WordPress's URL.
 * @return string
 */
function filter_url( string $url ): string {
	$bucket_url = defined( 'S3_UPLOADS_BUCKET_URL' ) ? (string) constant( 'S3_UPLOADS_BUCKET_URL' ) : '';
	// Only with the bucket in use: without S3-Uploads the folder stays WordPress's own.
	if ( '' === bucket() ) {
		$bucket_url = '';
	}
	return exports_url( $url, $bucket_url );
}

/**
 * Adds the hooks.
 */
function register(): void {
	add_filter( 'wp_privacy_exports_dir', __NAMESPACE__ . '\filter_dir' );
	add_filter( 'wp_privacy_exports_url', __NAMESPACE__ . '\filter_url' );
}

register();
