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
