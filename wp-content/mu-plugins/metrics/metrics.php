<?php
/**
 * Metrics: the few metrics only WordPress knows, in Prometheus's text format (Phase 1
 * design, "The custom metrics plugin").
 *
 * Served only on the internal metrics listener, port 9118 (Apache's second listener,
 * /opt/russetleaf/www/metrics/metrics.php; the apache_exporter sidecar keeps its default
 * 9117), never under the public site's URLs. The values are cached for a minute in a
 * transient (in Valkey, through the object cache), so a scrape does not query the
 * database each time.
 *
 * Metrics:
 *   wordpress_cron_overdue_events     WP-Cron events past their due time
 *   wordpress_object_cache_hit_ratio  the cache's hits over hits and misses (Valkey's
 *                                     keyspace counters, read with INFO)
 *   wordpress_info                    1, labeled version, php_version, image_version
 *   wordpress_posts_published, wordpress_comments_pending, wordpress_users  counts
 *   wordpress_php_memory_limit_bytes  the answering worker's PHP memory_limit, in bytes
 *   wordpress_php_memory_limit_changeable  1 when WordPress could raise it, else 0
 *                                     (step 5.2 fixes it with php_admin_value, so 0)
 * The last two are read from the worker that answers, never from the cache, so they show
 * what Apache's workers run with.
 *
 * This program is licensed under the terms of the GNU General Public License v3.0.
 *
 * @package RussetLeaf
 */

namespace RussetLeaf\Metrics;

defined( 'ABSPATH' ) || exit;

const CACHE_KEY     = 'russetleaf_metrics';
const CACHE_SECONDS = 60;

/**
 * Escapes a label value (backslash, double quote and line feed, as the text format
 * requires).
 *
 * @param string $value The value.
 * @return string
 */
function escape_label( string $value ): string {
	return str_replace( array( '\\', '"', "\n" ), array( '\\\\', '\\"', '\\n' ), $value );
}

/**
 * Formats a number as the text format does (NaN for a missing ratio).
 *
 * @param int|float|null $value The value.
 * @return string
 */
function format_value( $value ): string {
	if ( null === $value || ( is_float( $value ) && is_nan( $value ) ) ) {
		return 'NaN';
	}
	if ( is_int( $value ) ) {
		return (string) $value;
	}
	return rtrim( rtrim( sprintf( '%.6F', $value ), '0' ), '.' );
}

/**
 * The metrics in Prometheus's text format (version 0.0.4).
 *
 * @param array{cron_overdue: int, cache_hit_ratio: float|null, posts_published: int, comments_pending: int, users: int, version: string, php_version: string, image_version: string} $values The values.
 * @return string
 */
function render( array $values ): string {
	$gauges = array(
		'wordpress_cron_overdue_events'    => array( 'WP-Cron events past their due time.', $values['cron_overdue'] ),
		'wordpress_object_cache_hit_ratio' => array( 'Object cache hits over hits and misses.', $values['cache_hit_ratio'] ),
		'wordpress_posts_published'        => array( 'Published posts.', $values['posts_published'] ),
		'wordpress_comments_pending'       => array( 'Comments awaiting moderation.', $values['comments_pending'] ),
		'wordpress_users'                  => array( 'Users.', $values['users'] ),
	);

	$lines = array();
	foreach ( $gauges as $name => list( $help, $value ) ) {
		$lines[] = '# HELP ' . $name . ' ' . $help;
		$lines[] = '# TYPE ' . $name . ' gauge';
		$lines[] = $name . ' ' . format_value( $value );
	}
	$lines[] = '# HELP wordpress_info What is running: WordPress, PHP and the image.';
	$lines[] = '# TYPE wordpress_info gauge';
	$lines[] = sprintf(
		'wordpress_info{version="%s",php_version="%s",image_version="%s"} 1',
		escape_label( $values['version'] ),
		escape_label( $values['php_version'] ),
		escape_label( $values['image_version'] )
	);
	return implode( "\n", $lines ) . "\n";
}

/**
 * The PHP memory metrics of the worker that answers, in Prometheus's text format.
 *
 * @param int  $limit_bytes The worker's memory_limit, in bytes (-1 for no limit).
 * @param bool $changeable  Whether WordPress could change it (wp_is_ini_value_changeable()).
 * @return string
 */
function render_php_memory( int $limit_bytes, bool $changeable ): string {
	$lines = array(
		'# HELP wordpress_php_memory_limit_bytes The answering worker\'s PHP memory_limit, in bytes.',
		'# TYPE wordpress_php_memory_limit_bytes gauge',
		'wordpress_php_memory_limit_bytes ' . $limit_bytes,
		'# HELP wordpress_php_memory_limit_changeable 1 when WordPress could raise memory_limit, else 0.',
		'# TYPE wordpress_php_memory_limit_changeable gauge',
		'wordpress_php_memory_limit_changeable ' . ( $changeable ? '1' : '0' ),
	);
	return implode( "\n", $lines ) . "\n";
}

/**
 * Counts the WP-Cron events due before a time.
 *
 * @param array<int|string, mixed> $cron The cron array (_get_cron_array()).
 * @param int                      $now  The time, as a Unix timestamp.
 * @return int
 */
function count_overdue( array $cron, int $now ): int {
	$count = 0;
	foreach ( $cron as $timestamp => $hooks ) {
		if ( ! is_numeric( $timestamp ) || (int) $timestamp >= $now || ! is_array( $hooks ) ) {
			continue;
		}
		foreach ( $hooks as $events ) {
			$count += is_array( $events ) ? count( $events ) : 0;
		}
	}
	return $count;
}

/**
 * The hit ratio from Valkey's INFO stats, or null when they cannot be read.
 *
 * @param array<string, mixed> $stats The INFO section (keyspace_hits, keyspace_misses).
 * @return float|null
 */
function hit_ratio( array $stats ): ?float {
	if ( ! isset( $stats['keyspace_hits'], $stats['keyspace_misses'] ) ) {
		return null;
	}
	$hits  = (float) $stats['keyspace_hits'];
	$total = $hits + (float) $stats['keyspace_misses'];
	return $total > 0 ? $hits / $total : null;
}

/**
 * Valkey's INFO stats through Redis Object Cache's client (the wordpress user may run
 * INFO, spec decision 6), or an empty array.
 *
 * @return array<string, mixed>
 */
function cache_stats(): array {
	global $wp_object_cache;
	if ( ! is_object( $wp_object_cache ) || ! method_exists( $wp_object_cache, 'redis_instance' ) ) {
		return array();
	}
	try {
		$info = $wp_object_cache->redis_instance()->info( 'stats' );
	} catch ( \Throwable $e ) {
		return array();
	}
	if ( ! is_array( $info ) ) {
		return array();
	}
	// Predis groups the reply by section; phpredis does not.
	return isset( $info['Stats'] ) && is_array( $info['Stats'] ) ? $info['Stats'] : $info;
}

/**
 * Collects the values (uncached).
 *
 * @return array{cron_overdue: int, cache_hit_ratio: float|null, posts_published: int, comments_pending: int, users: int, version: string, php_version: string, image_version: string}
 */
function collect(): array {
	$cron     = _get_cron_array();
	$posts    = wp_count_posts( 'post' );
	$comments = wp_count_comments();
	$users    = count_users();
	$image    = getenv( 'RUSSETLEAF_IMAGE_VERSION' );

	return array(
		'cron_overdue'     => count_overdue( $cron, time() ),
		'cache_hit_ratio'  => hit_ratio( cache_stats() ),
		'posts_published'  => isset( $posts->publish ) ? (int) $posts->publish : 0,
		'comments_pending' => (int) $comments->moderated,
		'users'            => (int) $users['total_users'],
		'version'          => (string) get_bloginfo( 'version' ),
		'php_version'      => PHP_VERSION,
		'image_version'    => false === $image ? 'unknown' : $image,
	);
}

/**
 * The metrics: the cached ones, then the answering worker's PHP memory metrics.
 *
 * @return string
 */
function output(): string {
	return cached_output() . render_php_memory(
		wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) ),
		wp_is_ini_value_changeable( 'memory_limit' )
	);
}

/**
 * The cached metrics, from the cache when it is less than a minute old.
 *
 * @return string
 */
function cached_output(): string {
	$cached = get_transient( CACHE_KEY );
	if ( is_array( $cached ) && isset( $cached['cron_overdue'], $cached['version'], $cached['image_version'] ) ) {
		/**
		 * The values collect() stored.
		 *
		 * @var array{cron_overdue: int, cache_hit_ratio: float|null, posts_published: int, comments_pending: int, users: int, version: string, php_version: string, image_version: string} $cached
		 */
		return render( $cached );
	}
	$values = collect();
	set_transient( CACHE_KEY, $values, CACHE_SECONDS );
	return render( $values );
}
