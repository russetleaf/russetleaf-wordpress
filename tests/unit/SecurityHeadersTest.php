<?php
/**
 * Tests for the security-headers must-use plugin.
 *
 * This program is licensed under the terms of the GNU General Public License v3.0.
 *
 * @package RussetLeaf
 */

use PHPUnit\Framework\TestCase;
use RussetLeaf\SecurityHeaders;

/**
 * The security-headers plugin.
 */
final class SecurityHeadersTest extends TestCase {

	public function test_the_policy_is_report_only_and_allows_the_media_origin(): void {
		$headers = SecurityHeaders\headers( 'https://media.russetleaf.dev/uploads' );

		$this->assertArrayHasKey( 'Content-Security-Policy-Report-Only', $headers );
		$this->assertArrayNotHasKey( 'Content-Security-Policy', $headers );
		$policy = $headers['Content-Security-Policy-Report-Only'];
		$this->assertStringContainsString( "img-src 'self' data: blob: https://media.russetleaf.dev;", $policy );
		$this->assertStringContainsString( "worker-src 'self' blob:", $policy );
		$this->assertStringContainsString( "object-src 'none'", $policy );
	}

	public function test_without_a_media_url_only_the_site_is_allowed(): void {
		$policy = SecurityHeaders\headers( '' )['Content-Security-Policy-Report-Only'];
		$this->assertStringContainsString( "img-src 'self' data: blob:;", $policy );
	}

	public function test_the_other_headers(): void {
		$headers = SecurityHeaders\headers( '' );
		$this->assertSame( 'nosniff', $headers['X-Content-Type-Options'] );
		$this->assertSame( 'SAMEORIGIN', $headers['X-Frame-Options'] );
		$this->assertSame( 'strict-origin-when-cross-origin', $headers['Referrer-Policy'] );
		$this->assertStringContainsString( 'camera=()', $headers['Permissions-Policy'] );
		$this->assertArrayNotHasKey( 'Strict-Transport-Security', $headers, 'HSTS is set at the edge' );
	}

	public function test_origin_keeps_only_scheme_host_and_port(): void {
		$this->assertSame( 'https://media.russetleaf.dev', SecurityHeaders\origin( 'https://Media.RussetLeaf.dev/a/b?c' ) );
		$this->assertSame( 'http://moto:5000', SecurityHeaders\origin( 'http://moto:5000/bucket' ) );
		$this->assertSame( '', SecurityHeaders\origin( 'javascript:alert(1)' ) );
		$this->assertSame( '', SecurityHeaders\origin( 'not a url' ) );
	}

	public function test_init_sends_the_headers_except_on_the_command_line(): void {
		// The tests run on the command line, so register() adds no hook.
		$this->assertArrayNotHasKey( 'init', $GLOBALS['russetleaf_test_hooks'] );
	}
}
