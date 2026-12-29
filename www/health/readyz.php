<?php
/**
 * The readiness check, served at /readyz on port 8080 (Phase 1 step 5.2): answers 200
 * only when WordPress's database answers and WordPress is installed, so the chart's pods
 * are not ready on an empty database before the first-run Job has installed the site,
 * and leave the Service while the database cannot be reached.
 *
 * WordPress is loaded with SHORTINIT: the configuration, the database connection
 * (wp-content/db.php, over TLS) and the object cache, without plugins or themes. A
 * database that cannot be reached ends the request in WordPress's own error page with
 * status 500; a database without WordPress's tables answers 503.
 *
 * This program is licensed under the terms of the GNU General Public License v3.0.
 *
 * @package RussetLeaf
 */

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress's own constant.
define( 'SHORTINIT', true );
require '/usr/src/wordpress/wp-load.php';

header( 'Content-Type: text/plain; charset=utf-8' );
header( 'Cache-Control: no-store' );

global $wpdb;
$wpdb->suppress_errors( true );
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- a health check must reach the database itself; the table name is WordPress's own.
$russetleaf_siteurl = $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'siteurl'" );

if ( null === $russetleaf_siteurl || '' === $russetleaf_siteurl ) {
	http_response_code( 503 );
	echo "not installed\n";
	exit( 0 );
}
echo "ok\n";
