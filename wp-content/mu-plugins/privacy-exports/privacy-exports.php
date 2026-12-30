<?php
/**
 * Privacy exports: keeps personal-data export files out of the media bucket's uploads/
 * prefix, the only prefix the media distribution may read (Phase 1 step 5.2, finding 12c,
 * decision 8, answered A on 2026-12-29).
 *
 * WordPress writes each export zip to wp_privacy_exports_dir(), by default
 * "<upload basedir>/wp-personal-data-exports/", which with S3-Uploads is
 * s3://<bucket>/uploads/wp-personal-data-exports/, readable through
 * https://media.<site>/uploads/... and cached by CloudFront.
 *
 * Setting: RUSSETLEAF_PRIVACY_EXPORTS, with no default (decision 8 was answered A, bucket-root,
 * which each site's values set):
 *   bucket-root  (option A) the exports move to s3://<bucket>/wp-personal-data-exports/,
 *                at the bucket's root, through WordPress's own filters
 *                (wp_privacy_exports_dir and wp_privacy_exports_url), so the distribution
 *                answers 403 for them; WordPress's Download links and emailed links then
 *                answer 403 too, and the runbook downloads exports with WP-CLI;
 *   uploads      (option B) WordPress's own folder, which relies on a Deny in the bucket
 *                policy instead.
 * Unset, or any other value, while S3-Uploads is on: no export is written at all. The
 * plugin answers the export request with an error before WordPress's own generator
 * (wp_privacy_generate_personal_data_export_file, hooked at priority 10 of the action
 * wp_privacy_personal_data_export_file in wp-admin/includes/admin-filters.php) runs, as
 * the generator itself answers when it cannot create the folder, so a missing setting
 * never puts personal data in the public prefix. Nothing changes when S3-Uploads is off.
 *
 * This program is licensed under the terms of the GNU General Public License v3.0.
 *
 * @package RussetLeaf
 */

namespace RussetLeaf\PrivacyExports;

defined( 'ABSPATH' ) || exit;

const FOLDER = 'wp-personal-data-exports/';

const UNSET_MESSAGE = 'Personal-data exports are off: RUSSETLEAF_PRIVACY_EXPORTS is not set to bucket-root or uploads (step 5.2, decision 8).';

/**
 * The location setting: bucket-root or uploads, or an empty string when the variable is
 * unset or holds anything else. There is no default.
 *
 * @param string|false $value The variable's value, or false when unset.
 * @return string
 */
function location( $value ): string {
	return in_array( $value, array( 'bucket-root', 'uploads' ), true ) ? (string) $value : '';
}

/**
 * The export folder at the bucket's root, or WordPress's own.
 *
 * @param string $dir      WordPress's folder.
 * @param string $location The location setting.
 * @param string $bucket   S3-Uploads' bucket, or an empty string when it is off.
 * @return string
 */
function exports_dir( string $dir, string $location, string $bucket ): string {
	if ( 'bucket-root' !== $location || '' === $bucket ) {
		return $dir;
	}
	return 's3://' . $bucket . '/' . FOLDER;
}

/**
 * The export URL at the bucket's root, or WordPress's own.
 *
 * @param string $url        WordPress's URL.
 * @param string $location   The location setting.
 * @param string $bucket_url S3-Uploads' media URL, or an empty string when it is off.
 * @return string
 */
function exports_url( string $url, string $location, string $bucket_url ): string {
	if ( 'bucket-root' !== $location || '' === $bucket_url ) {
		return $url;
	}
	return rtrim( $bucket_url, '/' ) . '/' . FOLDER;
}

/**
 * Whether an export must be refused: S3-Uploads is on and the location is not set.
 *
 * @param string $location The location setting.
 * @param string $bucket   S3-Uploads' bucket, or an empty string when it is off.
 * @return bool
 */
function refused( string $location, string $bucket ): bool {
	return '' === $location && '' !== $bucket;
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
	return exports_dir( $dir, location( getenv( 'RUSSETLEAF_PRIVACY_EXPORTS' ) ), bucket() );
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
	return exports_url( $url, location( getenv( 'RUSSETLEAF_PRIVACY_EXPORTS' ) ), '' === bucket() ? '' : $bucket_url );
}

/**
 * The wp_privacy_personal_data_export_file action, at priority 9, before WordPress's
 * generator: ends the request with an error when the location is not set.
 *
 * @param int $request_id The export request.
 */
function refuse_unset_location( $request_id ): void {
	unset( $request_id );
	if ( ! refused( location( getenv( 'RUSSETLEAF_PRIVACY_EXPORTS' ) ), bucket() ) ) {
		return;
	}
	// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the reason belongs in the container's log, where the operator looks.
	error_log( 'russetleaf-privacy-exports: ' . UNSET_MESSAGE );
	wp_send_json_error( UNSET_MESSAGE );
}

/**
 * Adds the hooks.
 */
function register(): void {
	add_filter( 'wp_privacy_exports_dir', __NAMESPACE__ . '\filter_dir' );
	add_filter( 'wp_privacy_exports_url', __NAMESPACE__ . '\filter_url' );
	add_action( 'wp_privacy_personal_data_export_file', __NAMESPACE__ . '\refuse_unset_location', 9 );
}

register();
