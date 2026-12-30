<?php
/**
 * Tests for the comment-privacy must-use plugin (step 5.12).
 *
 * This program is licensed under the terms of the GNU General Public License v3.0.
 *
 * @package RussetLeaf
 */

use PHPUnit\Framework\TestCase;
use RussetLeaf\CommentPrivacy;

/**
 * The privacy notice's link under the comment form.
 */
final class CommentPrivacyTest extends TestCase {

	public function test_the_hook_is_added(): void {
		$hooks = $GLOBALS['russetleaf_test_hooks'];
		$this->assertSame( array( 'RussetLeaf\CommentPrivacy\filter_comment_form_defaults', 10, 1 ), $hooks['comment_form_defaults'][0] );
		$this->assertCount( 1, $hooks['comment_form_defaults'] );
	}

	public function test_the_comment_form_is_unchanged_without_a_privacy_page(): void {
		$defaults = array( 'comment_notes_after' => '<p>after</p>' );
		$this->assertSame( $defaults, CommentPrivacy\comment_form_privacy( $defaults, '' ) );
	}

	public function test_the_privacy_link_goes_under_the_comment_form(): void {
		$link   = '<a class="privacy-policy-link" href="https://russetleaf.dev/privacy/">Privacy notice</a>';
		$result = CommentPrivacy\comment_form_privacy( array( 'comment_notes_after' => '<p>after</p>' ), $link );
		$this->assertSame( '<p>after</p><p class="rl-comment-privacy">' . $link . '</p>', $result['comment_notes_after'] );
		$result = CommentPrivacy\comment_form_privacy( array(), $link );
		$this->assertSame( '<p class="rl-comment-privacy">' . $link . '</p>', $result['comment_notes_after'] );
	}
}
