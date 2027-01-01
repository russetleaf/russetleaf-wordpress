<?php
/**
 * Tests for the oidc-admins must-use plugin (step 5.8).
 *
 * This program is licensed under the terms of the GNU General Public License v3.0.
 *
 * @package RussetLeaf
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RussetLeaf\OidcAdmins;

/**
 * The allow-list: who may sign in through OpenID Connect.
 */
final class OidcAdminsTest extends TestCase {

	private const ALLOWED = array( 'rl-admin-test@example.com' );

	protected function setUp(): void {
		putenv( 'RL_OIDC_ALLOWED_EMAILS=rl-admin-test@example.com' );
		putenv( 'RL_OIDC_HOSTED_DOMAIN=example.com' );
	}

	protected function tearDown(): void {
		putenv( 'RL_OIDC_ALLOWED_EMAILS' );
		putenv( 'RL_OIDC_HOSTED_DOMAIN' );
	}

	/**
	 * A claim as Google's ID token carries it for the listed address.
	 *
	 * @param array<string, mixed> $changes Claims to change or add (null removes one).
	 * @return array<string, mixed>
	 */
	private static function claim( array $changes = array() ): array {
		$claim = array(
			'sub'            => '100000000000000000001',
			'email'          => 'rl-admin-test@example.com',
			'email_verified' => true,
			'hd'             => 'example.com',
		);
		foreach ( $changes as $key => $value ) {
			if ( null === $value ) {
				unset( $claim[ $key ] );
			} else {
				$claim[ $key ] = $value;
			}
		}
		return $claim;
	}

	public function test_hooks_are_added(): void {
		$hooks = $GLOBALS['russetleaf_test_hooks'];
		$this->assertSame( 'RussetLeaf\OidcAdmins\filter_id_token_claim', $hooks['openid-connect-modify-id-token-claim-before-validation'][0][0] );
		$creation = $hooks['openid-connect-generic-user-creation-test'][0];
		$this->assertSame( 'RussetLeaf\OidcAdmins\filter_user_creation', $creation[0] );
		$this->assertSame( 2, $creation[2] );
	}

	public function test_the_list_is_trimmed_lower_cased_and_deduplicated(): void {
		$this->assertSame( array(), OidcAdmins\parse_emails( false ) );
		$this->assertSame( array(), OidcAdmins\parse_emails( '' ) );
		$this->assertSame( array(), OidcAdmins\parse_emails( ' , ,' ) );
		$this->assertSame(
			array( 'a@example.com', 'b@example.com' ),
			OidcAdmins\parse_emails( ' A@Example.com, b@example.com ,a@example.com,' )
		);
		$this->assertSame( '', OidcAdmins\parse_domain( false ) );
		$this->assertSame( 'example.com', OidcAdmins\parse_domain( ' Example.COM ' ) );
	}

	public function test_a_listed_verified_address_in_the_domain_passes(): void {
		$this->assertTrue( OidcAdmins\check_claim( self::claim(), self::ALLOWED, 'example.com' ) );
		$this->assertTrue( OidcAdmins\check_claim( self::claim( array( 'email' => 'RL-Admin-Test@Example.COM' ) ), self::ALLOWED, 'example.com' ) );
		$this->assertTrue( OidcAdmins\check_claim( self::claim( array( 'email_verified' => 'true' ) ), self::ALLOWED, 'example.com' ) );
	}

	/**
	 * Claims that must be refused, each with the reason's code.
	 *
	 * @return array<string, array{mixed, string}>
	 */
	public static function refused_claims(): array {
		return array(
			'an address not on the list'  => array( self::claim( array( 'email' => 'someone@example.com' ) ), 'rl-oidc-not-allowed' ),
			'a listed name at another domain' => array( self::claim( array( 'email' => 'rl-admin-test@example.org' ) ), 'rl-oidc-not-allowed' ),
			'no email'                    => array( self::claim( array( 'email' => null ) ), 'rl-oidc-not-allowed' ),
			'an email that is not text'   => array( self::claim( array( 'email' => array( 'rl-admin-test@example.com' ) ) ), 'rl-oidc-not-allowed' ),
			'no claims at all'            => array( null, 'rl-oidc-not-allowed' ),
			'email_verified false'        => array( self::claim( array( 'email_verified' => false ) ), 'rl-oidc-unverified' ),
			'email_verified "false"'      => array( self::claim( array( 'email_verified' => 'false' ) ), 'rl-oidc-unverified' ),
			'email_verified 1'            => array( self::claim( array( 'email_verified' => 1 ) ), 'rl-oidc-unverified' ),
			'no email_verified'           => array( self::claim( array( 'email_verified' => null ) ), 'rl-oidc-unverified' ),
			'no hd (a consumer account)'  => array( self::claim( array( 'hd' => null ) ), 'rl-oidc-wrong-domain' ),
			'another hd'                  => array( self::claim( array( 'hd' => 'example.org' ) ), 'rl-oidc-wrong-domain' ),
		);
	}

	#[DataProvider( 'refused_claims' )]
	public function test_a_claim_is_refused( mixed $claim, string $code ): void {
		$result = OidcAdmins\check_claim( $claim, self::ALLOWED, 'example.com' );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( $code, $result->code );
		// One message for every reason, so the page does not say which check failed.
		$this->assertSame( 'This account is not allowed to sign in to this site.', $result->message );
	}

	public function test_an_empty_list_refuses_everyone(): void {
		$result = OidcAdmins\check_claim( self::claim(), array(), 'example.com' );
		$this->assertInstanceOf( WP_Error::class, $result );
		putenv( 'RL_OIDC_ALLOWED_EMAILS' );
		$this->assertInstanceOf( WP_Error::class, OidcAdmins\filter_id_token_claim( self::claim() ) );
		$this->assertFalse( OidcAdmins\filter_user_creation( true, self::claim() ) );
	}

	public function test_an_empty_domain_turns_the_hd_check_off(): void {
		// The ci values: Dex's mockCallback identity, with no hd claim.
		$dex = array(
			'sub'            => 'Cg0wLTM4NS0yODA4OS0wEgRtb2Nr',
			'email'          => 'kilgore@kilgore.trout',
			'email_verified' => true,
		);
		$this->assertTrue( OidcAdmins\check_claim( $dex, array( 'kilgore@kilgore.trout' ), '' ) );
		putenv( 'RL_OIDC_ALLOWED_EMAILS=kilgore@kilgore.trout' );
		putenv( 'RL_OIDC_HOSTED_DOMAIN=' );
		$this->assertSame( $dex, OidcAdmins\filter_id_token_claim( $dex ) );
	}

	public function test_the_id_token_filter_passes_an_allowed_claim_unchanged(): void {
		$claim = self::claim();
		$this->assertSame( $claim, OidcAdmins\filter_id_token_claim( $claim ) );
	}

	public function test_the_id_token_filter_refuses_from_the_environment(): void {
		$result = OidcAdmins\filter_id_token_claim( self::claim( array( 'email' => 'someone@example.com' ) ) );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'rl-oidc-not-allowed', $result->code );
	}

	public function test_the_id_token_filter_keeps_an_earlier_error(): void {
		$earlier = new WP_Error( 'earlier' );
		$this->assertSame( $earlier, OidcAdmins\filter_id_token_claim( $earlier ) );
	}

	public function test_account_creation_needs_both_the_plugin_setting_and_the_list(): void {
		$this->assertTrue( OidcAdmins\filter_user_creation( true, self::claim() ) );
		$this->assertTrue( OidcAdmins\filter_user_creation( '1', self::claim() ) );
		$this->assertFalse( OidcAdmins\filter_user_creation( false, self::claim() ) );
		$this->assertFalse( OidcAdmins\filter_user_creation( true, self::claim( array( 'email' => 'someone@example.com' ) ) ) );
		$this->assertFalse( OidcAdmins\filter_user_creation( true, self::claim( array( 'hd' => null ) ) ) );
	}
}
