<?php
/**
 * Comment cleanup: commenters' data kept no longer than needed (Phase 1 step 5.12,
 * decision 3A; GDPR Article 5(1)(e), storage limitation).
 *
 * A daily WP-Cron event, run by the chart's wordpress-cron CronJob
 * (`wp cron event run --due-now`, step 5.2), which:
 *
 * - deletes pending, spam and trashed comments whose date is more than 30 days ago
 *   (WordPress's own wp_scheduled_delete() empties only the trash, so spam and pending
 *   comments would otherwise stay for ever);
 * - clears the IP address and user agent of approved comments more than 30 days old,
 *   keeping the comment, its author's name, email address and URL while it is published.
 *
 * Each run handles at most BATCH comments of each kind, so a large backlog is worked off
 * over several days within the CronJob's deadline. The date compared is
 * comment_date_gmt, the time the comment was posted.
 *
 * This program is licensed under the terms of the GNU General Public License v3.0.
 *
 * @package RussetLeaf
 */

namespace RussetLeaf\CommentCleanup;

defined( 'ABSPATH' ) || exit;

// The WP-Cron event's hook name.
const HOOK = 'russetleaf_comment_cleanup';
// Days a pending, spam or trashed comment, or an approved one's IP address and user
// agent, is kept (decision 3A).
const DAYS = 30;
// The most comments of each kind handled in one run.
const BATCH = 500;
// The statuses deleted, as get_comments() names them.
const HELD_STATUSES = array( 'hold', 'spam', 'trash' );

/**
 * The cutoff: comments posted before it are handled, in comment_date_gmt's format.
 *
 * @param int $now The current time, as a Unix timestamp.
 * @return string
 */
function cutoff( int $now ): string {
	return gmdate( 'Y-m-d H:i:s', $now - DAYS * 86400 );
}

/**
 * The get_comments() arguments that find the IDs of comments of one status posted
 * before the cutoff.
 *
 * @param string $status The status: hold, spam or trash.
 * @param string $cutoff The cutoff, from cutoff().
 * @return array<string, mixed>
 */
function held_query( string $status, string $cutoff ): array {
	return array(
		'status'     => $status,
		'type'       => 'all',
		'fields'     => 'ids',
		'number'     => BATCH,
		'orderby'    => 'comment_date_gmt',
		'order'      => 'ASC',
		'date_query' => array(
			array(
				'column'    => 'comment_date_gmt',
				'before'    => $cutoff,
				'inclusive' => false,
			),
		),
	);
}

/**
 * Deletes pending, spam and trashed comments posted before the cutoff.
 *
 * @param string   $cutoff  The cutoff, from cutoff().
 * @param callable $find    Returns the IDs for held_query()'s arguments (get_comments).
 * @param callable $delete  Deletes one comment for good by its ID (wp_delete_comment).
 * @return int The number deleted.
 */
function delete_held( string $cutoff, callable $find, callable $delete ): int {
	$deleted = 0;
	foreach ( HELD_STATUSES as $status ) {
		foreach ( (array) $find( held_query( $status, $cutoff ) ) as $id ) {
			if ( $delete( (int) $id, true ) ) {
				++$deleted;
			}
		}
	}
	return $deleted;
}

/**
 * Clears the IP address and user agent of the given approved comments.
 *
 * @param int[]    $ids    The comments' IDs.
 * @param callable $update Updates one comment from an array of fields (wp_update_comment).
 * @return int The number cleared.
 */
function clear_approved( array $ids, callable $update ): int {
	$cleared = 0;
	foreach ( $ids as $id ) {
		$result = $update(
			array(
				'comment_ID'        => (int) $id,
				'comment_author_IP' => '',
				'comment_agent'     => '',
			)
		);
		if ( false !== $result && ! is_object( $result ) ) {
			++$cleared;
		}
	}
	return $cleared;
}

/**
 * The IDs of approved comments posted before the cutoff that still hold an IP address
 * or a user agent. WP_Comment_Query cannot filter on these two columns, so the query is
 * written here, prepared.
 *
 * @param string $cutoff The cutoff, from cutoff().
 * @return int[]
 */
function approved_with_details( string $cutoff ): array {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a daily batch job; the result must not come from a cache.
	$ids = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT comment_ID FROM {$wpdb->comments} WHERE comment_approved = '1' AND comment_date_gmt < %s AND ( comment_author_IP <> '' OR comment_agent <> '' ) ORDER BY comment_date_gmt ASC LIMIT %d",
			$cutoff,
			BATCH
		)
	);
	return array_map( 'intval', (array) $ids );
}

/**
 * The WP-Cron event: one cleanup run.
 */
function run(): void {
	$cutoff  = cutoff( time() );
	$deleted = delete_held( $cutoff, 'get_comments', 'wp_delete_comment' );
	$cleared = clear_approved( approved_with_details( $cutoff ), 'wp_update_comment' );
	// One line in the CronJob's log, with counts only (no commenter's data).
	// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the Job's log.
	error_log( sprintf( 'russetleaf comment cleanup: %d comment(s) deleted, %d cleared of IP address and user agent', $deleted, $cleared ) );
}

/**
 * Schedules the daily event when it is not scheduled yet.
 */
function schedule(): void {
	if ( false === wp_next_scheduled( HOOK ) ) {
		wp_schedule_event( time(), 'daily', HOOK );
	}
}

/**
 * Adds the hooks.
 */
function register(): void {
	add_action( HOOK, __NAMESPACE__ . '\run' );
	add_action( 'wp_loaded', __NAMESPACE__ . '\schedule' );
}

register();
