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
 * Where personal-data exports are written, and that none are written without a setting.
 */
final class PrivacyExportsTest extends TestCase {

	private const DEFAULT_DIR = 's3://rl-ci-media-test/uploads/wp-personal-data-exports/';
	private const DEFAULT_URL = 'https://media.example.com/uploads/wp-personal-data-exports/';

	public function test_hooks_are_added(): void {
		$hooks = $GLOBALS['russetleaf_test_hooks'];
		$this->assertSame( 'RussetLeaf\PrivacyExports\filter_dir', $hooks['wp_privacy_exports_dir'][0][0] );
		$this->assertSame( 'RussetLeaf\PrivacyExports\filter_url', $hooks['wp_privacy_exports_url'][0][0] );
	}

	public function test_the_refusal_runs_before_wordpress_generator(): void {
		$hook = $GLOBALS['russetleaf_test_hooks']['wp_privacy_personal_data_export_file'][0];
		$this->assertSame( 'RussetLeaf\PrivacyExports\refuse_unset_location', $hook[0] );
		$this->assertLessThan( 10, $hook[1] );
	}

	public function test_location_has_no_default(): void {
		$this->assertSame( '', PrivacyExports\location( false ) );
		$this->assertSame( '', PrivacyExports\location( '' ) );
		$this->assertSame( '', PrivacyExports\location( 'Uploads' ) );
		$this->assertSame( '', PrivacyExports\location( 'root' ) );
		$this->assertSame( 'bucket-root', PrivacyExports\location( 'bucket-root' ) );
		$this->assertSame( 'uploads', PrivacyExports\location( 'uploads' ) );
	}

	public function test_an_unset_location_refuses_exports_while_the_bucket_is_in_use(): void {
		$this->assertTrue( PrivacyExports\refused( '', 'rl-ci-media-test' ) );
		$this->assertFalse( PrivacyExports\refused( 'bucket-root', 'rl-ci-media-test' ) );
		$this->assertFalse( PrivacyExports\refused( 'uploads', 'rl-ci-media-test' ) );
		$this->assertFalse( PrivacyExports\refused( '', '' ) );
	}

	public function test_an_unset_location_leaves_the_folder_and_url_unmoved(): void {
		$this->assertSame( self::DEFAULT_DIR, PrivacyExports\exports_dir( self::DEFAULT_DIR, '', 'rl-ci-media-test' ) );
		$this->assertSame( self::DEFAULT_URL, PrivacyExports\exports_url( self::DEFAULT_URL, '', 'https://media.example.com' ) );
	}

	public function test_the_refusal_does_nothing_without_the_bucket(): void {
		// The tests define no S3_UPLOADS_BUCKET, so S3-Uploads counts as off.
		putenv( 'RUSSETLEAF_PRIVACY_EXPORTS' );
		PrivacyExports\refuse_unset_location( 1 );
		$this->assertSame( array(), $GLOBALS['russetleaf_test_json_errors'] );
	}

	public function test_the_folder_moves_out_of_uploads_at_the_bucket_root(): void {
		$dir = PrivacyExports\exports_dir( self::DEFAULT_DIR, 'bucket-root', 'rl-ci-media-test' );
		$this->assertSame( 's3://rl-ci-media-test/wp-personal-data-exports/', $dir );
		$this->assertStringNotContainsString( '/uploads/', $dir );
	}

	public function test_the_url_moves_out_of_uploads_too(): void {
		$this->assertSame(
			'https://media.example.com/wp-personal-data-exports/',
			PrivacyExports\exports_url( self::DEFAULT_URL, 'bucket-root', 'https://media.example.com' )
		);
		$this->assertSame(
			'https://media.example.com/wp-personal-data-exports/',
			PrivacyExports\exports_url( self::DEFAULT_URL, 'bucket-root', 'https://media.example.com/' )
		);
	}

	public function test_uploads_keeps_wordpress_defaults(): void {
		$this->assertSame( self::DEFAULT_DIR, PrivacyExports\exports_dir( self::DEFAULT_DIR, 'uploads', 'rl-ci-media-test' ) );
		$this->assertSame( self::DEFAULT_URL, PrivacyExports\exports_url( self::DEFAULT_URL, 'uploads', 'https://media.example.com' ) );
	}

	public function test_nothing_changes_without_the_bucket(): void {
		$local = '/usr/src/wordpress/wp-content/uploads/wp-personal-data-exports/';
		$this->assertSame( $local, PrivacyExports\exports_dir( $local, 'bucket-root', '' ) );
		$this->assertSame( 'http://localhost/x/', PrivacyExports\exports_url( 'http://localhost/x/', 'bucket-root', '' ) );
	}
}
