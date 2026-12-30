<?php
/**
 * Tests for the harden-users must-use plugin.
 *
 * This program is licensed under the terms of the GNU General Public License v3.0.
 *
 * @package RussetLeaf
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RussetLeaf\HardenUsers;

/**
 * The harden-users plugin.
 */
final class HardenUsersTest extends TestCase {

	protected function setUp(): void {
		$this->sign_out();
	}

	protected function tearDown(): void {
		$this->sign_out();
	}

	/**
	 * Signs in a user with the editor role's capabilities that matter here (no list_users).
	 */
	private function sign_in_editor(): void {
		$GLOBALS['russetleaf_test_user'] = array(
			'logged_in'    => true,
			'capabilities' => array( 'edit_posts', 'edit_others_posts', 'publish_posts' ),
		);
	}

	/**
	 * Signs the user out.
	 */
	private function sign_out(): void {
		$GLOBALS['russetleaf_test_user'] = array(
			'logged_in'    => false,
			'capabilities' => array(),
		);
	}

	/**
	 * Runs the REST guard on a route, as rest_pre_dispatch would.
	 *
	 * @param string $route The route.
	 * @return mixed
	 */
	private function dispatch( string $route ) {
		return HardenUsers\guard_rest_users( null, null, new WP_REST_Request( $route ) );
	}

	/**
	 * The users routes the block editor's core-data store reads for an editor.
	 *
	 * @return array<string, array{string}>
	 */
	public static function editor_routes(): array {
		return array(
			'the current user' => array( '/wp/v2/users/me' ),
			'the author list'  => array( '/wp/v2/users' ),
			'one author'       => array( '/wp/v2/users/1' ),
		);
	}

	#[DataProvider( 'editor_routes' )]
	public function test_a_signed_in_editor_is_left_to_the_rest_api( string $route ): void {
		$this->sign_in_editor();
		$this->assertNull( $this->dispatch( $route ) );
	}

	public function test_an_anonymous_users_list_gets_401(): void {
		$result = $this->dispatch( '/wp/v2/users' );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'rest_user_cannot_view', $result->code );
		$this->assertSame( array( 'status' => 401 ), $result->data );
	}

	public function test_an_anonymous_users_me_and_single_user_get_401(): void {
		foreach ( array( '/wp/v2/users/me', '/wp/v2/users/1', '/WP/V2/USERS/' ) as $route ) {
			$result = $this->dispatch( $route );
			$this->assertInstanceOf( WP_Error::class, $result, $route );
			$this->assertSame( array( 'status' => 401 ), $result->data, $route );
		}
	}

	public function test_other_routes_and_earlier_results_pass_through(): void {
		$this->assertNull( $this->dispatch( '/wp/v2/posts' ) );
		$this->assertNull( $this->dispatch( '/wp/v2/usersettings' ) );
		$earlier = new WP_Error( 'earlier' );
		$this->assertSame( $earlier, HardenUsers\guard_rest_users( $earlier, null, new WP_REST_Request( '/wp/v2/users' ) ) );
	}

	public function test_anonymous_author_queries_answer_404_and_signed_in_ones_pass(): void {
		$this->assertSame( array( 'error' => '404' ), HardenUsers\block_author_query( array( 'author' => '1' ) ) );
		$this->assertSame( array( 'p' => '1' ), HardenUsers\block_author_query( array( 'p' => '1' ) ) );
		$this->sign_in_editor();
		$this->assertSame( array( 'author' => '1' ), HardenUsers\block_author_query( array( 'author' => '1' ) ) );
	}
}
