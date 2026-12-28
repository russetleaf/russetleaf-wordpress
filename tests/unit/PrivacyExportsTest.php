<?php
/**
 * Tests for the privacy-exports must-use plugin (step 5.2, decision 8 option A).
 *
 * This program is licensed under the terms of the GNU General Public License v3.0.
 *
 * @package RussetLeaf
 */

use PHPUnit\Framework\TestCase;
use RussetLeaf\PrivacyExports;

/**
 * Where personal-data exports are written.
 */
final class PrivacyExportsTest extends TestCase {

	private const DEFAULT_DIR = 's3://rl-ci-media-test/uploads/wp-personal-data-exports/';
	private const DEFAULT_URL = 'https://media.example.com/uploads/wp-personal-data-exports/';

	public function test_hooks_are_added(): void {
		$hooks = $GLOBALS['russetleaf_test_hooks'];
		$this->assertSame( 'RussetLeaf\PrivacyExports\filter_dir', $hooks['wp_privacy_exports_dir'][0][0] );
		$this->assertSame( 'RussetLeaf\PrivacyExports\filter_url', $hooks['wp_privacy_exports_url'][0][0] );
	}

	public function test_location_defaults_to_the_bucket_root(): void {
		$this->assertSame( 'bucket-root', PrivacyExports\location( false ) );
		$this->assertSame( 'bucket-root', PrivacyExports\location( '' ) );
		$this->assertSame( 'bucket-root', PrivacyExports\location( 'bucket-root' ) );
		$this->assertSame( 'bucket-root', PrivacyExports\location( 'Uploads' ) );
		$this->assertSame( 'uploads', PrivacyExports\location( 'uploads' ) );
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
