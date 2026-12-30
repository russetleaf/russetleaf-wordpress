<?php
/**
 * Tests for the smaller must-use plugins: harden-users, s3-endpoint, smtp-ses,
 * trace-ids and xmlrpc-off.
 *
 * This program is licensed under the terms of the GNU General Public License v3.0.
 *
 * @package RussetLeaf
 */

use PHPUnit\Framework\TestCase;
use RussetLeaf\HardenUsers;
use RussetLeaf\S3Endpoint;
use RussetLeaf\SmtpSes;
use RussetLeaf\TraceIds;
use RussetLeaf\XmlrpcOff;

/**
 * The smaller plugins.
 */
final class PluginsTest extends TestCase {

	/**
	 * The callbacks recorded for a hook.
	 *
	 * @param string $hook The hook.
	 * @return list<mixed>
	 */
	private function callbacks( string $hook ): array {
		return array_map( fn( $entry ) => $entry[0], $GLOBALS['russetleaf_test_hooks'][ $hook ] ?? array() );
	}

	public function test_xmlrpc_is_off(): void {
		$this->assertContains( '__return_false', $this->callbacks( 'xmlrpc_enabled' ) );
		$this->assertContains( '__return_empty_array', $this->callbacks( 'xmlrpc_methods' ) );
		$this->assertSame(
			array( 'X-Frame-Options' => 'SAMEORIGIN' ),
			XmlrpcOff\remove_pingback_header(
				array(
					'X-Pingback'      => 'https://russetleaf.dev/xmlrpc.php',
					'X-Frame-Options' => 'SAMEORIGIN',
				)
			)
		);
	}

	public function test_users_routes_are_recognized(): void {
		$this->assertTrue( HardenUsers\is_users_route( '/wp/v2/users' ) );
		$this->assertTrue( HardenUsers\is_users_route( '/wp/v2/users/1' ) );
		$this->assertTrue( HardenUsers\is_users_route( '/wp/v2/users/me/' ) );
		$this->assertTrue( HardenUsers\is_users_route( '/WP/V2/Users' ) );
		$this->assertFalse( HardenUsers\is_users_route( '/wp/v2/posts' ) );
		$this->assertFalse( HardenUsers\is_users_route( '/wp/v2/usersettings' ) );
	}

	public function test_author_queries_are_recognized(): void {
		$this->assertTrue( HardenUsers\is_author_query( array( 'author' => '1' ) ) );
		$this->assertTrue( HardenUsers\is_author_query( array( 'author_name' => 'admin' ) ) );
		$this->assertFalse( HardenUsers\is_author_query( array( 'p' => '1' ) ) );
	}

	public function test_oembed_and_sitemap_lose_the_author(): void {
		$this->assertSame(
			array( 'title' => 'Post' ),
			HardenUsers\remove_oembed_author(
				array(
					'title'       => 'Post',
					'author_name' => 'admin',
					'author_url'  => 'https://russetleaf.dev/author/admin/',
				)
			)
		);
		$this->assertFalse( HardenUsers\remove_users_sitemap( 'provider', 'users' ) );
		$this->assertSame( 'provider', HardenUsers\remove_users_sitemap( 'provider', 'posts' ) );
	}

	public function test_the_hardening_hooks_are_added(): void {
		$this->assertContains( 'RussetLeaf\HardenUsers\guard_rest_users', $this->callbacks( 'rest_pre_dispatch' ) );
		$this->assertContains( 'RussetLeaf\HardenUsers\block_author_query', $this->callbacks( 'request' ) );
		$this->assertContains( 'RussetLeaf\HardenUsers\generic_login_error', $this->callbacks( 'login_errors' ) );
	}

	public function test_the_s3_endpoint_is_added_only_when_set(): void {
		$this->assertSame( array( 'region' => 'us-east-1' ), S3Endpoint\client_params( array( 'region' => 'us-east-1' ), '' ) );
		$this->assertSame(
			array(
				'region'                  => 'us-east-1',
				'endpoint'                => 'http://moto:5000',
				'use_path_style_endpoint' => true,
			),
			S3Endpoint\client_params( array( 'region' => 'us-east-1' ), 'http://moto:5000' )
		);
	}

	public function test_smtp_is_off_without_a_host(): void {
		$this->assertNull( SmtpSes\settings( fn( $name, $default_value ) => $default_value ) );
	}

	public function test_smtp_settings_and_phpmailer(): void {
		$values   = array(
			'WORDPRESS_SMTP_HOST'     => 'email-smtp.us-east-1.amazonaws.com',
			'WORDPRESS_SMTP_USER'     => 'smtp-user',
			'WORDPRESS_SMTP_PASSWORD' => 'smtp-password',
		);
		$settings = SmtpSes\settings( fn( $name, $default_value ) => $values[ $name ] ?? $default_value );
		$this->assertNotNull( $settings );
		$this->assertSame( 587, $settings['port'] );

		$mailer = new #[\AllowDynamicProperties] class() {
			/**
			 * Whether isSMTP() was called.
			 *
			 * @var bool
			 */
			public $smtp = false;

			/**
			 * Records the call.
			 */
			public function isSMTP(): void {
				$this->smtp = true;
			}
		};
		SmtpSes\configure( $mailer, $settings );
		$this->assertTrue( $mailer->smtp );
		// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer's own property names.
		$this->assertSame( 'email-smtp.us-east-1.amazonaws.com', $mailer->Host );
		$this->assertSame( 587, $mailer->Port );
		$this->assertTrue( $mailer->SMTPAuth );
		$this->assertSame( 'tls', $mailer->SMTPSecure );
		$this->assertSame( 'smtp-user', $mailer->Username );
		// phpcs:enable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
	}

	public function test_trace_ids_are_added_only_when_valid(): void {
		$trace = '4bf92f3577b34da6a3ce929d0e0e4736';
		$span  = '00f067aa0ba902b7';
		$this->assertSame( "trace_id={$trace} span_id={$span} PHP Warning: x", TraceIds\with_ids( 'PHP Warning: x', $trace, $span ) );
		$this->assertSame( 'm', TraceIds\with_ids( 'm', '', '' ) );
		$this->assertSame( 'm', TraceIds\with_ids( 'm', str_repeat( '0', 32 ), $span ) );
		$this->assertSame( 'm', TraceIds\with_ids( 'm', 'not-hex', $span ) );
		$this->assertSame( 'PHP Warning', TraceIds\level_name( E_USER_WARNING ) );
		$this->assertSame( 'PHP Notice', TraceIds\level_name( E_NOTICE ) );
	}
}
