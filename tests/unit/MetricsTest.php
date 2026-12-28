<?php
/**
 * Tests for the metrics must-use plugin: the text format, label escaping, and the values
 * it computes.
 *
 * This program is licensed under the terms of the GNU General Public License v3.0.
 *
 * @package RussetLeaf
 */

use PHPUnit\Framework\TestCase;
use RussetLeaf\Metrics;

/**
 * The metrics plugin.
 */
final class MetricsTest extends TestCase {

	/**
	 * A complete set of values.
	 *
	 * @return array{cron_overdue: int, cache_hit_ratio: float|null, posts_published: int, comments_pending: int, users: int, version: string, php_version: string, image_version: string}
	 */
	private function values(): array {
		return array(
			'cron_overdue'     => 3,
			'cache_hit_ratio'  => 0.875,
			'posts_published'  => 12,
			'comments_pending' => 1,
			'users'            => 2,
			'version'          => '7.2',
			'php_version'      => '8.5.14',
			'image_version'    => 'v1.4.0',
		);
	}

	public function test_render_writes_each_metric_with_help_and_type(): void {
		$output = Metrics\render( $this->values() );

		foreach ( array( 'wordpress_cron_overdue_events', 'wordpress_object_cache_hit_ratio', 'wordpress_posts_published', 'wordpress_comments_pending', 'wordpress_users', 'wordpress_info' ) as $name ) {
			$this->assertStringContainsString( "# HELP {$name} ", $output );
			$this->assertStringContainsString( "# TYPE {$name} gauge\n", $output );
		}
		$this->assertStringContainsString( "wordpress_cron_overdue_events 3\n", $output );
		$this->assertStringContainsString( "wordpress_object_cache_hit_ratio 0.875\n", $output );
		$this->assertStringContainsString( "wordpress_info{version=\"7.2\",php_version=\"8.5.14\",image_version=\"v1.4.0\"} 1\n", $output );
		$this->assertStringEndsWith( "\n", $output );
	}

	public function test_every_sample_line_matches_the_text_format(): void {
		$output = Metrics\render( $this->values() );
		foreach ( explode( "\n", trim( $output ) ) as $line ) {
			if ( str_starts_with( $line, '#' ) ) {
				$this->assertMatchesRegularExpression( '/^# (HELP|TYPE) [a-z_:][a-z0-9_:]* .+$/', $line );
				continue;
			}
			$this->assertMatchesRegularExpression( '/^[a-z_:][a-z0-9_:]*(\{([a-z_]+="([^"\\\\\n]|\\\\.)*",?)*\})? (NaN|-?[0-9]+(\.[0-9]+)?)$/', $line );
		}
	}

	public function test_a_missing_hit_ratio_is_nan(): void {
		$values                    = $this->values();
		$values['cache_hit_ratio'] = null;
		$this->assertStringContainsString( "wordpress_object_cache_hit_ratio NaN\n", Metrics\render( $values ) );
	}

	public function test_label_values_are_escaped(): void {
		$this->assertSame( 'a\\\\b\\"c\\nd', Metrics\escape_label( "a\\b\"c\nd" ) );
	}

	public function test_format_value_trims_trailing_zeros(): void {
		$this->assertSame( '1', Metrics\format_value( 1.0 ) );
		$this->assertSame( '0.5', Metrics\format_value( 0.5 ) );
		$this->assertSame( '7', Metrics\format_value( 7 ) );
	}

	public function test_count_overdue_counts_only_past_events(): void {
		$now  = 1_000_000;
		$cron = array(
			$now - 120 => array(
				'hook_a' => array(
					'key1' => array(),
					'key2' => array(),
				),
			),
			$now - 1   => array( 'hook_b' => array( 'key' => array() ) ),
			$now       => array( 'hook_c' => array( 'key' => array() ) ),
			$now + 60  => array( 'hook_d' => array( 'key' => array() ) ),
			'version'  => 2,
		);
		$this->assertSame( 3, Metrics\count_overdue( $cron, $now ) );
	}

	public function test_render_php_memory_writes_the_limit_and_whether_it_can_change(): void {
		$output = Metrics\render_php_memory( 134217728, false );

		$this->assertStringContainsString( "# TYPE wordpress_php_memory_limit_bytes gauge\n", $output );
		$this->assertStringContainsString( "\nwordpress_php_memory_limit_bytes 134217728\n", $output );
		$this->assertStringContainsString( "\nwordpress_php_memory_limit_changeable 0\n", $output );
		$this->assertStringContainsString( "\nwordpress_php_memory_limit_changeable 1\n", Metrics\render_php_memory( -1, true ) );
	}

	public function test_hit_ratio_from_valkey_stats(): void {
		$this->assertSame(
			0.75,
			Metrics\hit_ratio(
				array(
					'keyspace_hits'   => '30',
					'keyspace_misses' => '10',
				)
			)
		);
		$this->assertNull(
			Metrics\hit_ratio(
				array(
					'keyspace_hits'   => '0',
					'keyspace_misses' => '0',
				)
			)
		);
		$this->assertNull( Metrics\hit_ratio( array() ) );
	}
}
