<?php
/**
 * Tests for the privacy-exports must-use plugin (step 5.2, decision 8, answered A).
 *
 * This program is licensed under the terms of the GNU General Public License v3.0.
 *
 * @package RussetLeaf
 */

use PHPUnit\Framework\TestCase;
use RussetLeaf\PrivacyExports;

/**
 * Personal-data exports are written at the media bucket's root, outside uploads/.
 */
final class PrivacyExportsTest extends TestCase {

	private const DEFAULT_DIR = 's3://rl-ci-media-test/uploads/wp-personal-data-exports/';
	private const DEFAULT_URL = 'https://media.example.com/uploads/wp-personal-data-exports/';

	public function test_hooks_are_added(): void {
		$hooks = $GLOBALS['russetleaf_test_hooks'];
		$this->assertSame( 'RussetLeaf\PrivacyExports\filter_dir', $hooks['wp_privacy_exports_dir'][0][0] );
		$this->assertSame( 'RussetLeaf\PrivacyExports\filter_url', $hooks['wp_privacy_exports_url'][0][0] );
	}

	public function test_no_refusal_hook_and_no_setting(): void {
		// Decision 8A leaves no option to choose, so there is no setting and nothing to refuse.
		$this->assertArrayNotHasKey( 'wp_privacy_personal_data_export_file', $GLOBALS['russetleaf_test_hooks'] );
		$this->assertFalse( function_exists( 'RussetLeaf\PrivacyExports\location' ) );
	}

	public function test_the_folder_moves_out_of_uploads_at_the_bucket_root(): void {
		$dir = PrivacyExports\exports_dir( self::DEFAULT_DIR, 'rl-ci-media-test' );
		$this->assertSame( 's3://rl-ci-media-test/wp-personal-data-exports/', $dir );
		$this->assertStringNotContainsString( '/uploads/', $dir );
	}

	public function test_the_url_moves_out_of_uploads_too(): void {
		$this->assertSame(
			'https://media.example.com/wp-personal-data-exports/',
			PrivacyExports\exports_url( self::DEFAULT_URL, 'https://media.example.com' )
		);
		$this->assertSame(
			'https://media.example.com/wp-personal-data-exports/',
			PrivacyExports\exports_url( self::DEFAULT_URL, 'https://media.example.com/' )
		);
	}

	public function test_nothing_changes_without_the_bucket(): void {
		$local = '/usr/src/wordpress/wp-content/uploads/wp-personal-data-exports/';
		$this->assertSame( $local, PrivacyExports\exports_dir( $local, '' ) );
		$this->assertSame( 'http://localhost/x/', PrivacyExports\exports_url( 'http://localhost/x/', '' ) );
	}

	public function test_the_filters_leave_wordpress_defaults_without_the_bucket(): void {
		// The tests define no S3_UPLOADS_BUCKET, so S3-Uploads counts as off.
		$this->assertSame( self::DEFAULT_DIR, PrivacyExports\filter_dir( self::DEFAULT_DIR ) );
		$this->assertSame( self::DEFAULT_URL, PrivacyExports\filter_url( self::DEFAULT_URL ) );
	}

	public function test_the_bucket_url_is_the_configured_one_when_set(): void {
		$this->assertSame( 'https://media.example.com', PrivacyExports\bucket_url( 'rl-ci-media-test', 'https://media.example.com' ) );
		$this->assertSame( '', PrivacyExports\bucket_url( '', 'https://media.example.com' ) );
	}

	public function test_without_a_bucket_url_the_export_url_follows_the_moved_folder(): void {
		// S3-Uploads on, S3_UPLOADS_BUCKET_URL not set: S3-Uploads' default URL for the bucket.
		$bucket_url = PrivacyExports\bucket_url( 'rl-ci-media-test', '' );
		$this->assertSame( 'https://rl-ci-media-test.s3.amazonaws.com', $bucket_url );
		$this->assertSame(
			'https://rl-ci-media-test.s3.amazonaws.com/wp-personal-data-exports/',
			PrivacyExports\exports_url( 'https://rl-ci-media-test.s3.amazonaws.com/uploads/wp-personal-data-exports/', $bucket_url )
		);
		$this->assertSame( 'https://rl-ci-media-test.s3.amazonaws.com/site', PrivacyExports\bucket_url( 'rl-ci-media-test/site', '' ) );
		$this->assertSame( 's3://rl-ci-media-test/site/wp-personal-data-exports/', PrivacyExports\exports_dir( self::DEFAULT_DIR, 'rl-ci-media-test/site' ) );
	}
}
