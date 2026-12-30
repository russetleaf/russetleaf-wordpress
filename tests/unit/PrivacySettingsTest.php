<?php
/**
 * Tests for the privacy-settings must-use plugin (step 5.12, decision 9 option A, pending the
 * operator in russetleaf-docs #525).
 *
 * This program is licensed under the terms of the GNU General Public License v3.0.
 *
 * @package RussetLeaf
 */

use PHPUnit\Framework\TestCase;
use RussetLeaf\PrivacySettings;

/**
 * The Discussion settings fixed in the image.
 */
final class PrivacySettingsTest extends TestCase {

	public function test_each_setting_has_its_pre_option_filter(): void {
		$hooks = $GLOBALS['russetleaf_test_hooks'];
		foreach ( array_keys( PrivacySettings\settings() ) as $option ) {
			$this->assertSame( array( 'RussetLeaf\PrivacySettings\fixed_value', 10, 2 ), $hooks[ 'pre_option_' . $option ][0] );
		}
	}

	public function test_the_emoji_script_and_styles_are_removed(): void {
		$removed = $GLOBALS['russetleaf_test_removed'];
		$this->assertContains( array( 'print_emoji_detection_script', 7 ), $removed['wp_head'] );
		$this->assertContains( array( 'print_emoji_detection_script', 10 ), $removed['admin_print_scripts'] );
		$this->assertContains( array( 'wp_enqueue_emoji_styles', 10 ), $removed['wp_enqueue_scripts'] );
		$this->assertContains( array( 'wp_enqueue_emoji_styles', 10 ), $removed['admin_enqueue_scripts'] );
		$this->assertContains( array( 'print_emoji_styles', 10 ), $removed['wp_print_styles'] );
		$this->assertContains( array( 'print_emoji_styles', 10 ), $removed['admin_print_styles'] );
	}

	public function test_the_values_keep_data_at_home(): void {
		$this->assertSame(
			array(
				'comment_moderation'           => '1',
				'comments_notify'              => '0',
				'moderation_notify'            => '0',
				'require_name_email'           => '1',
				'show_avatars'                 => '0',
				'show_comments_cookies_opt_in' => '1',
			),
			PrivacySettings\settings()
		);
	}

	public function test_a_fixed_option_ignores_the_database(): void {
		// pre_option_* short-circuits get_option() for anything but false, so '0' must be
		// returned as a string, not as false.
		$this->assertSame( '0', PrivacySettings\fixed_value( false, 'show_avatars' ) );
		$this->assertSame( '1', PrivacySettings\fixed_value( false, 'comment_moderation' ) );
	}

	public function test_another_option_is_left_alone(): void {
		$this->assertFalse( PrivacySettings\fixed_value( false, 'blogname' ) );
		$this->assertSame( 'x', PrivacySettings\fixed_value( 'x', 'blogname' ) );
	}
}
