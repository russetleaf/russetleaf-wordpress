<?php
/**
 * The database drop-in: MariaDB over TLS with the server's certificate checked.
 *
 * WordPress core passes only MYSQL_CLIENT_FLAGS to mysqli_real_connect(), with no CA
 * setting, and PHP's driver checks the server's certificate only when an SSL option is
 * set. This drop-in replaces wpdb::db_connect() so that every connection, including
 * wpdb's reconnects, calls mysqli_ssl_set() with the CA bundle before connecting, and
 * connects with MYSQLI_CLIENT_SSL. The rest of db_connect() follows WordPress 7.2's.
 *
 * Sign-in modes (RUSSETLEAF_DB_AUTH, the chart's database.auth):
 *   password  the user and password from wp-config.php (the Secret wordpress-db-active)
 *   iam       Phase 3's extension point, written only after Phase 3 step 1.6 shows that
 *             PHP can sign in to RDS Proxy with an IAM token; refused until then
 *
 * This program is licensed under the terms of the GNU General Public License v3.0.
 *
 * @package RussetLeaf
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.RestrictedFunctions -- this drop-in is WordPress's database connection itself.

/**
 * The database class, wpdb with a TLS connection.
 */
class RussetLeaf_DB extends wpdb {

	/**
	 * Whether a connection has been made before (wpdb's own flag is private).
	 *
	 * @var bool
	 */
	private $russetleaf_has_connected = false;

	/**
	 * The user and password for a sign-in mode, or null for a mode not built yet.
	 *
	 * @param string $mode The mode, RUSSETLEAF_DB_AUTH.
	 * @return array{0: string, 1: string}|null The user and the password.
	 */
	public function credentials( $mode ) {
		if ( 'password' === $mode ) {
			return array( (string) $this->dbuser, (string) $this->dbpassword );
		}
		// 'iam' is Phase 3's: an RDS IAM authentication token as the password, with the RDS CA
		// bundle, which this image does not carry yet. Until then it is refused, so a wrong
		// setting fails loudly.
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the reason, in the logs only.
		error_log( 'db.php: database.auth "' . $mode . '" is not supported by this image; "iam" arrives with Phase 3 (the RDS CA bundle and IAM tokens), use "password"' );
		return null;
	}

	/**
	 * Connects to the database over TLS.
	 *
	 * @param bool $allow_bail Whether to stop with an error page when the connection fails.
	 * @return bool True when connected.
	 */
	public function db_connect( $allow_bail = true ) {
		$this->is_mysql = true;

		// WordPress handles its own errors (PHP 8.1 changed mysqli's default).
		mysqli_report( MYSQLI_REPORT_OFF );

		$dbh = mysqli_init();
		if ( false === $dbh ) {
			$this->dbh = null;
			return false;
		}
		$this->dbh = $dbh;

		$host    = $this->dbhost;
		$port    = null;
		$socket  = null;
		$is_ipv6 = false;

		$host_data = $this->parse_db_host( $this->dbhost );
		if ( $host_data ) {
			list( $host, $port, $socket, $is_ipv6 ) = $host_data;
		}
		if ( $is_ipv6 && extension_loaded( 'mysqlnd' ) ) {
			$host = "[$host]";
		}

		$connected   = false;
		$credentials = $this->credentials( defined( 'RUSSETLEAF_DB_AUTH' ) ? RUSSETLEAF_DB_AUTH : 'password' );
		$ca          = defined( 'RUSSETLEAF_DB_SSL_CA' ) ? RUSSETLEAF_DB_SSL_CA : '';
		if ( null !== $credentials && ( '' === $ca || ! is_readable( $ca ) ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the reason, in the logs only.
			error_log( 'db.php: the database CA bundle "' . $ca . '" is not readable' );
		} elseif ( null !== $credentials ) {
			// The CA bundle first, then the certificate check on: PHP documents
			// mysqli_ssl_set() as called before mysqli_real_connect().
			mysqli_ssl_set( $dbh, null, null, $ca, null, null );
			mysqli_options( $dbh, MYSQLI_OPT_SSL_VERIFY_SERVER_CERT, 1 );

			// TLS always; MYSQL_CLIENT_FLAGS may add flags but never turn the check off.
			$client_flags  = defined( 'MYSQL_CLIENT_FLAGS' ) ? (int) MYSQL_CLIENT_FLAGS : 0;
			$client_flags  = $client_flags & ~MYSQLI_CLIENT_SSL_DONT_VERIFY_SERVER_CERT;
			$client_flags |= MYSQLI_CLIENT_SSL;

			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- WordPress reports the failure itself, as core does.
			$connected = @mysqli_real_connect( $dbh, $host, $credentials[0], $credentials[1], null, $port, $socket, $client_flags );
		}

		if ( ! $connected || $dbh->connect_errno ) {
			if ( $dbh->connect_errno ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the reason for the error page, in the logs only.
				error_log( 'db.php: connection failed: ' . $dbh->connect_error );
			}
			$this->dbh = null;
		}

		if ( ! $this->dbh && $allow_bail ) {
			wp_load_translations_early();

			if ( file_exists( WP_CONTENT_DIR . '/db-error.php' ) ) {
				status_header( 500 );
				nocache_headers();
				require_once WP_CONTENT_DIR . '/db-error.php';
				die();
			}

			$this->bail( '<h1>' . __( 'Error establishing a database connection', 'default' ) . "</h1>\n", 'db_connect_fail' );

			return false;
		} elseif ( $this->dbh ) {
			if ( ! $this->russetleaf_has_connected ) {
				$this->init_charset();
			}

			$this->russetleaf_has_connected = true;

			$this->set_charset( $dbh );

			$this->ready = true;
			$this->set_sql_mode();
			$this->select( $this->dbname, $dbh );

			return true;
		}

		return false;
	}
}

// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- a db.php drop-in sets $wpdb, as WordPress documents.
$wpdb = new RussetLeaf_DB( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
