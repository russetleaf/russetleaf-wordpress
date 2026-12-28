<?php
/**
 * Tests for the lock-site-editor must-use plugin (step 5.10).
 *
 * This program is licensed under the terms of the GNU General Public License v3.0.
 *
 * @package RussetLeaf
 */

use PHPUnit\Framework\TestCase;
use RussetLeaf\LockSiteEditor;

/**
 * The Site Editor is locked everywhere but in local design.
 */
final class LockSiteEditorTest extends TestCase {

	public function test_hooks_are_added(): void {
		$hooks = $GLOBALS['russetleaf_test_hooks'];
		$this->assertSame( array( 'RussetLeaf\LockSiteEditor\filter_map_meta_cap', 10, 2 ), $hooks['map_meta_cap'][0] );
		$this->assertSame( 'RussetLeaf\LockSiteEditor\filter_editor_settings', $hooks['block_editor_settings_all'][0][0] );
	}

	public function test_only_local_is_unlocked(): void {
		$this->assertFalse( LockSiteEditor\locked( 'local' ) );
		$this->assertTrue( LockSiteEditor\locked( 'production' ) );
		$this->assertTrue( LockSiteEditor\locked( 'staging' ) );
		$this->assertTrue( LockSiteEditor\locked( 'development' ) );
		$this->assertTrue( LockSiteEditor\locked( '' ) );
	}

	public function test_edit_theme_options_itself_is_denied_when_locked(): void {
		$this->assertSame(
			array( 'do_not_allow' ),
			LockSiteEditor\map_caps( array( 'edit_theme_options' ), 'edit_theme_options', 'production' )
		);
		$this->assertSame(
			array( 'do_not_allow' ),
			LockSiteEditor\map_caps( array( 'edit_theme_options' ), 'edit_theme_options', 'staging' )
		);
	}

	public function test_meta_capabilities_mapped_to_it_are_denied_too(): void {
		// A template, template part, global styles, navigation or font post: edit_post maps
		// to the post type's capability, edit_theme_options.
		$this->assertSame(
			array( 'do_not_allow' ),
			LockSiteEditor\map_caps( array( 'edit_theme_options' ), 'edit_post', 'production' )
		);
		// The Customizer's capability maps to it as well.
		$this->assertSame(
			array( 'do_not_allow' ),
			LockSiteEditor\map_caps( array( 'edit_theme_options' ), 'customize', 'production' )
		);
	}

	public function test_other_capabilities_are_unchanged(): void {
		$this->assertSame(
			array( 'edit_published_posts' ),
			LockSiteEditor\map_caps( array( 'edit_published_posts' ), 'edit_post', 'production' )
		);
		$this->assertSame(
			array( 'manage_options' ),
			LockSiteEditor\map_caps( array( 'manage_options' ), 'manage_options', 'production' )
		);
	}

	public function test_local_design_keeps_the_capability(): void {
		$this->assertSame(
			array( 'edit_theme_options' ),
			LockSiteEditor\map_caps( array( 'edit_theme_options' ), 'edit_theme_options', 'local' )
		);
	}

	public function test_the_font_library_is_off_when_locked(): void {
		$this->assertSame(
			array(
				'other'              => 1,
				'fontLibraryEnabled' => false,
			),
			LockSiteEditor\editor_settings( array( 'other' => 1 ), 'production' )
		);
		$this->assertSame(
			array( 'fontLibraryEnabled' => true ),
			LockSiteEditor\editor_settings( array( 'fontLibraryEnabled' => true ), 'local' )
		);
	}
}
