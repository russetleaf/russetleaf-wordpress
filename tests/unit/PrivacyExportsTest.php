<?php
/**
 * Tests for the privacy-exports must-use plugin (step 5.2, decision 8A).
 *
 * This program is licensed under the terms of the GNU General Public License v3.0.
 *
 * @package RussetLeaf
 */

use PHPUnit\Framework\TestCase;
use RussetLeaf\PrivacyExports;

/**
 * Personal-data exports are written to the media bucket's root, outside uploads/.
 */
final class PrivacyExportsTest extends TestCase {

	private const DEFAULT_DIR = 's3://rl-ci-media-test/uploads/wp-personal-data-exports/';
	private const DEFAULT_URL = 'https://media.example.com/uploads/wp-personal-data-exports/';

	public function test_hooks_are_added(): void {
		$hooks = $GLOBALS['russetleaf_test_hooks'];
		$this->assertSame( 'RussetLeaf\PrivacyExports\filter_dir', $hooks['wp_privacy_exports_dir'][0][0] );
		$this->assertSame( 'RussetLeaf\PrivacyExports\filter_url', $hooks['wp_privacy_exports_url'][0][0] );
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

	public function test_the_filters_keep_wordpress_folder_while_s3_uploads_is_off(): void {
		// The tests define no S3_UPLOADS_BUCKET, so S3-Uploads counts as off.
		$local = '/usr/src/wordpress/wp-content/uploads/wp-personal-data-exports/';
		$this->assertSame( $local, PrivacyExports\filter_dir( $local ) );
		$this->assertSame( 'http://localhost/x/', PrivacyExports\filter_url( 'http://localhost/x/' ) );
	}
}
