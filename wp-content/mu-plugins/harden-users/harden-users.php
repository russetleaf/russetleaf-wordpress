<?php
/**
 * Harden users: blocks anonymous user enumeration (Phase 1 step 5.1).
 *
 * For visitors who are not signed in:
 *   - author archives and ?author=<id> answer 404 instead of redirecting to the
 *     author's name;
 *   - the REST API's users routes answer 401 (a signed-in user is left to the REST API's
 *     own permission checks, which the block editor needs: its core-data store reads
 *     /wp/v2/users/me for the current user and /wp/v2/users/?who=authors&per_page=100
 *     for the author list, in Gutenberg's packages/core-data/src/resolvers.ts);
 *   - the users sitemap is removed, and oEmbed responses carry no author name or URL;
 *   - a failed sign-in gives one message, whether the user exists or not.
 *
 * This program is licensed under the terms of the GNU General Public License v3.0.
 *
 * @package RussetLeaf
 */

namespace RussetLeaf\HardenUsers;

defined( 'ABSPATH' ) || exit;

/**
 * Whether a REST route is one of the users routes.
 *
 * @param string $route The route, such as /wp/v2/users/1.
 * @return bool
 */
function is_users_route( string $route ): bool {
	return 1 === preg_match( '#^/wp/v2/users(?:/|$)#i', rtrim( $route, '/' ) . '/' );
}

/**
 * Refuses the users routes to visitors who are not signed in. A signed-in user (an
 * editor reading /wp/v2/users/me, or the author list) is left to the REST API's own
 * permission checks.
 *
 * @param mixed            $result  The response so far (null to carry on).
 * @param \WP_REST_Server  $server  The server.
 * @param \WP_REST_Request $request The request.
 * @return mixed
 */
function guard_rest_users( $result, $server, $request ) {
	unset( $server );
	if ( null !== $result || ! is_users_route( $request->get_route() ) ) {
		return $result;
	}
	if ( is_user_logged_in() ) {
		return $result;
	}
	return new \WP_Error(
		'rest_user_cannot_view',
		__( 'Sorry, you are not allowed to list users.', 'default' ),
		array( 'status' => rest_authorization_required_code() )
	);
}

/**
 * Whether a query asks for an author archive or an author by ID.
 *
 * @param array<string, mixed> $query_vars The request's query variables.
 * @return bool
 */
function is_author_query( array $query_vars ): bool {
	return isset( $query_vars['author'] ) || isset( $query_vars['author_name'] );
}

/**
 * Answers 404 to anonymous author queries, before WordPress redirects ?author=<id> to
 * the author's archive (which would reveal the name).
 *
 * @param array<string, mixed> $query_vars The request's query variables.
 * @return array<string, mixed>
 */
function block_author_query( array $query_vars ): array {
	if ( is_admin() || is_user_logged_in() || ! is_author_query( $query_vars ) ) {
		return $query_vars;
	}
	return array( 'error' => '404' );
}

/**
 * Removes the author from oEmbed responses.
 *
 * @param array<string, mixed> $data The oEmbed data.
 * @return array<string, mixed>
 */
function remove_oembed_author( array $data ): array {
	unset( $data['author_name'], $data['author_url'] );
	return $data;
}

/**
 * Removes the users sitemap.
 *
 * @param mixed  $provider The sitemap provider.
 * @param string $name     Its name.
 * @return mixed False for the users provider.
 */
function remove_users_sitemap( $provider, string $name ) {
	return 'users' === $name ? false : $provider;
}

/**
 * One message for every failed sign-in.
 *
 * @return string
 */
function generic_login_error(): string {
	return __( 'The username or password is incorrect.', 'russetleaf' );
}

/**
 * Adds the hooks.
 */
function register(): void {
	add_filter( 'rest_pre_dispatch', __NAMESPACE__ . '\guard_rest_users', 10, 3 );
	add_filter( 'request', __NAMESPACE__ . '\block_author_query' );
	add_filter( 'oembed_response_data', __NAMESPACE__ . '\remove_oembed_author' );
	add_filter( 'wp_sitemaps_add_provider', __NAMESPACE__ . '\remove_users_sitemap', 10, 2 );
	add_filter( 'login_errors', __NAMESPACE__ . '\generic_login_error' );
}

register();
