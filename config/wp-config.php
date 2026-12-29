<?php
/**
 * The RussetLeaf WordPress configuration (Phase 1 step 5.1).
 *
 * Built into the image as /usr/src/wordpress/wp-config.php, so the official image's
 * entrypoint never writes one (it writes a config only when the file is missing or
 * empty). Secrets are read from mounted files, the rest from environment variables;
 * nothing here holds a secret. Step 5.2's chart sets the variables and mounts the files.
 *
 * Files (each variable's *_FILE form names the file; the defaults are the chart's paths):
 *   WORDPRESS_DB_USER_FILE, WORDPRESS_DB_PASSWORD_FILE  the Secret wordpress-db-active
 *   WORDPRESS_SALTS_DIR                                 the eight keys and salts, one file each
 *   WORDPRESS_REDIS_PASSWORD_FILE                       Valkey's wordpress user
 *   S3_UPLOADS_KEY_FILE, S3_UPLOADS_SECRET_FILE         the media bucket's access key
 *   WORDPRESS_SMTP_USER_FILE, WORDPRESS_SMTP_PASSWORD_FILE  the SES SMTP credentials
 *   WORDPRESS_OIDC_CLIENT_ID_FILE, WORDPRESS_OIDC_CLIENT_SECRET_FILE  the Google OAuth client
 *   WORDPRESS_DB_SSL_CA                                 the CA bundle MariaDB's certificate is checked with
 *   RUSSETLEAF_FORCE_HTTPS                              "false" only for local plain HTTP (default "true")
 *
 * This program is licensed under the terms of the GNU General Public License v3.0.
 *
 * @package RussetLeaf
 */

if ( ! function_exists( 'getenv_docker' ) ) {
	/**
	 * A setting from the file named by "<name>_FILE", else from the variable "<name>",
	 * else the default. The same lookup order as the official image's
	 * wp-config-docker.php, written here because the project's file replaces that one
	 * (its entrypoint has no such code). A trailing line break is removed from file
	 * contents, since Kubernetes Secrets are often written with one.
	 *
	 * @param string $name          The variable's name.
	 * @param mixed  $default_value The value when neither is set.
	 * @return mixed
	 */
	function getenv_docker( $name, $default_value ) {
		$file = getenv( $name . '_FILE' );
		if ( false !== $file && '' !== $file ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- WordPress is not loaded yet.
			$contents = file_get_contents( $file );
			if ( false === $contents ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- WordPress is not loaded yet.
				error_log( 'wp-config.php: cannot read ' . $name . '_FILE' );
				http_response_code( 500 );
				exit( 1 );
			}
			return rtrim( $contents, "\r\n" );
		}
		$value = getenv( $name );
		return false !== $value ? $value : $default_value;
	}
}

if ( ! function_exists( 'russetleaf_env_bool' ) ) {
	/**
	 * A true or false setting from an environment variable ("true", "1", "yes" or "on").
	 *
	 * @param string $name          The variable's name.
	 * @param bool   $default_value The value when it is not set.
	 * @return bool
	 */
	function russetleaf_env_bool( $name, $default_value ) {
		$value = getenv( $name );
		if ( false === $value || '' === $value ) {
			return $default_value;
		}
		return in_array( strtolower( $value ), array( 'true', '1', 'yes', 'on' ), true );
	}
}

// The Composer packages (S3-Uploads' AWS SDK, OpenTelemetry). php.ini also prepends
// this file to every request; require_once makes the second load a no-op.
require_once '/opt/russetleaf/vendor/autoload.php';

// ** Database: MariaDB over TLS (wp-content/db.php) ** //
define( 'DB_NAME', getenv_docker( 'WORDPRESS_DB_NAME', 'wordpress' ) );
define( 'DB_USER', getenv_docker( 'WORDPRESS_DB_USER', '' ) );
define( 'DB_PASSWORD', getenv_docker( 'WORDPRESS_DB_PASSWORD', '' ) );
define( 'DB_HOST', getenv_docker( 'WORDPRESS_DB_HOST', 'mariadb' ) );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );
// The CA bundle MariaDB's server certificate is checked with: trust-manager's
// internal-ca-bundle ConfigMap on premises (Phase 3 adds the RDS bundle for AWS).
define( 'RUSSETLEAF_DB_SSL_CA', getenv_docker( 'WORDPRESS_DB_SSL_CA', '/etc/russetleaf/internal-ca/ca.crt' ) );
// How db.php signs in: "password" (built now); "iam" is Phase 3's extension point.
define( 'RUSSETLEAF_DB_AUTH', getenv_docker( 'WORDPRESS_DB_AUTH', 'password' ) );

// ** Keys and salts: one file each, in the folder the chart mounts ** //
$russetleaf_salts_dir = getenv_docker( 'WORDPRESS_SALTS_DIR', '/run/secrets/wordpress-salts' );
foreach ( array( 'AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT' ) as $russetleaf_salt ) {
	$russetleaf_salt_path = $russetleaf_salts_dir . '/' . $russetleaf_salt;
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- WordPress is not loaded yet.
	$russetleaf_salt_value = is_readable( $russetleaf_salt_path ) ? rtrim( (string) file_get_contents( $russetleaf_salt_path ), "\r\n" ) : '';
	if ( strlen( $russetleaf_salt_value ) < 32 ) {
		// Never run with a missing or short key: cookies and nonces would be forgeable.
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- WordPress is not loaded yet.
		error_log( 'wp-config.php: ' . $russetleaf_salt . ' is missing or shorter than 32 characters in ' . $russetleaf_salts_dir );
		http_response_code( 500 );
		exit( 1 );
	}
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.VariableConstantNameFound -- WordPress's own key and salt names.
	define( $russetleaf_salt, $russetleaf_salt_value );
}
unset( $russetleaf_salts_dir, $russetleaf_salt, $russetleaf_salt_path, $russetleaf_salt_value );

// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- WordPress reads it from here.
$table_prefix = 'wp_';

// ** The site ** //
if ( false !== getenv( 'WP_HOME' ) ) {
	define( 'WP_HOME', getenv( 'WP_HOME' ) );
}
if ( false !== getenv( 'WP_SITEURL' ) ) {
	define( 'WP_SITEURL', getenv( 'WP_SITEURL' ) );
}
// Code changes only by a new image: no plugin or theme installs, updates or edits.
define( 'DISALLOW_FILE_MODS', russetleaf_env_bool( 'DISALLOW_FILE_MODS', true ) );
// The theme a fresh install activates: Twenty Twenty-Five, the one theme the image ships
// until step 5.10's russetleaf theme replaces it (step 5.1 question 4A); WordPress 7.2's own
// default, ipsum, is removed with the other bundled themes.
define( 'WP_DEFAULT_THEME', 'twentytwentyfive' );
define( 'DISALLOW_FILE_EDIT', true );
define( 'AUTOMATIC_UPDATER_DISABLED', true );
define( 'WP_AUTO_UPDATE_CORE', false );
// WP-Cron runs from step 5.2's CronJob, not on page views.
define( 'DISABLE_WP_CRON', russetleaf_env_bool( 'DISABLE_WP_CRON', false ) );
define( 'WP_DEBUG', russetleaf_env_bool( 'WORDPRESS_DEBUG', false ) );
define( 'WP_DEBUG_DISPLAY', false );
define( 'WP_DEBUG_LOG', false );

// ** The object cache: Valkey through Redis Object Cache's Predis client ** //
define( 'WP_REDIS_HOST', getenv_docker( 'WORDPRESS_REDIS_HOST', 'valkey' ) );
define( 'WP_REDIS_PORT', (int) getenv_docker( 'WORDPRESS_REDIS_PORT', '6379' ) );
define( 'WP_REDIS_CLIENT', 'predis' );
// The plugin is a must-use plugin here, so its drop-in finds Predis through this path.
define( 'WP_REDIS_PLUGIN_PATH', __DIR__ . '/wp-content/mu-plugins/redis-cache' );
// An ACL user (step 4.5): Redis Object Cache takes [user, password].
define( 'WP_REDIS_PASSWORD', array( getenv_docker( 'WORDPRESS_REDIS_USER', 'wordpress' ), getenv_docker( 'WORDPRESS_REDIS_PASSWORD', '' ) ) );
define( 'WP_REDIS_TIMEOUT', 1 );
define( 'WP_REDIS_READ_TIMEOUT', 1 );
define( 'WP_REDIS_DISABLE_DROPIN_AUTOUPDATE', true );
define( 'WP_REDIS_DISABLE_BANNERS', true );
define( 'WP_CACHE_KEY_SALT', getenv_docker( 'WORDPRESS_CACHE_KEY_SALT', '' ) );

// ** Media: S3-Uploads (spec decision 2), straight to the bucket ** //
if ( false !== getenv( 'S3_UPLOADS_BUCKET' ) ) {
	define( 'S3_UPLOADS_BUCKET', getenv( 'S3_UPLOADS_BUCKET' ) );
	define( 'S3_UPLOADS_REGION', getenv_docker( 'S3_UPLOADS_REGION', 'us-east-1' ) );
	define( 'S3_UPLOADS_KEY', getenv_docker( 'S3_UPLOADS_KEY', '' ) );
	define( 'S3_UPLOADS_SECRET', getenv_docker( 'S3_UPLOADS_SECRET', '' ) );
	// The media URL is one setting, so the disaster recovery plan can point it at Cloudflare R2.
	if ( false !== getenv( 'S3_UPLOADS_BUCKET_URL' ) ) {
		define( 'S3_UPLOADS_BUCKET_URL', getenv( 'S3_UPLOADS_BUCKET_URL' ) );
	}
	// The bucket has ACLs disabled (BucketOwnerEnforced), which refuses S3-Uploads'
	// default public-read; this is the only ACL such a bucket accepts.
	define( 'S3_UPLOADS_OBJECT_ACL', 'bucket-owner-full-control' );
	define( 'S3_UPLOADS_AUTOENABLE', true );
}

// ** Admin sign-in: OpenID Connect Generic Client (step 5.8, ADR 1008) ** //
// Set only when the chart's oidc.enabled sets WORDPRESS_OIDC_ISSUER. Every setting is a
// constant, which the plugin uses in place of its stored option and never saves to the
// database, so the admin screens cannot change it. The client secret is read from its
// mounted file, never a variable. Who may sign in is the must-use plugin oidc-admins'.
if ( '' !== (string) getenv( 'WORDPRESS_OIDC_ISSUER' ) ) {
	define( 'OIDC_CLIENT_ID', getenv_docker( 'WORDPRESS_OIDC_CLIENT_ID', '' ) );
	define( 'OIDC_CLIENT_SECRET', getenv_docker( 'WORDPRESS_OIDC_CLIENT_SECRET', '' ) );
	define( 'OIDC_ISSUER', getenv( 'WORDPRESS_OIDC_ISSUER' ) );
	define( 'OIDC_ENDPOINT_LOGIN_URL', getenv_docker( 'WORDPRESS_OIDC_ENDPOINT_LOGIN_URL', '' ) );
	define( 'OIDC_ENDPOINT_TOKEN_URL', getenv_docker( 'WORDPRESS_OIDC_ENDPOINT_TOKEN_URL', '' ) );
	define( 'OIDC_ENDPOINT_USERINFO_URL', getenv_docker( 'WORDPRESS_OIDC_ENDPOINT_USERINFO_URL', '' ) );
	define( 'OIDC_ENDPOINT_JWKS_URL', getenv_docker( 'WORDPRESS_OIDC_ENDPOINT_JWKS_URL', '' ) );
	define( 'OIDC_CLIENT_SCOPE', 'openid email profile' );
	define( 'OIDC_ENABLE_PKCE', 1 );
	// /wp-login.php sends the browser to the provider at once.
	define( 'OIDC_LOGIN_TYPE', 'auto' );
	// Pending step 5.8's decision 5 (the operator's): whether a first sign-in creates an
	// account. Set to 0, the spec's recommendation B: no account is created at sign-in;
	// each one is made beforehand with wp-cli (wp user create), and a sign-in is only
	// linked to an existing account by its verified address, never an unverified one.
	// The administrator the install Job creates is NOT linked as installed: its address
	// is install.adminEmail, a Google group nobody signs in as, so it must first be set
	// to the admin's Workspace address (wp user update rl-admin --user_email=...); until
	// then the sign-in is refused with "Can not authorize.". Options A and C would set 1,
	// where oidc-admins still limits creation to allowed addresses.
	define( 'OIDC_CREATE_IF_DOES_NOT_EXIST', 0 );
	define( 'OIDC_LINK_EXISTING_USERS', 1 );
	define( 'OIDC_LINK_UNVERIFIED_USERS', 0 );
	define( 'OIDC_ENFORCE_PRIVACY', 0 );
}

// ** OpenTelemetry: off unless OTEL_PHP_AUTOLOAD_ENABLED=true (read by the SDK) ** //

// ** HTTPS (step 5.2's decision on X-Forwarded-Proto: option B) ** //
// Every public request reaches the site only through Cloudflare over HTTPS and the
// tunnel, while the cluster's gateway replaces X-Forwarded-Proto with "http" (Cilium's
// default), so the header cannot be read. The site therefore always counts as HTTPS,
// unless RUSSETLEAF_FORCE_HTTPS is "false" (the local Compose setup only), and the admin
// pages require it (FORCE_SSL_ADMIN, as WordPress's HTTPS guide shows).
if ( 'false' !== strtolower( (string) getenv_docker( 'RUSSETLEAF_FORCE_HTTPS', 'true' ) ) ) {
	$_SERVER['HTTPS'] = 'on';
	define( 'FORCE_SSL_ADMIN', true );
}

/** Absolute path to the WordPress directory. */
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}

/** Sets up WordPress vars and included files. */
require_once ABSPATH . 'wp-settings.php';
