<?php
/**
 * Erasure log: re-applies past erasure requests after a restore (Phase 1 step 5.12,
 * decision 4A).
 *
 * A restore from backup brings back the personal data of anyone whose data was erased
 * after the backup was taken. The erasure log keeps, for each erasure, a keyed hash of
 * the requester's email address: HMAC-SHA-256 with a secret key, never a plain hash,
 * since a plain SHA-256 of an email address is the public identifier the Gravatar
 * service uses. Keyed hashes are still personal data (GDPR Recital 26), so the log and
 * its key are kept as secrets: the Secrets Manager entries rl/onprem/wordpress/erasure-log
 * and rl/onprem/wordpress/erasure-log-key (the key also in the Bitwarden item
 * "WordPress russetleaf - erasure log key").
 *
 * The WP-CLI command `wp russetleaf erasure-log`:
 *
 * - `hash <email>` prints the entry for one address, for the data-subject request
 *   runbook to add to the log after an erasure.
 * - `apply [--dry-run]` hashes every email address on the site's comments and users,
 *   and for each one in the log runs WordPress's registered personal-data erasers (the
 *   same erasers `wp user privacy-request erase` runs), after every restore and in
 *   step 5.6's staging scrub. It prints counts and hash prefixes only, never an address.
 *
 * Files (mounted from the two secrets): the log, one lower-case hexadecimal entry per
 * line, with blank lines and lines starting with "#" ignored, at RUSSETLEAF_ERASURE_LOG_FILE
 * (default /etc/russetleaf/erasure-log/entries); the key, the file's content without
 * surrounding white space, at RUSSETLEAF_ERASURE_LOG_KEY_FILE (default
 * /etc/russetleaf/erasure-log-key/key). Both can be given with --log and --key-file.
 *
 * PENDING 5.12 decision 8: an entry is a bare hash, with no erasure date, so entries
 * past the 12-month retention the privacy notice states cannot be pruned.
 * PENDING 5.12 decision 4, the HMAC key's lifetime and rotation: an entry has no key
 * version, so a rotated key would orphan earlier entries. The format changes once those
 * decisions are answered (docs/theme-design.md, pending answers).
 *
 * This program is licensed under the terms of the GNU General Public License v3.0.
 *
 * @package RussetLeaf
 */

namespace RussetLeaf\ErasureLog;

defined( 'ABSPATH' ) || exit;

const DEFAULT_LOG_FILE = '/etc/russetleaf/erasure-log/entries';
const DEFAULT_KEY_FILE = '/etc/russetleaf/erasure-log-key/key';
// The shortest key accepted: 32 characters, as the generated key is longer.
const MIN_KEY_LENGTH = 32;
// The characters of an entry's hash prefix printed in the output.
const PREFIX_LENGTH = 12;

/**
 * An email address as it is hashed: without surrounding white space, in lower case.
 *
 * @param string $email The address.
 * @return string
 */
function normalize( string $email ): string {
	return strtolower( trim( $email ) );
}

/**
 * The log entry for an address: HMAC-SHA-256 of the normalized address, in lower-case
 * hexadecimal.
 *
 * @param string $email The address.
 * @param string $key   The key.
 * @return string
 */
function entry( string $email, string $key ): string {
	return hash_hmac( 'sha256', normalize( $email ), $key );
}

/**
 * The key from its file's content, or null when it is too short to be the real key.
 *
 * @param string $content The key file's content.
 * @return string|null
 */
function parse_key( string $content ): ?string {
	$key = trim( $content );
	return strlen( $key ) >= MIN_KEY_LENGTH ? $key : null;
}

/**
 * The log's entries, as a set (entry => true), from the log file's content. A line that
 * is not a 64-character hexadecimal entry, a blank line or a comment is an error, so a
 * damaged log is never applied in part.
 *
 * PENDING 5.12 decision 8: no erasure date or pruning is parsed yet.
 * PENDING 5.12 decision 4, the HMAC key's lifetime and rotation: no key version is
 * parsed yet. See the file header.
 *
 * @param string $content The log file's content.
 * @return array<string, true>
 * @throws \UnexpectedValueException On a line that is not an entry.
 */
function parse_log( string $content ): array {
	$entries = array();
	$lines   = preg_split( '/\R/', $content );
	foreach ( false === $lines ? array() : $lines as $number => $line ) {
		$line = trim( $line );
		if ( '' === $line || str_starts_with( $line, '#' ) ) {
			continue;
		}
		$line = strtolower( $line );
		if ( 1 !== preg_match( '/^[0-9a-f]{64}$/', $line ) ) {
			throw new \UnexpectedValueException( sprintf( 'line %d of the erasure log is not an entry', (int) $number + 1 ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an integer, printed by WP-CLI on the command line.
		}
		$entries[ $line ] = true;
	}
	return $entries;
}

/**
 * The addresses whose entry is in the log, each address once (compared normalized).
 *
 * @param string[]            $emails  The site's addresses.
 * @param array<string, true> $entries The log's entries, from parse_log().
 * @param string              $key     The key.
 * @return array<string, string> Entry => the address as the site holds it.
 */
function matches( array $emails, array $entries, string $key ): array {
	$found = array();
	foreach ( $emails as $email ) {
		if ( '' === normalize( $email ) ) {
			continue;
		}
		$hash = entry( $email, $key );
		if ( isset( $entries[ $hash ] ) && ! isset( $found[ $hash ] ) ) {
			$found[ $hash ] = $email;
		}
	}
	return $found;
}

/**
 * Runs every eraser on one address, page by page, as WordPress's own erasure does.
 *
 * @param string                              $email   The address.
 * @param array<string, array<string, mixed>> $erasers The registered erasers
 *                                                     (wp_privacy_personal_data_erasers).
 * @param int                                 $max     The most pages per eraser.
 * @return array{removed: int, retained: int} The batches in which an eraser removed
 *                                           data, and those in which it kept some.
 */
function erase( string $email, array $erasers, int $max = 100 ): array {
	$totals = array(
		'removed'  => 0,
		'retained' => 0,
	);
	foreach ( $erasers as $eraser ) {
		if ( ! isset( $eraser['callback'] ) || ! is_callable( $eraser['callback'] ) ) {
			continue;
		}
		for ( $page = 1; $page <= $max; $page++ ) {
			$result = call_user_func( $eraser['callback'], $email, $page );
			if ( ! is_array( $result ) ) {
				break;
			}
			$totals['removed']  += ! empty( $result['items_removed'] ) ? 1 : 0;
			$totals['retained'] += ! empty( $result['items_retained'] ) ? 1 : 0;
			if ( ! empty( $result['done'] ) ) {
				break;
			}
		}
	}
	return $totals;
}

/**
 * The file a setting names: the option, else the environment variable, else the default.
 *
 * @param array<string, string> $assoc    The command's options.
 * @param string                $option   The option's name.
 * @param string                $env      The environment variable's name.
 * @param string                $fallback The default path.
 * @return string
 */
function path( array $assoc, string $option, string $env, string $fallback ): string {
	if ( isset( $assoc[ $option ] ) && '' !== $assoc[ $option ] ) {
		return $assoc[ $option ];
	}
	$value = getenv( $env );
	return false !== $value && '' !== $value ? $value : $fallback;
}

/**
 * Reads a file, or stops the command.
 *
 * @param string $file The file.
 * @param string $what What it holds, for the message.
 * @return string
 */
function read( string $file, string $what ): string {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file mounted from a Secret.
	$content = is_readable( $file ) ? file_get_contents( $file ) : false;
	if ( false === $content ) {
		\WP_CLI::error( sprintf( 'cannot read the %s at %s', $what, $file ) );
	}
	return (string) $content;
}

/**
 * The key, or stops the command.
 *
 * @param array<string, string> $assoc The command's options.
 * @return string
 */
function load_key( array $assoc ): string {
	$key = parse_key( read( path( $assoc, 'key-file', 'RUSSETLEAF_ERASURE_LOG_KEY_FILE', DEFAULT_KEY_FILE ), 'erasure log key' ) );
	if ( null === $key ) {
		\WP_CLI::error( sprintf( 'the erasure log key is shorter than %d characters', MIN_KEY_LENGTH ) );
	}
	return (string) $key;
}

/**
 * Every email address on the site's comments and users.
 *
 * @return string[]
 */
function site_emails(): array {
	global $wpdb;
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- run after a restore; the result must not come from a cache.
	$comments = (array) $wpdb->get_col( "SELECT DISTINCT comment_author_email FROM {$wpdb->comments} WHERE comment_author_email <> ''" );
	$users    = (array) $wpdb->get_col( "SELECT DISTINCT user_email FROM {$wpdb->users} WHERE user_email <> ''" );
	// phpcs:enable
	return array_map( 'strval', array_merge( $comments, $users ) );
}

/**
 * `wp russetleaf erasure-log hash <email> [--key-file=<file>]`: prints the log entry for
 * an address.
 *
 * @param string[]              $args  The address.
 * @param array<string, string> $assoc The options.
 */
function command_hash( array $args, array $assoc ): void {
	if ( 1 !== count( $args ) || '' === normalize( $args[0] ) ) {
		\WP_CLI::error( 'give one email address' );
	}
	\WP_CLI::line( entry( $args[0], load_key( $assoc ) ) );
}

/**
 * `wp russetleaf erasure-log apply [--dry-run] [--log=<file>] [--key-file=<file>]`:
 * erases again the data of every address in the log.
 *
 * @param string[]              $args  None.
 * @param array<string, string> $assoc The options.
 */
function command_apply( array $args, array $assoc ): void {
	unset( $args );
	$key = load_key( $assoc );
	try {
		$entries = parse_log( read( path( $assoc, 'log', 'RUSSETLEAF_ERASURE_LOG_FILE', DEFAULT_LOG_FILE ), 'erasure log' ) );
	} catch ( \UnexpectedValueException $e ) {
		\WP_CLI::error( $e->getMessage() );
	}
	$found   = matches( site_emails(), $entries, $key );
	$dry_run = isset( $assoc['dry-run'] );
	\WP_CLI::line( sprintf( 'The erasure log has %d entries; %d match an address on the site.', count( $entries ), count( $found ) ) );
	if ( $dry_run || array() === $found ) {
		\WP_CLI::success( $dry_run ? 'dry run: nothing erased' : 'nothing to erase' );
		return;
	}
	// Core's own filter, read as core's erasure does (wp_privacy_process_personal_data_erasure_page).
	$erasers = (array) apply_filters( 'wp_privacy_personal_data_erasers', array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own hook.
	foreach ( $found as $hash => $email ) {
		$totals = erase( $email, $erasers );
		\WP_CLI::line( sprintf( '%s…: data removed in %d batch(es), some kept in %d', substr( $hash, 0, PREFIX_LENGTH ), $totals['removed'], $totals['retained'] ) );
	}
	\WP_CLI::success( sprintf( 'erasure re-applied for %d address(es)', count( $found ) ) );
}

/**
 * Adds the WP-CLI command, under WP-CLI only.
 */
function register(): void {
	if ( ! defined( 'WP_CLI' ) || ! constant( 'WP_CLI' ) || ! class_exists( '\WP_CLI' ) ) {
		return;
	}
	\WP_CLI::add_command( 'russetleaf erasure-log hash', __NAMESPACE__ . '\command_hash' );
	\WP_CLI::add_command( 'russetleaf erasure-log apply', __NAMESPACE__ . '\command_apply' );
}

register();
