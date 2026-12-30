<?php
/**
 * OIDC admins: only the listed Google Workspace addresses sign in through OpenID Connect
 * (Phase 1 step 5.8, ADR 1008).
 *
 * The OpenID Connect Generic Client plugin signs a person in with any identity the
 * provider vouches for; this plugin narrows that to an allow-list, checked twice:
 *   - on every OIDC sign-in and every token refresh, on the ID token's claims
 *     (openid-connect-modify-id-token-claim-before-validation), so an address taken off
 *     the list can no longer sign in, and a signed-in session ends at its next refresh;
 *   - before an account is created or linked (openid-connect-generic-user-creation-test),
 *     on the claims the plugin creates the account from.
 * A claim passes only when its email is on the list (compared without regard to case),
 * email_verified is true, and, when a hosted domain is set, its hd claim equals it
 * (Google: to "identify users of Google Workspace or Cloud organizations; use the hd
 * claim"). An empty list refuses everyone.
 *
 * Settings, from the chart's values through environment variables:
 *   RL_OIDC_ALLOWED_EMAILS  the comma-separated allow-list (oidc.allowedEmails)
 *   RL_OIDC_HOSTED_DOMAIN   the Workspace domain the hd claim must equal
 *                           (oidc.hostedDomain); empty turns the hd check off (ci only,
 *                           where Dex's mockCallback identity has no hd claim)
 *
 * Refusing password logins for people (spec decision 1) is not here yet: it waits on
 * the operator's answer.
 *
 * This program is licensed under the terms of the GNU General Public License v3.0.
 *
 * @package RussetLeaf
 */

namespace RussetLeaf\OidcAdmins;

defined( 'ABSPATH' ) || exit;

/**
 * The allow-list from its comma-separated form: trimmed, lower case, empty entries
 * dropped.
 *
 * @param string|false $value The variable's value (false when it is not set).
 * @return list<string>
 */
function parse_emails( $value ): array {
	if ( false === $value ) {
		return array();
	}
	$emails = array();
	foreach ( explode( ',', $value ) as $email ) {
		$email = strtolower( trim( $email ) );
		if ( '' !== $email ) {
			$emails[] = $email;
		}
	}
	return array_values( array_unique( $emails ) );
}

/**
 * The hosted domain from its variable: trimmed, lower case; empty when not set.
 *
 * @param string|false $value The variable's value (false when it is not set).
 * @return string
 */
function parse_domain( $value ): string {
	return false === $value ? '' : strtolower( trim( $value ) );
}

/**
 * Whether a claim's email_verified is true. Google's ID token carries a boolean; a
 * string "true" is accepted too, since some providers' userinfo responses send one.
 *
 * @param mixed $value The claim's email_verified.
 * @return bool
 */
function is_verified( $value ): bool {
	return true === $value || ( is_string( $value ) && 'true' === strtolower( $value ) );
}

/**
 * Checks a claim against the allow-list and the hosted domain.
 *
 * @param mixed              $claim   The ID token's or the userinfo's claims.
 * @param array<int, string> $allowed The allow-list, lower case.
 * @param string             $domain  The hosted domain, lower case; empty turns the hd check off.
 * @return true|\WP_Error True when the claim may sign in.
 */
function check_claim( $claim, array $allowed, string $domain ) {
	$email = is_array( $claim ) && isset( $claim['email'] ) && is_string( $claim['email'] ) ? strtolower( trim( $claim['email'] ) ) : '';
	if ( '' === $email || ! in_array( $email, $allowed, true ) ) {
		return refusal( 'rl-oidc-not-allowed' );
	}
	if ( ! is_verified( $claim['email_verified'] ?? null ) ) {
		return refusal( 'rl-oidc-unverified' );
	}
	if ( '' !== $domain ) {
		$hd = isset( $claim['hd'] ) && is_string( $claim['hd'] ) ? strtolower( $claim['hd'] ) : '';
		if ( $hd !== $domain ) {
			return refusal( 'rl-oidc-wrong-domain' );
		}
	}
	return true;
}

/**
 * The error a refused claim gets. The message is the same for every reason, so the
 * sign-in page does not tell an outsider which check failed; the code, which the
 * plugin's log records, does.
 *
 * @param string $code The reason's code.
 * @return \WP_Error
 */
function refusal( string $code ): \WP_Error {
	return new \WP_Error( $code, __( 'This account is not allowed to sign in to this site.', 'russetleaf' ) );
}

/**
 * The allow-list from RL_OIDC_ALLOWED_EMAILS.
 *
 * @return list<string>
 */
function allowed_emails(): array {
	return parse_emails( getenv( 'RL_OIDC_ALLOWED_EMAILS' ) );
}

/**
 * The hosted domain from RL_OIDC_HOSTED_DOMAIN.
 *
 * @return string
 */
function hosted_domain(): string {
	return parse_domain( getenv( 'RL_OIDC_HOSTED_DOMAIN' ) );
}

/**
 * Refuses an ID token whose claims are not allowed, on every sign-in and every token
 * refresh; the plugin then sends the browser back to the sign-in page with the error.
 *
 * @param mixed $claim The ID token's claims (or an earlier filter's error).
 * @return mixed The claims, unchanged, or a \WP_Error.
 */
function filter_id_token_claim( $claim ) {
	if ( $claim instanceof \WP_Error ) {
		return $claim;
	}
	$result = check_claim( $claim, allowed_emails(), hosted_domain() );
	return true === $result ? $claim : $result;
}

/**
 * Lets an account be created or linked only for an allowed claim; the plugin refuses
 * the rest with "Can not authorize.".
 *
 * @param mixed $create     The plugin's own answer (its create_if_does_not_exist setting).
 * @param mixed $user_claim The claims the account would be created from.
 * @return bool
 */
function filter_user_creation( $create, $user_claim ): bool {
	return (bool) $create && true === check_claim( $user_claim, allowed_emails(), hosted_domain() );
}

/**
 * Adds the hooks.
 */
function register(): void {
	add_filter( 'openid-connect-modify-id-token-claim-before-validation', __NAMESPACE__ . '\filter_id_token_claim' );
	add_filter( 'openid-connect-generic-user-creation-test', __NAMESPACE__ . '\filter_user_creation', 10, 2 );
}

register();
