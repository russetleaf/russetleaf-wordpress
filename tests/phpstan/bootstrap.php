<?php
/**
 * PHPStan's bootstrap: the constants and the function wp-config.php defines, which the
 * analysed files use.
 *
 * This program is licensed under the terms of the GNU General Public License v3.0.
 *
 * @package RussetLeaf
 */

define( 'DB_USER', 'wordpress_a' );
define( 'DB_PASSWORD', '' );
define( 'DB_NAME', 'wordpress' );
define( 'DB_HOST', 'mariadb' );
define( 'RUSSETLEAF_DB_SSL_CA', '/etc/russetleaf/internal-ca/ca.crt' );
define( 'RUSSETLEAF_DB_AUTH', 'password' );
define( 'S3_UPLOADS_BUCKET_URL', 'https://media.russetleaf.dev' );

/**
 * As in wp-config.php.
 *
 * @param string $name          The variable's name.
 * @param mixed  $default_value The value when neither is set.
 * @return mixed
 */
function getenv_docker( $name, $default_value ) {
	$value = getenv( $name );
	return false !== $value ? $value : $default_value;
}

/**
 * The parts of WP-CLI's WP_CLI class the must-use plugins call (the erasure-log
 * command), which neither WordPress's stubs nor PHPStan's WordPress extension declare.
 */
class WP_CLI {
	/**
	 * Registers a command.
	 *
	 * @param string   $name     The command's name.
	 * @param callable $callable The command.
	 * @return bool
	 */
	public static function add_command( string $name, callable $callable ): bool {
		unset( $name, $callable );
		return true;
	}

	/**
	 * Prints a line.
	 *
	 * @param string $message The line.
	 */
	public static function line( string $message = '' ): void {
		unset( $message );
	}

	/**
	 * Prints a success message.
	 *
	 * @param string $message The message.
	 */
	public static function success( string $message ): void {
		unset( $message );
	}

	/**
	 * Prints an error and stops.
	 *
	 * @param string $message The message.
	 */
	public static function error( string $message ): never {
		unset( $message );
		exit( 1 );
	}
}
