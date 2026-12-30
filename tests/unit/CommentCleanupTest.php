<?php
/**
 * Tests for the comment-cleanup must-use plugin (step 5.12, decision 3A).
 *
 * This program is licensed under the terms of the GNU General Public License v3.0.
 *
 * @package RussetLeaf
 */

use PHPUnit\Framework\TestCase;
use RussetLeaf\CommentCleanup;

/**
 * Pending, spam and trashed comments deleted, approved ones' IP addresses and user
 * agents cleared, after 30 days.
 */
final class CommentCleanupTest extends TestCase {

	public function test_hooks_are_added(): void {
		$hooks = $GLOBALS['russetleaf_test_hooks'];
		$this->assertSame( 'RussetLeaf\CommentCleanup\run', $hooks['russetleaf_comment_cleanup'][0][0] );
		$this->assertContains( 'RussetLeaf\CommentCleanup\schedule', array_column( $hooks['wp_loaded'], 0 ) );
	}

	public function test_the_cutoff_is_30_days_before_now_in_utc(): void {
		// 2026-12-29 12:00:00 UTC.
		$this->assertSame( '2026-11-29 12:00:00', CommentCleanup\cutoff( 1798545600 ) );
	}

	public function test_the_query_finds_ids_of_one_status_posted_before_the_cutoff(): void {
		$args = CommentCleanup\held_query( 'spam', '2026-11-29 12:00:00' );
		$this->assertSame( 'spam', $args['status'] );
		$this->assertSame( 'ids', $args['fields'] );
		$this->assertSame( 'all', $args['type'] );
		$this->assertSame( CommentCleanup\BATCH, $args['number'] );
		$this->assertSame(
			array(
				array(
					'column'    => 'comment_date_gmt',
					'before'    => '2026-11-29 12:00:00',
					'inclusive' => false,
				),
			),
			$args['date_query']
		);
	}

	public function test_pending_spam_and_trashed_comments_are_deleted_for_good(): void {
		// Back-dated comments, by status, as get_comments() would return their IDs.
		$old     = array(
			'hold'  => array( 11, 12 ),
			'spam'  => array( 21 ),
			'trash' => array( 31 ),
		);
		$asked   = array();
		$deleted = array();
		$find    = function ( array $args ) use ( $old, &$asked ) {
			$asked[] = $args['status'];
			return $old[ $args['status'] ] ?? array();
		};
		$delete  = function ( int $id, bool $force ) use ( &$deleted ) {
			$deleted[] = array( $id, $force );
			return true;
		};

		$this->assertSame( 4, CommentCleanup\delete_held( '2026-11-29 12:00:00', $find, $delete ) );
		$this->assertSame( array( 'hold', 'spam', 'trash' ), $asked );
		$this->assertSame( array( array( 11, true ), array( 12, true ), array( 21, true ), array( 31, true ) ), $deleted );
	}

	public function test_approved_comments_are_never_asked_for_deletion(): void {
		$find = function ( array $args ) {
			$this->assertNotSame( 'approve', $args['status'] );
			$this->assertNotSame( 'all', $args['status'] );
			return array();
		};
		$this->assertSame( 0, CommentCleanup\delete_held( '2026-11-29 12:00:00', $find, fn() => true ) );
	}

	public function test_a_failed_deletion_is_not_counted(): void {
		$find = fn( array $args ) => 'spam' === $args['status'] ? array( 1, 2 ) : array();
		$this->assertSame( 1, CommentCleanup\delete_held( 'x', $find, fn( int $id ) => 1 === $id ) );
	}

	public function test_approved_comments_lose_only_their_ip_address_and_user_agent(): void {
		$updates = array();
		$update  = function ( array $fields ) use ( &$updates ) {
			$updates[] = $fields;
			return 1;
		};

		$this->assertSame( 2, CommentCleanup\clear_approved( array( 7, 8 ), $update ) );
		$this->assertSame(
			array(
				array(
					'comment_ID'        => 7,
					'comment_author_IP' => '',
					'comment_agent'     => '',
				),
				array(
					'comment_ID'        => 8,
					'comment_author_IP' => '',
					'comment_agent'     => '',
				),
			),
			$updates
		);
	}

	public function test_a_failed_update_is_not_counted(): void {
		$results = array(
			7 => false,
			8 => new WP_Error( 'db', 'failed' ),
			9 => 1,
		);
		$update  = fn( array $fields ) => $results[ $fields['comment_ID'] ];
		$this->assertSame( 1, CommentCleanup\clear_approved( array( 7, 8, 9 ), $update ) );
	}
}
