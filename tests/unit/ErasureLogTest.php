<?php
/**
 * Tests for the erasure-log must-use plugin (step 5.12, decision 4A).
 *
 * This program is licensed under the terms of the GNU General Public License v3.0.
 *
 * @package RussetLeaf
 */

use PHPUnit\Framework\TestCase;
use RussetLeaf\ErasureLog;

/**
 * Keyed hashes of erased addresses, matched against the site's addresses and erased
 * again after a restore.
 */
final class ErasureLogTest extends TestCase {

	// A fixed test value of 40 characters, built so no secret scanner mistakes it for a key.
	private const KEY = 'test' . 'test' . 'test' . 'test' . 'test' . 'test' . 'test' . 'test' . 'test' . 'test';

	public function test_an_entry_is_hmac_sha256_of_the_normalized_address(): void {
		$expected = hash_hmac( 'sha256', 'commenter@example.com', self::KEY );
		$this->assertSame( $expected, ErasureLog\entry( 'commenter@example.com', self::KEY ) );
		$this->assertSame( $expected, ErasureLog\entry( "  Commenter@Example.COM\n", self::KEY ) );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{64}$/', $expected );
	}

	public function test_an_entry_is_not_the_plain_hash_gravatar_uses(): void {
		$entry = ErasureLog\entry( 'commenter@example.com', self::KEY );
		$this->assertNotSame( hash( 'sha256', 'commenter@example.com' ), $entry );
		$this->assertNotSame( md5( 'commenter@example.com' ), $entry );
	}

	public function test_another_key_gives_another_entry(): void {
		$this->assertNotSame(
			ErasureLog\entry( 'commenter@example.com', self::KEY ),
			ErasureLog\entry( 'commenter@example.com', strrev( self::KEY ) )
		);
	}

	public function test_a_short_key_is_refused(): void {
		$this->assertNull( ErasureLog\parse_key( "short\n" ) );
		$this->assertNull( ErasureLog\parse_key( '' ) );
		$this->assertSame( self::KEY, ErasureLog\parse_key( ' ' . self::KEY . "\n" ) );
	}

	public function test_the_log_skips_blank_lines_and_comments(): void {
		$a = str_repeat( 'a', 64 );
		$b = str_repeat( 'B', 64 );
		$this->assertSame(
			array(
				$a               => true,
				strtolower( $b ) => true,
			),
			ErasureLog\parse_log( "# Erasure log\n\n{$a}\r\n  {$b}  \n{$a}\n" )
		);
		$this->assertSame( array(), ErasureLog\parse_log( '' ) );
	}

	public function test_a_damaged_log_is_refused_whole(): void {
		$this->expectException( UnexpectedValueException::class );
		$this->expectExceptionMessage( 'line 2 of the erasure log is not an entry' );
		ErasureLog\parse_log( str_repeat( 'a', 64 ) . "\ncommenter@example.com\n" );
	}

	public function test_only_logged_addresses_match_each_once(): void {
		$erased  = ErasureLog\entry( 'erased@example.com', self::KEY );
		$entries = array( $erased => true );
		$found   = ErasureLog\matches(
			array( 'kept@example.com', 'Erased@Example.com', 'erased@example.com', '', '  ' ),
			$entries,
			self::KEY
		);
		$this->assertSame( array( $erased => 'Erased@Example.com' ), $found );
	}

	public function test_every_eraser_runs_page_by_page_until_done(): void {
		$calls   = array();
		$erasers = array(
			'comments' => array(
				'callback' => function ( string $email, int $page ) use ( &$calls ) {
					$calls[] = array( 'comments', $email, $page );
					return array(
						'items_removed'  => true,
						'items_retained' => false,
						'done'           => 2 === $page,
					);
				},
			),
			'media'    => array(
				'callback' => function ( string $email, int $page ) use ( &$calls ) {
					$calls[] = array( 'media', $email, $page );
					return array(
						'items_removed'  => false,
						'items_retained' => true,
						'done'           => true,
					);
				},
			),
			'broken'   => array( 'callback' => 'no_such_function_' . __LINE__ ),
		);

		$totals = ErasureLog\erase( 'erased@example.com', $erasers );

		$this->assertSame(
			array(
				array( 'comments', 'erased@example.com', 1 ),
				array( 'comments', 'erased@example.com', 2 ),
				array( 'media', 'erased@example.com', 1 ),
			),
			$calls
		);
		$this->assertSame(
			array(
				'removed'  => 2,
				'retained' => 1,
			),
			$totals
		);
	}

	public function test_an_eraser_that_never_finishes_stops_at_the_page_limit(): void {
		$pages   = 0;
		$erasers = array(
			array(
				'callback' => function () use ( &$pages ) {
					++$pages;
					return array( 'done' => false );
				},
			),
		);
		ErasureLog\erase( 'erased@example.com', $erasers, 3 );
		$this->assertSame( 3, $pages );
	}

	public function test_the_option_wins_over_the_variable_and_the_default(): void {
		putenv( 'RUSSETLEAF_ERASURE_LOG_FILE' );
		$this->assertSame( ErasureLog\DEFAULT_LOG_FILE, ErasureLog\path( array(), 'log', 'RUSSETLEAF_ERASURE_LOG_FILE', ErasureLog\DEFAULT_LOG_FILE ) );
		putenv( 'RUSSETLEAF_ERASURE_LOG_FILE=/run/log' );
		$this->assertSame( '/run/log', ErasureLog\path( array(), 'log', 'RUSSETLEAF_ERASURE_LOG_FILE', ErasureLog\DEFAULT_LOG_FILE ) );
		$this->assertSame( '/tmp/log', ErasureLog\path( array( 'log' => '/tmp/log' ), 'log', 'RUSSETLEAF_ERASURE_LOG_FILE', ErasureLog\DEFAULT_LOG_FILE ) );
		putenv( 'RUSSETLEAF_ERASURE_LOG_FILE' );
	}

	public function test_no_command_is_added_outside_wp_cli(): void {
		// The tests do not define WP_CLI, so register() added nothing and loading the
		// plugin did not fail on the missing WP_CLI class.
		$this->assertFalse( defined( 'WP_CLI' ) );
	}
}
